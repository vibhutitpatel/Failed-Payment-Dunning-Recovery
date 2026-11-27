<?php
/**
 * PHPStan stubs for Action Scheduler functions missing from the WooCommerce stubs.
 *
 * Signatures copied from woocommerce/action-scheduler functions.php.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Stubs only.

/**
 * Schedule a recurring action.
 *
 * @param int    $timestamp           First run.
 * @param int    $interval_in_seconds Interval.
 * @param string $hook                Hook.
 * @param array  $args                Args.
 * @param string $group               Group.
 * @param bool   $unique              Whether the action should be unique.
 * @param int    $priority            Priority.
 * @return int
 */
function as_schedule_recurring_action( $timestamp, $interval_in_seconds, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {
	return 0;
}

/**
 * Whether an action is scheduled.
 *
 * @param string     $hook  Hook.
 * @param array|null $args  Args.
 * @param string     $group Group.
 * @return bool
 */
function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
	return false;
}

/**
 * Enqueue an async action.
 *
 * @param string $hook     Hook.
 * @param array  $args     Args.
 * @param string $group    Group.
 * @param bool   $unique   Whether the action should be unique.
 * @param int    $priority Priority.
 * @return int
 */
function as_enqueue_async_action( $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {
	return 0;
}

/**
 * Schedule a single action.
 *
 * @param int    $timestamp Run time.
 * @param string $hook      Hook.
 * @param array  $args      Args.
 * @param string $group     Group.
 * @param bool   $unique    Whether the action should be unique.
 * @param int    $priority  Priority.
 * @return int
 */
function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {
	return 0;
}

/**
 * Unschedule the next pending action that matches.
 *
 * @param string $hook  Hook.
 * @param array  $args  Args.
 * @param string $group Group.
 * @return int|null
 */
function as_unschedule_action( $hook, $args = array(), $group = '' ) {
	return null;
}
