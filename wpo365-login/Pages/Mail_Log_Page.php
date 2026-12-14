<?php

namespace Wpo\Pages;

use Wpo\Core\Extensions_Helpers;
use Wpo\Mail\Mail_Log;
use Wpo\Services\Options_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( '\Wpo\Pages\Mail_Log_Page' ) ) {

	/**
	 * The "Mail Log" admin page (a submenu of WPO365). The table itself is Mail_Log_List_Table.
	 *
	 * @since 46.0
	 */
	class Mail_Log_Page {

		const PAGE_SLUG       = 'wpo365-mail-log';
		const PER_PAGE_OPTION = 'wpo365_mail_log_per_page';

		/**
		 * The page's list table, created when the page loads.
		 *
		 * @var Mail_Log_List_Table|null
		 */
		private static $list_table = null;

		/**
		 * Adds the submenu and the Screen Options filter. Called in the admin only.
		 *
		 * @return void
		 */
		public static function add_hooks() {
			// After Wizard_Page::add_management_page() added the parent menu.
			add_action( 'admin_menu', '\Wpo\Pages\Mail_Log_Page::add_menu', 11 );
			add_action( 'network_admin_menu', '\Wpo\Pages\Mail_Log_Page::add_menu', 11 );
			// The option-specific filter came with WordPress 5.4.2 (and its backports); older versions only have the generic one.
			add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, '\Wpo\Pages\Mail_Log_Page::set_screen_option', 10, 3 );
			add_filter( 'set-screen-option', '\Wpo\Pages\Mail_Log_Page::set_screen_option', 10, 3 );
		}

		/**
		 * Adds the "Mail Log" submenu wherever the WPO365 menu is shown.
		 *
		 * @return void
		 */
		public static function add_menu() {
			global $admin_page_hooks;

			// Wizard_Page decides where the WPO365 menu is shown (multisite mode, WPO_ADMINS).
			if ( empty( $admin_page_hooks['wpo365-wizard'] ) || ! Mail_Log::user_can_manage_mail_log() ) {
				return;
			}

			$hook_suffix = add_submenu_page( 'wpo365-wizard', 'Mail Log', 'Mail Log', 'remove_users', self::PAGE_SLUG, '\Wpo\Pages\Mail_Log_Page::render_page' );

			if ( ! empty( $hook_suffix ) ) {
				add_action( 'load-' . $hook_suffix, '\Wpo\Pages\Mail_Log_Page::load_page' );
			}
		}

		/**
		 * Runs before the page is rendered: checks access, handles Delete log and the bulk action, adds Screen Options
		 * and the scripts.
		 *
		 * @return void
		 */
		public static function load_page() {
			if ( ! Mail_Log::user_can_manage_mail_log() ) {
				wp_die( esc_html( 'Sorry, you are not allowed to access this page.' ) );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by check_admin_referer() below.
			if ( isset( $_POST['wpo365_mail_log_action'] ) && $_POST['wpo365_mail_log_action'] === 'delete_log' ) {
				check_admin_referer( 'wpo365_mail_log_delete', 'wpo365_mail_log_nonce' );
				$deleted = Mail_Log::truncate_mail_log();
				wp_safe_redirect( self::get_page_url( array( 'wpo365_notice' => $deleted ? 'deleted' : 'delete_failed' ) ) );
				exit;
			}

			add_screen_option(
				'per_page',
				array(
					'label'   => 'Number of items per page:',
					'default' => 20,
					'option'  => self::PER_PAGE_OPTION,
				)
			);

			add_action( 'admin_enqueue_scripts', '\Wpo\Pages\Mail_Log_Page::enqueue_scripts' );

			if ( ! Options_Service::get_global_boolean_var( 'mail_log' ) ) {
				return;
			}

			self::$list_table = new Mail_Log_List_Table();
			$result           = self::$list_table->process_bulk_action();

			if ( is_array( $result ) ) {
				wp_safe_redirect(
					self::get_page_url(
						array(
							'wpo365_notice' => 'resent',
							'sent'          => isset( $result['sent'] ) ? absint( $result['sent'] ) : 0,
							'failed'        => isset( $result['failed'] ) ? absint( $result['failed'] ) : 0,
						)
					)
				);
				exit;
			}

			// Like edit.php: after a search or filter, drop the nonce and the bulk action fields from the URL.
			if ( ! empty( $_GET['_wp_http_referer'] ) && isset( $_SERVER['REQUEST_URI'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				wp_safe_redirect(
					remove_query_arg(
						array( '_wp_http_referer', '_wpnonce', 'action', 'action2', 'mail_ids' ),
						esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) )
					)
				);
				exit;
			}
		}

		/**
		 * Enqueues the page's script and styles, and the premium preview app if there is one.
		 *
		 * @return void
		 */
		public static function enqueue_scripts() {
			wp_enqueue_script(
				'wpo365-mail-log',
				trailingslashit( $GLOBALS['WPO_CONFIG']['plugin_url'] ) . 'scripts/wpo365-mail-log.js',
				array(),
				$GLOBALS['WPO_CONFIG']['version'],
				true
			);

			wp_register_style( 'wpo365-mail-log', false, array(), $GLOBALS['WPO_CONFIG']['version'] );
			wp_enqueue_style( 'wpo365-mail-log' );
			wp_add_inline_style( 'wpo365-mail-log', self::get_styles() );

			if ( Options_Service::get_global_boolean_var( 'mail_log' ) && method_exists( '\Wpo\Mail\Mail_Ajax_Service', 'enqueue_mail_preview_app' ) ) {
				\Wpo\Mail\Mail_Ajax_Service::enqueue_mail_preview_app();
			}
		}

		/**
		 * Saves the "Number of items per page" Screen Option.
		 *
		 * @param mixed  $status The value to save, or false.
		 * @param string $option The option name.
		 * @param mixed  $value  The submitted value.
		 *
		 * @return mixed
		 */
		public static function set_screen_option( $status, $option, $value ) {
			if ( $option === self::PER_PAGE_OPTION ) {
				return min( 999, max( 1, absint( $value ) ) );
			}

			return $status;
		}

		/**
		 * Renders the page.
		 *
		 * @return void
		 */
		public static function render_page() {
			$log_enabled  = Options_Service::get_global_boolean_var( 'mail_log' );
			$table_exists = Mail_Log::mail_table_exists();
			$premium      = method_exists( '\Wpo\Mail\Mail_Db', 'query_mail_log' );
			$preview      = method_exists( '\Wpo\Mail\Mail_Ajax_Service', 'enqueue_mail_preview_app' );
			$current_url  = remove_query_arg( array( 'wpo365_notice', 'sent', 'failed' ) );
			$search       = $log_enabled && self::$list_table ? self::$list_table->get_search_term() : '';
			$total_count  = 0;

			// Delete log empties the whole log, so it shows the unfiltered total, also during a search.
			if ( $table_exists ) {
				$counts      = Mail_Log::get_counts();
				$total_count = $counts['all'];
			}

			?>
			<div class="wrap wpo365-mail-log" id="wpo365-mail-log" data-premium="<?php echo esc_attr( $premium ? '1' : '0' ); ?>" data-preview="<?php echo esc_attr( $preview ? '1' : '0' ); ?>">
				<h1 class="wp-heading-inline">Mail Log</h1>
				<?php if ( $log_enabled ) : ?>
					<a href="<?php echo esc_url( $current_url ); ?>" class="page-title-action">Refresh</a>
				<?php endif; ?>
				<?php if ( $total_count > 0 ) : ?>
					<form method="post" class="wpo365-delete-log" action="<?php echo esc_url( self::get_page_url() ); ?>">
						<?php wp_nonce_field( 'wpo365_mail_log_delete', 'wpo365_mail_log_nonce' ); ?>
						<input type="hidden" name="wpo365_mail_log_action" value="delete_log" />
						<button type="submit" class="page-title-action" data-wpo365-confirm="Delete all entries of the mail log? This can't be undone."><?php echo esc_html( sprintf( 'Delete log (%s)', number_format_i18n( $total_count ) ) ); ?></button>
					</form>
				<?php endif; ?>
				<?php if ( $search !== '' ) : ?>
					<span class="subtitle">Search results for: <strong><?php echo esc_html( $search ); ?></strong></span>
				<?php endif; ?>
				<hr class="wp-header-end" />
				<?php self::render_notices(); ?>
				<p>
					Track email messages sent from WordPress.
					<a href="https://tutorials.wpo365.com/courses/email-configure-microsoft-graph-mailer/lessons/track-emails-sent-from-wordpress/" target="_blank" rel="noopener noreferrer" class="wpo365-mail-log-help"><span class="dashicons dashicons-info" aria-hidden="true"></span><span class="screen-reader-text">Read the tutorial (opens in a new tab)</span></a>
				</p>
				<?php if ( ! $log_enabled ) : ?>
					<p>
						The mail log is off. You can turn it on under
						<a href="<?php echo esc_url( self::get_wizard_url( '/mail' ) ); ?>">WPO365 &gt; Mail</a>.
					</p>
				<?php else : ?>
					<?php
					self::$list_table->prepare_items();
					self::$list_table->views();
					?>
					<form method="get" id="wpo365-mail-log-form">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
						<?php if ( ! empty( self::$list_table->get_status() ) ) : ?>
							<input type="hidden" name="status" value="<?php echo esc_attr( self::$list_table->get_status() ); ?>" />
						<?php endif; ?>
						<?php
						self::$list_table->search_box( 'Search mail log', 'wpo365-mail-log-search' );
						self::$list_table->display();
						?>
					</form>
					<div id="wpo365MailLogApp"></div>
				<?php endif; ?>
				<dialog id="wpo365-mail-log-dialog" class="wpo365-mail-log-dialog" aria-labelledby="wpo365-mail-log-dialog-title">
					<div class="wpo365-mail-log-dialog-body"></div>
					<form method="dialog" class="wpo365-mail-log-dialog-footer">
						<button type="submit" class="button button-primary">Close</button>
					</form>
				</dialog>
				<template id="wpo365-mail-log-teaser">
					<?php self::render_teaser( $premium ); ?>
				</template>
			</div>
			<?php
		}

		/**
		 * The page's URL.
		 *
		 * @param array $args Query arguments to add.
		 *
		 * @return string
		 */
		public static function get_page_url( $args = array() ) {
			$path = 'admin.php?page=' . self::PAGE_SLUG;
			$url  = self::use_network_admin() ? network_admin_url( $path ) : admin_url( $path );

			return empty( $args ) ? $url : add_query_arg( $args, $url );
		}

		/**
		 * The URL of a page of the WPO365 wizard.
		 *
		 * @param string $route The wizard's route, e.g. /mail.
		 *
		 * @return string
		 */
		public static function get_wizard_url( $route ) {
			$path = 'admin.php?page=wpo365-wizard#' . $route;

			return self::use_network_admin() ? network_admin_url( $path ) : admin_url( $path );
		}

		/**
		 * Renders the dialog text for the premium controls (search, date range, sorting, bulk action, preview).
		 *
		 * @param bool $premium Whether a premium plugin with the new features is active.
		 *
		 * @return void
		 */
		private static function render_teaser( $premium ) {
			$old_premium = ! $premium && class_exists( '\Wpo\Mail\Mail_Db' );

			if ( $premium ) {
				// The premium plugin is up to date, but its preview app is missing.
				?>
				<h2 id="wpo365-mail-log-dialog-title">Preview not available</h2>
				<p>Please update your premium WPO365 plugin to preview emails.</p>
				<?php
				return;
			}

			if ( $old_premium ) {
				?>
				<h2 id="wpo365-mail-log-dialog-title">Update needed</h2>
				<p>
					Update WPO365 | <?php echo esc_html( self::get_premium_plugin_names() ); ?> to use these features.
					Until then you can use the
					<a href="<?php echo esc_url( self::get_wizard_url( '/mailLogViewer' ) ); ?>">deprecated Mail Log Viewer</a>.
				</p>
				<?php
				return;
			}

			$links = array(
				'MAIL'         => 'https://www.wpo365.com/downloads/wpo365-mail/',
				'PROFESSIONAL' => 'https://www.wpo365.com/downloads/wpo365-professional/',
				'INTEGRATE'    => 'https://www.wpo365.com/downloads/wpo365-integrate/',
				'CUSTOMERS'    => 'https://www.wpo365.com/downloads/wpo365-customers/',
			);
			$html  = array();

			foreach ( $links as $name => $url ) {
				$html[] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $url ), esc_html( $name ) );
			}

			$last = array_pop( $html );
			?>
			<h2 id="wpo365-mail-log-dialog-title">Premium feature</h2>
			<p>
				Searching, sorting and previewing emails are premium features. They come with WPO365 |
				<?php
				echo wp_kses(
					implode( ', ', $html ),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
				and 
				<?php
				echo wp_kses(
					$last,
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
					.
			</p>
			<?php
		}

		/**
		 * Renders the result of Delete log or Resend selected.
		 *
		 * @return void
		 */
		private static function render_notices() {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of a redirect's result.
			$notice = isset( $_GET['wpo365_notice'] ) ? sanitize_key( wp_unslash( $_GET['wpo365_notice'] ) ) : '';
			$sent   = isset( $_GET['sent'] ) ? absint( $_GET['sent'] ) : 0;
			$failed = isset( $_GET['failed'] ) ? absint( $_GET['failed'] ) : 0;
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			if ( $notice === 'deleted' ) {
				$type    = 'success';
				$message = 'The mail log has been deleted.';
			} elseif ( $notice === 'delete_failed' ) {
				$type    = 'error';
				$message = 'The mail log could not be deleted. Check the WPO365 debug log for details.';
			} elseif ( $notice === 'resent' ) {
				$type    = $failed > 0 ? 'warning' : 'success';
				$message = sprintf( 'Sent again: %d. Failed: %d.', $sent, $failed );
			} else {
				return;
			}

			printf(
				'<div class="notice notice-%s is-dismissible" style="background-color: #ffffff;"><p>%s</p></div>',
				esc_attr( $type ),
				esc_html( $message )
			);
		}

		/**
		 * The names of the active premium plugins that provide the mail log features.
		 *
		 * @return string
		 */
		private static function get_premium_plugin_names() {
			$names = array(
				'wpo365-mail/wpo365-mail.php'            => 'MAIL',
				'wpo365-pro/wpo365-pro.php'              => 'PROFESSIONAL',
				'wpo365-integrate/wpo365-integrate.php'  => 'INTEGRATE',
				'wpo365-customers/wpo365-customers.php'  => 'CUSTOMERS',
				'wpo365-login-premium/wpo365-login.php'  => 'SYNC',
				'wpo365-login-intranet/wpo365-login.php' => 'INTRANET',
				'wpo365-intranet-5y/wpo365-intranet-5y.php' => 'INTRANET | 5Y',
				'wpo365-sync-5y/wpo365-sync-5y.php'      => 'SYNC | 5Y',
			);

			$active = Extensions_Helpers::get_active_extensions( false, is_network_admin() ? 'network' : 'site' );
			$found  = array();

			foreach ( $names as $plugin_file => $name ) {

				if ( is_array( $active ) && array_key_exists( $plugin_file, $active ) ) {
					$found[] = $name;
				}
			}

			return empty( $found ) ? 'MAIL' : implode( ' / ', $found );
		}

		/**
		 * Whether the page belongs in the network admin: on a multisite that shares the main site's options, or when
		 * the request is for the network admin.
		 *
		 * @return bool
		 */
		private static function use_network_admin() {
			return is_multisite() && ( is_network_admin() || ! Options_Service::mu_use_subsite_options() );
		}

		private static function get_styles() {
			return '
				.wpo365-mail-log form.wpo365-delete-log { display: inline; }
				.wpo365-mail-log button.page-title-action { cursor: pointer; font-family: inherit; line-height: inherit; }
				.wpo365-mail-log .column-preview, .wpo365-mail-log .column-attachments { width: 2.5em; text-align: center; }
				.wpo365-mail-log .column-status { width: 4em; text-align: center; }
				.wpo365-mail-log .column-to { width: 22%; }
				.wpo365-mail-log .column-sent { width: 10em; }
				.wpo365-mail-log .column-attempts { width: 5.5em; }
				.wpo365-mail-log td.column-to, .wpo365-mail-log td.column-subject { word-break: break-word; }
				.wpo365-mail-log .button-link.wpo365-mail-preview, .wpo365-mail-log .button-link.wpo365-mail-info { cursor: pointer; padding: 0; line-height: 1; }
				.wpo365-mail-log .wpo365-mail-status-icon { width: 20px; height: 20px; vertical-align: middle; }
				.wpo365-mail-log .tablenav .actions input[type=date] { vertical-align: middle; }
				.wpo365-mail-log .wpo365-mail-log-help { text-decoration: none; }
				.wpo365-mail-log .wpo365-mail-log-help .dashicons { font-size: 18px; width: 18px; height: 18px; vertical-align: text-bottom; }
				.wpo365-mail-log .tablenav .actions .wpo365-clear-filters { display: inline-block; margin-left: 4px; line-height: 2.15384615; vertical-align: middle; }
				.wpo365-mail-log-dialog { width: 90vw; max-width: 640px; padding: 0; border: 1px solid #c3c4c7; border-radius: 4px; box-shadow: 0 3px 30px rgba(0, 0, 0, 0.2); }
				.wpo365-mail-log-dialog::backdrop { background: rgba(0, 0, 0, 0.35); }
				.wpo365-mail-log-dialog-body { max-height: 60vh; overflow: auto; padding: 8px 24px 16px; }
				.wpo365-mail-log-dialog-body h2 { word-break: break-word; }
				.wpo365-mail-log-dialog-body li { word-break: break-word; }
				.wpo365-mail-log-dialog-footer { margin: 0; padding: 12px 24px; border-top: 1px solid #dcdcde; text-align: right; }
			';
		}
	}
}
