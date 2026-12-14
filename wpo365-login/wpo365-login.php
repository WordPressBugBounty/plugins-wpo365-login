<?php
/**
 *  Plugin Name: WPO365 | LOGIN
 *  Plugin URI: https://wordpress.org/plugins/wpo365-login
 *  Description: Seamless Microsoft Entra | Ext. ID | B2C | M365 Integration for WordPress. For SSO, Mail, Roles, Access, Sync, Copilot, SharePoint, PowerBI.
 *  Version: 46.0
 *  Author: marco@wpo365.com
 *  Author URI: https://www.wpo365.com
 *  License: GPL2+
 */

namespace Wpo;

require __DIR__ . '/vendor/autoload.php';

use Wpo\Core\Compatibility_Helpers;
use Wpo\Core\Globals;
use Wpo\Core\Wp_Hooks;

use Wpo\Services\Dependency_Service;
use Wpo\Services\Files_Service;
use Wpo\Services\Request_Service;
use Wpo\Services\Router_Service;
use Wpo\Services\Options_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Login' ) ) {

	class Login {

		/**
		 *
		 * @var \Wpo\Services\Dependency_Service
		 */
		private $dependencies;

		public function __construct() {
			$this->deactivation_hooks();
			add_action( 'plugins_loaded', array( $this, 'unregister_msgraphmailer_autoloader' ), PHP_INT_MIN );
			add_action( 'plugins_loaded', array( $this, 'init' ), 1 );
			add_filter( 'cron_schedules', '\Wpo\Core\Cron_Helpers::add_cron_schedules', 10, 1 ); // phpcs:ignore
		}

		public function get_plugin_url() {
			return plugin_dir_url( __FILE__ );
		}

		public function init() {
			$skip_init = defined( 'WPO_AUTH_SCENARIO' ) && constant( 'WPO_AUTH_SCENARIO' ) === 'internet' && ! \is_admin();

			if ( $skip_init ) {
				add_action( 'login_init', array( $this, 'load' ), 1 );
				add_action( 'init', '\Wpo\Services\Router_Service::add_sso_start_rewrite_rule' );
				add_filter( 'query_vars', '\Wpo\Services\Router_Service::add_sso_start_query_var' );

				// A direct hit on the custom login route (/wpo/login, /wpo/loggedout -
				// premium-only, hence the class_exists guard) must also escape the early return
				// below, the same way a direct hit on /wpo/sso/start already does - otherwise
				// Login_Service_Provider::add_hooks() (and therefore Login_Router::handle_request(),
				// the actual page renderer) would never run for those requests. Unlike the
				// sso_start pair above, Login_Router::add_rewrite_rule()/add_loggedout_rewrite_rule()
				// are NOT registered here too: they call Options_Service internally (via
				// Login_Url_Service::should_use_builtin_loggedout_page()), which needs
				// Globals::set_global_vars()/Options_Service::ensure_options_cache() to have
				// already run - neither has, at this point, when $skip_init is about to return
				// early. Registering them here would make them fire later anyway (WordPress's
				// 'init' action runs regardless of $skip_init), hitting
				// "Undefined global variable $WPO_CONFIG". They're only needed - and only safe to
				// call - once $this->load() actually runs, which registers them itself via
				// Wp_Hooks::add_wp_hooks() -> Login_Service_Provider::add_hooks(), early enough
				// (still during 'plugins_loaded', before WordPress's own 'init' action fires) to
				// take effect for the very same request.
				$is_custom_login_route_endpoint = class_exists( '\Wpo\Login\Login_Router' ) && \Wpo\Login\Login_Router::detect_login_or_loggedout_endpoint();

				if ( ! Router_Service::detect_sso_start_endpoint() && ! $is_custom_login_route_endpoint ) {
					return;
				}
			}

			$this->load();
		}

		public function load() {
			Globals::set_global_vars( __FILE__, __DIR__ );
			load_plugin_textdomain( 'wpo365-login', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
			$this->cache_dependencies();
			Options_Service::ensure_options_cache();
			Compatibility_Helpers::upgrade_actions();
			$this->update_request_log();
			Wp_Hooks::add_wp_hooks();
			Wp_Hooks::add_wp_cli_commands();
			$this->load_gutenberg_blocks();
			$has_route = Router_Service::has_route();

			if ( ! Options_Service::get_global_boolean_var( 'no_sso' ) && ! $has_route ) {

				// Note that login_init runs after init on the login page.
				if ( doing_action( 'login_init' ) ) {
					\Wpo\Services\Authentication_Service::authenticate_request();
				} else {
					add_action( 'init', '\Wpo\Services\Authentication_Service::authenticate_request', 1 );
				}
			}
		}

		/**
		 * Makes sure this plugin uses its own copies of the classes that WPO365 | MICROSOFT 365 GRAPH MAILER also ships.
		 * WordPress loads that plugin after this one and Composer puts its autoloader first, so its copies, possibly
		 * outdated, would be used otherwise. From version 7.0 that plugin removes its autoloader itself.
		 *
		 * @since 46.0
		 *
		 * @return void
		 */
		public function unregister_msgraphmailer_autoloader() {

			if ( ! \class_exists( '\Wpo\MsGraphMailer', false ) || ! \method_exists( 'Composer\Autoload\ClassLoader', 'getRegisteredLoaders' ) ) {
				return;
			}

			$reflector  = new \ReflectionClass( '\Wpo\MsGraphMailer' );
			$vendor_dir = wp_normalize_path( dirname( $reflector->getFileName() ) . '/vendor' );

			foreach ( \Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader_dir => $loader ) {

				if ( wp_normalize_path( $loader_dir ) === $vendor_dir ) {
					$loader->unregister();
				}
			}
		}

		/**
		 * @since 13.0
		 *
		 * To load the Gutenberg M365 blocks.
		 */
		private function load_gutenberg_blocks() {
			$apps = array(
				'docs' => array(
					'edition'               => 'basic',
					'load_front_end_assets' => true,
				),
			);

			$plugins_dir = __DIR__;
			$plugins_url = \plugins_url() . '/' . basename( __DIR__ );

			foreach ( $apps as $app => $settings ) {
				new \Wpo\Blocks\Loader( $app, $settings['edition'], $plugins_dir, $plugins_url, $settings['load_front_end_assets'] );
			}
		}

		private function cache_dependencies() {
			$this->dependencies = Dependency_Service::get_instance();
			$this->dependencies->add( 'Request_Service', Request_Service::get_instance( true ) );
			$this->dependencies->add( 'Files_Service', Files_Service::get_instance() );
		}

		private function update_request_log() {
			$request_service          = Request_Service::get_instance();
			$request                  = $request_service->get_request( $GLOBALS['WPO_CONFIG']['request_id'] );
			$request_log              = $request->get_item( 'request_log' );
			$request_log['debug_log'] = Options_Service::get_global_boolean_var( 'debug_log' );
			$request->set_item( 'request_log', $request_log );
		}

		private function deactivation_hooks() {

			if ( \class_exists( '\Wpo\Sync\Sync_Helpers' ) ) {
				// Delete possible cron jobs
				register_deactivation_hook(
					__FILE__,
					function () {
						\Wpo\Sync\Sync_Helpers::get_scheduled_events( null, true );
					}
				);
			}

			if ( \class_exists( '\Wpo\Mail\Mail_Db' ) ) {
				// Delete possible cron jobs
				register_deactivation_hook(
					__FILE__,
					function () {
						wp_clear_scheduled_hook( 'wpo_process_unsent_messages' );
						Options_Service::add_update_option( 'mail_auto_retry', false );
					}
				);
			}

			// Delete the mail refresh token cron job
			register_deactivation_hook(
				__FILE__,
				function () {
					wp_clear_scheduled_hook( 'wpo365_get_mail_refresh_token' );
					delete_site_transient( 'wpo365_get_mail_refresh_token_hook_ensured' );
				}
			);

			register_deactivation_hook(
				__FILE__,
				function () {
					global $wpdb;

					$wpdb->query( // phpcs:ignore
						$wpdb->prepare(
							'DELETE FROM %i WHERE `meta_key` LIKE %s OR `meta_key` LIKE %s OR `meta_key` LIKE %s OR `meta_key` LIKE %s',
							$wpdb->usermeta,
							'wpo_access%',
							'wpo_refresh%',
							'WPO365_AUTH%',
							'wpo_sync_users_%'
						)
					);

					$wpdb->query( // phpcs:ignore
						$wpdb->prepare(
							'DELETE FROM %i WHERE `option_name` LIKE %s AND `option_name` != %s AND `option_name` != %s',
							$wpdb->options,
							'%wpo365%',
							'wpo365_options',
							'wpo365_mail_authorization'
						)
					);

					$wpdb->query( // phpcs:ignore
						$wpdb->prepare(
							'DELETE FROM %i WHERE `option_name` = %s OR `option_name` = %s OR `option_name` = %s',
							$wpdb->options,
							'wpo_app_only_access_tokens',
							'wpo365_x509_certificates',
							'wpo_sync_v2_unscheduled'
						)
					);
				}
			);

			// Switch "Media Library Protection" off and remove its .htaccess rules: they route media requests
			// to this plugin's proxy, which can't apply the feature while this plugin is inactive. Then delete the
			// fast-path cache files and the recorded WordPress folder (the wpo365_mlda_key and wpo365_mlda_probe options are
			// removed by the %wpo365% sweep above, the shared-mode network key here). The directory is network-wide, so one
			// pass covers every site.
			register_deactivation_hook(
				__FILE__,
				function () {
					// The files Secure_Download_Service::write_htaccess() writes: the uploads folder's .htaccess (on a network
					// the network's uploads folder, as in Secure_Download_Service::uploads_root()) and, before 45.5, the root
					// .htaccess. Only rewritten when WPO365's block holds rules.
					$uploads        = wp_upload_dir( null, false );
					$basedir        = untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
					$htaccess_files = array(
						( is_multisite() ? preg_replace( '#/sites/\d+$#', '', $basedir ) : $basedir ) . '/.htaccess',
						trailingslashit( ABSPATH ) . '.htaccess',
					);

					foreach ( $htaccess_files as $htaccess ) {

						if ( ! is_readable( $htaccess ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_readable
							continue;
						}

						$contents = file_get_contents( $htaccess ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

						if ( $contents !== false && preg_match( '/# BEGIN WPO365(.*?)# END WPO365/s', $contents, $matches ) && strpos( $matches[1], 'RewriteRule' ) !== false ) {

							// Not loaded during e.g. a WP-CLI deactivation.
							if ( ! function_exists( 'insert_with_markers' ) ) {
								require_once ABSPATH . 'wp-admin/includes/misc.php';
							}

							insert_with_markers( $htaccess, 'WPO365', array() );
						}
					}

					if ( Options_Service::get_global_boolean_var( 'block_direct_media_access' ) ) {
						Options_Service::add_update_option( 'block_direct_media_access', false );
					}

					\Wpo\Core\Secure_Download_Handler::delete_cache_files();

					// Secure_Download_Service::NETWORK_KEY_OPTION (premium).
					delete_site_option( 'wpo365_mlda_network_key' );
				}
			);

			// Flush rewrite rules for all sites so the /wpo/sso/start rule is removed.
			register_deactivation_hook(
				__FILE__,
				function () {
					if ( is_multisite() ) {
						$site_ids = get_sites(
							array(
								'number' => 0,
								'fields' => 'ids',
							)
						);

						foreach ( $site_ids as $site_id ) {
							switch_to_blog( $site_id );
							flush_rewrite_rules( false );
							restore_current_blog();
						}
					} else {
						flush_rewrite_rules( false );
					}
				}
			);
		}
	}
}

$wpo365_login = new Login();
