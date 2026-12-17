# MIDR Location-Based Delivery for WooCommerce

Version 1.0.7 — by MIDR Technologies Limited.

This standalone plugin adds a configurable WooCommerce shipping method whose rate is selected by country, state/region, and delivery area. It contains no client-specific business logic and makes no external API calls.

## Install and configure

1. Install and activate WooCommerce, then install and activate this plugin ZIP.
2. Open **WooCommerce → MIDR Delivery Rates** and add rates manually or import a CSV.
3. Open **WooCommerce → Settings → Shipping → Shipping zones**, edit each applicable zone, and add **MIDR Location-Based Delivery**. Set its customer-facing title, normally `Home Delivery`.
4. Keep WooCommerce's native Local Pickup configured independently. This plugin does not replace or alter it.
5. Test checkout with one delivery order and one pickup order before production use.

A fresh install intentionally contains zero rates. Hazel's optional test configuration is in `data/hazels-31-rates.csv`; importing it is an explicit administrator action. The first row must be exactly:

```csv
country,state,area,fee,enabled
```

Import accepts at most 1,000 rows and 1 MB. It validates every row before replacing any stored configuration, merges exact country/state/area matches, and rejects duplicate or malformed data. Export uses the same format.

For development checks, run `npm install` and then `npm test && npm run check:js`. Development dependencies, tests, and package metadata are excluded from the installable ZIP.

## Storage and calculation

Configuration is stored in one non-autoloaded, schema-versioned WordPress option named `midr_location_delivery_rates`. Each validated record contains a stable ID, ISO country code, WooCommerce state/region code, area label, non-negative fee, enabled flag, and sort order. Client configuration is data, not PHP code.

The browser submits only a stable area ID. The shipping method looks up that ID again on the server and verifies that it is enabled and belongs to the current country/state. The resulting amount is a native, non-taxable WooCommerce shipping rate, so it participates in cart totals and order totals without a second fee line.

Configuration is cached for the request and checkout/admin assets load only on their relevant screens.
The selected area is included in WooCommerce's shipping-package cache fingerprint so area changes always produce a fresh authoritative rate.

## Checkout compatibility

- **Checkout Block:** registers conditional native select fields with WooCommerce's Additional Checkout Fields API. A field is shown and required only when this shipping method and its configured region are selected. Area changes call WooCommerce's Cart Extensions endpoint, which validates the ID, updates the WooCommerce session, and recalculates native shipping totals.
- **Classic checkout:** renders one native select and triggers WooCommerce's `update_checkout` event when it changes. Server validation rejects empty, disabled, unknown, or wrong-region IDs.
- **Local Pickup:** selecting WooCommerce Local Pickup hides/removes the plugin requirement and never adds this method's delivery rate.

The shipping rate label becomes `Home Delivery — Area`. Quantity or cart changes retain the authoritative location rate; switching area or delivery method recalculates through WooCommerce.

Before an area is selected, Cart and Checkout Blocks identify the temporary delivery rate as **Calculated at checkout**, not as a genuine free-delivery offer. If the optional MIDR WooCommerce WhatsApp Orders button is used in that state, the customer is sent to checkout with an instruction to choose an area; no zero-fee delivery order is created. Genuine zero-cost methods such as Local Pickup remain available and continue to display as free.

## Order interoperability

The shipping item stores visible `State / Region` and `Delivery Area` metadata, so normal WooCommerce emails and order views can consume them. HPOS-safe order metadata is also saved:

- `_midr_location_delivery_method`
- `_midr_location_delivery_country`
- `_midr_location_delivery_state`
- `_midr_location_delivery_state_name`
- `_midr_location_delivery_area_id`
- `_midr_location_delivery_area_name`
- `_midr_location_delivery_fee`

Other MIDR plugins can read these through `WC_Order::get_meta()`. When MIDR WooCommerce WhatsApp Orders is active, this plugin optionally prepares WooCommerce's native shipping packages before that plugin copies the cart into an order, then adds the same authoritative delivery metadata to the resulting shipping line. No companion-plugin files are modified, and the integration remains dormant when that plugin is absent.

## Permissions and security

All rate writes, CSV imports, and exports require the dedicated `midr_manage_location_delivery_rates` capability plus an action-specific nonce. Activation grants it to Administrator, WooCommerce Shop Manager, and MIDR Shop Manager when those roles exist. It is explicitly removed from MIDR Product Manager. Inputs are normalized and validated; output is escaped; no custom SQL is used.

## Deactivation, uninstall, and rollback

Deactivation preserves rates. Uninstall removes the plugin's custom role capability and version marker but deliberately retains the business configuration option. To erase rates permanently, export a backup first and delete `midr_location_delivery_rates` manually with an appropriate WordPress administration tool. Roll back by deactivating this plugin and reselecting the site's previous WooCommerce shipping method.

## Known v1 limits

- One selectable area level below state/region. The record model can be migrated later for sub-areas.
- Rates are per configured location, not distance, weight, cart total, or product class.
- State/region choices come from WooCommerce's country/state catalogue.
- The Hazel seed preserves the client-supplied spelling `Karimo`; the client should confirm it.
