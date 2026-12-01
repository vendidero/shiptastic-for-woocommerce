=== Shiptastic integration for USPS ===
Contributors: vendidero, vdwoocommercesupport
Tags: shipping, USPS, shiptastic, woocommerce, labels
Requires at least: 5.4
Tested up to: 7.0
Stable tag: 1.0.0
Requires PHP: 7.4
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Connect Shiptastic to the USPS® API and create USPS labels to shipments and returns.

== Description ==

This plugin registers USPS® (United States Postal Service) as a shipping service provider for [Shiptastic](http://wordpress.org/plugins/shiptastic-for-woocommerce). Navigate to
WooCommerce > Settings > Shiptastic > Shipping Service Providers > USPS and connect your store to the USPS API. After that, you may conveniently create
domestic and international USPS labels and return labels to your shipments right from within your admin panel.

The integration is available for stores based in the United States. To create labels you will need a USPS business account (Customer Registration ID, Mailer ID and an Enterprise Payment System (EPS) or permit account) as well as API credentials from the [USPS Developer Portal](https://developer.usps.com/).

== External services ==

This plugin connects to the USPS® APIs (United States Postal Service) to create, retrieve and cancel shipping labels. This is required to provide the plugin's core functionality.

* Authentication: Your API client ID and secret are sent to the USPS OAuth endpoint (apis.usps.com, or apis-tem.usps.com in sandbox mode) to obtain an access token. Your Customer Registration ID, Mailer ID and payment account number are sent to the USPS payments API to obtain a payment authorization.
* Labels: Whenever you create a label for a shipment or return, the sender and recipient address (name, company, street, city, postcode, country, email and phone number), package weight and dimensions, the chosen services and, for international shipments, customs data (item descriptions, quantities, values, weights, HS codes and origin countries) are transmitted to USPS. When you delete a label, its tracking number is sent to USPS to cancel it.

Data is only transmitted once you have configured your USPS credentials and actively create or cancel a label. The service is provided by the United States Postal Service: [Terms of Use](https://www.usps.com/terms-of-use.htm), [Privacy Policy](https://about.usps.com/who/legal/privacy-policy/full-privacy-policy.htm).

== Frequently Asked Questions ==

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the Shiptastic Integration for USPS plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/wordpress/plugin/shiptastic-integration-for-usps/vdp). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Installation ==

= Minimal Requirements =

* WordPress 5.4 or newer
* WooCommerce 3.9 (newest version recommended)
* Shiptastic for WooCommerce
* PHP Version 7.4 or newer

== Changelog ==
= 1.0.0 =
* Initial version release
