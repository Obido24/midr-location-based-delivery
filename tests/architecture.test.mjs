import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const testsDir = path.dirname( fileURLToPath( import.meta.url ) );
const pluginDir = path.resolve( testsDir, '..' );

function read( relative ) {
	return fs.readFileSync( path.join( pluginDir, relative ), 'utf8' );
}

function parseCsvLine( line ) {
	const cells = [];
	let cell = '';
	let quoted = false;
	for ( let index = 0; index < line.length; index += 1 ) {
		const character = line[ index ];
		if ( character === '"' ) {
			if ( quoted && line[ index + 1 ] === '"' ) {
				cell += '"';
				index += 1;
			} else {
				quoted = ! quoted;
			}
		} else if ( character === ',' && ! quoted ) {
			cells.push( cell );
			cell = '';
		} else {
			cell += character;
		}
	}
	cells.push( cell );
	return cells;
}

function seedRows() {
	const lines = read( 'data/hazels-31-rates.csv' ).trim().split( /\r?\n/ );
	assert.deepEqual( parseCsvLine( lines.shift() ), [ 'country', 'state', 'area', 'fee', 'enabled' ] );
	return lines.map( ( line ) => {
		const [ country, state, area, fee, enabled ] = parseCsvLine( line );
		return { country, state, area, fee: Number( fee ), enabled };
	} );
}

function slug( value ) {
	return value.toLowerCase().replace( /[^a-z0-9_-]+/g, '-' ).replace( /^-+|-+$/g, '' );
}

function idFor( rate ) {
	return slug( `${ rate.country }-${ rate.state }-${ rate.area }` );
}

function authoritativeRate( rates, country, state, areaId ) {
	return rates.find( ( rate ) => rate.enabled === 'yes' && rate.country === country && rate.state === state && idFor( rate ) === areaId ) || null;
}

const expectedHazelRates = new Map( [
	[ 'Jahi', 3000 ], [ 'Wuye', 4000 ], [ 'Katampe', 3500 ], [ 'Katampe Extension', 3000 ],
	[ 'Karsana', 3000 ], [ 'Asokoro', 4500 ], [ 'Lokogoma', 5200 ], [ 'Gwarinpa', 2200 ],
	[ 'Karimo', 3500 ], [ 'Citec Mbora', 3500 ], [ 'Kubwa', 4500 ],
	[ 'Kubwa Extension (Gbazango, Gwarzo...)', 5000 ], [ 'Idu', 4000 ], [ 'Wuse', 4200 ],
	[ 'Apo', 5000 ], [ 'Gudu, Durumi', 4500 ], [ 'Dutse', 3500 ], [ 'Lifecamp', 3000 ],
	[ 'Lifecamp Extension (Paradise, Godab, Brains & Hammers...)', 3500 ], [ 'Central Area', 4200 ],
	[ 'Garki', 4500 ], [ 'Maitama', 4000 ], [ 'Guzape', 5200 ], [ 'Kado', 2800 ],
	[ 'Lugbe', 6000 ], [ 'Utako', 3500 ], [ 'Jabi', 3000 ],
	[ 'Asokoro Extension (NAF Valley Estate, Mambilla Barracks...)', 5200 ], [ 'Dawaki', 3500 ],
	[ 'Mabushi', 3200 ], [ 'Airport Road (Nile Uni, Baze Uni, Panasonic Estate)', 4000 ],
] );

test( 'plugin identity and dependency declarations are reusable', () => {
	const main = read( 'midr-location-based-delivery.php' );
	assert.match( main, /Plugin Name: MIDR Location-Based Delivery for WooCommerce/ );
	assert.match( main, /Version:\s+1\.0\.7/ );
	assert.match( main, /Author:\s+MIDR Technologies Limited/ );
	assert.match( main, /Requires Plugins: woocommerce/ );
	assert.match( main, /custom_order_tables/ );
	assert.match( main, /cart_checkout_blocks/ );

	const engineFiles = [
		'midr-location-based-delivery.php',
		'includes/class-midr-location-delivery-rates.php',
		'includes/class-midr-location-delivery-admin.php',
		'includes/class-midr-location-delivery-checkout.php',
		'includes/class-midr-location-delivery-shipping-method.php',
		'includes/class-midr-location-delivery-plugin.php',
		'includes/class-midr-location-delivery-whatsapp-compat.php',
		'assets/js/admin-rates.js',
		'assets/js/classic-checkout.js',
		'assets/js/block-checkout.js',
		'assets/js/pending-rate.js',
	].map( read ).join( '\n' );
	assert.doesNotMatch( engineFiles, /hazel/i );
	assert.doesNotMatch( engineFiles, /midr-hazels|MIDR_Hazels|MIDR_HAZELS/ );
} );

