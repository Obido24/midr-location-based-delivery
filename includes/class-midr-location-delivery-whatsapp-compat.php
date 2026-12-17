<?php
/**
 * Optional interoperability with MIDR WooCommerce WhatsApp Orders.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Prepares native shipping data for WhatsApp-created orders. */
class MIDR_Location_Delivery_WhatsApp_Compat {

	/** @var bool Prevent recursive saves while adding authoritative metadata. */
	private $syncing = false;

	/** Register hooks only when the companion plugin is available. */
	public function hooks() {
		if ( ! defined( 'MIDR_WWAO_VERSION' ) ) {
			return;
		}

		add_action( 'template_redirect', array( $this, 'prepare_cart' ), 1 );
		add_action( 'woocommerce_update_order', array( $this, 'sync_order_metadata' ), 20, 2 );
	}

	/**
	 * Calculate the selected native shipping rate before WhatsApp copies the cart.
	 *
	 * The companion order handler runs early during template_redirect. Without this
	 * preparation, WooCommerce may not yet have populated its package-rate cache.
	 */
	public function prepare_cart() {
		if ( empty( $_GET['midr_wwao_action'] ) || 'create_order' !== sanitize_key( wp_unslash( $_GET['midr_wwao_action'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The action is ignored unless it matches the companion plugin's public endpoint.
			return;
		}

		$nonce = isset( $_GET['midr_wwao_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['midr_wwao_nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below with the companion plugin's nonce action.
		if ( ! wp_verify_nonce( $nonce, 'midr_wwao_create_order' ) ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}

		WC()->cart->calculate_shipping();
		WC()->cart->calculate_totals();

		if ( ! $this->uses_midr_shipping() ) {
			return;
		}

		$destination = $this->customer_destination();
		$area_id     = MIDR_Location_Delivery_Checkout::selected_area_id( $destination['country'], $destination['state'] );
		$record      = MIDR_Location_Delivery_Rates::get_enabled( $area_id, $destination['country'], $destination['state'] );

		if ( $record ) {
			return;
		}

		wc_add_notice( __( 'Please choose your delivery area at checkout before ordering on WhatsApp.', 'midr-location-based-delivery' ), 'error' );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/** Whether the cart's selected package rates include this delivery method. */
	private function uses_midr_shipping() {
		if ( ! WC()->session ) {
			return false;
		}

		$prefix = WC_Shipping_MIDR_Location_Delivery::METHOD_ID . ':';
		foreach ( (array) WC()->session->get( 'chosen_shipping_methods', array() ) as $method ) {
			if ( 0 === strpos( (string) $method, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/** Read the session customer's shipping destination with billing fallback. */
	private function customer_destination() {
		if ( ! WC()->customer ) {
			return array( 'country' => '', 'state' => '' );
		}

		$country = WC()->customer->get_shipping_country() ? WC()->customer->get_shipping_country() : WC()->customer->get_billing_country();
		$state   = WC()->customer->get_shipping_state() ? WC()->customer->get_shipping_state() : WC()->customer->get_billing_state();

		return array(
			'country' => strtoupper( wc_clean( $country ) ),
			'state'   => strtoupper( wc_clean( $state ) ),
		);
	}

	/** Add authoritative location metadata to a WhatsApp-created MIDR shipping line. */
	public function sync_order_metadata( $order_id, $order ) {
		if ( $this->syncing ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof WC_Order || 'midr_wwao' !== $order->get_created_via() ) {
			return;
		}

		$country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$state   = $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state();
		$area_id = MIDR_Location_Delivery_Checkout::selected_area_id( $country, $state );
		$record  = MIDR_Location_Delivery_Rates::get_enabled( $area_id, $country, $state );

		if ( ! $record ) {
			return;
		}

		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Shipping || WC_Shipping_MIDR_Location_Delivery::METHOD_ID !== $item->get_method_id() ) {
				continue;
			}

			$this->syncing = true;
			$item->add_meta_data( __( 'State / Region', 'midr-location-based-delivery' ), MIDR_Location_Delivery_Rates::state_name( $record['country'], $record['state'] ), true );
			$item->add_meta_data( __( 'Delivery Area', 'midr-location-based-delivery' ), $record['area'], true );
			$item->save();

			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_METHOD, WC_Shipping_MIDR_Location_Delivery::METHOD_ID );
			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_COUNTRY, $record['country'] );
			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_STATE, $record['state'] );
			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_STATE_NAME, MIDR_Location_Delivery_Rates::state_name( $record['country'], $record['state'] ) );
			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_AREA_ID, $record['id'] );
			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_AREA, $record['area'] );
			$order->update_meta_data( MIDR_Location_Delivery_Checkout::META_FEE, $record['fee'] );
			$order->save();
			$this->syncing = false;
			break;
		}
	}
}
