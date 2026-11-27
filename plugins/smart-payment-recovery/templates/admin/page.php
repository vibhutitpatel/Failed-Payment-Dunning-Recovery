<?php
/**
 * Admin page shell: heading, tab navigation and the current tab template.
 *
 * Included by Menu::include_template(), which provides $args.
 *
 * @package SmartPaymentRecovery
 *
 * @var array{tab: string, nav: array<int, array{label: string, url: string, active: bool}>, template: string, notices: string[], table: ?object, logger: \SmartPaymentRecovery\Logging\LoggerInterface} $args
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables live in the including method scope.

if ( ! isset( $args ) || ! is_array( $args ) ) {
	return;
}
?>
<div class="wrap wcspr-admin">
	<h1><?php echo esc_html__( 'Smart Payment Recovery', 'smart-payment-recovery' ); ?></h1>

	<nav class="nav-tab-wrapper wcspr-tabs" aria-label="<?php echo esc_attr__( 'Payment Recovery sections', 'smart-payment-recovery' ); ?>">
		<?php foreach ( $args['nav'] as $item ) : ?>
			<a href="<?php echo esc_url( $item['url'] ); ?>" class="<?php echo esc_attr( $item['active'] ? 'nav-tab nav-tab-active' : 'nav-tab' ); ?>"<?php echo $item['active'] ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $item['label'] ); ?></a>
		<?php endforeach; ?>
	</nav>

	<div class="wcspr-tab-content">
		<?php
		// The template path comes from Tabs::all(), which only accepts files inside this plugin's templates directory.
		require $args['template'];
		?>
	</div>
</div>
