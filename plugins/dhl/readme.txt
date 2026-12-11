=== Shiptastic Integration for DHL ===
Contributors: vendidero, vdwoocommercesupport
Tags: shipping, DHL, shiptastic, woocommerce
Requires at least: 6.7
Tested up to: 7.2
Stable tag: 4.2.4
Requires PHP: 7.0
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Connect Shiptastic to the DHL API and create DHL labels to shipments and returns.

== Description ==

This plugin registers DHL as a shipping service provider for [Shiptastic](http://wordpress.org/plugins/shiptastic-for-woocommerce). Navigate to
WooCommerce > Settings > Shiptastic > Shipping Service Providers > DHL and connect your store to the DHL API. After that, you may conveniently create
DHL labels to your shipments right from within your admin panel and allow your customers to choose pickup locations from within your checkout.

Please note: This plugin does currently only work for shop owners in Germany (DHL Paket). We are working on a version which supports DHL Express too.

== Frequently Asked Questions ==

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the Shiptastic Integration for DHL plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/aedfb753-e047-4c76-a510-f93456dedb2c). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Installation ==

= Minimal Requirements =

* WordPress 4.9 or newer
* WooCommerce 3.9 (newest version recommended)
* Shiptastic for WooCommerce
* PHP Version 7.0 or newer

== External services ==

This plugin connects to an API to create labels and/or provide your customer with pickup locations to choose from.
This service is provided by DHL: [terms of use](https://developer.dhl.com/terms-use?language_content_entity=en), [privacy policy](https://developer.dhl.com/privacy-notice?language_content_entity=en).

== Changelog ==
= 4.2.4 =
* Improvement: Remove GoGreen (discontinued by DHL), GoGreen enabled for domestic shipments is migrated to GoGreen Plus
* New: Optional GoGreen Plus participation numbers (GoGreen Plus as standard commission) for DHL Paket, Kleinpaket and inlay returns
* Fix: Deutsche Post Packstation labels list the Postnummer only once, below the name

= 4.2.3 =
* Fix: Support custom neighbor/location for Kleinpaket but disable preferred day

= 4.2.2 =
* New: Paperless customs support for CH/US
* Improvement: Max length for customs description
* Improvement: Add FR + IT to CDP countries
* Improvement: Do not support custom neighbor for Kleinpaket

= 4.2.1 =
* Improvement: Increase CN23 item count as per API docs
* Improvement: Internetmarke error reporting
* Improvement: Prevent certain notices (e.g. regarding shipper street length) to show
* Improvement: Replace/Hide shipping address in case CDP was booked

= 4.2.0 =
* Improvement: Disable legacy SOAP API in favour of REST as it will be shut down by DHL on 2026-05-01
* Improvement: Remove legacy Warenpost national in favour of Kleinpaket

= 4.1.9 =
* Improvement: Register inlay_return as additional file type
* Improvement: Connection check in case only Kleinpaket is used

= 4.1.8 =
* Improvement: Prevent side-effects in parcel services logic
* Improvement: Import DHL settings during first install
* Improvement: Transmit phone number by default for international labels

= 4.1.7 =
* Improvement: Register additional CDP countries

= 4.1.6 =
* New: Woo 10.3 asset handle compatibility

= 4.1.5 =
* Improvement: Add FR to CDP supporting countries
* Fix: Prevent marking shipments as in-transit due to PARCV event

= 4.1.4 =
* Improvement: DHL Paket International PDDP service for US

= 4.1.3 =
* Fix: Pass missing duties/incoterms to label
* Fix: Set language header for Paket API

= 4.1.2 =
* Fix: Block-based state management
* Fix: Standalone translation loading

= 4.1.1 =
* Fix: TipTip script dependencies for Woo >= 10.0.3

= 4.1.0 =
* New: Support remote shipment tracking

= 4.0.1 =
* New: Introduce GoGreen Plus
* New: Allow bulky goods service for DHL Europaket

= 4.0.0 =
* Initial version release