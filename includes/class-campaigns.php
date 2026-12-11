<?php
/**
 * Campaigns: storage (a private post type plus one meta field with the configuration) and
 * status by date.
 *
 * The code works with English keys and values. The stored meta keeps the 1.x format (Spanish
 * keys and values), so campaigns created by any version keep working: from_storage() and
 * to_storage() translate between both shapes.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Campaigns {

	const CPT  = 'beyond_descuento';
	const META = '_beyond_descuento';

	/** Runtime key => stored key. */
	const KEYS = array(
		'active'             => 'activa',
		'start'              => 'inicio',
		'end'                => 'fin',
		'type'               => 'tipo',
		'value'              => 'valor',
		'scope'              => 'alcance',
		'categories'         => 'categorias',
		'products'           => 'productos',
		'exclude_categories' => 'excluir_categorias',
		'exclude_products'   => 'excluir_productos',
		'own_sale'           => 'oferta_propia',
		'coupons'            => 'cupones',
		'rounding'           => 'redondeo',
		'min_cart'           => 'min_carrito',
		'min_qty'            => 'min_cantidad',
		'label'              => 'etiqueta',
		'bar'                => 'barra',
		'bar_text'           => 'barra_texto',
		'bar_countdown'      => 'barra_cuenta',
		'bar_bg'             => 'barra_fondo',
		'bar_color'          => 'barra_color',
		'add_to_offers'      => 'agregar_ofertas',
	);

	/** Runtime value => stored value, for the keys whose values are words. */
	const VALUES = array(
		'type'     => array(
			'percent' => 'porcentaje',
			'amount'  => 'monto',
		),
		'scope'    => array(
			'store'      => 'tienda',
			'categories' => 'categorias',
			'products'   => 'productos',
		),
		'own_sale' => array(
			'respect'       => 'respetar',
			'on_sale_price' => 'sobre_rebajado',
			'best'          => 'mejor',
		),
		'coupons'  => array(
			'allow' => 'permitir',
			'block' => 'bloquear',
		),
	);

	/** @var array|null Per-request cache. */
	private static $cache = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
	}

	public static function register_post_type() {
		register_post_type(
			self::CPT,
			array(
				'label'           => __( 'Discount campaigns', 'beyond-descuentos' ),
				'public'          => false,
				'show_ui'         => false,
				'show_in_rest'    => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
				'rewrite'         => false,
			)
		);
	}

	/** Default configuration of a campaign. */
	public static function defaults() {
		return array(
			'active'             => false,
			'start'              => 0,         // UTC timestamp; 0 = right away.
			'end'                => 0,         // UTC timestamp; 0 = no end.
			'type'               => 'percent', // percent | amount.
			'value'              => 0,
			'scope'              => 'store',   // store | categories | products.
			'categories'         => array(),
			'products'           => array(),
			'exclude_categories' => array(),
			'exclude_products'   => array(),
			'own_sale'           => 'best',    // respect | on_sale_price | best.
			'coupons'            => 'allow',   // allow | block.
			'rounding'           => 'no',      // no | 10 | 100 | 1000 | 990.
			'min_cart'           => 0,
			'min_qty'            => 0,
			'label'              => '',
			'bar'                => false,
			'bar_text'           => '',
			'bar_countdown'      => true,
			'bar_bg'             => '#111111',
			'bar_color'          => '#ffffff',
			'add_to_offers'      => false,     // Its products join the offers category while it runs.
		);
	}

	/**
	 * Stored meta (1.x format) => runtime configuration. Unknown values fall back to the default.
	 */
	public static function from_storage( $stored ) {
		$stored = is_array( $stored ) ? $stored : array();
		$out    = self::defaults();
		foreach ( self::KEYS as $key => $legacy ) {
			if ( ! array_key_exists( $legacy, $stored ) ) {
				continue;
			}
			$value = $stored[ $legacy ];
			if ( isset( self::VALUES[ $key ] ) ) {
				$found = array_search( (string) $value, self::VALUES[ $key ], true );
				$value = false === $found ? $out[ $key ] : $found;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/** Runtime configuration => stored meta (1.x format). */
	public static function to_storage( array $cfg ) {
		$cfg = array_intersect_key( wp_parse_args( $cfg, self::defaults() ), self::defaults() );
		$out = array();
		foreach ( self::KEYS as $key => $legacy ) {
			$value = $cfg[ $key ];
			if ( isset( self::VALUES[ $key ] ) ) {
				$known = self::VALUES[ $key ];
				$value = isset( $known[ $value ] ) ? $known[ $value ] : $known[ self::defaults()[ $key ] ];
			}
			$out[ $legacy ] = $value;
		}
		return $out;
	}

	/**
	 * Every saved campaign, normalized.
	 *
	 * @return array[] Each one with 'id', 'name' and the configuration.
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$posts = get_posts(
				array(
					'post_type'        => self::CPT,
					'post_status'      => 'publish',
					'posts_per_page'   => -1,
					'orderby'          => 'date',
					'order'            => 'DESC',
					'suppress_filters' => false,
				)
			);
			$list  = array();
			foreach ( $posts as $p ) {
				$list[] = self::from_post( $p );
			}
			self::$cache = $list;
		}
		/**
		 * Adds or changes campaigns in memory (tests, integrations).
		 *
		 * @param array[] $campaigns
		 */
		return apply_filters( 'beyond_descuentos_campaigns', self::$cache );
	}

	public static function get( $id ) {
		$p = get_post( (int) $id );
		if ( ! $p || self::CPT !== $p->post_type || 'publish' !== $p->post_status ) {
			return null;
		}
		return self::from_post( $p );
	}

	private static function from_post( $p ) {
		$cfg = self::from_storage( get_post_meta( $p->ID, self::META, true ) );
		return array_merge(
			$cfg,
			array(
				'id'   => (int) $p->ID,
				'name' => $p->post_title,
			)
		);
	}

	/**
	 * Creates or updates a campaign. Returns its id.
	 */
	public static function save( $id, $name, array $cfg ) {
		$data = array(
			'post_type'   => self::CPT,
			'post_status' => 'publish',
			'post_title'  => $name,
		);
		if ( $id ) {
			$data['ID'] = (int) $id;
			$id         = wp_update_post( $data, true );
		} else {
			$id = wp_insert_post( $data, true );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, self::META, self::to_storage( $cfg ) );
		self::$cache = null;
		return (int) $id;
	}

	public static function delete( $id ) {
		wp_trash_post( (int) $id );
		self::$cache = null;
	}

	public static function flush_cache() {
		self::$cache = null;
	}

	/**
	 * Status of a campaign at a given time.
	 *
	 * @return string paused | scheduled | live | ended
	 */
	public static function status( array $c, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		if ( empty( $c['active'] ) ) {
			return 'paused';
		}
		if ( ! empty( $c['end'] ) && (int) $c['end'] <= $now ) {
			return 'ended';
		}
		if ( ! empty( $c['start'] ) && (int) $c['start'] > $now ) {
			return 'scheduled';
		}
		return 'live';
	}

	/** Campaigns running right now. */
	public static function live() {
		$now = time();
		return array_values(
			array_filter(
				self::all(),
				function ( $c ) use ( $now ) {
					return 'live' === self::status( $c, $now );
				}
			)
		);
	}

	/**
	 * Next time an active campaign starts or ends (UTC timestamp), or 0 if none is coming.
	 * Used by the page cache.
	 */
	public static function next_boundary() {
		$now  = time();
		$next = 0;
		foreach ( self::all() as $c ) {
			if ( empty( $c['active'] ) ) {
				continue;
			}
			foreach ( array( 'start', 'end' ) as $field ) {
				$t = (int) $c[ $field ];
				if ( $t > $now && ( ! $next || $t < $next ) ) {
					$next = $t;
				}
			}
		}
		return $next;
	}

	/** Signature of the live campaigns: it changes when what is applied changes. */
	public static function signature() {
		$parts = array();
		foreach ( self::live() as $c ) {
			$parts[] = $c['id'] . ':' . md5( wp_json_encode( $c ) );
		}
		return md5( implode( '|', $parts ) );
	}

	/** Badge text: the custom one, or "-20%" / "-$10.000". */
	public static function label( array $c ) {
		if ( '' !== trim( (string) $c['label'] ) ) {
			return trim( (string) $c['label'] );
		}
		if ( 'amount' === $c['type'] ) {
			return '-' . wp_strip_all_tags( wc_price( (float) $c['value'] ) );
		}
		return '-' . wc_format_localized_decimal( round( (float) $c['value'], 2 ) ) . '%';
	}

	/** Conditions make the discount apply in the cart, not in the catalog. */
	public static function is_conditional( array $c ) {
		return (float) $c['min_cart'] > 0 || (int) $c['min_qty'] > 1;
	}
}
