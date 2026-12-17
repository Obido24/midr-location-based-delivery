( function () {
	'use strict';

	var selector = 'select[id^="order-midr-location-based-delivery-area-"]';
	var requestNumber = 0;
	var changeTimer = null;

	function handleAreaChange( event ) {
		var field = event.target;
		if ( ! field || ! field.matches( selector ) ) {
			return;
		}
		window.clearTimeout( changeTimer );
		changeTimer = window.setTimeout( function () {
			updateCart( field );
		}, 0 );
	}

	function updateCart( field ) {
		var checkout = window.wc && window.wc.blocksCheckout;
		if ( ! checkout || typeof checkout.extensionCartUpdate !== 'function' ) {
			window.console.error( 'MIDR delivery could not access the WooCommerce Checkout Block update API.' );
			return;
		}

		var currentRequest = ++requestNumber;
		field.setAttribute( 'aria-busy', 'true' );

		checkout.extensionCartUpdate( {
			namespace: 'midr-location-based-delivery',
			data: { area_id: field.value || '' },
			overwriteDirtyCustomerData: false,
		} ).catch( function ( error ) {
			// WooCommerce also renders the Store API error in its checkout notice area.
			window.console.error( 'MIDR delivery could not recalculate the cart.', error );
		} ).finally( function () {
			if ( currentRequest === requestNumber && document.contains( field ) ) {
				field.removeAttribute( 'aria-busy' );
			}
		} );
	}

	document.addEventListener( 'input', handleAreaChange, true );
	document.addEventListener( 'change', handleAreaChange, true );
}() );
