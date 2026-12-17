( function () {
	'use strict';

	function fillStates( countrySelect ) {
		var row = countrySelect.closest( 'tr, form' );
		var stateSelect = row ? row.querySelector( '.midr-state-select' ) : null;
		if ( ! stateSelect ) {
			return;
		}

		var selected = stateSelect.dataset.selected || stateSelect.value;
		var states = midrLocationDeliveryAdmin.states[ countrySelect.value ] || {};
		stateSelect.textContent = '';
		var placeholder = document.createElement( 'option' );
		placeholder.value = '';
		placeholder.textContent = Object.keys( states ).length ? midrLocationDeliveryAdmin.selectStateLabel : midrLocationDeliveryAdmin.noStatesLabel;
		stateSelect.appendChild( placeholder );

		Object.keys( states ).forEach( function ( code ) {
			var option = document.createElement( 'option' );
			option.value = code;
			option.textContent = states[ code ];
			option.selected = code === selected;
			stateSelect.appendChild( option );
		} );
		stateSelect.dataset.selected = '';
	}

	document.querySelectorAll( '.midr-country-select' ).forEach( function ( countrySelect ) {
		fillStates( countrySelect );
		countrySelect.addEventListener( 'change', function () {
			fillStates( countrySelect );
		} );
	} );
}() );
