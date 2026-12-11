<?php
/**
 * Report per campaign: orders, units, sales and savings given. Built in a single query from the
 * mark the engine leaves on every order line (_beyond_descuento). Counts processing, completed
 * and on-hold orders.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Report {

	const TRANSIENT = 'beyond_descuentos_report';

	/**
	 * @return array campaign id => ['orders', 'units', 'sales', 'savings']
	 */
	public static function by_campaign() {
		$cache = get_transient( self::TRANSIENT );
		if ( is_array( $cache ) ) {
			return $cache;
		}
		global $wpdb;

		$hpos       = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$orders     = $hpos ? "{$wpdb->prefix}wc_orders" : $wpdb->posts;
		$col_id     = $hpos ? 'id' : 'ID';
		$col_status = $hpos ? 'status' : 'post_status';
		$items      = "{$wpdb->prefix}woocommerce_order_items";
		$meta       = "{$wpdb->prefix}woocommerce_order_itemmeta";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names.
		$rows = $wpdb->get_results(
			"SELECT c.meta_value AS campaign,
			        COUNT(DISTINCT oi.order_id) AS orders,
			        SUM(CAST(q.meta_value AS DECIMAL(20,4))) AS units,
			        SUM(CAST(t.meta_value AS DECIMAL(20,4))) AS sales,
			        SUM(CAST(a.meta_value AS DECIMAL(20,4))) AS savings
			   FROM {$items} oi
			   JOIN {$meta} c ON c.order_item_id = oi.order_item_id AND c.meta_key = '_beyond_descuento'
			   LEFT JOIN {$meta} q ON q.order_item_id = oi.order_item_id AND q.meta_key = '_qty'
			   LEFT JOIN {$meta} t ON t.order_item_id = oi.order_item_id AND t.meta_key = '_line_total'
			   LEFT JOIN {$meta} a ON a.order_item_id = oi.order_item_id AND a.meta_key = '_beyond_descuento_ahorro'
			   JOIN {$orders} o ON o.{$col_id} = oi.order_id AND o.{$col_status} IN ('wc-processing','wc-completed','wc-on-hold')
			  GROUP BY c.meta_value",
			ARRAY_A
		);
		// phpcs:enable

		$result = array();
		foreach ( (array) $rows as $r ) {
			$result[ (int) $r['campaign'] ] = array(
				'orders'  => (int) $r['orders'],
				'units'   => (float) $r['units'],
				'sales'   => (float) $r['sales'],
				'savings' => (float) $r['savings'],
			);
		}
		set_transient( self::TRANSIENT, $result, 10 * MINUTE_IN_SECONDS );
		return $result;
	}

	public static function flush() {
		delete_transient( self::TRANSIENT );
	}
}
