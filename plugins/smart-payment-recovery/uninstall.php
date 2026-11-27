<?php
/**
 * Uninstall entry point.
 *
 * @package SmartPaymentRecovery
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/autoload.php';

\SmartPaymentRecovery\Core\Uninstaller::run();
