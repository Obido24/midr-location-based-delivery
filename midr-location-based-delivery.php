<?php
/**
 * Plugin Name: MIDR Location-Based Delivery for WooCommerce
 * Plugin URI:  https://midrtechnologies.com/
 * Description: Configurable country, state/region, and delivery-area shipping rates for WooCommerce.
 * Version:     1.0.7
 * Author:      MIDR Technologies Limited
 * Requires at least: 6.7
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.9
 * WC tested up to: 11.1
 * Text Domain: midr-location-based-delivery
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'MIDR_LOCATION_DELIVERY_VERSION', '1.0.7' );
define( 'MIDR_LOCATION_DELIVERY_DB_VERSION', '1' );
define( 'MIDR_LOCATION_DELIVERY_FILE', __FILE__ );
define( 'MIDR_LOCATION_DELIVERY_PATH', plugin_dir_path( __FILE__ ) );
define( 'MIDR_LOCATION_DELIVERY_URL', plugin_dir_url( __FILE__ ) );

require_once MIDR_LOCATION_DELIVERY_PATH . 'includes/class-midr-location-delivery-rates.php';
require_once MIDR_LOCATION_DELIVERY_PATH . 'includes/class-midr-location-delivery-admin.php';
require_once MIDR_LOCATION_DELIVERY_PATH . 'includes/class-midr-location-delivery-checkout.php';
require_once MIDR_LOCATION_DELIVERY_PATH . 'includes/class-midr-location-delivery-whatsapp-compat.php';
require_once MIDR_LOCATION_DELIVERY_PATH . 'includes/class-midr-location-delivery-plugin.php';

/** Create an empty configuration and the narrow management capability. */
function midr_location_delivery_activate() {
	MIDR_Location_Delivery_Rates::install();
	MIDR_Location_Delivery_Admin::sync_capabilities();
}
register_activation_hook( __FILE__, 'midr_location_delivery_activate' );

/** Declare compatibility with current WooCommerce storage and checkout features. */
function midr_location_delivery_declare_compatibility() {
	if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'midr_location_delivery_declare_compatibility' );

/** Start after normal plugins so WooCommerce APIs are ready. */
function midr_location_delivery_bootstrap() {
	MIDR_Location_Delivery_Plugin::instance()->init();
}
add_action( 'plugins_loaded', 'midr_location_delivery_bootstrap', 20 );
