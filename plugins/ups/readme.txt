=== Shiptastic integration for UPS – WooCommerce Shipping Labels & Returns ===
Contributors: vendidero, vdwoocommercesupport
Tags: ups, shipping label, woocommerce shipping, return label, access point
Requires at least: 6.7
Tested up to: 7.0
Stable tag: 1.2.0
Requires PHP: 7.0
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Create UPS® shipping labels, return labels and Access Point™ deliveries for your WooCommerce orders via Shiptastic and the official UPS API.

== Description ==

Shiptastic integration for UPS connects your WooCommerce store to the official UPS® REST API. Create UPS shipping labels and return labels for your orders right from your WordPress admin, let customers choose a UPS Access Point™ at checkout and keep them informed with automatic shipment tracking.

The plugin is an add-on for [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/), the free shipment management plugin for WooCommerce. Shiptastic handles shipments, packaging and returns – this add-on adds UPS as a shipping service provider.

= Features =

* **UPS shipping labels** – Create UPS labels (PDF, or ZPL for direct printing on thermal printers) for your WooCommerce shipments right from your admin panel and void them if needed.
* **UPS return labels** – Create return labels for customer returns using UPS Print Return Label, Electronic Return Label, Print and Mail, Return Service 1-Attempt/3-Attempt or Exchange Print Return Label.
* **UPS Access Point™ delivery** – Let customers search for and pick a nearby UPS Access Point™ as their delivery location directly within your checkout (parcels up to 20 kg).
* **Shipment tracking** – Tracking numbers and links are added to your shipments automatically. Shipment status, delivery date, time and location are retrieved from the UPS Tracking API.
* **Customer notifications** – Optionally let UPS notify your customers via email about their shipment.
* **International shipping & customs** – Customs data, commercial invoices, incoterms and reasons for export are transmitted to UPS for international shipments.
* **Negotiated rates** – Your UPS account's negotiated rates are used for label creation by default.
* **Label references** – Add custom references (e.g. shipment and order number) to your labels using placeholders.
* **Sandbox mode** – Test your setup with the UPS sandbox before going live.
* **Easy & secure connection** – Connect your UPS account via OAuth in a few clicks – no developer account needed. Optionally connect your own UPS developer app (Client ID and Client Secret) instead.

= Supported UPS services =

Available services depend on the country your store ships from:

* **United States**: UPS Ground, UPS Next Day Air, UPS Next Day Air Early, UPS Next Day Air Saver, UPS 2nd Day Air, UPS 2nd Day Air A.M., UPS 3 Day Select, UPS Standard, UPS Worldwide Express, UPS Worldwide Express Plus, UPS Worldwide Expedited, UPS Worldwide Saver
* **Canada**: UPS Standard, UPS Expedited, UPS Express, UPS Express Early, UPS Express Saver, UPS 3 Day Select, UPS Access Point Economy, UPS Worldwide Express, UPS Worldwide Express Plus, UPS Worldwide Expedited
* **European Union** (e.g. Germany, Austria, Netherlands, France, Poland): UPS Standard, UPS Express, UPS Expedited, UPS Express Saver / Worldwide Saver, UPS Express Plus, UPS Access Point Economy, UPS Express 12:00 (Germany), UPS Today services (Poland)
* **All countries**: UPS Worldwide Economy DDU/DDP, UPS Worldwide Express Freight, UPS Worldwide Express Freight Midday

= How it works =

1. Install and activate [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/) and this plugin.
2. Navigate to WooCommerce > Settings > Shiptastic > Shipping Service Providers > UPS and enter your UPS account number.
3. Connect your UPS account via OAuth.
4. Create UPS labels for your shipments and returns right from the order screen.

