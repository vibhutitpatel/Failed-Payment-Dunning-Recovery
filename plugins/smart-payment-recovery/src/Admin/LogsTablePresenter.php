<?php
/**
 * Logs table presenter.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Admin;

use SmartPaymentRecovery\Logging\LogLevel;
use SmartPaymentRecovery\Security\Request;

/**
 * Pure column rendering and filter parsing for the logs list table. Every method returns escaped output.
 */
final class LogsTablePresenter {

	/**
	 * Rows per page.
	 */
	const PER_PAGE = 20;

	/**
	 * Longest search term kept.
	 */
	const MAX_SEARCH = 100;

	/**
	 * Parsed filters from the query string. The logs view only reads and has no state-changing action.
	 *
	 * @param array<mixed> $get Raw $_GET.
	 * @return array{level: string, search: string, event_id: int, paged: int}
	 */
	public static function filters( array $get ): array {
		return array(
			'level'    => Request::enum( $get, 'level', LogLevel::all(), '' ),
			'search'   => mb_substr( Request::text( $get, 's', '' ), 0, self::MAX_SEARCH ),
			'event_id' => max( 0, Request::int( $get, 'event_id', 0 ) ),
			'paged'    => max( 1, Request::int( $get, 'paged', 1 ) ),
		);
	}

	/**
	 * Filters in the shape LogRepository::paginate() expects, without empty values.
	 *
	 * @param array{level: string, search: string, event_id: int, paged: int} $filters Parsed filters.
	 * @return array<string, mixed>
	 */
	public static function repository_filters( array $filters ): array {
		$out = array();

		if ( '' !== $filters['level'] ) {
			$out['level'] = $filters['level'];
		}
		if ( '' !== $filters['search'] ) {
			$out['search'] = $filters['search'];
		}
		if ( $filters['event_id'] > 0 ) {
			$out['event_id'] = $filters['event_id'];
		}

		return $out;
	}

	/**
	 * Stored UTC time in the site timezone and formats.
	 *
	 * @param string $utc Stored "Y-m-d H:i:s" in UTC.
	 * @return string
	 */
	public static function time( string $utc ): string {
		$timestamp = strtotime( $utc . ' UTC' );

		if ( false === $timestamp ) {
			return esc_html( $utc );
		}

		$format = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );

		return esc_html( (string) wp_date( $format, $timestamp ) );
	}

	/**
	 * Level badge. An unknown level is shown as an error.
	 *
	 * @param string $level Stored level.
	 * @return string
	 */
	public static function level_badge( string $level ): string {
		$level = LogLevel::is_valid( $level ) ? $level : LogLevel::ERROR;

		return '<span class="wcspr-badge wcspr-badge--' . esc_attr( $level ) . '">' . esc_html( $level ) . '</span>';
	}

	/**
	 * Channel text.
	 *
	 * @param string $channel Stored channel.
	 * @return string
	 */
	public static function channel( string $channel ): string {
		return esc_html( $channel );
	}

	/**
	 * Message text.
	 *
	 * @param string $message Stored message.
	 * @return string
	 */
	public static function message( string $message ): string {
		return esc_html( $message );
	}

	/**
	 * Event id as a positive integer, or an em dash.
	 *
	 * @param mixed $event_id Stored event id.
	 * @return string
	 */
	public static function event_id( $event_id ): string {
		if ( is_int( $event_id ) || ( is_string( $event_id ) && 1 === preg_match( '/^\d+$/', $event_id ) ) ) {
			$id = (int) $event_id;
			if ( $id > 0 ) {
				return (string) $id;
			}
		}

		return "\xE2\x80\x94";
	}
}
