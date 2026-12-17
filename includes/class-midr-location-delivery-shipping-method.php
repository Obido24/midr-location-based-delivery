<?php
/**
 * WooCommerce zone shipping method.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Calculates a native, non-taxable WooCommerce shipping rate from server configuration. */
class WC_Shipping_MIDR_Location_Delivery extends WC_Shipping_Method {

	/** Stable WooCommerce shipping method ID. */
	const METHOD_ID = 'midr_location_delivery';

	/** Set up a zone-instance shipping method. */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::METHOD_ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'MIDR Location-Based Delivery', 'midr-location-based-delivery' );
		$this->method_description = __( 'Charges the configured delivery-area rate for the customer’s WooCommerce state/region.', 'midr-location-based-delivery' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );

		$this->init_form_fields();
		$this->init_settings();
		$this->enabled    = $this->get_option( 'enabled', 'yes' );
		$this->title      = $this->get_option( 'title', __( 'Home Delivery', 'midr-location-based-delivery' ) );
		$this->tax_status = 'none';

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/** Instance settings shown inside a WooCommerce shipping zone. */
	public function init_form_fields() {
		$this->instance_form_fields = array(
			'enabled' => array(
				'title'   => __( 'Enable/Disable', 'midr-location-based-delivery' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable this delivery method', 'midr-location-based-delivery' ),
				'default' => 'yes',
			),
			'title'   => array(
				'title'       => __( 'Method title', 'midr-location-based-delivery' ),
				'type'        => 'text',
				'description' => __( 'Shown to customers before the selected area name.', 'midr-location-based-delivery' ),
				'default'     => __( 'Home Delivery', 'midr-location-based-delivery' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Add a rate only when the destination has enabled configuration.
	 * The selected area ID is looked up server-side; no browser-supplied price is read.
	 */
	public function calculate_shipping( $package = array() ) {
		$country = isset( $package['destination']['country'] ) ? strtoupper( wc_clean( $package['destination']['country'] ) ) : '';
		$state   = isset( $package['destination']['state'] ) ? strtoupper( wc_clean( $package['destination']['state'] ) ) : '';

		if ( ! MIDR_Location_Delivery_Rates::serves( $country, $state ) ) {
			return;
		}

		$area_id = MIDR_Location_Delivery_Checkout::selected_area_id( $country, $state );
		$record  = MIDR_Location_Delivery_Rates::get_enabled( $area_id, $country, $state );
		$label   = $this->title;
		$cost    = 0;
		$meta    = array();

		if ( $record ) {
			$cost  = $record['fee'];
			$label = sprintf( '%1$s — %2$s', $this->title, $record['area'] );
		} else {
			$label = sprintf( '%1$s — %2$s', $this->title, __( 'Delivery fee calculated at checkout', 'midr-location-based-delivery' ) );
			$meta  = array( 'midr_pending_area' => 'yes' );
		}

		$this->add_rate(
			array(
				'id'        => $this->get_rate_id(),
				'label'     => $label,
				'cost'      => $cost,
				'taxes'     => false,
				'meta_data' => $meta,
				'package'   => $package,
			)
		);
	}
}
