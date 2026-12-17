( function ( $ ) {
	'use strict';

	var config = window.midrLocationDelivery || {};
	var fieldSelector = '#midr_location_delivery_area';
	var rowSelector = '.midr-location-delivery-field';

	function selectedShippingMethod() {
		var checked = $( 'input[name^="shipping_method"]:checked' ).val();
		if ( checked ) {
			return checked;
		}
		return $( 'select[name^="shipping_method"]' ).first().val() || '';
	}

	function destinationValue( field ) {
		var useShipping = $( '#ship-to-different-address-checkbox' ).is( ':checked' );
		var shipping = $( '#shipping_' + field ).val();
		var billing = $( '#billing_' + field ).val();
		return String( useShipping && shipping ? shipping : billing || shipping || '' ).toUpperCase();
	}

	function syncField() {
		var method = selectedShippingMethod();
		var region = destinationValue( 'country' ) + '|' + destinationValue( 'state' );
		var areas = config.regions && config.regions[ region ] ? config.regions[ region ] : [];
		var isDelivery = method.indexOf( String( config.methodId || '' ) + ':' ) === 0;
		var $field = $( fieldSelector );
		var $row = $( rowSelector );

		if ( ! $field.length ) {
			return;
		}

		var prior = String( $field.val() || '' );
		var signature = region + '|' + areas.map( function ( area ) { return area.id; } ).join( ',' );
		if ( $field.attr( 'data-midr-signature' ) !== signature ) {
			$field.empty().append( $( '<option>', { value: '', text: config.placeholder || 'Select your delivery area' } ) );
			areas.forEach( function ( area ) {
				$field.append( $( '<option>', { value: area.id, text: area.label } ) );
			} );
			$field.attr( 'data-midr-signature', signature );
			$field.val( prior );
			if ( $field.val() === null ) {
				$field.val( '' );
			}
		}

		$field.prop( 'required', isDelivery );
		$row.toggle( isDelivery );
	}

	$( document.body )
		.on( 'updated_checkout', syncField )
		.on( 'change', 'input[name^="shipping_method"], select[name^="shipping_method"], #billing_country, #billing_state, #shipping_country, #shipping_state, #ship-to-different-address-checkbox', syncField )
		.on( 'change', fieldSelector, function () {
			$( document.body ).trigger( 'update_checkout' );
		} );

	$( syncField );
}( jQuery ) );
