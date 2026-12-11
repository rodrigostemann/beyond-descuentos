<?php
/**
 * Automatic offers category.
 *
 * While a product has a running sale, the chosen category (e.g. "Offers") is added to it
 * without removing any of the categories it already had. When the sale ends it is removed,
 * and the product stays in its usual categories only.
 *
 * What counts as a running sale:
 * - The product's own sale price (or one of its variations') within its dates. Sales without
 *   dates count only if the setting allows it.
 * - A live campaign of this plugin with "Add to the offers category" checked that actually
 *   lowers the product's price.
 *
 * Removal rule: a product that also has another category leaves the offers category when it
 * has no running sale, even if someone put it there by hand (it comes back on its next sale).
 * If offers is its only category it is left alone, so it never ends up without a category.
 *
 * When it is checked:
 * - When a product or variation is saved (this includes WooCommerce starting or ending a
 *   scheduled sale, because it saves the product).
 * - At the exact time of each product's next sale start or end (a task of its own, in case
 *   WooCommerce does not save the product at that moment).
 * - When a campaign starts or ends, when the settings are saved, and once an hour.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Offers_Category {

	/** Settings option, stored with its 1.x keys (activa, categoria, sin_fechas). */
	const OPTION           = 'beyond_descuentos_ofertas';
	const LAST_SYNC_OPTION = 'beyond_descuentos_offers_last_sync';
	const HOOK_ALL         = 'beyond_descuentos_offers_sync';
	const HOOK_PRODUCT     = 'beyond_descuentos_offers_product';
	const META_AUTO        = '_beyond_ofertas_auto';

	/** @var int[] Products to check at the end of the request. */
	private static $queue = array();

	/** @var bool True while this class writes categories, so its own change is not queued again. */
	private static $writing = false;

	public static function init() {
		add_action( self::HOOK_ALL, array( __CLASS__, 'sync_all' ) );
		add_action( self::HOOK_PRODUCT, array( __CLASS__, 'sync_product' ) );
		// WooCommerce registers the product_cat taxonomy on 'init': it cannot be read earlier.
		add_action( 'init', array( __CLASS__, 'register' ), 20 );
	}

	public static function register() {
		if ( ! self::enabled() ) {
			if ( wp_next_scheduled( self::HOOK_ALL ) ) {
				wp_clear_scheduled_hook( self::HOOK_ALL );
			}
			return;
		}

		if ( ! wp_next_scheduled( self::HOOK_ALL ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK_ALL );
		}

		// On product and variation saves: checked at the end of the request, once the product,
		// its variations and its categories have all been saved.
		add_action( 'woocommerce_new_product', array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'enqueue' ) );
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms_change' ), 10, 4 );
		// WooCommerce scheduled sales (Action Scheduler).
		add_action( 'wc_product_start_scheduled_sale', array( __CLASS__, 'enqueue' ) );
		add_action( 'wc_product_end_scheduled_sale', array( __CLASS__, 'enqueue' ) );
		// Campaigns of this plugin that start, end or change.
		add_action( 'beyond_descuentos_transition_done', array( __CLASS__, 'sync_all' ) );

		add_action( 'shutdown', array( __CLASS__, 'process_queue' ) );
	}

	/* ------------------------------------------------------------ Settings */

	/**
	 * @return array enabled (bool), category (term id), undated (sales without an end date count too).
	 */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'activa'     => false,
				'categoria'  => 0,
				'sin_fechas' => true,
			)
		);
		return array(
			'enabled'  => ! empty( $s['activa'] ),
			'category' => (int) $s['categoria'],
			'undated'  => ! empty( $s['sin_fechas'] ),
		);
	}

	/** Offers category term, or null if the feature is off or misconfigured. */
	public static function term() {
		$s = self::settings();
		if ( ! $s['enabled'] || ! $s['category'] ) {
			return null;
		}
		$t = get_term( $s['category'], 'product_cat' );
		return ( $t && ! is_wp_error( $t ) ) ? $t : null;
	}

	public static function enabled() {
		return (bool) self::term();
	}

	/** Saves the settings. Returns true if they changed. */
	public static function save_settings( array $new ) {
		$before = self::settings();
		$s      = array(
			'enabled'  => ! empty( $new['enabled'] ),
			'category' => absint( $new['category'] ?? 0 ),
			'undated'  => ! empty( $new['undated'] ),
		);
		update_option(
			self::OPTION,
			array(
				'activa'     => $s['enabled'],
				'categoria'  => $s['category'],
				'sin_fechas' => $s['undated'],
			),
			false
		);

		if ( $s['enabled'] && $s['category'] ) {
			if ( ! wp_next_scheduled( self::HOOK_ALL ) ) {
				wp_schedule_event( time() + 300, 'hourly', self::HOOK_ALL );
			}
			self::sync_all();
		} else {
			wp_clear_scheduled_hook( self::HOOK_ALL );
		}
		// If the category changed or the feature was turned off, what the plugin added to the
		// old category is left as it is (there is no way to know if someone wanted it there).
		return $before !== $s;
	}

	/** Last full sync: ['time' => int, 'counts' => array], or null. */
	public static function last_sync() {
		$last = get_option( self::LAST_SYNC_OPTION );
		return is_array( $last ) && ! empty( $last['time'] ) ? $last : null;
	}

	/* ------------------------------------------------------------ Should it be there? */

	/**
	 * Does this product (the parent, not a variation) have a sale today that puts it in the
	 * offers category?
	 *
	 * @return string '' if not; if so, the reason (the product's own sale or the campaign name).
	 */
	public static function reason( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return '';
		}
		$items = $product->is_type( 'variable' )
			? array_filter( array_map( 'wc_get_product', $product->get_children() ) )
			: array( $product );

		$settings  = self::settings();
		$campaigns = array_filter(
			Beyond_Descuentos_Campaigns::live(),
			function ( $c ) {
				return ! empty( $c['add_to_offers'] );
			}
		);

		foreach ( $items as $item ) {
			$own = Beyond_Descuentos_Engine::own_prices( $item );
			if ( ! $own ) {
				continue; // No price: never on sale.
			}
			if ( null !== $own['sale'] ) {
				$dated = $item->get_date_on_sale_from( 'edit' ) || $item->get_date_on_sale_to( 'edit' );
				if ( $dated || $settings['undated'] ) {
					return $dated ? __( 'Scheduled sale of the product', 'beyond-descuentos' ) : __( 'Sale price without dates', 'beyond-descuentos' );
				}
			}
			foreach ( $campaigns as $c ) {
				if ( null !== Beyond_Descuentos_Engine::campaign_price( $c, $item, $own ) ) {
					/* translators: %s: campaign name */
					return sprintf( __( 'Campaign “%s”', 'beyond-descuentos' ), $c['name'] );
				}
			}
		}
		return '';
	}

	/**
	 * What the sync would do with a product, without changing anything.
	 *
	 * @return array ['action' => add|remove|keep|none|respect, 'reason' => string]
	 */
	public static function product_plan( $product, $term = null ) {
		$term = $term ? $term : self::term();
		$none = array(
			'action' => 'none',
			'reason' => '',
		);
		if ( ! $term || ! $product instanceof WC_Product || $product->get_parent_id() ) {
			return $none;
		}
		// Published products only: a draft is checked when it is published (when it is saved).
		if ( 'publish' !== $product->get_status( 'edit' ) ) {
			return $none;
		}
		$cats   = array_map( 'intval', (array) $product->get_category_ids( 'edit' ) );
		$tid    = (int) $term->term_id;
		$in     = in_array( $tid, $cats, true );
		$others = array_diff( $cats, array( $tid ) );
		$reason = self::reason( $product );

		if ( $reason ) {
			return array(
				'action' => $in ? 'keep' : 'add',
				'reason' => $reason,
			);
		}
		if ( ! $in ) {
			return $none;
		}
		if ( ! $others ) {
			return array(
				'action' => 'respect',
				'reason' => __( 'Offers is its only category: left alone', 'beyond-descuentos' ),
			);
		}
		return array(
			'action' => 'remove',
			'reason' => __( 'No running sale', 'beyond-descuentos' ),
		);
	}

	/* ------------------------------------------------------------ Sync */

	public static function enqueue( $id ) {
		$id = (int) ( is_object( $id ) && method_exists( $id, 'get_id' ) ? $id->get_id() : $id );
		if ( $id ) {
			self::$queue[ $id ] = true;
		}
	}

	/** If someone changes a product's categories by hand, it is checked at the end. */
	public static function on_terms_change( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( 'product_cat' === $taxonomy && ! self::$writing ) {
			self::enqueue( $object_id );
		}
	}

	public static function process_queue() {
		if ( ! self::$queue ) {
			return;
		}
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		$parents     = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			if ( 'product_variation' === $post->post_type ) {
				$parents[ (int) $post->post_parent ] = true;
			} elseif ( 'product' === $post->post_type ) {
				$parents[ (int) $id ] = true;
			}
		}
		foreach ( array_keys( $parents ) as $pid ) {
			self::sync_product( $pid );
		}
	}

	/**
	 * Applies the plan to a product and schedules its next check.
	 *
	 * @return string The action applied (add, remove, or another one without changes).
	 */
	public static function sync_product( $id ) {
		$term    = self::term();
		$product = $term ? wc_get_product( (int) $id ) : null;
		if ( ! $product ) {
			return 'none';
		}
		if ( $product->get_parent_id() ) {
			$product = wc_get_product( $product->get_parent_id() );
			if ( ! $product ) {
				return 'none';
			}
		}
		$pid  = (int) $product->get_id();
		$plan = self::product_plan( $product, $term );

		self::$writing = true;
		if ( 'add' === $plan['action'] ) {
			wp_set_object_terms( $pid, (int) $term->term_id, 'product_cat', true );
			update_post_meta( $pid, self::META_AUTO, time() );
			self::clean_product( $pid );
		} elseif ( 'remove' === $plan['action'] ) {
			wp_remove_object_terms( $pid, (int) $term->term_id, 'product_cat' );
			delete_post_meta( $pid, self::META_AUTO );
			self::clean_product( $pid );
		}
		self::$writing = false;

		self::schedule_check( $product );
		return $plan['action'];
	}

	/**
	 * Checks every product that could change: those in the offers category, those with a sale
	 * price and, if live campaigns add to offers, those in their scope.
	 *
	 * @return array Count per action.
	 */
	public static function sync_all() {
		$counts = array();
		if ( ! self::term() ) {
			return $counts;
		}
		foreach ( self::candidates() as $pid ) {
			$action            = self::sync_product( $pid );
			$counts[ $action ] = ( $counts[ $action ] ?? 0 ) + 1;
		}
		if ( ! empty( $counts['add'] ) || ! empty( $counts['remove'] ) ) {
			Beyond_Descuentos_Transitions::purge_caches();
		}
		update_option(
			self::LAST_SYNC_OPTION,
			array(
				'time'   => time(),
				'counts' => $counts,
			),
			false
		);
		return $counts;
	}

	/** What a full sync would do today, without changing anything (preview). */
	public static function full_plan( $term = null ) {
		$rows = array();
		$term = $term ? $term : self::term();
		if ( ! $term ) {
			return $rows;
		}
		foreach ( self::candidates( $term ) as $pid ) {
			$p = wc_get_product( $pid );
			if ( ! $p ) {
				continue;
			}
			$plan = self::product_plan( $p, $term );
			if ( 'none' !== $plan['action'] ) {
				$rows[] = array_merge(
					$plan,
					array(
						'id'   => $pid,
						'name' => $p->get_name(),
					)
				);
			}
		}
		return $rows;
	}

	/** Ids of parent products worth checking. */
	public static function candidates( $term = null ) {
		global $wpdb;
		$term = $term ? $term : self::term();
		if ( ! $term ) {
			return array();
		}
		$ids = get_objects_in_term( (int) $term->term_id, 'product_cat' );
		$ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );

		// Products and variations with a stored sale price (running, future or expired).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			"SELECT p.ID, p.post_parent, p.post_type FROM {$wpdb->posts} p
			 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sale_price' AND m.meta_value <> ''
			 WHERE p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft')"
		);
		foreach ( (array) $rows as $r ) {
			$ids[] = 'product_variation' === $r->post_type ? (int) $r->post_parent : (int) $r->ID;
		}

		// Live campaigns that add to offers: the products in their scope.
		foreach ( Beyond_Descuentos_Campaigns::live() as $c ) {
			if ( empty( $c['add_to_offers'] ) ) {
				continue;
			}
			$ids = array_merge( $ids, self::campaign_products( $c ) );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	private static function campaign_products( array $c ) {
		if ( 'products' === $c['scope'] ) {
			$ids = array();
			foreach ( (array) $c['products'] as $id ) {
				$post  = get_post( (int) $id );
				$ids[] = ( $post && 'product_variation' === $post->post_type ) ? (int) $post->post_parent : (int) $id;
			}
			return $ids;
		}
		$args = array(
			'status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'limit'  => -1,
			'return' => 'ids',
		);
		if ( 'categories' === $c['scope'] ) {
			$slugs = array();
			foreach ( (array) $c['categories'] as $tid ) {
				foreach ( array_merge( array( (int) $tid ), array_map( 'intval', (array) get_term_children( (int) $tid, 'product_cat' ) ) ) as $t ) {
					$term = get_term( $t, 'product_cat' );
					if ( $term && ! is_wp_error( $term ) ) {
						$slugs[] = $term->slug;
					}
				}
			}
			if ( ! $slugs ) {
				return array();
			}
			$args['category'] = array_unique( $slugs );
		}
		return array_map( 'intval', wc_get_products( $args ) );
	}

	/**
	 * Schedules a check of the product at the next start or end of its sale (or of one of its
	 * variations'), so it joins or leaves the category at the exact time.
	 */
	private static function schedule_check( $product ) {
		$pid   = (int) $product->get_id();
		$now   = time();
		$items = $product->is_type( 'variable' )
			? array_filter( array_map( 'wc_get_product', $product->get_children() ) )
			: array( $product );

		$next = 0;
		foreach ( $items as $item ) {
			if ( '' === (string) $item->get_sale_price( 'edit' ) ) {
				continue;
			}
			foreach ( array( $item->get_date_on_sale_from( 'edit' ), $item->get_date_on_sale_to( 'edit' ) ) as $d ) {
				$t = $d ? $d->getTimestamp() : 0;
				if ( $t > $now && ( ! $next || $t < $next ) ) {
					$next = $t;
				}
			}
		}

		$scheduled = wp_next_scheduled( self::HOOK_PRODUCT, array( $pid ) );
		if ( $next && $scheduled === $next + 5 ) {
			return;
		}
		wp_clear_scheduled_hook( self::HOOK_PRODUCT, array( $pid ) );
		wp_clear_scheduled_hook( 'beyond_descuentos_ofertas_producto', array( $pid ) ); // 1.x name.
		if ( $next ) {
			// +5 s so it runs already inside the new status (the end is hh:mm:59).
			wp_schedule_single_event( $next + 5, self::HOOK_PRODUCT, array( $pid ) );
		}
	}

	private static function clean_product( $pid ) {
		clean_post_cache( $pid );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $pid );
		}
		do_action( 'litespeed_purge_post', $pid );
	}

	/** On plugin deactivation: its tasks are removed (categories stay as they are). */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK_ALL );
		wp_unschedule_hook( self::HOOK_PRODUCT );
		wp_clear_scheduled_hook( 'beyond_descuentos_ofertas_todo' );
		wp_unschedule_hook( 'beyond_descuentos_ofertas_producto' );
	}
}
