<?php

namespace Wpo\Pages;

use Wpo\Mail\Mail_Log;
use Wpo\Services\Options_Service;

// Prevent public access to this script
defined( 'ABSPATH' ) || die();

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

if ( ! class_exists( '\Wpo\Pages\Mail_Log_List_Table' ) ) {

	/**
	 * The table of the "Mail Log" page. Search, date range, sorting and the bulk action are handed to the premium
	 * Mail_Db when it's there; without it they're shown as a teaser.
	 *
	 * @since 46.0
	 */
	class Mail_Log_List_Table extends \WP_List_Table {

		/**
		 * Whether a premium plugin provides search, date range, sorting and Resend selected.
		 *
		 * @var bool
		 */
		private $premium;

		/**
		 * The number of attempts auto-retry makes (1 without it).
		 *
		 * @var int
		 */
		private $max_attempts;

		/**
		 * The number of entries per quick filter.
		 *
		 * @var array
		 */
		private $counts = array();

		public function __construct() {
			parent::__construct(
				array(
					'singular' => 'mail',
					'plural'   => 'mails',
					'ajax'     => false,
				)
			);

			$this->premium      = method_exists( '\Wpo\Mail\Mail_Db', 'query_mail_log' );
			$this->max_attempts = Options_Service::get_global_boolean_var( 'mail_auto_retry' ) && method_exists( '\Wpo\Mail\Mail_Db', 'process_unsent_messages' ) ? 4 : 1;
		}

		public function get_columns() {
			return array(
				'cb'          => '<input type="checkbox" />',
				'preview'     => '<span class="dashicons dashicons-visibility" aria-hidden="true"></span><span class="screen-reader-text">Preview</span>',
				'status'      => 'Status',
				'attachments' => '<span class="dashicons dashicons-paperclip" aria-hidden="true"></span><span class="screen-reader-text">Attachments</span>',
				'to'          => 'To',
				'subject'     => 'Subject',
				'sent'        => 'Sent',
				'attempts'    => 'Attempts',
			);
		}

		/**
		 * Sortable for everyone: without premium, the script shows the teaser instead.
		 *
		 * @return array
		 */
		protected function get_sortable_columns() {
			return array(
				'to'      => array( 'to', false ),
				'subject' => array( 'subject', false ),
				'sent'    => array( 'sent', true ),
			);
		}

		protected function get_bulk_actions() {
			return array( 'resend' => 'Resend selected' );
		}

		protected function get_views() {
			$current = $this->get_status();
			$filters = array(
				''                                => 'All',
				Mail_Log::STATUS_NOT_SENT         => 'Not sent',
				Mail_Log::STATUS_SENT_WITH_ERRORS => 'Sent with errors',
			);
			$views   = array();

			// The counts follow the search and date range, so the links keep them, and the sort.
			$keep = $this->premium ? array_map( 'rawurlencode', array_filter( self::get_filter_values(), 'strlen' ) ) : array();

			foreach ( $filters as $status => $label ) {
				$count = isset( $this->counts[ empty( $status ) ? 'all' : $status ] ) ? $this->counts[ empty( $status ) ? 'all' : $status ] : 0;
				$url   = Mail_Log_Page::get_page_url( empty( $status ) ? $keep : array_merge( $keep, array( 'status' => $status ) ) );

				$views[ empty( $status ) ? 'all' : $status ] = sprintf(
					'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
					esc_url( $url ),
					$status === $current ? ' class="current" aria-current="page"' : '',
					esc_html( $label ),
					esc_html( number_format_i18n( $count ) )
				);
			}

			return $views;
		}

		public function prepare_items() {
			$per_page = $this->get_items_per_page( Mail_Log_Page::PER_PAGE_OPTION, 20 );
			$args     = $this->get_query_args( $per_page );
			$result   = $this->premium ? \Wpo\Mail\Mail_Db::query_mail_log( $args ) : Mail_Log::query( $args );

			$this->items  = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
			$this->counts = isset( $result['counts'] ) && is_array( $result['counts'] ) ? $result['counts'] : array();
			$total        = isset( $result['total'] ) ? (int) $result['total'] : 0;

			$this->set_pagination_args(
				array(
					'total_items' => $total,
					'per_page'    => $per_page,
					'total_pages' => (int) ceil( $total / $per_page ),
				)
			);

			$this->_column_headers = array( $this->get_columns(), get_hidden_columns( $this->screen ), $this->get_sortable_columns(), 'to' );
		}

		/**
		 * Hands the selected entries to premium. Runs before the page is rendered.
		 *
		 * @return array|null The result (keys sent and failed) to show, or null if there was no bulk action.
		 */
		public function process_bulk_action() {
			if ( $this->current_action() !== 'resend' ) {
				return null;
			}

			check_admin_referer( 'bulk-' . $this->_args['plural'] );

			if ( ! $this->premium || ! method_exists( '\Wpo\Mail\Mail_Db', 'resend_selected' ) ) {
				return null;
			}

			$ids = isset( $_REQUEST['mail_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['mail_ids'] ) ) : array();
			$ids = array_values( array_filter( array_unique( $ids ) ) );

			if ( empty( $ids ) ) {
				return null;
			}

			return \Wpo\Mail\Mail_Db::resend_selected( $ids );
		}

		/**
		 * The quick filter of the current request.
		 *
		 * @return string One of the Mail_Log::STATUS_* constants, or an empty string for all.
		 */
		public function get_status() {
			$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return in_array( $status, array( Mail_Log::STATUS_NOT_SENT, Mail_Log::STATUS_SENT_WITH_ERRORS ), true ) ? $status : '';
		}

		/**
		 * The search term the table applies (premium only).
		 *
		 * @return string
		 */
		public function get_search_term() {
			if ( ! $this->premium ) {
				return '';
			}

			$filters = self::get_filter_values();

			return $filters['s'];
		}

		public function no_items() {
			echo esc_html( 'No emails found.' );
		}

		protected function extra_tablenav( $which ) {
			if ( $which !== 'top' ) {
				return;
			}

			$teaser  = $this->premium ? '' : ' data-wpo365-premium="1"';
			$filters = self::get_filter_values();
			$from    = $filters['date_from'];
			$to      = $filters['date_to'];

			?>
			<div class="alignleft actions">
				<label for="wpo365-mail-date-from">From</label>
				<input type="date" id="wpo365-mail-date-from" name="date_from" value="<?php echo esc_attr( $from ); ?>"<?php echo $teaser; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> />
				<label for="wpo365-mail-date-to">To</label>
				<input type="date" id="wpo365-mail-date-to" name="date_to" value="<?php echo esc_attr( $to ); ?>"<?php echo $teaser; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> />
				<input type="submit" name="filter_action" class="button" value="Filter"<?php echo $teaser; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> />
				<?php if ( $this->has_active_filters() ) : ?>
					<a href="<?php echo esc_url( Mail_Log_Page::get_page_url() ); ?>" class="wpo365-clear-filters">Clear filters</a>
				<?php endif; ?>
			</div>
			<?php
		}

		protected function column_cb( $item ) {
			return sprintf(
				'<label class="screen-reader-text" for="wpo365-mail-%1$d">Select email #%1$d</label><input type="checkbox" id="wpo365-mail-%1$d" name="mail_ids[]" value="%1$d" />',
				absint( $item->id )
			);
		}

		protected function column_preview( $item ) {
			return sprintf(
				'<button type="button" class="button-link wpo365-mail-preview" data-id="%1$d" aria-label="Preview email #%1$d"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>',
				absint( $item->id )
			);
		}

		protected function column_status( $item ) {
			$status = Mail_Log::get_status( $item );
			$label  = self::get_status_label( $status );

			return sprintf(
				'<button type="button" class="button-link wpo365-mail-info" data-id="%1$d" title="%2$s" aria-label="%3$s">%4$s</button><template id="wpo365-mail-info-%1$d">%5$s</template>',
				absint( $item->id ),
				esc_attr( $label ),
				esc_attr( sprintf( '%s: show details of email #%d', $label, $item->id ) ),
				self::get_status_icon( $status ),
				$this->get_info_html( $item, $label )
			);
		}

		protected function column_attachments( $item ) {
			$attachments = json_decode( (string) $item->mail_attachments, true );

			if ( empty( $attachments ) || ! is_array( $attachments ) ) {
				return '';
			}

			$names = array();

			foreach ( $attachments as $attachment ) {

				if ( is_string( $attachment ) ) {
					$names[] = wp_basename( $attachment );
				}
			}

			$names = implode( ', ', $names );

			return sprintf(
				'<span class="dashicons dashicons-paperclip" title="%1$s" aria-hidden="true"></span><span class="screen-reader-text">Attachments: %2$s</span>',
				esc_attr( $names ),
				esc_html( $names )
			);
		}

		protected function column_to( $item ) {
			return esc_html( implode( ', ', self::get_recipients( $item->mail_to ) ) );
		}

		protected function column_subject( $item ) {
			$html = esc_html( (string) $item->mail_subject );

			if ( ! empty( $item->mail_resent_as ) ) {
				$html .= sprintf( '<br /><span class="description">Sent again as #%d</span>', absint( $item->mail_resent_as ) );
			}

			return $html;
		}

		protected function column_sent( $item ) {
			$sent = ! empty( $item->mail_last_attempt ) ? $item->mail_last_attempt : $item->mail_sent;

			return empty( $sent ) ? '&ndash;' : esc_html( substr( (string) $sent, 0, 16 ) );
		}

		protected function column_attempts( $item ) {
			return esc_html( sprintf( '%d/%d', (int) $item->mail_attempts, $this->max_attempts ) );
		}

		protected function column_default( $item, $column_name ) {
			return '';
		}

		/**
		 * The query arguments of the current request. Search, date range and sorting only with premium.
		 *
		 * @param int $per_page The number of entries per page.
		 *
		 * @return array
		 */
		private function get_query_args( $per_page ) {
			$args = array(
				'status'   => $this->get_status(),
				'paged'    => $this->get_pagenum(),
				'per_page' => $per_page,
			);

			if ( ! $this->premium ) {
				return $args;
			}

			$filters = self::get_filter_values();

			$args['s']         = $filters['s'];
			$args['date_from'] = $filters['date_from'];
			$args['date_to']   = $filters['date_to'];
			$args['orderby']   = $filters['orderby'] !== '' ? $filters['orderby'] : 'sent';
			$args['order']     = $filters['order'] === 'asc' ? 'asc' : 'desc';

			return $args;
		}

		/**
		 * The content of the Info dialog: title, status and attempts, and the recorded messages.
		 *
		 * @param object $item  The row.
		 * @param string $label The status label.
		 *
		 * @return string HTML.
		 */
		private function get_info_html( $item, $label ) {
			$status_line = sprintf( '%s · %d/%d', $label, (int) $item->mail_attempts, $this->max_attempts );

			if ( ! empty( $item->mail_from ) ) {
				$status_line .= sprintf( ' · From: %s', $item->mail_from );
			}

			if ( ! empty( $item->mail_resent_as ) ) {
				$status_line .= sprintf( ' · Sent again as #%d', $item->mail_resent_as );
			}

			$html     = sprintf(
				'<h2 id="wpo365-mail-log-dialog-title">%s</h2><p>%s</p>',
				esc_html( sprintf( 'Email #%d: %s', $item->id, (string) $item->mail_subject ) ),
				esc_html( $status_line )
			);
			$messages = Mail_Log::get_info_messages( $item->mail_error );

			if ( empty( $messages ) ) {
				return $html . '<p>No details were recorded for this email.</p>';
			}

			// The messages are sanitized by get_info_messages().
			return $html . '<ul class="ul-disc"><li>' . implode( '</li><li>', $messages ) . '</li></ul>';
		}

		/**
		 * The recipients logged in mail_to (a JSON list of addresses, or of [address, name] pairs).
		 *
		 * @param string $mail_to The column's value.
		 *
		 * @return array
		 */
		private static function get_recipients( $mail_to ) {
			$decoded = json_decode( (string) $mail_to, true );

			if ( ! is_array( $decoded ) ) {
				return array( (string) $mail_to );
			}

			$recipients = array();

			foreach ( $decoded as $recipient ) {

				if ( is_string( $recipient ) ) {
					$recipients[] = $recipient;
				} elseif ( is_array( $recipient ) && isset( $recipient[0] ) && is_string( $recipient[0] ) ) {
					$recipients[] = $recipient[0];
				}
			}

			return $recipients;
		}

		private static function get_status_label( $status ) {
			if ( $status === Mail_Log::STATUS_NOT_SENT ) {
				return 'Not sent';
			}

			return $status === Mail_Log::STATUS_SENT_WITH_ERRORS ? 'Sent with errors' : 'Sent';
		}

		/**
		 * The status icon: a check, a warning or a cross in a circle. Inline SVGs, so they look the same on every
		 * WordPress version.
		 *
		 * @param string $status One of the Mail_Log::STATUS_* constants.
		 *
		 * @return string SVG markup (static).
		 */
		private static function get_status_icon( $status ) {
			$svg = '<svg class="wpo365-mail-status-icon" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="9" fill="%s"/><path d="%s" fill="none" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

			if ( $status === Mail_Log::STATUS_NOT_SENT ) {
				return sprintf( $svg, '#d63638', 'M6.5 6.5l7 7M13.5 6.5l-7 7' );
			}

			if ( $status === Mail_Log::STATUS_SENT_WITH_ERRORS ) {
				return sprintf( $svg, '#dba617', 'M10 5.5v5.5M10 14.5v0.01' );
			}

			return sprintf( $svg, '#00a32a', 'M5.75 10.25l2.75 2.75 5.75-6' );
		}

		/**
		 * Accepts a date as Y-m-d only.
		 *
		 * @param mixed $value The submitted value.
		 *
		 * @return string The date, or an empty string.
		 */
		private static function sanitize_date( $value ) {
			if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
				return '';
			}

			$parts = explode( '-', $value );

			return checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ? $value : '';
		}

		/**
		 * The search term, date range and sort order from the URL; an empty string for each one that isn't set or valid.
		 *
		 * @return array
		 */
		private static function get_filter_values() {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter values.
			$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
			$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : '';

			$values = array(
				's'         => isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '',
				'date_from' => isset( $_GET['date_from'] ) ? self::sanitize_date( wp_unslash( $_GET['date_from'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'date_to'   => isset( $_GET['date_to'] ) ? self::sanitize_date( wp_unslash( $_GET['date_to'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'orderby'   => in_array( $orderby, array( 'to', 'subject', 'sent' ), true ) ? $orderby : '',
				'order'     => in_array( $order, array( 'asc', 'desc' ), true ) ? $order : '',
			);
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			return $values;
		}

		/**
		 * Whether a quick filter, search, date range or sort order is active.
		 *
		 * @return bool
		 */
		private function has_active_filters() {
			return $this->get_status() !== '' || count( array_filter( self::get_filter_values(), 'strlen' ) ) > 0;
		}
	}
}
