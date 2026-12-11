<?php
/**
 * What shoppers see: the discount badge, the top bar with a countdown, the "You saved" row in
 * the cart and checkout, and a page cache lifetime aligned with campaign dates.
 *
 * CSS classes: every element carries an English class and the 1.x class (bd-etiqueta,
 * bd-condicional, bd-barra...), so theme customizations written for 1.x keep working.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Front {

	/** Settings option. Stored with its 1.x keys and values; see settings(). */
	const OPTION = 'beyond_descuentos_ajustes';

	/** Badge position: runtime value => stored value. */
	const POSITIONS = array(
		'price' => 'precio',
		'image' => 'foto',
		'none'  => 'ninguna',
	);

	/** @var bool */
	private static $bar_printed = false;

	/** @var array Badge calculated per product (per request). */
	private static $badges = array();

	public static function init() {
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'price_html' ), 50, 2 );
		add_filter( 'woocommerce_sale_flash', array( __CLASS__, 'sale_flash' ), 50, 3 );
		add_action( 'wp_head', array( __CLASS__, 'styles' ), 50 );
		add_action( 'wp_body_open', array( __CLASS__, 'bar' ), 5 );
		add_action( 'wp_footer', array( __CLASS__, 'bar_fallback' ), 5 );
		add_action( 'woocommerce_cart_totals_before_order_total', array( __CLASS__, 'savings_row' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( __CLASS__, 'savings_row' ) );
		add_action( 'template_redirect', array( __CLASS__, 'cache_ttl' ), 1 );
	}

	/** Forgets the badges calculated in this request. */
	public static function reset() {
		self::$badges = array();
	}

	/**
	 * Display settings with English keys.
	 *
	 * @return array label_position (price|image|none), label_color, label_font, show_savings.
	 */
	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				'posicion_etiqueta' => 'precio',
				'color_etiqueta'    => '#d63638',
				'fuente_etiqueta'   => 'inherit', // CSS font-family value, e.g. var(--font-sans).
				'mostrar_ahorro'    => true,
			)
		);
		$position = array_search( (string) $s['posicion_etiqueta'], self::POSITIONS, true );
		return array(
			'label_position' => false === $position ? 'price' : $position,
			'label_color'    => $s['color_etiqueta'],
			'label_font'     => $s['fuente_etiqueta'],
			'show_savings'   => ! empty( $s['mostrar_ahorro'] ),
		);
	}

	/** Saves the display settings in their stored format. */
	public static function save_settings( array $s ) {
		$position = isset( $s['label_position'], self::POSITIONS[ $s['label_position'] ] ) ? $s['label_position'] : 'price';
		update_option(
			self::OPTION,
			array(
				'posicion_etiqueta' => self::POSITIONS[ $position ],
				'color_etiqueta'    => isset( $s['label_color'] ) ? $s['label_color'] : '#d63638',
				'fuente_etiqueta'   => isset( $s['label_font'] ) ? $s['label_font'] : 'inherit',
				'mostrar_ahorro'    => ! empty( $s['show_savings'] ),
			)
		);
	}

	/* ------------------------------------------------------------ Badge */

	/**
	 * Badge text for a product, or null.
	 *
	 * @return array|null ['text' => string, 'conditional' => bool]
	 */
	public static function product_badge( $product ) {
		$key = (int) $product->get_id();
		if ( array_key_exists( $key, self::$badges ) ) {
			return self::$badges[ $key ];
		}
		$result = null;

		// 1. Catalog discount (no conditions). For variable products, the one of the best variation.
		$candidates = $product->is_type( 'variable' ) ? array_slice( $product->get_children(), 0, 50 ) : array( $product );
		$best       = null;
		foreach ( $candidates as $candidate ) {
			$p = is_numeric( $candidate ) ? wc_get_product( $candidate ) : $candidate;
			if ( ! $p ) {
				continue;
			}
			$m = Beyond_Descuentos_Engine::best_catalog( $p );
			if ( $m ) {
				$own   = Beyond_Descuentos_Engine::own_prices( $p );
				$ratio = $own ? $m['price'] / $own['regular'] : 1;
				if ( null === $best || $ratio < $best['ratio'] ) {
					$best = array(
						'ratio'    => $ratio,
						'campaign' => $m['campaign'],
					);
				}
			}
		}
		if ( $best ) {
			$result = array(
				'text'        => Beyond_Descuentos_Campaigns::label( $best['campaign'] ),
				'conditional' => false,
			);
		} else {
			// 2. Campaign with conditions: the badge says so ("-20% when buying 2").
			$base = $product->is_type( 'variable' ) && $candidates ? wc_get_product( $candidates[0] ) : $product;
			if ( $base ) {
				foreach ( Beyond_Descuentos_Campaigns::live() as $c ) {
					if ( ! Beyond_Descuentos_Campaigns::is_conditional( $c ) || null === Beyond_Descuentos_Engine::campaign_price( $c, $base ) ) {
						continue;
					}
					$conditions = array();
					if ( (int) $c['min_qty'] > 1 ) {
						/* translators: %d: minimum quantity */
						$conditions[] = sprintf( __( 'when buying %d', 'beyond-descuentos' ), (int) $c['min_qty'] );
					}
					if ( (float) $c['min_cart'] > 0 ) {
						/* translators: %s: minimum cart amount */
						$conditions[] = sprintf( __( 'on orders over %s', 'beyond-descuentos' ), wp_strip_all_tags( wc_price( (float) $c['min_cart'] ) ) );
					}
					$result = array(
						'text'        => Beyond_Descuentos_Campaigns::label( $c ) . ' ' . implode( ' ' . _x( 'and', 'joins two badge conditions', 'beyond-descuentos' ) . ' ', $conditions ),
						'conditional' => true,
					);
					break;
				}
			}
		}
		self::$badges[ $key ] = $result;
		return $result;
	}

	public static function price_html( $html, $product ) {
		if ( ( is_admin() && ! wp_doing_ajax() ) || '' === $html ) {
			return $html;
		}
		$badge = self::product_badge( $product );
		if ( ! $badge ) {
			return $html;
		}
		// Conditional badges always go next to the price: the strikethrough alone does not explain them.
		if ( 'price' !== self::settings()['label_position'] && ! $badge['conditional'] ) {
			return $html;
		}
		$class = 'bd-badge bd-etiqueta' . ( $badge['conditional'] ? ' bd-conditional bd-condicional' : '' );
		return '<span class="' . esc_attr( $class ) . '">' . esc_html( $badge['text'] ) . '</span> ' . $html;
	}

	public static function sale_flash( $html, $post, $product ) {
		if ( 'image' !== self::settings()['label_position'] || ! $product instanceof WC_Product ) {
			return $html;
		}
		$badge = self::product_badge( $product );
		if ( ! $badge || $badge['conditional'] ) {
			return $html;
		}
		return '<span class="onsale bd-onsale">' . esc_html( $badge['text'] ) . '</span>';
	}

	/* ------------------------------------------------------------ Top bar */

	private static function bar_campaign() {
		foreach ( Beyond_Descuentos_Campaigns::live() as $c ) {
			if ( ! empty( $c['bar'] ) ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Bar text variables. Each one also answers to its translated name (es: {nombre},
	 * {descuento}, {fin}), and the Spanish names always work, as in 1.x.
	 */
	public static function bar_variables( array $c ) {
		$values = array(
			'name'     => $c['name'],
			'discount' => Beyond_Descuentos_Campaigns::label( $c ),
			'end'      => $c['end'] ? wp_date( _x( 'F j \a\t H:i', 'bar end date format, see https://www.php.net/manual/datetime.format.php', 'beyond-descuentos' ), (int) $c['end'] ) : '',
		);
		$names  = self::variable_names();
		$legacy = array(
			'name'     => 'nombre',
			'discount' => 'descuento',
			'end'      => 'fin',
		);
		$map    = array();
		foreach ( $values as $key => $value ) {
			$map[ '{' . $key . '}' ]            = $value;
			$map[ '{' . $legacy[ $key ] . '}' ] = $value;
			$map[ $names[ $key ] ]              = $value;
		}
		return $map;
	}

	/** Bar variables as shown in the admin, in the site language. */
	public static function variable_names() {
		return array(
			'name'     => _x( '{name}', 'bar text variable', 'beyond-descuentos' ),
			'discount' => _x( '{discount}', 'bar text variable', 'beyond-descuentos' ),
			'end'      => _x( '{end}', 'bar text variable', 'beyond-descuentos' ),
		);
	}

	public static function bar() {
		if ( self::$bar_printed || is_admin() ) {
			return;
		}
		$c = self::bar_campaign();
		if ( ! $c ) {
			return;
		}
		self::$bar_printed = true;

		$names = self::variable_names();
		$text  = trim( (string) $c['bar_text'] );
		if ( '' === $text ) {
			$text = $names['name'] . ': ' . $names['discount'];
		}
		$text      = strtr( $text, self::bar_variables( $c ) );
		$countdown = ! empty( $c['bar_countdown'] ) && (int) $c['end'] > time();
		$bg        = sanitize_hex_color( $c['bar_bg'] ) ? $c['bar_bg'] : '#111111';
		$color     = sanitize_hex_color( $c['bar_color'] ) ? $c['bar_color'] : '#ffffff';
		$key       = 'bd-barra-' . (int) $c['id'] . '-' . (int) $c['end'];
		?>
		<div id="bd-bar" class="bd-bar bd-barra" role="region" aria-label="<?php esc_attr_e( 'Promotion', 'beyond-descuentos' ); ?>" data-key="<?php echo esc_attr( $key ); ?>" style="background:<?php echo esc_attr( $bg ); ?>;color:<?php echo esc_attr( $color ); ?>">
			<span class="bd-bar-text bd-barra-texto"><?php echo esc_html( $text ); ?></span>
			<?php if ( $countdown ) : ?>
				<span class="bd-bar-countdown bd-barra-cuenta" data-end="<?php echo esc_attr( (int) $c['end'] * 1000 ); ?>" data-label="<?php esc_attr_e( 'Ends in', 'beyond-descuentos' ); ?>"></span>
			<?php endif; ?>
			<button type="button" class="bd-bar-close bd-barra-cerrar" aria-label="<?php esc_attr_e( 'Close', 'beyond-descuentos' ); ?>" style="color:<?php echo esc_attr( $color ); ?>">&times;</button>
		</div>
		<script>
		(function () {
			var b = document.getElementById('bd-bar');
			if (!b) { return; }
			var key = b.getAttribute('data-key');
			try { if (sessionStorage.getItem(key)) { b.parentNode.removeChild(b); return; } } catch (e) {}
			if (b.parentNode !== document.body || b !== document.body.firstElementChild) {
				document.body.insertBefore(b, document.body.firstChild);
			}
			// Fixed or sticky headers at the top (the theme menu) move down by the bar's height
			// while it is in view, and go back to their place when scrolling down the page.
			// They are looked up once the page has loaded: the bar is printed before the menu.
			var fixed = [];
			function place() {
				var bottom = b.parentNode ? b.getBoundingClientRect().bottom : 0;
				fixed.forEach(function (f) { f.el.style.top = Math.max(f.top, bottom) + 'px'; });
			}
			function release() { fixed.forEach(function (f) { f.el.style.top = ''; }); }
			function start() {
				if (!b.parentNode) { return; }
				document.querySelectorAll('header, #header, #masthead, [class*="header"], [class*="navbar"]').forEach(function (el) {
					if (el === b || b.contains(el) || fixed.length > 10) { return; }
					var cs = getComputedStyle(el);
					if ((cs.position === 'fixed' || cs.position === 'sticky') && parseFloat(cs.top) < 80 && el.getBoundingClientRect().width > window.innerWidth / 2) {
						fixed.push({ el: el, top: parseFloat(cs.top) || 0 });
					}
				});
				if (fixed.length) {
					place();
					window.addEventListener('scroll', place, { passive: true });
					window.addEventListener('resize', place);
				}
			}
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', start);
			} else {
				start();
			}
			b.querySelector('.bd-bar-close').addEventListener('click', function () {
				try { sessionStorage.setItem(key, '1'); } catch (e) {}
				b.parentNode.removeChild(b);
				window.removeEventListener('scroll', place);
				release();
			});
			var c = b.querySelector('.bd-bar-countdown');
			if (!c) { return; }
			var end = parseInt(c.getAttribute('data-end'), 10);
			var label = c.getAttribute('data-label');
			function two(n) { return n < 10 ? '0' + n : '' + n; }
			function paint() {
				var s = Math.max(0, Math.floor((end - Date.now()) / 1000));
				if (s <= 0) { b.parentNode && b.parentNode.removeChild(b); release(); return; }
				var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60);
				c.textContent = label + ' ' + (d ? d + 'd ' : '') + two(h) + ':' + two(m) + ':' + two(s % 60);
				setTimeout(paint, 1000);
			}
			paint();
		})();
		</script>
		<?php
	}

	/** For themes that do not call wp_body_open: it prints at the end and the script moves it up. */
	public static function bar_fallback() {
		self::bar();
	}

	/* ------------------------------------------------------------ Savings */

	public static function savings_row() {
		if ( ! self::settings()['show_savings'] ) {
			return;
		}
		$savings = Beyond_Descuentos_Engine::cart_savings();
		if ( $savings <= 0 ) {
			return;
		}
		?>
		<tr class="bd-savings bd-ahorro">
			<th><?php esc_html_e( 'You saved', 'beyond-descuentos' ); ?></th>
			<td data-title="<?php esc_attr_e( 'You saved', 'beyond-descuentos' ); ?>"><strong><?php echo wp_kses_post( wc_price( $savings ) ); ?></strong></td>
		</tr>
		<?php
	}

	/* ------------------------------------------------------------ Cache */

	/**
	 * Keeps LiteSpeed from caching a page past the next start or end of a campaign, so the
	 * price changes at the exact time without waiting for a cache purge.
	 */
	public static function cache_ttl() {
		if ( is_admin() ) {
			return;
		}
		$boundary = Beyond_Descuentos_Campaigns::next_boundary();
		if ( ! $boundary ) {
			return;
		}
		$seconds = $boundary - time();
		if ( $seconds > 0 && $seconds < WEEK_IN_SECONDS ) {
			do_action( 'litespeed_control_set_ttl', max( 60, $seconds ) );
		}
	}

	/* ------------------------------------------------------------ Styles */

	/** Safe font-family value: letters, digits, quotes, commas, spaces, hyphens and var(--x). */
	public static function safe_font( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v || ! preg_match( '/^[\w\s,"\'()\-]+$/u', $v ) ) {
			return 'inherit';
		}
		return $v;
	}

	public static function styles() {
		if ( ! Beyond_Descuentos_Campaigns::live() ) {
			return;
		}
		$s     = self::settings();
		$color = sanitize_hex_color( $s['label_color'] );
		$color = $color ? $color : '#d63638';
		$font  = self::safe_font( $s['label_font'] );
		?>
		<style id="beyond-descuentos">
		.bd-badge{display:inline-block;background:<?php echo esc_html( $color ); ?>;color:#fff;font-family:<?php echo esc_html( $font ); ?>;font-size:.7em;font-weight:700;line-height:1;letter-spacing:.01em;padding:.4em .75em;border-radius:100px;margin-right:.45em;vertical-align:middle;white-space:nowrap}
		.bd-badge.bd-conditional{background:#2271b1}
		.bd-onsale{background:<?php echo esc_html( $color ); ?>;font-family:<?php echo esc_html( $font ); ?>}
		.bd-bar{position:relative;z-index:99998;display:flex;align-items:center;justify-content:center;gap:.75em;flex-wrap:wrap;padding:.55em 2.5em;font-size:14px;line-height:1.3;text-align:center}
		.bd-bar-countdown{font-weight:700;font-variant-numeric:tabular-nums}
		.bd-bar-close{position:absolute;right:.5em;top:50%;transform:translateY(-50%);background:none;border:0;font-size:20px;line-height:1;cursor:pointer;padding:.2em .4em}
		.bd-savings td{color:<?php echo esc_html( $color ); ?>}
		@media (max-width:600px){.bd-bar{font-size:12.5px;padding:.45em 2.2em;gap:.1em .5em}.bd-bar-close{font-size:18px}}
		</style>
		<?php
	}
}
