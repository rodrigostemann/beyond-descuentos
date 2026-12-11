<?php
/**
 * Deleting the plugin removes its scheduled tasks, caches and working options.
 *
 * Campaigns, display settings and the marks on order lines stay: orders keep showing which
 * campaign applied and how much the customer saved, and reinstalling the plugin brings the
 * campaigns back. Products keep the categories they have at that moment.
 *
 * @package BeyondDescuentos
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array(
	'beyond_descuentos_transition',
	'beyond_descuentos_offers_sync',
	'beyond_descuentos_offers_product',
	'beyond_descuentos_transicion',
	'beyond_descuentos_ofertas_todo',
	'beyond_descuentos_ofertas_producto',
) as $beyond_descuentos_hook ) {
	wp_unschedule_hook( $beyond_descuentos_hook );
}

delete_transient( 'beyond_descuentos_report' );
delete_transient( 'beyond_descuentos_reporte' );
delete_option( 'beyond_descuentos_offers_last_sync' );
delete_option( 'beyond_descuentos_ofertas_ultima' );
delete_option( 'beyond_descuentos_version' );
