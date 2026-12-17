<?php
/**
 * Plugin bootstrap and dependency handling.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates the small plugin services.
 */
class MIDR_Location_Delivery_Plugin {

	/** @var MIDR_Location_Delivery_Plugin|null */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return MIDR_Location_Delivery_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize only when WooCommerce is available.
	 */
	public function init() {
		load_plugin_textdomain( 'midr-location-based-delivery', false, dirname( plugin_basename( MIDR_LOCATION_DELIVERY_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'WC' ) || ! class_exists( 'WC_Shipping_Method' ) ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_required_notice' ) );
			return;
		}

		require_once MIDR_LOCATION_DELIVERY_PATH . 'includes/class-midr-location-delivery-shipping-method.php';
		add_filter( 'woocommerce_shipping_methods', array( $this, 'register_shipping_method' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MIDR_LOCATION_DELIVERY_FILE ), array( $this, 'plugin_action_links' ) );

		$this->maybe_upgrade();

		$admin = new MIDR_Location_Delivery_Admin();
		$admin->hooks();

		$checkout = new MIDR_Location_Delivery_Checkout();
		$checkout->hooks();

		$whatsapp_compat = new MIDR_Location_Delivery_WhatsApp_Compat();
		$whatsapp_compat->hooks();
	}

	/** Register the zone-compatible native WooCommerce shipping method. */
	public function register_shipping_method( $methods ) {
		$methods[ WC_Shipping_MIDR_Location_Delivery::METHOD_ID ] = 'WC_Shipping_MIDR_Location_Delivery';
		return $methods;
	}

	/** Add a direct link to the focused rate manager. */
	public function plugin_action_links( $links ) {
		if ( current_user_can( MIDR_Location_Delivery_Admin::CAPABILITY ) ) {
			array_unshift(
				$links,
				'<a href="' . esc_url( admin_url( 'admin.php?page=' . MIDR_Location_Delivery_Admin::PAGE_SLUG ) ) . '">' . esc_html__( 'Manage rates', 'midr-location-based-delivery' ) . '</a>'
			);
		}
		return $links;
	}

	/** Install missing storage and run idempotent version maintenance. */
	private function maybe_upgrade() {
		if ( MIDR_LOCATION_DELIVERY_VERSION === get_option( 'midr_location_delivery_version' ) ) {
			return;
		}

		MIDR_Location_Delivery_Rates::install();
		MIDR_Location_Delivery_Admin::sync_capabilities();
		update_option( 'midr_location_delivery_version', MIDR_LOCATION_DELIVERY_VERSION, false );
	}

	/**
	 * Explain the missing dependency without causing a fatal error.
	 */
	public function woocommerce_required_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		?>
		<div class="notice notice-error"><p><?php echo esc_html__( 'MIDR Location-Based Delivery for WooCommerce requires WooCommerce to be installed and active.', 'midr-location-based-delivery' ); ?></p></div>
		<?php
	}
}
