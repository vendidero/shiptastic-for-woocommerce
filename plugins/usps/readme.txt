=== Shiptastic integration for USPS – WooCommerce Shipping Labels & Tracking ===
Contributors: vendidero, vdwoocommercesupport
Tags: usps, usps label, shipping label, usps tracking, return label
Requires at least: 5.4
Tested up to: 7.0
Stable tag: 1.0.0
Requires PHP: 7.4
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Create USPS® domestic, international and return labels with your own USPS business account and track your shipments via the official USPS APIs.

== Description ==

Shiptastic integration for USPS connects your WooCommerce store to the official, current USPS® APIs (USPS APIs v3). Create USPS shipping labels and return labels for your orders right from your WordPress admin using your own USPS business account and keep your customers informed with automatic shipment tracking. Postage is paid directly to USPS via your Enterprise Payment System (EPS) account – no third-party platform, no label fees.

The plugin is an add-on for [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/), the free shipment management plugin for WooCommerce. Shiptastic handles shipments, packaging and returns – this add-on adds USPS as a shipping service provider.

= Features =

* **USPS shipping labels** – Create USPS labels for your WooCommerce shipments right from your admin panel, individually or in bulk, and cancel (refund) unused labels.
* **International shipping & customs** – International labels include the customs form: item descriptions, quantities, values, weights, HS tariff numbers and countries of origin are transmitted to USPS automatically.
* **USPS return labels** – Create return labels for customer returns using USPS Ground Advantage Return, Priority Mail Return Service or First-Class Package Return Service.
* **Shipment tracking** – Tracking numbers and links are added to your shipments automatically. Shipment status, expected delivery date, delivery location and recipient are retrieved periodically from the USPS Tracking API.
* **End-of-day SCAN Forms** – Close the day's handover with one click (or automatically at your close time): all labels of the day are linked to a SCAN Form (PS Form 5630) which USPS scans once at acceptance instead of scanning each parcel. Requires Shiptastic 6.0 or newer.
* **Carrier Pickup** – Schedule a free USPS pickup at your address for the next available day, while creating labels or from the handovers page. Pickups are updated automatically as more shipments are added. Requires Shiptastic 6.0 or newer.
* **Post Office & Smart Locker delivery** – Let customers choose a nearby Post Office (Hold For Pickup) or USPS Smart Locker as their delivery location directly within your checkout.
* **Address check** – Shipping addresses are checked against the USPS address database before creating a label. Missing apartment or suite numbers and undeliverable addresses are highlighted, and the standardized USPS address (incl. ZIP+4) can be applied with one click. USPS may check US addresses of shipments sent with other carriers too. Requires Shiptastic 6.0 or newer.
* **Extra services** – Add insurance (incl. insured value), signature confirmation, adult signature or return receipt to your labels.
* **Label formats** – 4" × 6" labels as PDF or (Shiptastic 6.0 or newer) as ZPL (203 or 300 dpi) for direct printing on thermal printers.
* **Label references** – Add a custom reference (e.g. shipment and order number) to your labels using placeholders.
* **Your own USPS account** – Labels are created and paid via your own USPS business account (CRID, MID and EPS or permit account).
* **Test environment** – Test your setup with the USPS test environment (TEM) before going live.
* **Current USPS APIs** – Built on the USPS APIs v3 (OAuth 2.0), not the retired USPS Web Tools APIs.

= Supported USPS services =

* **Domestic**: USPS Ground Advantage, Priority Mail, Priority Mail Express, First-Class Package Service, Parcel Select, Media Mail, Library Mail
* **International**: Priority Mail Express International, Priority Mail International, First-Class Package International Service
* **Returns**: USPS Ground Advantage Return, Priority Mail Return Service, First-Class Package Return Service

= How it works =

