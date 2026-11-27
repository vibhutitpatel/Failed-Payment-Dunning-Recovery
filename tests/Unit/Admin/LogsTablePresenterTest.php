<?php
/**
 * Logs table presenter tests.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use SmartPaymentRecovery\Admin\LogsTablePresenter;
use SmartPaymentRecovery\Tests\Unit\TestCase;

/**
 * Covers the pure column rendering and filter parsing used by the logs list table.
 */
class LogsTablePresenterTest extends TestCase {

	/**
	 * Stub the sanitizers.
	 */
	protected function set_up() {
		parent::set_up();
		Functions\when( 'wp_unslash' )->alias(
			static function ( $value ) {
				return is_string( $value ) ? stripslashes( $value ) : $value;
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( $key ) {
				return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
			}
		);
		Functions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return trim( strip_tags( (string) $value ) );
			}
		);
	}

	/**
	 * Spy on the escape functions, with real escaping.
	 *
	 * @return \ArrayObject Calls keyed by function name.
	 */
	private function spy_escapes(): \ArrayObject {
		$calls = new \ArrayObject(
			array(
				'esc_html' => array(),
				'esc_attr' => array(),
			)
		);

		foreach ( array( 'esc_html', 'esc_attr' ) as $fn ) {
			Functions\when( $fn )->alias(
				static function ( $text ) use ( $calls, $fn ) {
					$list         = $calls[ $fn ];
					$list[]       = $text;
					$calls[ $fn ] = $list;
					return htmlspecialchars( (string) $text, ENT_QUOTES );
				}
			);
		}

		return $calls;
	}

	/**
	 * Message is escaped; level is allow-listed with an escaped label.
	 */
	public function test_logs_presenter_escapes_message_and_allowlists_level() {
		$calls = $this->spy_escapes();

		$this->assertSame( '&lt;script&gt;alert(1)&lt;/script&gt;', LogsTablePresenter::message( '<script>alert(1)</script>' ) );
		$this->assertContains( '<script>alert(1)</script>', $calls['esc_html'] );

		$this->assertSame( '<span class="wcspr-badge wcspr-badge--warning">warning</span>', LogsTablePresenter::level_badge( 'warning' ) );

		$hostile = LogsTablePresenter::level_badge( '"><script>x</script>' );
		$this->assertSame( '<span class="wcspr-badge wcspr-badge--error">error</span>', $hostile );
		$this->assertNotContains( '"><script>x</script>', $calls['esc_attr'], 'Hostile level must never reach an attribute.' );
		$this->assertContains( 'warning', $calls['esc_attr'] );
		$this->assertContains( 'error', $calls['esc_html'] );

		$this->assertSame( 'ch&lt;b&gt;', LogsTablePresenter::channel( 'ch<b>' ) );
		$this->assertContains( 'ch<b>', $calls['esc_html'] );
	}

	/**
	 * Event id is an int or a dash.
	 */
	public function test_event_id_shown_as_int_or_dash() {
		$this->spy_escapes();

		$this->assertSame( '42', LogsTablePresenter::event_id( '42' ) );
		$this->assertSame( '7', LogsTablePresenter::event_id( 7 ) );
		$this->assertSame( "\xE2\x80\x94", LogsTablePresenter::event_id( null ) );
		$this->assertSame( "\xE2\x80\x94", LogsTablePresenter::event_id( '' ) );
		$this->assertSame( "\xE2\x80\x94", LogsTablePresenter::event_id( '0' ) );
		$this->assertSame( "\xE2\x80\x94", LogsTablePresenter::event_id( 'abc' ) );
	}

	/**
	 * A stored UTC timestamp is shown in site time using the site formats.
	 */
	public function test_utc_converted_to_site_time() {
		$this->spy_escapes();
		Functions\when( 'get_option' )->alias(
			static function ( $name ) {
				return 'date_format' === $name ? 'Y-m-d' : 'H:i';
			}
		);
		Functions\when( 'wp_date' )->alias(
			static function ( $format, $timestamp ) {
				$date = new \DateTime( '@' . $timestamp );
				$date->setTimezone( new \DateTimeZone( 'Asia/Kolkata' ) );
				return $date->format( $format );
			}
		);

		$this->assertSame( '2026-11-27 15:30', LogsTablePresenter::time( '2026-11-27 10:00:00' ) );
		// Crossing midnight proves the offset is applied, not just the format.
		$this->assertSame( '2026-11-28 02:00', LogsTablePresenter::time( '2026-11-27 20:30:00' ) );
	}

	/**
	 * An unparseable stored time is escaped and shown as is.
	 */
	public function test_unparseable_time_is_escaped_raw() {
		$this->spy_escapes();
		Functions\when( 'get_option' )->justReturn( 'Y' );
		Functions\when( 'wp_date' )->justReturn( 'never' );

		$this->assertSame( 'not &lt;a&gt; date', LogsTablePresenter::time( 'not <a> date' ) );
	}

	/**
	 * Filters are read with typed helpers and clamped.
	 */
	public function test_filters_are_parsed_and_clamped() {
		$filters = LogsTablePresenter::filters(
			array(
				'level'    => 'warning',
				's'        => '  needle  ',
				'paged'    => '3',
				'event_id' => '12',
			)
		);
		$this->assertSame(
			array(
				'level'    => 'warning',
				'search'   => 'needle',
				'event_id' => 12,
				'paged'    => 3,
			),
			$filters
		);

		$bad = LogsTablePresenter::filters(
			array(
				'level'    => 'nope',
				'paged'    => '-5',
				'event_id' => 'x',
			)
		);
		$this->assertSame( '', $bad['level'] );
		$this->assertSame( 1, $bad['paged'] );
		$this->assertSame( 0, $bad['event_id'] );
		$this->assertSame( '', $bad['search'] );

		$this->assertSame( 1, LogsTablePresenter::filters( array( 'paged' => '0' ) )['paged'] );
	}

	/**
	 * Search is capped at 100 characters.
	 */
	public function test_search_is_capped_at_100_characters() {
		$filters = LogsTablePresenter::filters( array( 's' => str_repeat( 'a', 150 ) ) );

		$this->assertSame( 100, strlen( $filters['search'] ) );
	}

	/**
	 * The repository filter array leaves out empty values.
	 */
	public function test_repository_filters_omit_empty_values() {
		$this->assertSame(
			array( 'level' => 'error' ),
			LogsTablePresenter::repository_filters(
				array(
					'level'    => 'error',
					'search'   => '',
					'event_id' => 0,
					'paged'    => 2,
				)
			)
		);
	}
}
