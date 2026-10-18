<?php

namespace Wpo\Services;

use Wpo\Core\Compatibility_Helpers;
use Wpo\Services\Authentication_Service;
use Wpo\Services\Error_Service;
use Wpo\Services\Log_Service;
use Wpo\Services\Options_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Services\Teams_Token_Service' ) ) {

	class Teams_Token_Service {

		/**
		 * Set to true once the table has been confirmed to exist in the current request.
		 *
		 * @var bool
		 */
		private static $table_ready = false;

		/**
		 * IDs of the users whose tokens have already been cleared in the current request (wp_logout fires after
		 * clear_auth_cookie).
		 *
		 * @var int[]
		 */
		private static $cleared = array();

		/**
		 * Fingerprint of the token memoized in the current request (see clear_unassigned_token()).
		 *
		 * @var string|null
		 */
		private static $memoized = null;

		/**
		 * Accepts a token that Microsoft Teams obtained for the user only once. Such a token cannot carry a WPO365 nonce
		 * and Teams hands out the same token until shortly before it expires, so its fingerprint is stored until then -
		 * or until the user signs out (see clear_token()). Writes directly to the database, bypassing any persistent object
		 * cache, and lets the primary key decide.
		 *
		 * Calls Authentication_Service::goodbye() and exits on failure:
		 *   - Token used before → Error_Service::TAMPERED_WITH
		 *   - Database error    → Error_Service::CHECK_LOG
		 *
		 * Approximately once per 100 calls, fingerprints of tokens that have expired are purged from the table.
		 *
		 * @since 45.1
		 *
		 * @param string $token  The (verified) token as it was posted.
		 * @param int    $expiry The token's exp claim.
		 *
		 * @return string The token's fingerprint, to link it to the user once signed in (see assign_user()).
		 */
		public static function memoize_token( $token, $expiry ) {
			global $wpdb;

			self::maybe_create_table();

			$table_name  = self::table_name();
			$fingerprint = hash( 'sha256', $token );

			// Same leeway as Jwt_Token_Service::validate_signature() allows after a token's expiry.
			$leeway     = Options_Service::get_global_numeric_var( 'leeway' );
			$leeway     = empty( $leeway ) ? 300 : $leeway;
			$expires_at = gmdate( 'Y-m-d H:i:s', intval( $expiry ) + $leeway );

			// Returns the number of rows inserted: 0 when the primary key already exists.
			$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"INSERT IGNORE INTO `{$table_name}` (fingerprint, expires_at) VALUES (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$fingerprint,
					$expires_at
				)
			);

			if ( $inserted === false ) {
				Compatibility_Helpers::compat_warning(
					sprintf(
						'%s -> Could not save the fingerprint of a Microsoft Teams token and therefore the user could not be signed in with Microsoft Teams (silent authentication) [Error: %s]',
						__METHOD__,
						$wpdb->last_error
					)
				);
				Authentication_Service::goodbye( Error_Service::CHECK_LOG );
			}

			if ( $inserted === 0 ) {
				Log_Service::write_log(
					'WARN',
					sprintf(
						'%s -> A Microsoft Teams token has been used before [fp=%s]. The user can sign in again with Microsoft Teams once that token has expired.',
						__METHOD__,
						substr( $fingerprint, 0, 8 )
					)
				);
				Authentication_Service::goodbye( Error_Service::TAMPERED_WITH );
			}

			// Releases the token at the end of the request unless a user has been signed in with it - also after goodbye() exits.
			self::$memoized = $fingerprint;
			add_action( 'shutdown', '\Wpo\Services\Teams_Token_Service::clear_unassigned_token' );

			// Delete fingerprints of tokens that have expired.
			if ( wp_rand( 1, 100 ) === 1 ) {
				$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->prepare(
						"DELETE FROM `{$table_name}` WHERE expires_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						gmdate( 'Y-m-d H:i:s' )
					)
				);
			}

			return $fingerprint;
		}

		/**
		 * Links the fingerprint of a Microsoft Teams token to the WordPress user it signed in, so that clear_token() can let
		 * the token be used again once that user signs out.
		 *
		 * @since 45.1
		 *
		 * @param string $fingerprint As returned by memoize_token().
		 * @param int    $wp_user_id
		 *
		 * @return void
		 */
		public static function assign_user( $fingerprint, $wp_user_id ) {
			global $wpdb;

			if ( empty( $fingerprint ) || empty( $wp_user_id ) ) {
				return;
			}

			$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				self::table_name(),
				array( 'user_id' => intval( $wp_user_id ) ),
				array( 'fingerprint' => $fingerprint ),
				array( '%d' ),
				array( '%s' )
			);

			if ( $updated === false ) {
				Log_Service::write_log(
					'ERROR',
					sprintf(
						'%s -> Could not link the fingerprint of a Microsoft Teams token to user %d, so the token cannot be used again after the user signs out [Error: %s]',
						__METHOD__,
						$wp_user_id,
						$wpdb->last_error
					)
				);
			}
		}

		/**
		 * Lets the Microsoft Teams tokens of a user who signs out of WordPress be used again, so that the user can sign
		 * in again inside Teams with the same (cached) token. Hooked on wp_logout and on clear_auth_cookie, which also
		 * fires when a session ends otherwise, e.g. with Authentication_Service::goodbye().
		 *
		 * @since 45.1
		 *
		 * @param int $user_id The user who signs out. wp_logout passes it since WordPress 5.5; before 5.5 and for
		 *                     clear_auth_cookie the current user is taken, which is still set when these actions fire.
		 *
		 * @return void
		 */
		public static function clear_token( $user_id = 0 ) {
			global $wpdb;

			$user_id = empty( $user_id ) ? get_current_user_id() : intval( $user_id );

			if ( empty( $user_id ) || in_array( $user_id, self::$cleared, true ) ) {
				return;
			}

			self::$cleared[] = $user_id;

			if ( ! self::table_exists() ) {
				return;
			}

			$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				self::table_name(),
				array( 'user_id' => $user_id ),
				array( '%d' )
			);

			if ( $deleted === false ) {
				Log_Service::write_log(
					'ERROR',
					sprintf(
						'%s -> Could not clear the Microsoft Teams tokens of user %d after signing out [Error: %s]',
						__METHOD__,
						$user_id,
						$wpdb->last_error
					)
				);
			}
		}

		/**
		 * Lets the token memoized in the current request be used again if the sign-in did not complete, i.e. no
		 * WordPress user has been linked to it (see assign_user()) - e.g. because the user is not allowed to sign in.
		 * Otherwise the next attempt with the same (cached) token would show "tampered with" instead of the real error.
		 * Hooked on shutdown by memoize_token().
		 *
		 * @since 45.1
		 *
		 * @return void
		 */
		public static function clear_unassigned_token() {
			global $wpdb;

			if ( empty( self::$memoized ) ) {
				return;
			}

			$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				self::table_name(),
				array(
					'fingerprint' => self::$memoized,
					'user_id'     => 0,
				),
				array( '%s', '%d' )
			);

			if ( ! empty( $deleted ) ) {
				Log_Service::write_log(
					'DEBUG',
					sprintf(
						'%s -> Cleared the fingerprint of a Microsoft Teams token, because the sign-in did not complete [fp=%s]',
						__METHOD__,
						substr( self::$memoized, 0, 8 )
					)
				);
			}

			self::$memoized = null;
		}

		/**
		 * Returns the table name. Note that we are using base_prefix instead of prefix and thus expect one table per
		 * installation and not per subsite in a WPMU network.
		 *
		 * @return string
		 */
		private static function table_name() {
			global $wpdb;
			return $wpdb->base_prefix . 'wpo365_teams_tokens';
		}

		/**
		 * Whether the table exists. Checked at most once per request once it does, guarded by the static $table_ready
		 * flag.
		 *
		 * @return bool
		 */
		private static function table_exists() {

			if ( self::$table_ready ) {
				return true;
			}

			global $wpdb;
			$table_name = self::table_name();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			self::$table_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name;

			return self::$table_ready;
		}

		/**
		 * Creates the table if it does not already exist. Column types are lowercase, because dbDelta() in WordPress 5.x
		 * and 6.0 compares them case-sensitively.
		 *
		 * @return void
		 */
		private static function maybe_create_table() {

			if ( self::table_exists() ) {
				return;
			}

			global $wpdb;
			$table_name      = self::table_name();
			$charset_collate = $wpdb->get_charset_collate();
			$sql             = "CREATE TABLE {$table_name} (
				fingerprint varchar(64) NOT NULL,
				expires_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (fingerprint)
			) {$charset_collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			self::$table_ready = true;
		}
	}
}
