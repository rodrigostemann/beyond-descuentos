<?php
/**
 * The campaign discount, shown on the order.
 *
 * The engine applies a campaign by lowering the product price, so the order stores the price
 * already discounted. At checkout it leaves two hidden values on each line: the campaign
 * (_beyond_descuento) and that line's savings (_beyond_descuento_ahorro). This class shows them,
 * without storing anything new, everywhere WooCommerce renders an order: customer and admin
 * emails, the thank-you page, My Account and the order screen in the admin.
 *
 * - Per line: "Regular price" (per unit) and "Discount" (campaign and line amount).
 * - In the totals, before the Subtotal: "Subtotal before discount" and one discount row per
 *   campaign, so the numbers add up: before discount − discount = Subtotal. An excluded product
 *   with its own sale counts at its sale price (the order does not store the regular one).
 *
 * Since it is calculated when displayed, it also works for orders placed before this feature.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Orders {

	public static function init() {
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( __CLASS__, 'line_meta' ), 50, 2 );
		add_filter( 'woocommerce_get_order_item_totals', array( __CLASS__, 'total_rows' ), 50, 3 );
		add_action( 'woocommerce_admin_order_totals_after_discount', array( __CLASS__, 'admin_row' ), 50 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_internal_meta' ) );
	}

	/** The admin order screen does not list the raw internal values (they are shown with a name). */
	public static function hide_internal_meta( $hidden ) {
		$hidden[] = '_beyond_descuento';
		$hidden[] = '_beyond_descuento_ahorro';
		return $hidden;
	}

	/** Visible campaign name (or a generic one if it no longer exists). */
	private static function campaign_name( $id ) {
		$c = $id ? Beyond_Descuentos_Campaigns::get( (int) $id ) : null;
		if ( $c && ! empty( $c['name'] ) ) {
			return $c['name'];
		}
		return __( 'Promotion', 'beyond-descuentos' );
	}

	/** "<Campaign> discount:", without repeating the word when the name already contains it. */
	private static function discount_label( $id ) {
		$name = self::campaign_name( $id );
		$word = __( 'Discount', 'beyond-descuentos' );
		if ( false !== stripos( $name, $word ) ) {
			return $name . ':';
		}
		/* translators: %s: campaign name */
		return sprintf( __( '%s discount:', 'beyond-descuentos' ), $name );
	}

	/** How prices are shown: 'incl' (tax included) or 'excl'. */
	private static function tax_mode( $tax_display = '' ) {
		if ( 'incl' === $tax_display || 'excl' === $tax_display ) {
			return $tax_display;
		}
		return get_option( 'woocommerce_tax_display_cart' ) === 'incl' ? 'incl' : 'excl';
	}

	/**
	 * Discount data of a line, or null if no campaign applied. Everything on the same basis the
	 * prices are shown on (with or without tax), so the numbers add up in stores with VAT.
	 *
	 * The stored savings are on the basis the store's prices are entered in: with tax when
	 * "prices entered with tax", without it otherwise. WooCommerce always stores the line
	 * subtotal without tax and the tax separately.
	 */
	private static function line_data( $item, $tax_display = '' ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return null;
		}
		$campaign = (int) $item->get_meta( '_beyond_descuento', true );
		$savings  = (float) $item->get_meta( '_beyond_descuento_ahorro', true );
		if ( ! $campaign || $savings <= 0 ) {
			return null;
		}
		$qty    = max( 1, (float) $item->get_quantity() );
		$net    = (float) $item->get_subtotal();
		$gross  = $net + (float) $item->get_subtotal_tax();
		$factor = $net > 0 ? $gross / $net : 1; // 1 when there is no tax.

		$savings_net  = wc_prices_include_tax() ? $savings / $factor : $savings;
		$incl         = 'incl' === self::tax_mode( $tax_display );
		$savings_show = $incl ? $savings_net * $factor : $savings_net;
		$line_show    = $incl ? $gross : $net;

		return array(
			'campaign'     => $campaign,
			'savings'      => $savings_show,
			'line'         => $line_show,
			'regular_unit' => ( $line_show + $savings_show ) / $qty,
		);
	}

	/** Groups the order savings by campaign. */
	private static function summary( $order, $tax_display = '' ) {
		$by_campaign = array();
		foreach ( $order->get_items() as $item ) {
			$d = self::line_data( $item, $tax_display );
			if ( ! $d ) {
				continue;
			}
			if ( ! isset( $by_campaign[ $d['campaign'] ] ) ) {
				$by_campaign[ $d['campaign'] ] = 0;
			}
			$by_campaign[ $d['campaign'] ] += $d['savings'];
		}
		return $by_campaign;
	}

	/** Adds "Regular price" and "Discount" to the order line. */
	public static function line_meta( $meta, $item ) {
		$d = self::line_data( $item );
		if ( ! $d ) {
			return $meta;
		}
		$currency = array( 'currency' => $item->get_order() ? $item->get_order()->get_currency() : '' );

		$meta['beyond_regular_price'] = (object) array(
			'key'           => 'beyond_regular_price',
			'value'         => wc_price( $d['regular_unit'], $currency ),
			'display_key'   => __( 'Regular price', 'beyond-descuentos' ),
			'display_value' => wc_price( $d['regular_unit'], $currency ) . ' ' . __( 'each', 'beyond-descuentos' ),
		);
		$meta['beyond_discount']      = (object) array(
			'key'           => 'beyond_discount',
			'value'         => $d['savings'],
			'display_key'   => __( 'Discount', 'beyond-descuentos' ),
			'display_value' => '-' . wc_price( $d['savings'], $currency ) . ', ' . esc_html( self::campaign_name( $d['campaign'] ) ),
		);
		return $meta;
	}

	/** Total rows: regular subtotal and discount before the Subtotal. */
	public static function total_rows( $rows, $order, $tax_display = '' ) {
		$by_campaign = self::summary( $order, $tax_display );
		if ( ! $by_campaign ) {
			return $rows;
		}
		$currency = array( 'currency' => $order->get_currency() );
		// Subtotal as WooCommerce shows it in that same row (with or without tax).
		$subtotal = (float) $order->get_subtotal();
		if ( 'incl' === self::tax_mode( $tax_display ) ) {
			foreach ( $order->get_items() as $item ) {
				$subtotal += (float) $item->get_subtotal_tax();
			}
		}
		$new = array(
			'beyond_regular_subtotal' => array(
				'label' => __( 'Subtotal before discount:', 'beyond-descuentos' ),
				'value' => wc_price( $subtotal + array_sum( $by_campaign ), $currency ),
			),
		);
		foreach ( $by_campaign as $id => $savings ) {
			$new[ 'beyond_discount_' . $id ] = array(
				'label' => self::discount_label( $id ),
				'value' => '-' . wc_price( $savings, $currency ),
			);
		}

		// Before the Subtotal; at the top if that row does not exist.
		$out    = array();
		$placed = false;
		foreach ( $rows as $key => $row ) {
			if ( 'cart_subtotal' === $key && ! $placed ) {
				$out    = array_merge( $out, $new );
				$placed = true;
			}
			$out[ $key ] = $row;
		}
		if ( ! $placed ) {
			$out = array_merge( $new, $out );
		}
		return $out;
	}

	/** Order screen in the admin: one row with each campaign's discount. */
	public static function admin_row( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		// The admin shows "Items Subtotal" without tax.
		foreach ( self::summary( $order, 'excl' ) as $id => $savings ) {
			?>
			<tr>
				<td class="label"><?php echo esc_html( self::discount_label( $id ) ); ?></td>
				<td width="1%"></td>
				<td class="total">-<?php echo wp_kses_post( wc_price( $savings, array( 'currency' => $order->get_currency() ) ) ); ?>
					<br><small><?php esc_html_e( 'already included in the prices', 'beyond-descuentos' ); ?></small></td>
			</tr>
			<?php
		}
	}
}
