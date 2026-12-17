<?php
/**
 * Checkout Block and classic checkout integration.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Coordinates checkout selection, validation, recalculation, and order persistence. */
class MIDR_Location_Delivery_Checkout {

	const CLASSIC_FIELD = 'midr_location_delivery_area';
	const SESSION_KEY   = 'midr_location_delivery_area_id';
	const META_METHOD   = '_midr_location_delivery_method';
	const META_COUNTRY  = '_midr_location_delivery_country';
	const META_STATE    = '_midr_location_delivery_state';
	const META_STATE_NAME = '_midr_location_delivery_state_name';
	const META_AREA_ID  = '_midr_location_delivery_area_id';
	const META_AREA     = '_midr_location_delivery_area_name';
	const META_FEE      = '_midr_location_delivery_fee';

	/** @var array<string, array{country:string,state:string}> */
	private $field_regions = array();

	/** Register frontend and order hooks. */
	public function hooks() {
		add_action( 'woocommerce_init', array( $this, 'register_block_fields' ) );
		add_action( 'woocommerce_set_additional_field_value', array( $this, 'capture_additional_field' ), 10, 4 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'capture_store_api_request' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_store_api_order' ), 20, 2 );

		add_action( 'woocommerce_after_order_notes', array( $this, 'render_classic_field' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'capture_classic_request' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_classic_checkout' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_classic_order' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( $this, 'add_shipping_item_meta' ), 20, 4 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_script' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_pending_rate_script' ) );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'add_area_to_shipping_packages' ) );

		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'render_admin_order_data' ) );
	}

	/** Include the selected area in WooCommerce's shipping-rate cache fingerprint. */
	public function add_area_to_shipping_packages( $packages ) {
		$area_id = function_exists( 'WC' ) && WC()->session ? sanitize_key( WC()->session->get( self::SESSION_KEY, '' ) ) : '';
		foreach ( $packages as $index => $package ) {
			$packages[ $index ]['midr_location_delivery_area_id'] = $area_id;
		}
		return $packages;
	}

	/** Register one conditional native select per configured region for Checkout Blocks. */
	public function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => 'midr-location-based-delivery',
					'callback'  => array( $this, 'update_block_cart' ),
				)
			);
		}

		foreach ( MIDR_Location_Delivery_Rates::grouped() as $region_key => $records ) {
			list( $country, $state ) = explode( '|', $region_key, 2 );
			$field_id = MIDR_Location_Delivery_Rates::checkout_field_id( $country, $state );
			$this->field_regions[ $field_id ] = array( 'country' => $country, 'state' => $state );

			$options = array();
			foreach ( $records as $record ) {
				$options[] = array(
					'value' => $record['id'],
					'label' => sprintf( '%1$s — %2$s', $record['area'], $this->plain_price( $record['fee'] ) ),
				);
			}

			$matching_context = $this->block_matching_context( $country, $state );
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => $field_id,
					'label'                      => __( 'Delivery Area', 'midr-location-based-delivery' ),
					'location'                   => 'order',
					'type'                       => 'select',
					'options'                    => $options,
					'placeholder'                => __( 'Select your delivery area', 'midr-location-based-delivery' ),
					'required'                   => $matching_context,
					'hidden'                     => array( 'not' => $matching_context ),
					'show_in_order_confirmation' => false,
					'sanitize_callback'          => 'sanitize_key',
					'validate_callback'          => array( $this, 'validate_block_value' ),
				)
			);
		}
	}

	/**
	 * Validate a Checkout Block area change and recalculate through the Store API.
	 *
	 * The browser supplies only a stable identifier. The authoritative fee always
	 * comes from the server-side rate catalogue for the customer's destination.
	 *
	 * @param array<string, mixed> $data Extension request data.
	 * @throws WC_REST_Exception When the supplied area is invalid for the destination.
	 */
	public function update_block_cart( $data ) {
		$area_id = isset( $data['area_id'] ) ? sanitize_key( $data['area_id'] ) : '';
		$address = $this->customer_shipping_address();
		$field   = MIDR_Location_Delivery_Rates::checkout_field_id( $address['country'], $address['state'] );

		if ( '' === $area_id ) {
			$this->set_session_area( '' );
			$this->set_customer_field( $field, '' );
			return;
		}

		$record = MIDR_Location_Delivery_Rates::get_enabled( $area_id, $address['country'], $address['state'] );
		if ( ! $record ) {
			$this->set_session_area( '' );
			$this->set_customer_field( $field, '' );
			throw new WC_REST_Exception( 'midr_invalid_delivery_area', __( 'Please select a valid delivery area.', 'midr-location-based-delivery' ), 400 );
		}

		$this->set_session_area( $record['id'] );
		$this->set_customer_field( $field, $record['id'] );
	}

	/** Validate that a selected record is enabled and belongs to that field's region. */
	public function validate_block_value( $value, $field ) {
		if ( '' === $value || null === $value ) {
			return true;
		}
		$field_id = isset( $field['id'] ) ? $field['id'] : '';
		$region   = isset( $this->field_regions[ $field_id ] ) ? $this->field_regions[ $field_id ] : null;
		if ( ! $region || ! MIDR_Location_Delivery_Rates::get_enabled( $value, $region['country'], $region['state'] ) ) {
			return new WP_Error( 'midr_invalid_delivery_area', __( 'Please select a valid delivery area.', 'midr-location-based-delivery' ) );
		}
		return true;
	}

	/** Mirror native additional-field changes to a short session key used by rate calculation. */
	public function capture_additional_field( $key, $value, $group, $object ) {
		if ( 0 !== strpos( $key, 'midr-location-based-delivery/area-' ) || 'other' !== $group ) {
			return;
		}
		$this->set_session_area( $value );
	}

	/** Harden direct Store API POSTs by capturing order fields before totals are calculated. */
	public function capture_store_api_request( $customer, $request ) {
		$address = $this->request_shipping_address( $request );
		$field   = MIDR_Location_Delivery_Rates::checkout_field_id( $address['country'], $address['state'] );
		$fields  = (array) $request->get_param( 'additional_fields' );
		$value   = isset( $fields[ $field ] ) ? sanitize_key( $fields[ $field ] ) : '';

		if ( MIDR_Location_Delivery_Rates::get_enabled( $value, $address['country'], $address['state'] ) ) {
			$this->set_session_area( $value );
			$customer->update_meta_data( '_wc_other/' . $field, $value );
		} else {
			$this->set_session_area( '' );
		}
	}

	/** Save authoritative Store API selection after WooCommerce builds the order. */
	public function save_store_api_order( $order, $request ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$address = $this->request_shipping_address( $request );
		$field   = MIDR_Location_Delivery_Rates::checkout_field_id( $address['country'], $address['state'] );
		$fields  = (array) $request->get_param( 'additional_fields' );
		$area_id = isset( $fields[ $field ] ) ? sanitize_key( $fields[ $field ] ) : self::selected_area_id( $address['country'], $address['state'] );
		$record  = MIDR_Location_Delivery_Rates::get_enabled( $area_id, $address['country'], $address['state'] );
		$this->set_session_area( $record ? $record['id'] : '' );

		if ( ! $this->order_uses_method( $order ) ) {
			$this->clear_order_meta( $order );
			return;
		}

		$country = $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country();
		$state   = $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state();
		$record  = MIDR_Location_Delivery_Rates::get_enabled( $area_id, $country, $state );

		if ( $record ) {
			$this->save_order_meta( $order, $record );
		}
	}

	/** Render the classic fallback using the current WooCommerce shipping state. */
	public function render_classic_field( $checkout ) {
		$country = WC()->customer ? WC()->customer->get_shipping_country() : '';
		$state   = WC()->customer ? WC()->customer->get_shipping_state() : '';
		$options = array( '' => __( 'Select your delivery area', 'midr-location-based-delivery' ) );
		$key     = MIDR_Location_Delivery_Rates::region_key( $country, $state );
		$groups  = MIDR_Location_Delivery_Rates::grouped();

		foreach ( isset( $groups[ $key ] ) ? $groups[ $key ] : array() as $record ) {
			$options[ $record['id'] ] = sprintf( '%1$s — %2$s', $record['area'], $this->plain_price( $record['fee'] ) );
		}

		woocommerce_form_field(
			self::CLASSIC_FIELD,
			array(
				'type'     => 'select',
				'class'    => array( 'form-row-wide', 'midr-location-delivery-field' ),
				'label'    => __( 'Delivery Area', 'midr-location-based-delivery' ),
				'required' => $this->method_selected(),
				'options'  => $options,
			),
			self::selected_area_id( $country, $state )
		);
	}

	/** Persist the classic field during WooCommerce's update-order-review request. */
	public function capture_classic_request( $post_data ) {
		$data = array();
		parse_str( $post_data, $data );
		$use_shipping = ! empty( $data['ship_to_different_address'] );
		$country = $use_shipping && ! empty( $data['shipping_country'] ) ? $data['shipping_country'] : ( $data['billing_country'] ?? '' );
		$state   = $use_shipping && ! empty( $data['shipping_state'] ) ? $data['shipping_state'] : ( $data['billing_state'] ?? '' );
		$area_id = isset( $data[ self::CLASSIC_FIELD ] ) ? sanitize_key( $data[ self::CLASSIC_FIELD ] ) : '';

		$this->set_session_area( MIDR_Location_Delivery_Rates::get_enabled( $area_id, $country, $state ) ? $area_id : '' );
	}

	/** Block classic checkout when this method lacks a valid authoritative record. */
	public function validate_classic_checkout() {
		if ( ! $this->method_selected() ) {
			return;
		}
		$use_shipping = ! empty( $_POST['ship_to_different_address'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		$country = $use_shipping && ! empty( $_POST['shipping_country'] ) ? wc_clean( wp_unslash( $_POST['shipping_country'] ) ) : wc_clean( wp_unslash( $_POST['billing_country'] ?? '' ) );
		$state   = $use_shipping && ! empty( $_POST['shipping_state'] ) ? wc_clean( wp_unslash( $_POST['shipping_state'] ) ) : wc_clean( wp_unslash( $_POST['billing_state'] ?? '' ) );
		$area_id = isset( $_POST[ self::CLASSIC_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::CLASSIC_FIELD ] ) ) : '';

		if ( ! MIDR_Location_Delivery_Rates::get_enabled( $area_id, $country, $state ) ) {
			wc_add_notice( __( 'Please select a valid delivery area.', 'midr-location-based-delivery' ), 'error' );
		}
	}

	/** Save authoritative metadata for a classic order. */
	public function save_classic_order( $order, $data ) {
		if ( ! $this->method_selected() ) {
			$this->clear_order_meta( $order );
			return;
		}
		$country = ! empty( $data['shipping_country'] ) ? $data['shipping_country'] : ( $data['billing_country'] ?? '' );
		$state   = ! empty( $data['shipping_state'] ) ? $data['shipping_state'] : ( $data['billing_state'] ?? '' );
		$record  = MIDR_Location_Delivery_Rates::get_enabled( self::selected_area_id( $country, $state ), $country, $state );
		if ( $record ) {
			$this->save_order_meta( $order, $record );
		}
	}

	/** Ensure shipping-line metadata is native and visible to email/order consumers. */
	public function add_shipping_item_meta( $item, $package_key, $package, $order ) {
		if ( ! $item instanceof WC_Order_Item_Shipping || WC_Shipping_MIDR_Location_Delivery::METHOD_ID !== $item->get_method_id() ) {
			return;
		}
		$country = $package['destination']['country'] ?? '';
		$state   = $package['destination']['state'] ?? '';
		$record  = MIDR_Location_Delivery_Rates::get_enabled( self::selected_area_id( $country, $state ), $country, $state );
		if ( $record ) {
			$item->add_meta_data( __( 'State / Region', 'midr-location-based-delivery' ), MIDR_Location_Delivery_Rates::state_name( $country, $state ), true );
			$item->add_meta_data( __( 'Delivery Area', 'midr-location-based-delivery' ), $record['area'], true );
		}
	}

	/** Load the appropriate checkout helper only on checkout, never site-wide. */
	public function enqueue_checkout_script() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			wp_enqueue_script(
				'midr-location-delivery-block-checkout',
				MIDR_LOCATION_DELIVERY_URL . 'assets/js/block-checkout.js',
				array( 'wc-blocks-checkout' ),
				MIDR_LOCATION_DELIVERY_VERSION,
				true
			);
			return;
		}

		$regions = array();
		foreach ( MIDR_Location_Delivery_Rates::grouped() as $key => $records ) {
			$regions[ $key ] = array();
			foreach ( $records as $record ) {
				$regions[ $key ][] = array( 'id' => $record['id'], 'label' => sprintf( '%1$s — %2$s', $record['area'], $this->plain_price( $record['fee'] ) ) );
			}
		}

		wp_enqueue_script( 'midr-location-delivery-checkout', MIDR_LOCATION_DELIVERY_URL . 'assets/js/classic-checkout.js', array( 'jquery', 'wc-checkout' ), MIDR_LOCATION_DELIVERY_VERSION, true );
		wp_localize_script(
			'midr-location-delivery-checkout',
			'midrLocationDelivery',
			array(
				'methodId'   => WC_Shipping_MIDR_Location_Delivery::METHOD_ID,
				'regions'    => $regions,
				'placeholder'=> __( 'Select your delivery area', 'midr-location-based-delivery' ),
			)
		);
	}

	/** Replace WooCommerce Blocks' temporary zero-rate "Free" label with its true state. */
	public function enqueue_pending_rate_script() {
		$is_cart     = function_exists( 'is_cart' ) && is_cart();
		$is_checkout = function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-received' );

		if ( ! $is_cart && ! $is_checkout ) {
			return;
		}

		wp_enqueue_script(
			'midr-location-delivery-pending-rate',
			MIDR_LOCATION_DELIVERY_URL . 'assets/js/pending-rate.js',
			array( 'wp-data' ),
			MIDR_LOCATION_DELIVERY_VERSION,
			true
		);
		wp_localize_script(
			'midr-location-delivery-pending-rate',
			'midrLocationDeliveryPendingRate',
			array(
				'methodId' => WC_Shipping_MIDR_Location_Delivery::METHOD_ID,
				'label'    => __( 'Calculated at checkout', 'midr-location-based-delivery' ),
			)
		);
	}

	/** Display delivery method and authoritative metadata clearly in admin. */
	public function render_admin_order_data( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$methods = array();
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$methods[] = $item->get_method_title();
		}
		if ( $methods ) {
			echo '<p><strong>' . esc_html__( 'Delivery Method:', 'midr-location-based-delivery' ) . '</strong> ' . esc_html( implode( ', ', $methods ) ) . '</p>';
		}

		$area = $order->get_meta( self::META_AREA, true );
		if ( $area ) {
			echo '<p><strong>' . esc_html__( 'State / Region:', 'midr-location-based-delivery' ) . '</strong> ' . esc_html( $order->get_meta( self::META_STATE_NAME, true ) ) . '<br>';
			echo '<strong>' . esc_html__( 'Delivery Area:', 'midr-location-based-delivery' ) . '</strong> ' . esc_html( $area ) . '<br>';
			echo '<strong>' . esc_html__( 'Delivery Fee:', 'midr-location-based-delivery' ) . '</strong> ' . wp_kses_post( wc_price( (float) $order->get_meta( self::META_FEE, true ), array( 'currency' => $order->get_currency() ) ) ) . '</p>';
		}
	}

	/** Get the selected ID only if it remains valid for the supplied destination. */
	public static function selected_area_id( $country, $state ) {
		$value = '';
		if ( function_exists( 'WC' ) && WC()->session ) {
			$value = sanitize_key( WC()->session->get( self::SESSION_KEY, '' ) );
		}
		if ( ! $value && function_exists( 'WC' ) && WC()->customer ) {
			$field = MIDR_Location_Delivery_Rates::checkout_field_id( $country, $state );
			$value = sanitize_key( WC()->customer->get_meta( '_wc_other/' . $field, true ) );
		}
		return MIDR_Location_Delivery_Rates::get_enabled( $value, $country, $state ) ? $value : '';
	}

	/** JSON-schema condition for this method plus a particular shipping region. */
	private function block_matching_context( $country, $state ) {
		return array(
			'allOf' => array(
				array( 'properties' => array( 'cart' => array( 'properties' => array( 'shipping_rates' => array( 'contains' => array( 'type' => 'string', 'pattern' => '^' . WC_Shipping_MIDR_Location_Delivery::METHOD_ID . ':' ) ) ) ) ) ),
				array( 'properties' => array( 'customer' => array( 'properties' => array( 'shipping_address' => array( 'properties' => array( 'country' => array( 'const' => $country ), 'state' => array( 'const' => $state ) ), 'required' => array( 'country', 'state' ) ) ) ) ) ),
			),
		);
	}

	/** Read request shipping, falling back to billing like WooCommerce itself. */
	private function request_shipping_address( $request ) {
		$shipping = (array) $request->get_param( 'shipping_address' );
		$billing  = (array) $request->get_param( 'billing_address' );
		return array(
			'country' => strtoupper( wc_clean( $shipping['country'] ?? $billing['country'] ?? '' ) ),
			'state'   => strtoupper( wc_clean( $shipping['state'] ?? $billing['state'] ?? '' ) ),
		);
	}

	/** Read the current session customer's shipping destination with billing fallback. */
	private function customer_shipping_address() {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return array( 'country' => '', 'state' => '' );
		}

		$country = WC()->customer->get_shipping_country() ? WC()->customer->get_shipping_country() : WC()->customer->get_billing_country();
		$state   = WC()->customer->get_shipping_state() ? WC()->customer->get_shipping_state() : WC()->customer->get_billing_state();

		return array(
			'country' => strtoupper( wc_clean( $country ) ),
			'state'   => strtoupper( wc_clean( $state ) ),
		);
	}

	/** Keep the native additional field in the WooCommerce customer session. */
	private function set_customer_field( $field, $value ) {
		if ( ! function_exists( 'WC' ) || ! WC()->customer || ! $field ) {
			return;
		}
		$key = '_wc_other/' . $field;
		if ( '' === $value ) {
			WC()->customer->delete_meta_data( $key );
		} else {
			WC()->customer->update_meta_data( $key, sanitize_key( $value ) );
		}
		WC()->customer->save();
	}

	/** Determine whether our shipping method is currently chosen. */
	private function method_selected() {
		$methods = function_exists( 'WC' ) && WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();
		if ( isset( $_POST['shipping_method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Validated by WooCommerce checkout nonce.
			$methods = array_map( 'wc_clean', (array) wp_unslash( $_POST['shipping_method'] ) );
		}
		foreach ( $methods as $method ) {
			if ( 0 === strpos( $method, WC_Shipping_MIDR_Location_Delivery::METHOD_ID . ':' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether a built order uses our method. */
	private function order_uses_method( $order ) {
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( WC_Shipping_MIDR_Location_Delivery::METHOD_ID === $item->get_method_id() ) {
				return true;
			}
		}
		return false;
	}

	/** Persist interoperable, HPOS-safe order metadata. */
	private function save_order_meta( $order, $record ) {
		$order->update_meta_data( self::META_METHOD, WC_Shipping_MIDR_Location_Delivery::METHOD_ID );
		$order->update_meta_data( self::META_COUNTRY, $record['country'] );
		$order->update_meta_data( self::META_STATE, $record['state'] );
		$order->update_meta_data( self::META_STATE_NAME, MIDR_Location_Delivery_Rates::state_name( $record['country'], $record['state'] ) );
		$order->update_meta_data( self::META_AREA_ID, $record['id'] );
		$order->update_meta_data( self::META_AREA, $record['area'] );
		$order->update_meta_data( self::META_FEE, $record['fee'] );
	}

	/** Remove stale delivery metadata from pickup or other shipping methods. */
	private function clear_order_meta( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		foreach ( array( self::META_METHOD, self::META_COUNTRY, self::META_STATE, self::META_STATE_NAME, self::META_AREA_ID, self::META_AREA, self::META_FEE ) as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	/** Store only a sanitized ID; the shipping method always performs a fresh lookup. */
	private function set_session_area( $value ) {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, sanitize_key( $value ) );
		}
	}

	/** Produce a plain-text store-currency price for select labels. */
	private function plain_price( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}
}