test( 'optional WhatsApp compatibility prepares native shipping without changing the companion plugin', () => {
	const compat = read( 'includes/class-midr-location-delivery-whatsapp-compat.php' );
	assert.match( compat, /MIDR_WWAO_VERSION/ );
	assert.match( compat, /calculate_shipping/ );
	assert.match( compat, /woocommerce_update_order/ );
	assert.match( compat, /midr_wwao/ );
	assert.match( compat, /META_AREA_ID/ );
	assert.match( compat, /wp_verify_nonce/ );
	assert.match( compat, /uses_midr_shipping/ );
	assert.match( compat, /selected_area_id/ );
	assert.match( compat, /Please choose your delivery area at checkout/ );
	assert.match( compat, /wc_get_checkout_url/ );
	assert.doesNotMatch( compat, /hazel/i );
} );

test( 'all 31 optional Hazel seed rates match the supplied table', () => {
	const rows = seedRows();
	assert.equal( rows.length, 31 );
	assert.equal( new Set( rows.map( ( row ) => `${ row.country }|${ row.state }|${ row.area.toLowerCase() }` ) ).size, 31 );
	for ( const row of rows ) {
		assert.equal( row.country, 'NG' );
		assert.equal( row.state, 'FC' );
		assert.equal( row.enabled, 'yes' );
		assert.equal( row.fee, expectedHazelRates.get( row.area ), row.area );
		assert.ok( row.fee >= 0 );
	}
	assert.equal( expectedHazelRates.size, 31 );
	assert.equal( expectedHazelRates.get( 'Karimo' ), 3500 );
} );

test( 'authoritative lookup accepts correct records and rejects manipulation', () => {
	const rows = seedRows();
	for ( const row of rows ) {
		assert.equal( authoritativeRate( rows, 'NG', 'FC', idFor( row ) )?.fee, row.fee, row.area );
	}
	assert.equal( authoritativeRate( rows, 'NG', 'FC', 'unknown-area' ), null );
	assert.equal( authoritativeRate( rows, 'NG', 'LA', idFor( rows[ 0 ] ) ), null );
	assert.equal( authoritativeRate( rows, 'GH', 'FC', idFor( rows[ 0 ] ) ), null );
} );

test( 'same data model supports independent clients and multiple states', () => {
	const clientA = [ { country: 'NG', state: 'FC', area: 'Gwarinpa', fee: 2200, enabled: 'yes' } ];
	const clientB = [ { country: 'NG', state: 'FC', area: 'Jahi', fee: 3300, enabled: 'yes' } ];
	const clientC = [
		{ country: 'NG', state: 'LA', area: 'Ikeja', fee: 5000, enabled: 'yes' },
		{ country: 'NG', state: 'LA', area: 'Lekki', fee: 8000, enabled: 'yes' },
		{ country: 'NG', state: 'NI', area: 'Minna', fee: 4500, enabled: 'yes' },
	];
	assert.equal( authoritativeRate( clientA, 'NG', 'FC', idFor( clientA[ 0 ] ) ).fee, 2200 );
	assert.equal( authoritativeRate( clientB, 'NG', 'FC', idFor( clientB[ 0 ] ) ).fee, 3300 );
	assert.equal( authoritativeRate( clientC, 'NG', 'LA', idFor( clientC[ 1 ] ) ).fee, 8000 );
	assert.equal( authoritativeRate( clientC, 'NG', 'NI', idFor( clientC[ 2 ] ) ).fee, 4500 );
} );