1. Install and activate [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/) and this plugin.
2. Create an app within the [USPS Developer Portal](https://developers.usps.com/) to get your consumer key and secret.
3. Navigate to WooCommerce > Settings > Shiptastic > Shipping Service Providers > USPS and enter your API credentials along with your CRID, MID and EPS account number.
4. Create USPS labels for your shipments and returns right from the order screen.

A detailed setup guide is available in our [documentation](https://vendidero.com/doc/shiptastic/integrate-with-usps).

= Disclaimer =

This plugin is developed by vendidero and is not affiliated with, endorsed or sponsored by the United States Postal Service. USPS®, Priority Mail®, Priority Mail Express®, USPS Ground Advantage™, First-Class Package Service® and other USPS marks are trademarks of the United States Postal Service.

== External services ==

This plugin connects to the USPS® APIs (United States Postal Service, apis.usps.com – or apis-tem.usps.com in test mode) to create, cancel and track shipping labels. This is required to provide the plugin's core functionality. No data is transmitted before you have configured your USPS API credentials.

* **Authentication (OAuth)**: Your API consumer key and secret are sent to the USPS OAuth API to obtain an access token whenever a new token is needed.
* **Payment authorization**: Your Customer Registration ID (CRID), Mailer ID (MID) and payment account (EPS or permit number) are sent to the USPS Payments API to authorize label payments when you create a label or test the connection.
* **Labels**: When you create a label for a shipment or return, the sender and recipient address (name, company, street, city, state, ZIP code, country and phone number), the package weight and dimensions, the mail class, the selected extra services (incl. the insured value) and – for international shipments – the customs data (item descriptions, quantities, values, weights, HS tariff numbers and countries of origin) are transmitted to the USPS Domestic Labels or International Labels API. When you cancel a label, its tracking number is sent to USPS.
* **SCAN Forms and pickups**: When you close a handover (or schedule a pickup), the tracking numbers of the shipments included, your sender address (name, company, address, email) as well as the number, types and estimated weight of the parcels are transmitted to the USPS SCAN Form and Carrier Pickup APIs.
* **Address check**: When you open the label creation form for a shipment to a US address (and the address check is enabled), the shipping address (company, street, apartment/suite, city, state and ZIP code) is sent to the USPS Addresses API to check and standardize it. Results are cached for a day.
* **Pickup locations**: In case Post Office/Smart Locker delivery is enabled, the ZIP code (or city and state) entered by your customers within the checkout is sent to the USPS Locations API to find nearby Post Offices and Smart Lockers. When creating a label for such a shipment, the USPS facility ID and the customer's email address and phone number are transmitted to USPS (required for pickup notifications).
* **Tracking**: In case remote shipment status updates are enabled, the tracking numbers of your shipments are sent to the USPS Tracking API periodically to retrieve their current status.

The service is provided by the United States Postal Service: [Terms of Use](https://www.usps.com/terms-of-use.htm), [Privacy Policy](https://about.usps.com/who/legal/privacy-policy/full-privacy-policy.htm), [USPS APIs](https://developers.usps.com/).

== Installation ==

= Minimal Requirements =

* WordPress 5.4 or newer
* WooCommerce (newest version recommended)
* [Shiptastic for WooCommerce](https://wordpress.org/plugins/shiptastic-for-woocommerce/)
* PHP Version 7.4 or newer
* A store based in the United States
* A USPS business account with access to the USPS APIs: an app within the USPS Developer Portal, a Customer Registration ID (CRID), a Mailer ID (MID) and an Enterprise Payment System (EPS) or permit account

= Automatic Installation =

1. Go to Plugins > Add New in your WordPress admin and search for "Shiptastic USPS".
2. Install and activate the plugin. Shiptastic for WooCommerce will be requested as a dependency if it is not installed yet.
3. Configure USPS under WooCommerce > Settings > Shiptastic > Shipping Service Providers > USPS.

== Frequently Asked Questions ==

= What do I need to create USPS labels? =
A USPS business account with access to the USPS APIs. Create an app within the [USPS Developer Portal](https://developers.usps.com/) and make sure it has access to the OAuth, Payments, Domestic Labels, International Labels, Addresses, Locations, SCAN Form, Carrier Pickup and Tracking APIs. You will also need your Customer Registration ID (CRID) and Mailer ID (MID) from the USPS Business Customer Gateway as well as an Enterprise Payment System (EPS) account (or permit) that postage is paid from. Access to the label APIs may need to be requested from USPS for your app.

= Who do I pay for postage? =
Postage is paid directly to USPS via your EPS (or permit) account at your USPS rates. The plugin itself does not charge any label fees.

= Does the plugin still use the USPS Web Tools APIs? =
No. USPS retired the legacy Web Tools APIs. This plugin uses the current USPS APIs v3 (developers.usps.com) with OAuth 2.0.

= Can I create USPS return labels? =
Yes. Shiptastic lets you (and, if enabled, your customers) create return shipments for orders, and this plugin creates the matching USPS return labels (USPS Ground Advantage Return, Priority Mail Return Service or First-Class Package Return Service). Return services may require an enrollment with USPS.

= Does the plugin support international shipments? =
Yes. International labels are created via the USPS International Labels API including the customs form. Make sure to maintain HS tariff numbers, countries of origin and weights for your products to speed up customs clearance.

= How does shipment tracking work? =
The tracking number of each label is stored with the shipment and linked to the USPS tracking page. Enable the remote status option within the USPS tracking settings to retrieve the current shipment status (e.g. in transit, out for delivery, delivered) and the expected delivery date from the USPS Tracking API periodically – Shiptastic then updates your shipments automatically.

= Can I create SCAN Forms and schedule pickups? =
Yes, as of Shiptastic 6.0. Labels are bundled to handovers per day (WooCommerce > Shipments > Handovers): closing a handover links its labels to a SCAN Form (PDF), a USPS Carrier Pickup may be booked for the handover. You may also book a pickup while creating labels and close handovers automatically at your close time (USPS settings > Handover).

= Can customers pick up their parcels at a Post Office or a USPS Smart Locker? =
Yes. Enable pickup locations within the USPS settings to let customers choose a nearby Post Office (Hold For Pickup) or USPS Smart Locker within your checkout. The label is then addressed to the chosen location and the customer is notified by USPS once the parcel is ready for pickup.

= How does the address check work? =
While creating a label, the shipping address is checked against the USPS address database. In case USPS suggests a standardized or corrected address, you may apply it to the shipment (and order) with one click. Addresses with a missing apartment or suite number or addresses USPS does not deliver to are highlighted. The address check can be disabled (or limited to USPS shipments) within the USPS address check settings.

= Does the plugin calculate USPS shipping rates at checkout? =
No, this plugin focuses on label creation, returns and tracking. Shipping costs are configured using WooCommerce shipping methods or the Shiptastic shipping method.

= Can I test the integration before going live? =
Yes. Enable the sandbox option within the USPS settings to use the USPS test environment (TEM). Labels created within the test environment are not valid for shipping.

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the Shiptastic Integration for USPS plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/wordpress/plugin/shiptastic-integration-for-usps/vdp). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Changelog ==
= 1.0.0 =
* Initial version release
