<?php
/**
 * Transitions: when a campaign starts or ends (on its dates, or when it is activated or paused
 * by hand) the price and page caches must be purged and the product feeds regenerated, so
 * Google Shopping and Meta show the right price.
 *
 * The price itself changes at the exact time without waiting for this (it is calculated on
 * every visit); what depends on the cron is the cache purge and the feed.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

class Beyond_Descuentos_Transitions {

	const HOOK = 'beyond_descuentos_transition';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
	}

	/** Schedules the transition at the campaign's start and end. */
	public static function schedule( array $c ) {
		$id = (int) $c['id'];
		wp_clear_scheduled_hook( self::HOOK, array( $id ) );
		wp_clear_scheduled_hook( 'beyond_descuentos_transicion', array( $id ) ); // 1.x name.
		if ( empty( $c['active'] ) ) {
			return;
		}
		foreach ( array( 'start', 'end' ) as $field ) {
			$t = (int) $c[ $field ];
			if ( $t > time() ) {
				// +5 s so it runs already inside the new status.
				wp_schedule_single_event( $t + 5, self::HOOK, array( $id ) );
			}
		}
	}

	/**
	 * After a campaign is saved, activated, paused or deleted.
	 *
	 * @param array|null $before Campaign as it was (null if new).
	 * @param array|null $after  Campaign as it is now (null if deleted).
	 */
	public static function on_change( $before, $after ) {
		if ( $after ) {
			self::schedule( $after );
		} elseif ( $before ) {
			wp_clear_scheduled_hook( self::HOOK, array( (int) $before['id'] ) );
			wp_clear_scheduled_hook( 'beyond_descuentos_transicion', array( (int) $before['id'] ) );
		}
		$live_before = $before && 'live' === Beyond_Descuentos_Campaigns::status( $before );
		$live_after  = $after && 'live' === Beyond_Descuentos_Campaigns::status( $after );
		// If it was or stays live, the change shows right away: purge and regenerate now.
		if ( $live_before || $live_after ) {
			self::run( $after ? $after['id'] : $before['id'] );
		}
	}

	public static function run( $id = 0 ) {
		Beyond_Descuentos_Campaigns::flush_cache();
		Beyond_Descuentos_Engine::reset();
		self::purge_caches();
		self::regenerate_feeds();
		if ( $id ) {
			update_post_meta( (int) $id, '_beyond_descuento_transicion', time() );
		}
		/**
		 * Fires after a campaign transition (start, end, activation, pause or deletion).
		 *
		 * @param int $id Campaign id, or 0.
		 */
		do_action( 'beyond_descuentos_transition_done', (int) $id );
	}

	/** WooCommerce price caches and page caches (LiteSpeed, WP Rocket, W3TC, WP Super Cache, SiteGround). */
	public static function purge_caches() {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::get_transient_version( 'product', true );
		}
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients();
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
	}

	/** Asks Product Feed Pro to regenerate its active feeds (if installed). */
	public static function regenerate_feeds() {
		if ( ! defined( 'ADT_PFP_AS_GENERATE_PRODUCT_FEED' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$feeds = get_posts(
			array(
				'post_type'   => 'adt_product_feed',
				'post_status' => 'publish',
				'fields'      => 'ids',
				'numberposts' => -1,
			)
		);
		foreach ( $feeds as $feed_id ) {
			as_schedule_single_action( time() + 30, ADT_PFP_AS_GENERATE_PRODUCT_FEED, array( 'feed_id' => (int) $feed_id ) );
		}
	}
}
