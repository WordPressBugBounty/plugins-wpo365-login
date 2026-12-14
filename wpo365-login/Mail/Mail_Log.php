<?php

namespace Wpo\Mail;

use Wpo\Core\Permissions_Helpers;
use Wpo\Core\WordPress_Helpers;
use Wpo\Core\Wpmu_Helpers;
use Wpo\Services\Log_Service;
use Wpo\Services\Options_Service;
use Wpo\Services\Request_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Mail\Mail_Log' ) ) {

	/**
	 * Owns the wpo365_mail table (schema and upgrades) and records every email that wp_mail() sends.
	 *
	 * Ships with the free plugins. The premium Mail_Db adds search, sorting and (re)sending on top of it.
	 *
	 * @since 46.0
	 */
	class Mail_Log {

		const DB_VERSION        = '2';
		const DB_VERSION_OPTION = 'wpo365_mail_db_version';

		const STATUS_NOT_SENT         = 'not_sent';
		const STATUS_SENT_WITH_ERRORS = 'sent_with_errors';
		const STATUS_SENT             = 'sent';

		/**
		 * Column names per table, cached for the request.
		 *
		 * @var array
		 */
		private static $columns = array();

		/**
		 * Filters wp_mail: logs the email and memoizes the row's ID as "mail_log_id" in the request, so that the Mailer
		 * can record the result. A resend (marked with "mail_resend_id") reuses its existing row.
		 *
		 * @param array $wp_mail The wp_mail() arguments (to, subject, message, headers, attachments).
		 *
		 * @return array The same arguments, unchanged.
		 */
		public static function add_mail_log( $wp_mail ) {
			if ( ! Options_Service::get_global_boolean_var( 'mail_log' ) || ! is_array( $wp_mail ) ) {
				return $wp_mail;
			}

			$request = self::get_request();
			$request->remove_item( 'mail_log_non_fatal' );
			$request->remove_item( 'mail_log_from' );
			$request->set_item( 'mail_log_recipients', self::get_intended_recipients( $wp_mail ) );
			$request->set_item( 'mail_log_attachments', self::get_intended_attachments( $wp_mail ) );

			$resend_id = $request->get_item( 'mail_resend_id' );

			// Premium plugins released before WPO365 45.3 (e.g. INTEGRATE and MAIL 45.1) mark a resend only with mail_log_id (and have no on_wp_mail_failed()).
			if ( empty( $resend_id ) && class_exists( '\Wpo\Mail\Mail_Db' ) && ! method_exists( '\Wpo\Mail\Mail_Db', 'on_wp_mail_failed' ) ) {
				$resend_id = $request->get_item( 'mail_log_id' );
			}

			if ( ! self::ensure_mail_table() ) {
				$request->remove_item( 'mail_log_id' );
				return $wp_mail;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();

			if ( ! empty( $resend_id ) ) {
				$request->remove_item( 'mail_resend_id' );
				$request->set_item( 'mail_log_id', $resend_id );

				// mail_sent_with_errors describes the last attempt only.
				$wpdb->update( $table_name, array( 'mail_sent_with_errors' => 0 ), array( 'id' => absint( $resend_id ) ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				Log_Service::write_log( 'DEBUG', sprintf( '%s -> Not creating a new log entry for an item that is being sent again [ID: %d]', __METHOD__, $resend_id ) );
				return $wp_mail;
			}

			$request->remove_item( 'mail_log_id' );

			$to          = isset( $wp_mail['to'] ) ? $wp_mail['to'] : array();
			$headers     = isset( $wp_mail['headers'] ) ? $wp_mail['headers'] : array();
			$attachments = isset( $wp_mail['attachments'] ) ? $wp_mail['attachments'] : array();
			$attachments = is_string( $attachments ) ? self::get_intended_attachments( $wp_mail ) : $attachments;
			$blog_id     = $request->get_item( 'mail_log_blog_id' );
			$info        = $request->get_item( 'mail_log_info' );
			$request->remove_item( 'mail_log_blog_id' );
			$request->remove_item( 'mail_log_info' );

			$data    = array(
				// wp_mail() splits a string of recipients on commas, so log the list it actually sends to.
				'mail_to'               => is_string( $to ) ? wp_json_encode( array_map( 'trim', explode( ',', $to ) ) ) : wp_json_encode( $to ),
				'mail_subject'          => isset( $wp_mail['subject'] ) ? $wp_mail['subject'] : '',
				'mail_body'             => isset( $wp_mail['message'] ) ? $wp_mail['message'] : '',
				'mail_headers'          => is_string( $headers ) ? wp_json_encode( array( $headers ) ) : wp_json_encode( $headers ),
				'mail_attachments'      => wp_json_encode( $attachments ),
				'mail_success'          => 0,
				'mail_error'            => null,
				'mail_sent_with_errors' => 0,
				'mail_blog_id'          => empty( $blog_id ) ? get_current_blog_id() : absint( $blog_id ),
			);
			$formats = array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d' );

			$rows_inserted = $wpdb->insert( $table_name, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

			// The table may have lost its new columns (e.g. recreated by an older plugin version).
			if ( $rows_inserted !== 1 && WordPress_Helpers::stripos( $wpdb->last_error, 'unknown column' ) !== false ) {
				self::delete_db_version();

				if ( self::ensure_mail_table() ) {
					$rows_inserted = $wpdb->insert( $table_name, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				}
			}

			if ( $rows_inserted !== 1 ) {
				Log_Service::write_log( 'ERROR', sprintf( '%s -> Could not write mail log entry to the database [Error: %s]', __METHOD__, $wpdb->last_error ) );
				return $wp_mail;
			}

			$mail_log_id = (int) $wpdb->insert_id;
			$request->set_item( 'mail_log_id', $mail_log_id );
			$request->set_item( 'mail_log_inserted_id', $mail_log_id );

			if ( ! empty( $info ) ) {
				self::append_info( $mail_log_id, $info );
			}

			// After every 100th logged item check if any older entries needs deleting
			if ( $mail_log_id % 100 === 0 ) {
				self::mail_log_retention();
			}

			return $wp_mail;
		}

		/**
		 * Updates the mail log entry of the email being sent (the row memoized as "mail_log_id" in the request).
		 *
		 * A call that doesn't count as an attempt only adds its message. If it reports an error, that error didn't stop
		 * the email, and a successful attempt that follows marks the entry as sent with errors.
		 *
		 * @param bool   $success       Whether the email was sent successfully.
		 * @param string $error_message Message to append to the entry's mail_error.
		 * @param bool   $count_attempt Whether this ends the attempt (increments mail_attempts, sets mail_last_attempt).
		 *
		 * @return void
		 */
		public static function update_mail_log( $success = false, $error_message = null, $count_attempt = false ) {
			$request = self::get_request();

			if ( ! $count_attempt && ! $success ) {
				$request->set_item( 'mail_log_non_fatal', true );
			}

			if ( ! Options_Service::get_global_boolean_var( 'mail_log' ) ) {
				return;
			}

			$mail_log_id = $request->get_item( 'mail_log_id' );

			if ( empty( $mail_log_id ) ) {
				Log_Service::write_log( 'WARN', sprintf( '%s -> Failed to obtain the memoized mail log ID', __METHOD__ ) );
				return;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();
			$row        = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT * FROM `{$table_name}` WHERE `id` = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$mail_log_id
				)
			);

			if ( empty( $row ) ) {
				Log_Service::write_log( 'WARN', sprintf( '%s -> Failed to retrieve an existing mail log entry for entry with ID %d', __METHOD__, $mail_log_id ) );
				return;
			}

			$updates = array( 'mail_error' => self::join_messages( $row->mail_error, $error_message ) );

			if ( $count_attempt ) {
				$updates['mail_success'] = $success ? 1 : 0;

				if ( $success ) {
					$updates['mail_sent'] = WordPress_Helpers::time_zone_corrected_formatted_date();
				}

				if ( property_exists( $row, 'mail_attempts' ) ) {
					$updates['mail_attempts']     = empty( $row->mail_attempts ) ? 1 : (int) $row->mail_attempts + 1;
					$updates['mail_last_attempt'] = WordPress_Helpers::time_zone_corrected_formatted_date( floor( time() / 60 ) * 60 );
				}

				if ( property_exists( $row, 'mail_sent_with_errors' ) ) {
					$updates['mail_sent_with_errors'] = $success && ! empty( $request->get_item( 'mail_log_non_fatal' ) ) ? 1 : 0;
				}

				$mail_from = $request->get_item( 'mail_log_from' );

				if ( ! empty( $mail_from ) && property_exists( $row, 'mail_from' ) ) {
					$updates['mail_from'] = $mail_from;
				}

				$request->remove_item( 'mail_log_non_fatal' );
				$request->remove_item( 'mail_log_from' );
			}

			$wpdb->update( $table_name, $updates, array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		/**
		 * Records an error that wp_mail() caught itself (e.g. an invalid From address, or PHPMailer failing to send
		 * when the Graph Mailer did not take over) as a failed attempt for the current mail log entry.
		 *
		 * @param \WP_Error $error The error that wp_mail() passes to the wp_mail_failed action.
		 *
		 * @return void
		 */
		public static function on_wp_mail_failed( $error ) {
			$request = self::get_request();

			if ( empty( $request->get_item( 'mail_log_id' ) ) ) {
				return;
			}

			$error_message = is_wp_error( $error ) ? $error->get_error_message() : 'Unknown error';

			// Counts the attempt and clears mail_log_id.
			Mailer::update_mail_log(
				sprintf( 'WordPress could not send the email [Error: %s]', esc_html( $error_message ) ),
				false,
				'ERROR',
				true
			);
		}

		/**
		 * Safety net: clears the current mail log ID once wp_mail() has finished, in case nothing else did (e.g. when
		 * PHPMailer sent the email because the Graph Mailer did not take over).
		 *
		 * @return void
		 */
		public static function on_wp_mail_succeeded() {
			$request = self::get_request();
			$request->remove_item( 'mail_log_id' );
			$request->remove_item( 'mail_log_recipients' );
			$request->remove_item( 'mail_log_attachments' );
		}

		/**
		 * The status of a mail log entry. Must match get_status_condition().
		 *
		 * @param object $row A mail log row with mail_success, mail_sent and (optionally) mail_sent_with_errors.
		 *
		 * @return string One of the STATUS_* constants.
		 */
		public static function get_status( $row ) {
			$success = ! empty( $row->mail_success );

			if ( ! $success && $row->mail_sent === null ) {
				return self::STATUS_NOT_SENT;
			}

			if ( ! $success || ! empty( $row->mail_sent_with_errors ) ) {
				return self::STATUS_SENT_WITH_ERRORS;
			}

			return self::STATUS_SENT;
		}

		/**
		 * The SQL condition for a status. Must match get_status().
		 *
		 * @param string $status One of the STATUS_* constants.
		 *
		 * @return string The condition, or an empty string for an unknown status.
		 */
		public static function get_status_condition( $status ) {
			$not_sent = 'IFNULL(`mail_success`, 0) = 0 AND `mail_sent` IS NULL';

			if ( $status === self::STATUS_NOT_SENT ) {
				return "($not_sent)";
			}

			if ( $status === self::STATUS_SENT_WITH_ERRORS ) {
				return "(NOT ($not_sent) AND (IFNULL(`mail_success`, 0) = 0 OR IFNULL(`mail_sent_with_errors`, 0) = 1))";
			}

			return '';
		}

		/**
		 * The WHERE clause for the quick filter in $args['status']. Premium adds its own conditions with " AND ...".
		 *
		 * @param array $args Query arguments.
		 *
		 * @return string A WHERE clause that is always valid SQL.
		 */
		public static function get_where_clause( $args ) {
			$status    = isset( $args['status'] ) ? $args['status'] : '';
			$condition = self::get_status_condition( $status );

			return empty( $condition ) ? 'WHERE 1=1' : "WHERE $condition";
		}

		/**
		 * The number of entries per quick filter.
		 *
		 * @param string $filter_sql Extra conditions, each starting with " AND " (premium: search and date range).
		 * @param array  $params     The values for the placeholders in $filter_sql.
		 *
		 * @return array Keys all, not_sent and sent_with_errors.
		 */
		public static function get_counts( $filter_sql = '', $params = array() ) {
			global $wpdb;
			$table_name = self::get_mail_table_name();
			$not_sent   = self::get_status_condition( self::STATUS_NOT_SENT );
			$with_error = self::get_status_condition( self::STATUS_SENT_WITH_ERRORS );
			$sql        = "SELECT COUNT(*) AS `all_count`, SUM(CASE WHEN $not_sent THEN 1 ELSE 0 END) AS `not_sent`, SUM(CASE WHEN $with_error THEN 1 ELSE 0 END) AS `sent_with_errors` FROM `{$table_name}` WHERE 1=1{$filter_sql}";

			$row = $wpdb->get_row( empty( $params ) ? $sql : $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared

			return array(
				'all'                         => empty( $row ) ? 0 : (int) $row->all_count,
				self::STATUS_NOT_SENT         => empty( $row ) ? 0 : (int) $row->not_sent,
				self::STATUS_SENT_WITH_ERRORS => empty( $row ) ? 0 : (int) $row->sent_with_errors,
			);
		}

		/**
		 * The columns that the list selects (everything but the body).
		 *
		 * @return string
		 */
		public static function get_list_columns() {
			return '`id`, `mail_sent`, `mail_to`, `mail_subject`, `mail_headers`, `mail_attachments`, `mail_success`, `mail_error`, `mail_attempts`, `mail_last_attempt`, `mail_from`, `mail_sent_with_errors`, `mail_resent_as`, `mail_blog_id`';
		}

		/**
		 * The free list: newest first, one page, filtered by status.
		 *
		 * @param array $args Keys status, paged (1-based) and per_page.
		 *
		 * @return array Keys items, total and counts.
		 */
		public static function query( $args ) {
			$result = array(
				'items'  => array(),
				'total'  => 0,
				'counts' => array(
					'all'                         => 0,
					self::STATUS_NOT_SENT         => 0,
					self::STATUS_SENT_WITH_ERRORS => 0,
				),
			);

			if ( ! self::ensure_mail_table() ) {
				return $result;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();
			$where      = self::get_where_clause( $args );
			$per_page   = isset( $args['per_page'] ) ? max( 1, absint( $args['per_page'] ) ) : 20;
			$paged      = isset( $args['paged'] ) ? max( 1, absint( $args['paged'] ) ) : 1;
			$columns    = self::get_list_columns();

			$result['items'] = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT $columns FROM `{$table_name}` $where ORDER BY `id` DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$per_page,
					( $paged - 1 ) * $per_page
				)
			);

			$result['total']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table_name}` $where" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result['counts'] = self::get_counts();

			if ( ! is_array( $result['items'] ) ) {
				$result['items'] = array();
			}

			return $result;
		}

		/**
		 * Splits a mail_error value into its messages ("ID #n | text | ID #n | text") and sanitizes each one.
		 *
		 * @param string $mail_error The entry's mail_error.
		 *
		 * @return array The messages, as HTML that is safe to print.
		 */
		public static function get_info_messages( $mail_error ) {
			if ( empty( $mail_error ) || ! is_string( $mail_error ) ) {
				return array();
			}

			$messages = preg_split( '/(?:^|\s\|\s)ID #\d*\s\|\s/', $mail_error, -1, PREG_SPLIT_NO_EMPTY );
			$messages = is_array( $messages ) ? $messages : array( $mail_error );
			$result   = array();

			foreach ( $messages as $message ) {
				$message = trim( $message );

				if ( $message !== '' ) {
					$result[] = wp_kses( $message, WordPress_Helpers::get_allowed_message_html() );
				}
			}

			return $result;
		}

		/**
		 * Appends a message to an entry's mail_error, in the same format as the Mailer's messages.
		 *
		 * @param int    $id      The entry's ID.
		 * @param string $message The message (may contain HTML; it's sanitized when shown).
		 *
		 * @return void
		 */
		public static function append_info( $id, $message ) {
			if ( ! self::mail_table_exists() ) {
				return;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();
			$mail_error = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT `mail_error` FROM `{$table_name}` WHERE `id` = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$id
				)
			);

			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$table_name,
				array( 'mail_error' => self::join_messages( $mail_error, sprintf( 'ID #%d | %s', $id, $message ) ) ),
				array( 'id' => absint( $id ) ),
				array( '%s' ),
				array( '%d' )
			);
		}

		/**
		 * Records that an entry was sent again as a new entry, so that auto-retry skips the original.
		 *
		 * @param int $id     The original entry's ID.
		 * @param int $new_id The new entry's ID.
		 *
		 * @return bool True if the original was updated.
		 */
		public static function mark_resent( $id, $new_id ) {
			if ( ! self::has_column( 'mail_resent_as' ) ) {
				return false;
			}

			global $wpdb;
			$result = $wpdb->update( self::get_mail_table_name(), array( 'mail_resent_as' => absint( $new_id ) ), array( 'id' => absint( $id ) ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

			return $result !== false;
		}

		/**
		 * Deletes all entries.
		 *
		 * @return bool True if truncated, false if the table was not found.
		 */
		public static function truncate_mail_log() {
			if ( ! self::mail_table_exists() ) {
				Log_Service::write_log( 'WARN', __METHOD__ . ' -> Trying to truncate the mail log but the wpo365_mail table does not exist' );
				return false;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();
			$wpdb->query( "TRUNCATE TABLE `{$table_name}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Log_Service::write_log( 'DEBUG', __METHOD__ . ' -> Truncated the wpo365_mail table successfully' );

			return empty( $wpdb->last_error );
		}

		/**
		 * Deletes entries older than the configured retention period (default 90 days).
		 *
		 * @return void
		 */
		public static function mail_log_retention() {
			if ( ! self::mail_table_exists() ) {
				return;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();
			$retention  = Options_Service::get_global_numeric_var( 'mail_log_retention' );
			$retention  = empty( $retention ) ? 90 : $retention;

			$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"DELETE FROM `{$table_name}` WHERE `mail_last_attempt` < CURDATE() - INTERVAL %d DAY", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$retention
				)
			);

			if ( ! empty( $wpdb->last_error ) ) {
				Log_Service::write_log( 'ERROR', sprintf( '%s -> Failed to delete items older than %d days from %s [error: %s]', __METHOD__, $retention, $table_name, $wpdb->last_error ) );
			} else {
				Log_Service::write_log( 'DEBUG', sprintf( '%s -> Deleted %d items older than %d days from %s', __METHOD__, $result, $retention, $table_name ) );
			}
		}

		/**
		 * Whether the current user may view, resend and delete the mail log. On a multisite, the network's mail log
		 * is for super admins only.
		 *
		 * @return bool
		 */
		public static function user_can_manage_mail_log() {
			$user = wp_get_current_user();

			if ( ! Permissions_Helpers::user_is_admin( $user ) ) {
				return false;
			}

			if ( ! is_multisite() ) {
				return true;
			}

			if ( Options_Service::mu_use_subsite_options() && ! Wpmu_Helpers::mu_is_network_admin() ) {
				return true;
			}

			return is_super_admin( $user->ID );
		}

		/**
		 * Creates the table, or adds the columns it's missing. Gated by a schema-version option, written only once
		 * every column exists.
		 *
		 * @return bool True if the table exists with every column.
		 */
		public static function ensure_mail_table() {
			$table_exists = self::mail_table_exists();

			if ( $table_exists && self::get_db_version() === self::DB_VERSION ) {
				return true;
			}

			global $wpdb;
			$table_name = self::get_mail_table_name();

			// A failing CREATE or ALTER must not print database errors into the response.
			$suppress = $wpdb->suppress_errors();

			if ( ! $table_exists ) {
				self::create_mail_table();
			} else {
				self::add_missing_columns();
			}

			$wpdb->suppress_errors( $suppress );
			unset( self::$columns[ $table_name ] );

			$missing = array_diff( array_keys( self::get_column_definitions() ), self::get_columns() );

			if ( ! empty( $missing ) || ! self::mail_table_exists() ) {
				Log_Service::write_log(
					'ERROR',
					sprintf(
						'%s -> Could not create or update the mail log table %s [missing columns: %s] [error: %s]',
						__METHOD__,
						$table_name,
						implode( ', ', $missing ),
						$wpdb->last_error
					)
				);
				return false;
			}

			self::set_db_version();
			return true;
		}

		/**
		 * Whether the mail log table has a column.
		 *
		 * @param string $column The column name.
		 *
		 * @return bool
		 */
		public static function has_column( $column ) {
			return in_array( $column, self::get_columns(), true );
		}

		/**
		 * The mail log table of the current context (the subsite's table when it uses its own options).
		 *
		 * @return string
		 */
		public static function get_mail_table_name() {
			global $wpdb;

			if ( self::uses_subsite_table() ) {
				return $wpdb->prefix . 'wpo365_mail';
			}

			return $wpdb->base_prefix . 'wpo365_mail';
		}

		/**
		 * Whether the mail log table exists.
		 *
		 * @return bool
		 */
		public static function mail_table_exists() {
			global $wpdb;
			$table_name = self::get_mail_table_name();

			return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) ) === $table_name; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		/**
		 * The intended recipients of an email: To, plus Cc and Bcc from the headers, lowercased. Takes the address from
		 * "Name <addr>", as wp_mail() does.
		 *
		 * @param array $wp_mail The wp_mail() arguments.
		 *
		 * @return array
		 */
		public static function get_intended_recipients( $wp_mail ) {
			$recipients = array();
			$to         = isset( $wp_mail['to'] ) ? $wp_mail['to'] : array();
			$headers    = isset( $wp_mail['headers'] ) ? $wp_mail['headers'] : array();
			$lists      = array( is_array( $to ) ? implode( ',', $to ) : (string) $to );

			if ( ! is_array( $headers ) ) {
				$headers = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
			}

			foreach ( $headers as $header ) {

				if ( ! is_string( $header ) || strpos( $header, ':' ) === false ) {
					continue;
				}

				list( $name, $content ) = explode( ':', $header, 2 );
				$name                   = strtolower( trim( $name ) );

				if ( $name === 'cc' || $name === 'bcc' ) {
					$lists[] = $content;
				}
			}

			foreach ( $lists as $list ) {

				foreach ( explode( ',', $list ) as $recipient ) {

					if ( preg_match( '/(.*)<(.+)>/', $recipient, $matches ) && count( $matches ) === 3 ) {
						$recipient = $matches[2];
					}

					$recipient = strtolower( trim( $recipient ) );

					// A display name with a comma is split as well; its parts carry no address.
					if ( strpos( $recipient, '@' ) !== false ) {
						$recipients[] = $recipient;
					}
				}
			}

			return array_values( array_unique( $recipients ) );
		}

		/**
		 * The paths of the attachments passed to wp_mail(), which drops a file it can't attach without a word.
		 *
		 * @param array $wp_mail The wp_mail() arguments.
		 *
		 * @return array
		 */
		public static function get_intended_attachments( $wp_mail ) {
			$attachments = isset( $wp_mail['attachments'] ) ? $wp_mail['attachments'] : array();

			if ( ! is_array( $attachments ) ) {
				$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
			}

			$result = array();

			foreach ( $attachments as $attachment ) {

				if ( is_string( $attachment ) && trim( $attachment ) !== '' ) {
					$result[] = $attachment;
				}
			}

			return $result;
		}

		/**
		 * The column definitions after mail_error, i.e. those that older tables may be missing.
		 *
		 * @return array Column name => definition.
		 */
		private static function get_column_definitions() {
			return array(
				'mail_attempts'         => 'tinyint DEFAULT 0',
				'mail_last_attempt'     => 'datetime NULL DEFAULT NULL',
				'mail_from'             => 'varchar(320) NULL DEFAULT NULL',
				'mail_sent_with_errors' => 'tinyint DEFAULT 0',
				'mail_resent_as'        => 'bigint NULL DEFAULT NULL',
				'mail_blog_id'          => 'bigint NULL DEFAULT NULL',
			);
		}

		/**
		 * Creates the table. Only called when it doesn't exist, so dbDelta() never compares columns.
		 *
		 * @return void
		 */
		private static function create_mail_table() {
			global $wpdb;
			$table_name      = self::get_mail_table_name();
			$charset_collate = $wpdb->get_charset_collate();
			$columns         = '';

			foreach ( self::get_column_definitions() as $name => $definition ) {
				$columns .= "\n\t\t\t\t$name $definition,";
			}

			$sql = "CREATE TABLE {$table_name} (
				id bigint NOT NULL AUTO_INCREMENT,
				mail_sent datetime NULL DEFAULT NULL,
				mail_to text NOT NULL,
				mail_subject text,
				mail_body longtext,
				mail_headers text,
				mail_attachments text,
				mail_success tinyint(1),
				mail_error text,$columns
				PRIMARY KEY  (id)
			) {$charset_collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );
		}

		/**
		 * Adds the columns an existing table is missing.
		 *
		 * @return void
		 */
		private static function add_missing_columns() {
			global $wpdb;
			$table_name = self::get_mail_table_name();
			$existing   = self::get_columns();
			$changes    = array();

			foreach ( self::get_column_definitions() as $name => $definition ) {

				if ( ! in_array( $name, $existing, true ) ) {
					$changes[] = "ADD COLUMN `$name` $definition";
				}
			}

			// Tables from before 24.0 required mail_sent.
			if ( ! in_array( 'mail_attempts', $existing, true ) ) {
				$changes[] = 'MODIFY COLUMN `mail_sent` datetime NULL DEFAULT NULL';
			}

			if ( empty( $changes ) ) {
				return;
			}

			$wpdb->query( "ALTER TABLE `{$table_name}` " . implode( ', ', $changes ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		/**
		 * The table's column names, cached for the request.
		 *
		 * @return array
		 */
		private static function get_columns() {
			global $wpdb;
			$table_name = self::get_mail_table_name();

			if ( ! isset( self::$columns[ $table_name ] ) ) {
				$suppress                     = $wpdb->suppress_errors();
				$columns                      = $wpdb->get_col( "SHOW COLUMNS FROM `{$table_name}`", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::$columns[ $table_name ] = is_array( $columns ) ? $columns : array();
				$wpdb->suppress_errors( $suppress );
			}

			return self::$columns[ $table_name ];
		}

		/**
		 * Joins an existing mail_error and a new message.
		 *
		 * @param string|null $mail_error The existing value.
		 * @param string|null $message    The new message.
		 *
		 * @return string|null
		 */
		private static function join_messages( $mail_error, $message ) {
			if ( empty( $message ) ) {
				return $mail_error;
			}

			return empty( $mail_error ) ? $message : sprintf( '%s | %s', $mail_error, $message );
		}

		/**
		 * Whether the current context uses the subsite's own table (as Mail_Db::get_mail_table_name()).
		 *
		 * @return bool
		 */
		private static function uses_subsite_table() {
			return Options_Service::mu_use_subsite_options() && ! Wpmu_Helpers::mu_is_network_admin();
		}

		private static function get_db_version() {
			return self::uses_subsite_table() ? get_option( self::DB_VERSION_OPTION ) : get_site_option( self::DB_VERSION_OPTION );
		}

		private static function set_db_version() {
			if ( self::uses_subsite_table() ) {
				update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
			} else {
				update_site_option( self::DB_VERSION_OPTION, self::DB_VERSION );
			}
		}

		private static function delete_db_version() {
			if ( self::uses_subsite_table() ) {
				delete_option( self::DB_VERSION_OPTION );
			} else {
				delete_site_option( self::DB_VERSION_OPTION );
			}
		}

		private static function get_request() {
			$request_service = Request_Service::get_instance();
			return $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
		}
	}
}