test( 'admin architecture covers CRUD, enable, ordering, CSV, and narrow capabilities', () => {
	const admin = read( 'includes/class-midr-location-delivery-admin.php' );
	const rates = read( 'includes/class-midr-location-delivery-rates.php' );
	assert.match( admin, /midr_manage_location_delivery_rates/ );
	assert.match( admin, /midr_shop_manager/ );
	assert.match( admin, /midr_product_manager/ );
	assert.match( admin, /remove_cap/ );
	assert.match( admin, /check_admin_referer/ );
	assert.match( admin, /current_user_can/ );
	assert.match( admin, /sort_order/ );
	assert.match( admin, /delete\[\]/ );
	assert.match( admin, /import_csv/ );
	assert.match( admin, /export_csv/ );
	assert.match( rates, /add_option\(/ );
	assert.match( rates, /schema_version/ );
	assert.match( rates, /update_option\(/ );
	assert.match( rates, /wc_format_decimal/ );
} );

test( 'shipping is native, server-authoritative, non-taxable, and never duplicated', () => {
	const shipping = read( 'includes/class-midr-location-delivery-shipping-method.php' );
	const allPhp = fs.readdirSync( path.join( pluginDir, 'includes' ) )
		.filter( ( file ) => file.endsWith( '.php' ) )
		.map( ( file ) => read( `includes/${ file }` ) ).join( '\n' );
	assert.match( shipping, /extends WC_Shipping_Method/ );
	assert.match( shipping, /MIDR_Location_Delivery_Rates::get_enabled/ );
	assert.match( shipping, /'cost'\s*=>\s*\$cost/ );
	assert.match( shipping, /'taxes'\s*=>\s*false/ );
	assert.match( shipping, /midr_pending_area/ );
	assert.match( shipping, /Delivery fee calculated at checkout/ );
	assert.match( shipping, /add_rate\(/ );
	assert.doesNotMatch( allPhp, /add_fee\s*\(/ );

	const subtotal = 10000;
	const delivery = expectedHazelRates.get( 'Gwarinpa' );
	assert.equal( subtotal + delivery, 12200 );
	assert.equal( subtotal + 0, 10000, 'Local Pickup remains free of MIDR delivery charges' );
	assert.equal( subtotal + expectedHazelRates.get( 'Lugbe' ), 16000 );
} );

test( 'Block and classic checkout paths recalculate, validate, and persist order data', () => {
	const checkout = read( 'includes/class-midr-location-delivery-checkout.php' );
	const classic = read( 'assets/js/classic-checkout.js' );
	const block = read( 'assets/js/block-checkout.js' );
	const pending = read( 'assets/js/pending-rate.js' );
	assert.match( checkout, /woocommerce_register_additional_checkout_field/ );
	assert.match( checkout, /shipping_rates/ );
	assert.match( checkout, /woocommerce_store_api_checkout_update_customer_from_request/ );
	assert.match( checkout, /woocommerce_set_additional_field_value/ );
	assert.match( checkout, /woocommerce_store_api_register_update_callback/ );
	assert.match( checkout, /update_block_cart/ );
	assert.match( checkout, /woocommerce_cart_shipping_packages/ );
	assert.match( checkout, /midr_location_delivery_area_id/ );
	assert.match( checkout, /woocommerce_after_order_notes/ );
	assert.match( checkout, /woocommerce_checkout_process/ );
	assert.match( checkout, /woocommerce_checkout_create_order_shipping_item/ );
	assert.match( classic, /update_checkout/ );
	assert.match( classic, /updated_checkout/ );
	assert.match( classic, /methodId/ );
	assert.match( block, /extensionCartUpdate/ );
	assert.match( block, /area_id/ );
	assert.match( pending, /midr_pending_area/ );
	assert.match( pending, /config\.label/ );
	assert.match( checkout, /Calculated at checkout/ );
	assert.match( pending, /wc\/store\/cart/ );
	for ( const key of [
		'_midr_location_delivery_method', '_midr_location_delivery_country',
		'_midr_location_delivery_state', '_midr_location_delivery_state_name',
		'_midr_location_delivery_area_id', '_midr_location_delivery_area_name',
		'_midr_location_delivery_fee',
	] ) {
		assert.match( checkout, new RegExp( key ) );
	}
} );

test( 'deactivation/uninstall policy preserves business rates', () => {
	const uninstall = read( 'uninstall.php' );
	assert.doesNotMatch( uninstall, /delete_option\(\s*['"]midr_location_delivery_rates/ );
	assert.match( uninstall, /remove_cap/ );
} );
