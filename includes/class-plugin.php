<?php
/**
 * Bootstrap: translations, HPOS compatibility, component start-up, deactivation and upgrades.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Plugin {

	const TEXT_DOMAIN    = 'beyond-descuentos';
	const VERSION_OPTION = 'beyond_descuentos_version';

	/**
	 * Cron hooks renamed in 2.0.0: 1.x name => 2.x name.
	 */
	const LEGACY_HOOKS = array(
		'beyond_descuentos_transicion'       => 'beyond_descuentos_transition',
		'beyond_descuentos_ofertas_todo'     => 'beyond_descuentos_offers_sync',
		'beyond_descuentos_ofertas_producto' => 'beyond_descuentos_offers_product',
	);

	/** @var Beyond_Descuentos_Plugin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ), 0 );
		Beyond_Descuentos_Credit::init();
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_action( 'plugins_loaded', array( $this, 'boot' ) );
	}

	/**
	 * Loads translations. The plugin ships a single Spanish translation (es_ES), which is
	 * also used for any other Spanish locale (es_CL, es_MX, es_AR...) without a file of its own.
	 */
	public function load_textdomain() {
		$locale = determine_locale();
		$dir    = BEYOND_DESCUENTOS_DIR . 'languages/';

		if ( 0 === strpos( $locale, 'es_' ) && ! file_exists( $dir . self::TEXT_DOMAIN . '-' . $locale . '.mo' ) ) {
			load_textdomain( self::TEXT_DOMAIN, $dir . self::TEXT_DOMAIN . '-es_ES.mo' );
			return;
		}
		load_plugin_textdomain( self::TEXT_DOMAIN, false, dirname( plugin_basename( BEYOND_DESCUENTOS_FILE ) ) . '/languages' );
	}

	/**
	 * High-performance order storage (HPOS): the report reads order line items, which live in
	 * the same tables with and without HPOS.
	 */
	public function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BEYOND_DESCUENTOS_FILE, true );
		}
	}

	public function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'missing_woocommerce' ) );
			return;
		}

		self::maybe_upgrade();

		Beyond_Descuentos_Campaigns::init();
		Beyond_Descuentos_Engine::init();
		Beyond_Descuentos_Front::init();
		Beyond_Descuentos_Transitions::init();
		Beyond_Descuentos_Orders::init();
		Beyond_Descuentos_Offers_Category::init();
		if ( is_admin() ) {
			Beyond_Descuentos_Admin::init();
		}

		// An event scheduled under a 1.x name that has not been migrated yet still runs.
		foreach ( self::LEGACY_HOOKS as $legacy => $hook ) {
			add_action(
				$legacy,
				function ( ...$args ) use ( $hook ) {
					do_action_ref_array( $hook, $args );
				}
			);
		}
	}

	public function missing_woocommerce() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Beyond Descuentos needs WooCommerce to be active.', 'beyond-descuentos' ) . '</p></div>';
	}

	/**
	 * On activation: the start and end of every active campaign are scheduled again (they are
	 * removed on deactivation), so caches are purged at the exact time.
	 */
	public static function activate() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		foreach ( Beyond_Descuentos_Campaigns::all() as $c ) {
			Beyond_Descuentos_Transitions::schedule( $c );
		}
	}

	/**
	 * On deactivation: scheduled tasks are removed and caches are purged, so no discounted price
	 * stays stored in cached pages. Categories stay as they are.
	 */
	public static function deactivate() {
		wp_unschedule_hook( Beyond_Descuentos_Transitions::HOOK );
		foreach ( array_keys( self::LEGACY_HOOKS ) as $legacy ) {
			wp_unschedule_hook( $legacy );
		}
		Beyond_Descuentos_Offers_Category::unschedule();
		Beyond_Descuentos_Transitions::purge_caches();
	}

	/**
	 * Runs once after an update. 2.0.0 renamed the cron hooks and one working option; campaign
	 * data, settings and order line marks keep their 1.x storage format and need no migration.
	 */
	public static function maybe_upgrade() {
		$installed = (string) get_option( self::VERSION_OPTION, '' );
		if ( BEYOND_DESCUENTOS_VERSION === $installed ) {
			return;
		}
		if ( '' === $installed || version_compare( $installed, '2.0.0', '<' ) ) {
			self::migrate_from_1x();
		}
		update_option( self::VERSION_OPTION, BEYOND_DESCUENTOS_VERSION, false );
	}

	/**
	 * Moves every event scheduled under a 1.x hook name to its new name, keeping its time and
	 * arguments (each campaign's start and end, each product's next offer change).
	 */
	private static function migrate_from_1x() {
		$crons = _get_cron_array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $timestamp => $hooks ) {
				foreach ( self::LEGACY_HOOKS as $legacy => $hook ) {
					if ( empty( $hooks[ $legacy ] ) ) {
						continue;
					}
					foreach ( $hooks[ $legacy ] as $event ) {
						$args = isset( $event['args'] ) ? (array) $event['args'] : array();
						wp_unschedule_event( $timestamp, $legacy, $args );
						if ( ! empty( $event['schedule'] ) ) {
							if ( ! wp_next_scheduled( $hook, $args ) ) {
								wp_schedule_event( $timestamp, $event['schedule'], $hook, $args );
							}
						} elseif ( ! wp_get_scheduled_event( $hook, $args, $timestamp ) ) {
							// A campaign has two events with the same arguments (start and end):
							// each one is checked at its own time.
							wp_schedule_single_event( $timestamp, $hook, $args );
						}
					}
				}
			}
		}

		$last = get_option( 'beyond_descuentos_ofertas_ultima' );
		if ( is_array( $last ) && isset( $last['hora'] ) ) {
			update_option(
				Beyond_Descuentos_Offers_Category::LAST_SYNC_OPTION,
				array(
					'time'   => (int) $last['hora'],
					'counts' => array(),
				),
				false
			);
		}
		delete_option( 'beyond_descuentos_ofertas_ultima' );
		delete_transient( 'beyond_descuentos_reporte' );
	}
}
