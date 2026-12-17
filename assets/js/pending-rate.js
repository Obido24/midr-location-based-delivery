( function () {
	'use strict';

	var config = window.midrLocationDeliveryPendingRate || {};
	var scheduled = false;
	var unsubscribe = null;
	var observer = null;

	function getShippingRates() {
		if ( ! window.wp || ! window.wp.data || typeof window.wp.data.select !== 'function' ) {
			return [];
		}

		var store = window.wp.data.select( 'wc/store/cart' );
		if ( ! store ) {
			return [];
		}

		if ( typeof store.getShippingRates === 'function' ) {
			return store.getShippingRates() || [];
		}

		if ( typeof store.getCartData === 'function' ) {
			var cart = store.getCartData() || {};
			return cart.shippingRates || cart.shipping_rates || [];
		}

		return [];
	}

	function hasPendingMeta( rate ) {
		return Array.isArray( rate.meta_data ) && rate.meta_data.some( function ( meta ) {
			return meta && 'midr_pending_area' === meta.key && 'yes' === String( meta.value );
		} );
	}

	function pendingRate() {
		var packages = getShippingRates();
		for ( var packageIndex = 0; packageIndex < packages.length; packageIndex += 1 ) {
			var rates = packages[ packageIndex ].shipping_rates || packages[ packageIndex ].shippingRates || [];
			for ( var rateIndex = 0; rateIndex < rates.length; rateIndex += 1 ) {
				var rate = rates[ rateIndex ];
				if ( rate.selected && rate.method_id === config.methodId && hasPendingMeta( rate ) ) {
					return rate;
				}
			}
		}
		return null;
	}

	function restoreValuesExcept( targets ) {
		document.querySelectorAll( '[data-midr-original-value]' ).forEach( function ( element ) {
			if ( targets.has( element ) ) {
				return;
			}
			element.textContent = element.getAttribute( 'data-midr-original-value' );
			element.removeAttribute( 'data-midr-original-value' );
		} );
	}

	function replaceValue( element ) {
		if ( ! element || element.textContent === config.label ) {
			return;
		}
		if ( ! element.hasAttribute( 'data-midr-original-value' ) ) {
			element.setAttribute( 'data-midr-original-value', element.textContent.trim() );
		}
		element.textContent = config.label;
	}

	function applyPendingLabel() {
		scheduled = false;
		var rate = pendingRate();
		var targets = new Set();
		if ( ! rate ) {
			restoreValuesExcept( targets );
			return;
		}

		document.querySelectorAll( '.wc-block-components-totals-shipping .wc-block-components-totals-item__value' ).forEach( function ( element ) {
			targets.add( element );
		} );

		document.querySelectorAll( '.wc-block-components-radio-control__option input' ).forEach( function ( input ) {
			if ( input.value !== rate.rate_id ) {
				return;
			}
			var option = input.closest( '.wc-block-components-radio-control__option' );
			if ( option ) {
				var secondaryLabel = option.querySelector( '.wc-block-components-radio-control__secondary-label' );
				if ( secondaryLabel ) {
					targets.add( secondaryLabel );
				}
			}
		} );

		restoreValuesExcept( targets );
		targets.forEach( replaceValue );
	}

	function schedule() {
		if ( scheduled ) {
			return;
		}
		scheduled = true;
		window.requestAnimationFrame( applyPendingLabel );
	}

	function start() {
		schedule();
		if ( window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function' ) {
			unsubscribe = window.wp.data.subscribe( schedule );
		}
		observer = new MutationObserver( schedule );
		observer.observe( document.body, { childList: true, subtree: true } );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start, { once: true } );
	} else {
		start();
	}

	window.addEventListener( 'pagehide', function () {
		if ( typeof unsubscribe === 'function' ) {
			unsubscribe();
		}
		if ( observer ) {
			observer.disconnect();
		}
	}, { once: true } );
}() );
