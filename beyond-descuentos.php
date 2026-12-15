<?php
/**
 * Plugin Name:          Beyond Descuentos
 * Plugin URI:           https://www.beyondagency.cl
 * Description:          Scheduled discount campaigns for WooCommerce: the whole store, categories or products, with start and end date and time, strikethrough prices, a discount badge, a countdown bar, purchase conditions, coupon control, an automatic offers category and a sales report per campaign. Prices are calculated on the fly; stored prices are never rewritten. Built at Beyond Agency.
 * Version:              2.0.1
 * Requires at least:    6.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.0
 * Author:               Rodrigo Stemann
 * Author URI:           https://www.beyondagency.cl
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          beyond-descuentos
 * Domain Path:          /languages
 *
 * "Descuentos" is Spanish for "discounts": the plugin keeps the name it has on the stores
 * where it runs. Campaign data, settings and order line marks use the same storage format as
 * 1.x, so existing campaigns, reports and orders keep working.
 *
 * @package BeyondDescuentos
 */

defined( 'ABSPATH' ) || exit;

define( 'BEYOND_DESCUENTOS_VERSION', '2.0.1' );
define( 'BEYOND_DESCUENTOS_FILE', __FILE__ );
define( 'BEYOND_DESCUENTOS_DIR', plugin_dir_path( __FILE__ ) );

require_once BEYOND_DESCUENTOS_DIR . 'includes/class-plugin.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-campaigns.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-engine.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-front.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-transitions.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-report.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-orders.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-offers-category.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-admin.php';
require_once BEYOND_DESCUENTOS_DIR . 'includes/class-credit.php';

register_activation_hook( __FILE__, array( 'Beyond_Descuentos_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Beyond_Descuentos_Plugin', 'deactivate' ) );

Beyond_Descuentos_Plugin::instance();
