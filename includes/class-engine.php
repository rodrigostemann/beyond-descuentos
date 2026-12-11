<?php
/**
 * Price engine. Calculates the discount on the fly through WooCommerce filters: it never
 * rewrites the stored product prices. When a campaign is paused or ends, prices go back to
 * normal by themselves.
 *
 * Rules:
 * - A product without a regular price (or priced at 0) is never touched: that is the case of
 *   products sold through a demo or a quote, with no price in the store.
 * - If several campaigns apply to a product, the one that leaves the lowest price wins.
 *   Discounts do not stack.
 * - Campaigns with conditions (minimum cart amount or minimum quantity) do not change the
 *   catalog price: they apply in the cart once the condition is met.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Engine {

	/** @var array Best catalog discount per product id (per request). */
	private static $catalog = array();

	/** @var array Conditional discounts applied in the cart, per product object. */
	private static $cart = array();

	public static function init() {
		add_filter( 'woocommerce_product_get_price', array( __CLASS__, 'filter_price' ), 50, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( __CLASS__, 'filter_price' ), 50, 2 );
		add_filter( 'woocommerce_product_get_sale_price', array( __CLASS__, 'filter_sale_price' ), 50, 2 );
		add_filter( 'woocommerce_product_variation_get_sale_price', array( __CLASS__, 'filter_sale_price' ), 50, 2 );
		add_filter( 'woocommerce_product_is_on_sale', array( __CLASS__, 'filter_is_on_sale' ), 50, 2 );
		add_filter( 'woocommerce_variation_prices_price', array( __CLASS__, 'filter_variation' ), 50, 3 );
		add_filter( 'woocommerce_variation_prices_sale_price', array( __CLASS__, 'filter_variation' ), 50, 3 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( __CLASS__, 'variation_prices_hash' ), 50, 1 );

		add_action( 'woocommerce_before_calculate_totals', array( __CLASS__, 'calculate_cart' ), 50 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'validate_coupon' ), 50, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'mark_order_line' ), 50, 4 );
	}

	/* ------------------------------------------------------------ Calculation */

	/**
	 * Regular price and the product's own running sale, read without filters.
	 *
	 * @return array|null ['regular' => float, 'sale' => float|null], or null if it has no price.
	 */
	public static function own_prices( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}
		$regular = (float) $product->get_regular_price( 'edit' );
		if ( $regular <= 0 ) {
			return null;
		}
		$sale    = $product->get_sale_price( 'edit' );
		$on_sale = false;
		if ( '' !== (string) $sale && (float) $sale < $regular ) {
			$now     = time();
			$from    = $product->get_date_on_sale_from( 'edit' );
			$to      = $product->get_date_on_sale_to( 'edit' );
			$on_sale = ( ! $from || $from->getTimestamp() <= $now ) && ( ! $to || $to->getTimestamp() >= $now );
		}
		return array(
			'regular' => $regular,
			'sale'    => $on_sale ? (float) $sale : null,
		);
	}

	/** Does the campaign reach this product? (scope and exclusions). */
	public static function applies( array $c, $product ) {
		$id     = (int) $product->get_id();
		$parent = (int) $product->get_parent_id();
		$ids    = array_filter( array_unique( array( $id, $parent ) ) );
		$cats   = wc_get_product_cat_ids( $parent ? $parent : $id ); // Includes parent categories.

		if ( array_intersect( $ids, array_map( 'intval', (array) $c['exclude_products'] ) ) ) {
			return false;
		}
		if ( array_intersect( $cats, array_map( 'intval', (array) $c['exclude_categories'] ) ) ) {
			return false;
		}
		switch ( $c['scope'] ) {
			case 'categories':
				return (bool) array_intersect( $cats, array_map( 'intval', (array) $c['categories'] ) );
			case 'products':
				return (bool) array_intersect( $ids, array_map( 'intval', (array) $c['products'] ) );
			default:
				return true;
		}
	}

	/**
	 * Price this campaign would give the product, or null if it does not apply or does not
	 * improve it. Dates are not checked here: the caller decides (catalog, cart or preview).
	 */
	public static function campaign_price( array $c, $product, $own = null ) {
		$p = null === $own ? self::own_prices( $product ) : $own;
		if ( ! $p || ! self::applies( $c, $product ) ) {
			return null;
		}
		$value = (float) $c['value'];
		if ( $value <= 0 ) {
			return null;
		}
		$sale = $p['sale'];
		if ( null !== $sale && 'respect' === $c['own_sale'] ) {
			return null;
		}
		$base  = ( null !== $sale && 'on_sale_price' === $c['own_sale'] ) ? $sale : $p['regular'];
		$price = 'amount' === $c['type'] ? $base - $value : $base * ( 1 - min( 100, $value ) / 100 );
		$price = self::round_price( $price, (string) $c['rounding'] );
		$price = round( max( 0, min( $price, $base ) ), wc_get_price_decimals() );

		// What the product already costs without the campaign: if it is not lower, it does not apply.
		$current = null !== $sale ? min( $sale, $p['regular'] ) : $p['regular'];
		return $price < $current ? (float) $price : null;
	}

	/** Price rounding: to tens, hundreds, thousands, or ending in 990. */
	public static function round_price( $v, $mode ) {
		switch ( $mode ) {
			case '10':
				return round( $v / 10 ) * 10;
			case '100':
				return round( $v / 100 ) * 100;
			case '1000':
				return round( $v / 1000 ) * 1000;
			case '990':
				// Down to the next "...990": 27,193 → 26,990; 27,995 → 27,990.
				if ( $v < 1000 ) {
					return round( $v );
				}
				return floor( ( $v + 10 ) / 1000 ) * 1000 - 10;
			default:
				return $v;
		}
	}

	/**
	 * Best catalog discount (live campaigns without conditions) for a product.
	 *
	 * @return array|null ['price' => float, 'campaign' => array]
	 */
	public static function best_catalog( $product ) {
		if ( ! $product instanceof WC_Product || $product->is_type( array( 'variable', 'grouped' ) ) ) {
			return null;
		}
		$key = (int) $product->get_id();
		if ( array_key_exists( $key, self::$catalog ) ) {
			return self::$catalog[ $key ];
		}
		$best = null;
		$own  = self::own_prices( $product );
		if ( $own ) {
			foreach ( Beyond_Descuentos_Campaigns::live() as $c ) {
				if ( Beyond_Descuentos_Campaigns::is_conditional( $c ) ) {
					continue;
				}
				$price = self::campaign_price( $c, $product, $own );
				if ( null !== $price && ( null === $best || $price < $best['price'] ) ) {
					$best = array(
						'price'    => $price,
						'campaign' => $c,
					);
				}
			}
		}
		self::$catalog[ $key ] = $best;
		return $best;
	}

	/** Discount applied to a product: the conditional one from the cart, or the catalog one. */
	public static function applied_to( $product ) {
		$o = spl_object_id( $product );
		if ( isset( self::$cart[ $o ] ) && self::$cart[ $o ]['pid'] === (int) $product->get_id() ) {
			return self::$cart[ $o ];
		}
		return self::best_catalog( $product );
	}

	/** Forgets this request's calculations (after saving or changing campaigns). */
	public static function reset() {
		self::$catalog = array();
		self::$cart    = array();
		if ( class_exists( 'Beyond_Descuentos_Front' ) ) {
			Beyond_Descuentos_Front::reset();
		}
	}

	/* ------------------------------------------------------------ Price filters */

	public static function filter_price( $price, $product ) {
		$o = spl_object_id( $product );
		if ( isset( self::$cart[ $o ] ) && self::$cart[ $o ]['pid'] === (int) $product->get_id() ) {
			return self::$cart[ $o ]['price'];
		}
		$m = self::best_catalog( $product );
		return $m ? $m['price'] : $price;
	}

	/** The sale price equals the discounted price (so WooCommerce strikes the regular one through). */
	public static function filter_sale_price( $sale, $product ) {
		return self::filter_price( $sale, $product );
	}

	public static function filter_is_on_sale( $on_sale, $product ) {
		if ( $on_sale || $product->is_type( array( 'variable', 'grouped' ) ) ) {
			return $on_sale; // Variable products work it out from their variations' prices.
		}
		return (bool) self::applied_to( $product );
	}

	/** Variation prices ("from – to" ranges and feeds). */
	public static function filter_variation( $price, $variation, $parent = null ) {
		$m = self::best_catalog( $variation );
		return $m ? $m['price'] : $price;
	}

	/** WooCommerce caches variable price ranges: the signature invalidates that cache. */
	public static function variation_prices_hash( $hash ) {
		static $signature = null;
		if ( null === $signature ) {
			$signature = Beyond_Descuentos_Campaigns::signature();
		}
		$hash[] = 'beyond-descuentos-' . $signature;
		return $hash;
	}

	/* ------------------------------------------------------------ Cart, coupons and order */

	/** Applies the campaigns with conditions when the cart meets them. */
	public static function calculate_cart( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		self::$cart = array();

		$conditional = array_filter( Beyond_Descuentos_Campaigns::live(), array( 'Beyond_Descuentos_Campaigns', 'is_conditional' ) );
		if ( ! $conditional ) {
			return;
		}

		$subtotal = 0;
		foreach ( $cart->get_cart() as $item ) {
			$subtotal += (float) $item['data']->get_price() * (float) $item['quantity'];
		}

		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'];
			$catalog = (float) $product->get_price();
			$own     = self::own_prices( $product );
			if ( ! $own ) {
				continue;
			}
			$best = null;
			foreach ( $conditional as $c ) {
				if ( (float) $c['min_cart'] > 0 && $subtotal < (float) $c['min_cart'] ) {
					continue;
				}
				if ( (int) $c['min_qty'] > 1 && (float) $item['quantity'] < (int) $c['min_qty'] ) {
					continue;
				}
				$price = self::campaign_price( $c, $product, $own );
				if ( null !== $price && $price < $catalog && ( null === $best || $price < $best['price'] ) ) {
					$best = array(
						'price'    => $price,
						'campaign' => $c,
						'pid'      => (int) $product->get_id(),
					);
				}
			}
			if ( $best ) {
				self::$cart[ spl_object_id( $product ) ] = $best;
			}
		}
	}

	/** Blocks coupons when the cart holds products of a campaign that does not allow them. */
	public static function validate_coupon( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! $discounts instanceof WC_Discounts ) {
			return $valid;
		}
		foreach ( $discounts->get_items() as $line ) {
			$product = isset( $line->product ) ? $line->product : null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$m = self::applied_to( $product );
			if ( $m && 'block' === $m['campaign']['coupons'] ) {
				// Plain text: WooCommerce shows it filtered through wp_kses, without escaping it again.
				throw new Exception(
					sprintf(
						/* translators: %s: campaign name */
						__( 'Coupons cannot be used with products from the “%s” promotion.', 'beyond-descuentos' ),
						wp_strip_all_tags( $m['campaign']['name'] )
					),
					100
				);
			}
		}
		return $valid;
	}

	/** Records on each order line which campaign applied and how much the customer saved. */
	public static function mark_order_line( $item, $cart_item_key, $values, $order ) {
		$product = isset( $values['data'] ) ? $values['data'] : null;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$m = self::applied_to( $product );
		if ( ! $m ) {
			return;
		}
		$own     = self::own_prices( $product );
		$savings = $own ? max( 0, ( $own['regular'] - (float) $product->get_price() ) * (float) $values['quantity'] ) : 0;
		$item->add_meta_data( '_beyond_descuento', (int) $m['campaign']['id'], true );
		$item->add_meta_data( '_beyond_descuento_ahorro', wc_format_decimal( $savings, wc_get_price_decimals() ), true );
	}

	/** Total cart savings against the regular price (including the products' own sales). */
	public static function cart_savings() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}
		$total = 0;
		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'];
			$regular = (float) $product->get_regular_price( 'edit' );
			$price   = (float) $product->get_price();
			if ( $regular > $price && $price >= 0 ) {
				$total += ( $regular - $price ) * (float) $item['quantity'];
			}
		}
		return $total;
	}
}
