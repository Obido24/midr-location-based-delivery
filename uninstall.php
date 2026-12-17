<?php
/**
 * Conservative uninstall: revoke the plugin capability but retain business data.
 *
 * @package MIDR_Location_Based_Delivery
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

foreach ( array( 'administrator', 'midr_shop_manager', 'shop_manager', 'midr_product_manager' ) as $role_slug ) {
	$role = get_role( $role_slug );
	if ( $role ) {
		$role->remove_cap( 'midr_manage_location_delivery_rates' );
	}
}

delete_option( 'midr_location_delivery_version' );

// Intentionally retained: midr_location_delivery_rates (store business configuration).
