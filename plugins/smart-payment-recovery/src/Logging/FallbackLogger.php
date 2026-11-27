<?php
/**
 * Fallback logger.
 *
 * @package SmartPaymentRecovery
 */

namespace SmartPaymentRecovery\Logging;

/**
 * Writes to the WooCommerce logger when present, otherwise to the PHP error log.
 */
final class FallbackLogger implements LoggerInterface {

	/**
	 * Log source / channel name.
	 */
	private const SOURCE = 'smart-payment-recovery';

	/**
	 * Levels the WooCommerce logger accepts.
	 */
	private const LEVELS = array( 'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug' );

	/**
	 * Returns the WooCommerce logger or null.
	 *
	 * @var callable
	 */
	private $wc_logger;

	/**
	 * Constructor.
	 *
	 * @param callable|null $wc_logger Optional resolver returning a WC logger object or null. Defaults to wc_get_logger().
	 */
	public function __construct( ?callable $wc_logger = null ) {
		$this->wc_logger = $wc_logger ?? static function () {
			return function_exists( 'wc_get_logger' ) ? wc_get_logger() : null;
		};
	}

	/**
	 * Log an entry.
	 *
	 * @param string       $level   Level.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		$level = in_array( $level, self::LEVELS, true ) ? $level : 'info';
		$line  = $this->clean( $message );

		if ( array() !== $context ) {
			$json = wp_json_encode( $context );
			if ( is_string( $json ) ) {
				$line .= ' ' . $this->clean( $json );
			}
		}

		$wc = ( $this->wc_logger )();

		if ( is_object( $wc ) && is_callable( array( $wc, 'log' ) ) ) {
			$wc->log( $level, $line, array( 'source' => self::SOURCE ) );
			return;
		}

		error_log( '[' . self::SOURCE . '] ' . $level . ': ' . $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort sink when no logger service is available.
	}

	/**
	 * Debug entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function debug( string $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	/**
	 * Info entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	/**
	 * Warning entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Error entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Critical entry.
	 *
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 * @return void
	 */
	public function critical( string $message, array $context = array() ): void {
		$this->log( 'critical', $message, $context );
	}

	/**
	 * Replace CR, LF and other control characters with a space, preventing log-line injection.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function clean( string $text ): string {
		$clean = preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text );

		return is_string( $clean ) ? $clean : '';
	}
}