A detailed setup guide is available in our [documentation](https://vendidero.com/doc/shiptastic/integrate-with-ups).

= Using your own UPS developer app =

By default, the plugin connects to UPS via a built-in OAuth flow – no UPS developer account required. Alternatively, you may connect using your own app registered within the [UPS Developer Portal](https://developer.ups.com/):

1. Create an app in the UPS Developer Portal, link it to your UPS account and add the following APIs: Authorization (OAuth), Shipping, Tracking, Track Alert and Locator.
2. Add the following constant to your wp-config.php: `define( 'WC_STC_UPS_ENABLE_CUSTOM_API', true );`
3. Navigate to WooCommerce > Settings > Shiptastic > Shipping Service Providers > UPS. Instead of the OAuth connect button, the settings now show the Client ID and Client Secret fields. Enter the credentials of your app along with your UPS account number.

The plugin authenticates using the OAuth client credentials flow, so no redirect URL needs to be configured within your app. Instead of saving your credentials within the database, you may also define them via `WC_STC_UPS_API_CLIENT_ID` and `WC_STC_UPS_API_CLIENT_SECRET` constants in your wp-config.php.

Using your own app additionally enables real-time (push) shipment status updates via UPS Track Alert. With the built-in connection, shipment status is retrieved periodically via the UPS Tracking API instead.

= Disclaimer =

This plugin is developed by vendidero and is not affiliated with, endorsed or sponsored by United Parcel Service of America, Inc. UPS®, the UPS brandmark and UPS Access Point™ are trademarks of United Parcel Service of America, Inc.

== Installation ==

= Minimal Requirements =

* WordPress 5.4 or newer
* WooCommerce (newest version recommended)
* [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/)
* PHP Version 7.0 or newer
* A UPS account (account number)

= Automatic Installation =

1. Go to Plugins > Add New in your WordPress admin and search for "Shiptastic UPS".
2. Install and activate the plugin. Shiptastic for WooCommerce will be requested as a dependency if it is not installed yet.
3. Configure UPS under WooCommerce > Settings > Shiptastic > Shipping Service Providers > UPS.

== Frequently Asked Questions ==

= Do I need to register an app in the UPS Developer Portal? =
No. By default, you simply connect your UPS account via OAuth from within the UPS settings. If you prefer to use your own UPS developer app (Client ID and Client Secret), see "Using your own UPS developer app" within the description.

= Do I need a UPS account number? =
Yes. Labels are created and billed through your own UPS account. Your negotiated rates are applied by default.

= Can I create UPS return labels? =
Yes. Shiptastic lets you (and, if enabled, your customers) create return shipments for orders, and this plugin creates the matching UPS return labels for most UPS services. You may choose the UPS return service (e.g. Print Return Label or Electronic Return Label) within your return label settings.

= Can customers choose a UPS Access Point™ at checkout? =
Yes. Customers can search for and select a nearby UPS Access Point™ while checking out. Access Point delivery is available for parcels up to 20 kg and may be disabled for certain payment methods (e.g. cash on delivery).

= Which countries are supported? =
You can ship from any country UPS offers API access in. The list of available UPS services is adjusted automatically based on your store's base country – see the list of supported services above.

= Does the plugin calculate UPS shipping rates at checkout? =
No, this plugin focuses on label creation, returns, Access Point delivery and tracking. Shipping costs are configured using WooCommerce shipping methods or the Shiptastic shipping method.

= Can I test the integration before going live? =
Yes. Enable the sandbox mode within the UPS settings to create test labels using the UPS sandbox environment.

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the Shiptastic Integration for UPS plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/bd96dfc3-1bae-4a0a-8596-1ced3ae0ab20). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Changelog ==
= 1.2.0 =
* Improvement: Remove de_DE locale from default tracking link
* Improvement: Set the NegotiatedRatesIndicator by default
* Improvement: Remove custom incoterms select as it has been moved to core

= 1.1.0 =
* New: Support remote shipment tracking

= 1.0.1 =
* Fix: Custom notification email
* Improvement: Pass 0 in case of missing phone number for international shipments

= 1.0.0 =
* Initial version release