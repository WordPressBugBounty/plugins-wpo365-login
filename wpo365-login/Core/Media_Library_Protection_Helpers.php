<?php

namespace Wpo\Core;

use Wpo\Services\Log_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Core\Media_Library_Protection_Helpers' ) ) {

	/**
	 * Helpers for Media Library Protection that run inside WordPress: on admin pages, in the health messages and in the
	 * plugin self-test. What runs for a request for a Media Library item, often before WordPress loads, is in
	 * Secure_Download_Handler.
	 *
	 * @since   45.5
	 */
	class Media_Library_Protection_Helpers {

		/**
		 * Option that holds the current site's last probe() result. Its own option, so it's never part of wpo365_options.
		 *
		 * @var string
		 */
		const PROBE_OPTION = 'wpo365_mlda_probe';

		/**
		 * Records where WordPress is, for a website whose wp-content folder isn't inside the WordPress folder (e.g.
		 * Bedrock), so that Secure_Download_Handler can load it. Called on admin pages while Media Library Protection is
		 * on. For the default layout it returns after comparing two strings. Only otherwise does it read the file, and
		 * write it when it's missing or outdated.
		 *
		 * @since   45.5
		 *
		 * @return  void
		 */
		public static function remember_wp_root() {
			$wp_root = untrailingslashit( wp_normalize_path( ABSPATH ) );
			$default = wp_normalize_path( Secure_Download_Handler::default_wp_root() );

			if ( $default === $wp_root || realpath( $default ) === realpath( $wp_root ) ) {
				return;
			}

			$path     = Secure_Download_Handler::wp_root_file_path();
			$contents = Secure_Download_Handler::wp_root_file_contents( $wp_root );

			if ( is_readable( $path ) && file_get_contents( $path ) === $contents ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				return;
			}

			$dir = dirname( $path );

			// Compatibility_Helpers::check_media_folder_layout() warns when WordPress can't be found because this write failed.
			if ( ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) || ! wp_is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir
				return;
			}

			file_put_contents( $path, $contents, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		/**
		 * Creates a test file in the current site's uploads folder, requests it without cookies and deletes it, to check
		 * that the web server routes requests for Media Library items to Secure_Download_Handler, which answers such a
		 * request itself. The file exists, because web servers often treat requests for missing files differently, e.g.
		 * hand them to WordPress' rules first. It isn't an attachment, so it never shows in the Media Library. A redirect
		 * to the same URL over the other scheme (e.g. http to https) is followed once. Stores and returns the result:
		 * - "routed": the handler's answer, with this request's token;
		 * - "not_routed": any other answer, e.g. the web server served the file itself, or a CDN answered;
		 * - "failed": no answer, or 401 (e.g. a website behind Basic authentication), which proves nothing either way;
		 * - "no_file": the test file couldn't be created, so nothing was requested. "error" then holds the reason.
		 *
		 * @since   45.5
		 *
		 * @return  array{result:string,time:int,status:int,error:string}
		 */
		public static function probe() {
			$token  = bin2hex( random_bytes( 16 ) );
			$status = 0;
			$error  = '';
			$url    = '';

			// A .jpg, because that type is almost never removed from the allowed upload types. Only the name is checked.
			// The name must match the pattern in Secure_Download_Handler::handle().
			$upload = wp_upload_bits( 'wpo365-mlda-probe-' . $token . '.jpg', null, 'WPO365' );

			if ( ! empty( $upload['error'] ) ) {
				$result = 'no_file';
				$error  = is_string( $upload['error'] ) ? $upload['error'] : 'unknown error';
			} else {
				$args = array(
					'timeout'     => 5,
					'redirection' => 0,
					// WordPress' own filter for requests to itself.
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
					'headers'     => array( 'Cache-Control' => 'no-cache' ),
				);

				// The URL as WordPress builds it from its address settings. Not the scheme of the current request, because
				// is_ssl() is false in WP-CLI, and behind a proxy that doesn't pass the scheme on.
				$url      = $upload['url'];
				$response = wp_remote_get( $url, $args );
				$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
				$location = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, 'location' );

				// A redirect to the same URL over the other scheme isn't an answer: ask there instead, once. Any other
				// redirect, e.g. WordPress' sign-in redirect, is.
				if (
					in_array( $status, array( 301, 302, 307, 308 ), true )
					&& is_string( $location )
					&& $location !== $url
					&& set_url_scheme( $location, 'https' ) === set_url_scheme( $url, 'https' )
				) {
					$url      = $location;
					$response = wp_remote_get( $url, $args );
					$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
				}

				wp_delete_file( $upload['file'] );

				$header = is_wp_error( $response ) ? '' : wp_remote_retrieve_header( $response, Secure_Download_Handler::PROBE_HEADER );

				if ( $status === 204 && $header === $token ) {
					$result = 'routed';
				} elseif ( $status === 0 || $status === 401 ) {
					$result = 'failed';
				} else {
					$result = 'not_routed';
				}
			}

			Log_Service::write_log(
				$result === 'routed' ? 'DEBUG' : 'WARN',
				$result === 'no_file'
					? sprintf( '%s -> Could not create the test file: %s', __METHOD__, $error )
					: sprintf( '%s -> Request for %s: %s (HTTP status %d)', __METHOD__, $url, $result, $status )
			);

			$probe = array(
				'result' => $result,
				'time'   => time(),
				'status' => $status,
				'error'  => $error,
			);

			update_option( self::PROBE_OPTION, $probe, true );

			return $probe;
		}

		/**
		 * The current site's last probe() result, or null when there is none.
		 *
		 * @since   45.5
		 *
		 * @return  array{result:string,time:int,status:int,error:string}|null
		 */
		public static function get_probe_result() {
			$stored = get_option( self::PROBE_OPTION );

			return is_array( $stored ) && isset( $stored['result'], $stored['time'], $stored['status'] ) ? $stored : null;
		}

		/**
		 * What a probe() result means for the administrator, as an HTML-safe text for the health message and the
		 * self-test. Empty for "routed".
		 *
		 * @since   45.5
		 *
		 * @param   array{result:string,time:int,status:int,error:string} $probe
		 *
		 * @return  string
		 */
		public static function probe_explanation( $probe ) {
			$could_not_check = 'WPO365 could not check whether requests for Media Library items reach it, because';

			switch ( $probe['result'] ) {
				case 'not_routed':
					return sprintf(
						'<em>Media Library Protection</em> is switched on, but a test request for a Media Library item did not reach WPO365 (the web server answered with HTTP status %d). Media Library items are therefore probably not protected. Possible causes are that the web server ignores the .htaccess file in the uploads folder, that nginx has no rule for WPO365, or that Media Library items are served from another host.',
						(int) $probe['status']
					);

				case 'no_file':
					return sprintf(
						'%s it could not create a test file in the uploads folder (%s).',
						$could_not_check,
						esc_html( isset( $probe['error'] ) ? (string) $probe['error'] : '' )
					);

				case 'failed':
					return (int) $probe['status'] === 401
						? $could_not_check . ' the website asked the test request to authenticate (HTTP status 401). Possibly the website is protected with a password.'
						: $could_not_check . ' the website did not answer a test request that it sent to itself. Possibly a firewall blocks such requests, or the server does not allow loopback requests (requests that a website sends to itself).';

				default:
					return '';
			}
		}
	}
}
