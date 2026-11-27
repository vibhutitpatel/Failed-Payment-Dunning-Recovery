<?php
/**
 * Logs list table.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Admin;

use SmartPaymentRecovery\Database\LogRepository;
use SmartPaymentRecovery\Logging\LogLevel;

/**
 * Read-only table of log rows. Column rendering lives in LogsTablePresenter.
 *
 * This table only reads $_GET to filter and page. It has no bulk or row actions and changes no state,
 * so it uses no nonce. The page is gated by the logs capability before it is built.
 */
final class LogsListTable extends \WP_List_Table {

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param LogRepository $repository Log repository.
	 */
	public function __construct( LogRepository $repository ) {
		$this->repository = $repository;

		parent::__construct(
			array(
				'singular' => 'log',
				'plural'   => 'logs',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'time'     => __( 'Time', 'smart-payment-recovery' ),
			'level'    => __( 'Level', 'smart-payment-recovery' ),
			'channel'  => __( 'Channel', 'smart-payment-recovery' ),
			'message'  => __( 'Message', 'smart-payment-recovery' ),
			'event_id' => __( 'Event', 'smart-payment-recovery' ),
		);
	}

	/**
	 * Load the current page of rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'message' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters, no state change.
		$filters = LogsTablePresenter::filters( $_GET );
		$result  = $this->repository->paginate( LogsTablePresenter::repository_filters( $filters ), $filters['paged'], LogsTablePresenter::PER_PAGE );

		$this->items = $result['items'];

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => LogsTablePresenter::PER_PAGE,
			)
		);
	}

	/**
	 * Time column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_time( $item ) {
		return LogsTablePresenter::time( $this->value( $item, 'created_at' ) );
	}

	/**
	 * Level column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_level( $item ) {
		return LogsTablePresenter::level_badge( $this->value( $item, 'level' ) );
	}

	/**
	 * Channel column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_channel( $item ) {
		return LogsTablePresenter::channel( $this->value( $item, 'channel' ) );
	}

	/**
	 * Message column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_message( $item ) {
		return LogsTablePresenter::message( $this->value( $item, 'message' ) );
	}

	/**
	 * Event id column.
	 *
	 * @param array<string, mixed> $item Row.
	 * @return string
	 */
	protected function column_event_id( $item ) {
		return LogsTablePresenter::event_id( $item['event_id'] ?? null );
	}

	/**
	 * Fallback for any other column. Never prints row data.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * Empty message.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No log entries found.', 'smart-payment-recovery' );
	}

	/**
	 * Level filter above the table.
	 *
	 * @param string $which Position.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter, no state change.
		$current = LogsTablePresenter::filters( $_GET )['level'];

		echo '<div class="alignleft actions">';
		echo '<label for="wcspr-filter-level" class="screen-reader-text">' . esc_html__( 'Filter by level', 'smart-payment-recovery' ) . '</label>';
		echo '<select name="level" id="wcspr-filter-level">';
		echo '<option value="">' . esc_html__( 'All levels', 'smart-payment-recovery' ) . '</option>';
		foreach ( LogLevel::all() as $level ) {
			echo '<option value="' . esc_attr( $level ) . '"' . selected( $current, $level, false ) . '>' . esc_html( $level ) . '</option>';
		}
		echo '</select>';
		submit_button( __( 'Filter', 'smart-payment-recovery' ), '', 'filter_action', false );
		echo '</div>';
	}

	/**
	 * String value of a row field.
	 *
	 * @param array<string, mixed> $item Row.
	 * @param string               $key  Field.
	 * @return string
	 */
	private function value( array $item, string $key ): string {
		return isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) ? (string) $item[ $key ] : '';
	}
}
