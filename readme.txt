=== MIDR Location-Based Delivery for WooCommerce ===
Contributors: midrtechnologies
Tags: woocommerce, shipping, delivery, location, local pickup
Requires at least: 6.7
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 1.0.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Configurable country, state/region, and delivery-area shipping rates for WooCommerce.

== Description ==

MIDR Location-Based Delivery registers a native WooCommerce shipping method with server-authoritative, administrator-managed area rates. It supports the Checkout Block, a classic checkout fallback, HPOS, CSV import/export, and coexistence with WooCommerce Local Pickup.

Fresh installations start with no client rates. See README.md for configuration, storage, metadata, security, and rollback details.

== Installation ==

1. Install and activate WooCommerce.
2. Upload and activate this plugin.
3. Configure rates at WooCommerce > MIDR Delivery Rates.
4. Add MIDR Location-Based Delivery to the appropriate WooCommerce shipping zone.
5. Test Home Delivery and Local Pickup before production use.

== Changelog ==

= 1.0.7 =
* Stop optional WhatsApp ordering before a delivery area is selected and direct the customer to checkout.
* Mark the temporary pre-selection delivery rate as calculated at checkout instead of presenting it as genuinely free.
* Preserve valid zero-cost methods such as WooCommerce Local Pickup.

= 1.0.6 =
* Recalculate Checkout Block shipping totals immediately after a validated delivery-area change.
* Persist the validated area in the WooCommerce customer session while rejecting unknown or wrong-region identifiers.
* Include the area selection in WooCommerce's shipping-rate cache fingerprint.
* Prepare native shipping packages and metadata for optional MIDR WooCommerce WhatsApp Orders interoperability.

= 1.0.0 =
* Initial reusable release with native shipping rates, Block/classic checkout support, order metadata, admin CRUD, and CSV import/export.
