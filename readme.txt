=== Shiptastic – Order Fulfillment, Shipment Tracking & Returns for WooCommerce ===
Contributors: vendidero, vdwoocommercesupport
Tags: shipment tracking, returns, barcode scanner, fulfillment, shipping labels
Requires at least: 6.7
Tested up to: 7.2
Stable tag: 5.1.8
Requires PHP: 5.6
License: GPLv3
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Order fulfillment for WooCommerce: pick, pack & ship orders in batches, partial shipments, tracking, labels, returns, box packing & warehouses.

== Description ==

Shiptastic brings order fulfillment into your WooCommerce dashboard. Pick, pack and ship orders in batches with the fulfillment app, ship orders in one or several (partial) shipments, create labels or add tracking numbers, let customers request returns and keep them informed with shipping notifications – without an expensive third-party service.

= Features =

* **Order fulfillment app** – Work through your order queue in batches: pick the items from their storage locations and verify them by barcode scan (SKU/GTIN, hand scanners supported), pack them into the right packaging, create labels and shipping documents and mark orders as shipped. Short picks leave missing items for a later run. Build your own workflows (e.g. create shipments, pick, pack, create labels, update the order status) and organize the queue with tags.
* **Shipments & partial shipments** – Create shipments automatically (e.g. once an order is paid) or by hand. Ship an order in several shipments, ship backorders later.
* **Shipment tracking** – Add tracking numbers and tracking links to shipments. Customers receive a shipping notification with tracking info and find it in their account. Several tracking numbers per order are supported by design: one per shipment.
* **Import tracking numbers** – Import tracking numbers via CSV (by order or shipment number) or the REST API. Tracking numbers added by ShipStation, WooCommerce Shipping, Advanced Shipment Tracking or WooCommerce Shipment Tracking are synced to shipments automatically.
* **Returns** – Customers (incl. guests) request returns from their account or a return form. Accept requests automatically or manually, send return instructions and return labels, optionally charge a return fee.
* **Shipping labels** – Create labels for shipments and returns with our carrier integrations, in bulk too.
* **Shipping rules (table rate shipping)** – Calculate shipping costs by weight, cart total, quantity, products, shipping classes or packaging. Offer free shipping above an amount and set up complex shipping scenarios without code.
* **Box packing** – Store your boxes and packaging. Shiptastic packs carts and orders into the best fitting packaging and uses the result to calculate shipping costs and create shipments.
* **Pickup locations** – Let customers choose a pickup location (e.g. parcel lockers, access points) during checkout, block-based checkout included.
* **Warehouses & dropshipping** – Manage several warehouses and locations, ship from the right one and hand off orders to fulfillment partners or dropship suppliers.
* **International shipping** – Store HS codes and countries of origin, Shiptastic detects shipments that require customs declarations (incl. special customs territories like Northern Ireland, the Canary Islands or US territories).
* **Shipping service providers** – Use one of our carrier integrations or add any carrier manually with its own tracking link.
* **Developer friendly** – REST API for shipments, webhooks and plenty of hooks and filters.

= Popular use cases =

* **Fulfill orders in batches** – Replace printing order lists with a guided pick, pack and ship process incl. barcode scanning – from a single order to hundreds a day.
* **Ship orders partially** – Items out of stock or shipped from different locations? Ship what you have now and the rest later – customers are notified per shipment.
* **Use your label tool** – Create labels in ShipStation, WooCommerce Shipping or any other tool: the tracking numbers end up in Shiptastic shipments and customer emails automatically.
* **Dropshipping & fulfillment partners** – Hand off orders to suppliers or 3PLs, import their tracking numbers by CSV.
* **Handle returns** – Replace return emails with a self-service return portal and process returns in your dashboard.
* **Weight based or table rate shipping** – Charge shipping costs by weight, packaging or cart total.

= Carrier integrations =

* **UPS®** – Labels for shipments and returns, UPS Access Point™ delivery: [UPS integration](https://wordpress.org/plugins/shiptastic-integration-for-ups).
* **DHL & Deutsche Post** – Labels for shipments and returns, Packstation/Postfiliale/Paketshop delivery for business customers in Germany: [DHL integration](https://wordpress.org/plugins/shiptastic-integration-for-dhl).
* **Any other carrier** – Add carriers like USPS, FedEx, Royal Mail, Canada Post, Australia Post, DPD or GLS with their tracking links.

= Compatibility =

* WooCommerce High-Performance Order Storage (HPOS) and the block-based cart & checkout
* WooCommerce PayPal Payments (tracking numbers are synced to PayPal automatically)
* ShipStation, WooCommerce Shipping, Advanced Shipment Tracking, WooCommerce Shipment Tracking
* Sendcloud, WPML, TranslatePress, product bundles
* [Germanized](https://wordpress.org/plugins/woocommerce-germanized/) for German/EU legal compliance

== Frequently Asked Questions ==

= Where can I find the docs? =
Find the [docs](https://vendidero.com/doc/shiptastic/home-shiptastic) on our website.

= How does the fulfillment app work? =
Open WooCommerce > Fulfillment and set up a workflow. Orders that still need to be shipped are added to the queue automatically – choose a workflow (e.g. pick, pack, create labels) and work through the orders in batches. Each step guides you through the orders of the batch, items you could not pick are left for a later run.

= Can I use a barcode scanner? =
Yes. While picking and packing, scan an item's SKU or GTIN to count it. Hand scanners acting as a keyboard (USB, Bluetooth or built into Android devices) work without clicking into a field first. On touch devices, items may be counted by swiping too.

= How do I add a tracking number to an order? =
Open the order and add (or edit) a shipment within the Shipments box. Enter the tracking number and choose the shipping service provider, then mark the shipment as shipped. Your customer receives a shipping notification including the tracking link.

= Can I add several tracking numbers to one order? =
Yes. Each shipment has its own tracking number – split an order into as many shipments as you need, e.g. one per parcel.

= Can I ship an order partially? =
Yes. Choose the items (and quantities) per shipment. Items left are shipped with a later shipment, the order shows as partially shipped until all items have been shipped.

= How do I import tracking numbers? =
Navigate to WooCommerce > Shipments > Import tracking numbers and upload a CSV file of any layout, e.g. the export of your label tool. Assign the columns (order or shipment number, tracking number and optionally shipping provider, tracking link, date shipped, item SKU and quantity) – Shiptastic suggests the mapping based on the column names and remembers it for the next file. Orders without a shipment receive a new shipment for the items left to ship.

= I'm switching from Advanced Shipment Tracking or WooCommerce Shipment Tracking. Can I keep my tracking numbers? =
Yes. Shiptastic detects tracking numbers stored by Advanced Shipment Tracking, WooCommerce Shipment Tracking and WooCommerce Shipping and imports them as shipments in the background (WooCommerce > Shipments > Import tracking numbers). Customers are not notified during the import, the original data stays untouched.

= Does Shiptastic work with ShipStation or WooCommerce Shipping? =
Yes. Tracking numbers sent by ShipStation (incl. the items shipped) or created by WooCommerce Shipping are added to the order's shipments, which are marked as shipped.

= Are tracking numbers synced to PayPal? =
Yes, if you are using WooCommerce PayPal Payments: tracking numbers of shipped shipments are sent to PayPal automatically, which helps to release payment holds and to win disputes.

= How to accept return requests from guests? =
Make sure that you've created a page with the [shiptastic_return_request_form] shortcode. This shortcode will provide
customers (guests, registered customers) with a form to submit a return requests to an order applicable. Also make sure that the
shipping service provider linked to the order/shipment has the return options enabled.

= Can I calculate shipping costs by weight (table rate shipping)? =
Yes. Add a Shiptastic shipping method to your shipping zone and create shipping rules based on weight, cart total, quantity, products, shipping classes or packaging.

= Is Shiptastic compatible with HPOS and the block checkout? =
Yes, Shiptastic supports High-Performance Order Storage as well as the block-based cart and checkout.

= Where do I report security bugs found in this plugin? =
Please report security bugs found in the source code of the plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/6fc53392-d89b-41f3-bc28-eb3680901b4d). The Patchstack team will assist you with verification, CVE assignment, and notify the developers of this plugin.

== Installation ==

= Minimal Requirements =

* WordPress 5.4 or newer
* WooCommerce 3.9 or newer (newest version recommended)
* PHP Version 5.6 or newer (7.4 or newer recommended, required for box packing)

= Automatic Installation =

We recommend installing Shiptastic for WooCommerce through the WordPress Backend. Please install WooCommerce before installing Shiptastic. After activation, the setup wizard helps you to choose your carriers, packaging and shipping defaults.

== Screenshots ==

1. Manage shipments
2. Create shipping scenarios
3. Order Fulfillment
4. Customer return requests
5. Pickup location delivery
6. Manage returns

== Changelog ==
= 5.1.8 =
* Improvement: Pickup location checkout styles
* Fix: Prevent passing the order object to deferred sync

= 5.1.7 =
* Improvement: WC 11.3 introduces its own customs product fields (e.g. hs code). Use those fields, if available, instead of our own
* Improvement: Update shipment estimated delivery date based on remote status updates
* Improvement: Run shipment tracking, if available, more regularly based on the shipment status (e.g. hourly for shipments expected today, every 4 hours for shipments in transit)

= 5.1.6 =
* Improvement: Introduce new shipment status fields (current location, est delivery date, delivery located at, delivery received by)
* Fix: Parse shipment status timestamps

= 5.1.5 =
* Improvement: Store block-based pickup location in customer session
* Improvement: Append tracking id to tracking instruction, if it exists, for manually set providers
* Improvement: Use a heuristic (DHL Packstation) to determine whether pickup location was entered in address instead (block-based checkout)

= 5.1.4 =
* Fix: Path check improvements
* Fix: Windows/IIS path compatibility

= 5.1.3 =
* Fix: Wrong absolute path check

= 5.1.2 =
* Improvement: WP 7.1 compatibility
* Improvement: Add a guard to prevent running packing algo for a very high number of items
* Fix: Aggregate weight logic for bundles
* Fix: Exclude shipment_attachments query param in table view
* Fix: Add unprefixed shipping_provider meta for block-based checkout

= 5.1.1 =
* Improvement: Store current pickup location code + customer number in customer session
* Improvement: Store OAuth tokens within wp_options instead of transients to prevent issues with external object storage, e.g. memcached (which has a hard 30-day limit and may fail upon storing a transient with a longer lifetime).
* Fix: Respect incoterms default setting
* Fix: Do only override a variants' weight/dim with parent shipping data in case the data equals parent data to prevent filter overrides
* Fix: Make email preview more generic
* Security: Fixed a security issue which allowed downloading return labels for guest orders without proper permission check - thanks to Guillermo Álvarez for reporting

= 5.1.0 =
* New: Attachments for shipments, e.g. commercial invoices, customs documents
* Improvement: Holiday list for different countries
* Improvement: Support parsing order notes to retrieve tracking info provided by third-parties
* Fix: Shipping cost rule based on shipping class

= 5.0.4 =
* Improvement: Set ready-for-shipping after creating a return label
* Improvement: Enable remote status tracking for returns too
* Improvement: Order withdrawal compatibility refactoring
* Improvement: Prevent warnings when cart totals have not yet been set
* Improvement: Support weight/dimension limit for pickup locations
* Improvement: Additional shipper address_1 setting validation
* Improvement: Accept array status within REST controller
* Fix: Line subtotal key usage within shipping method package

= 5.0.3 =
* New: WC 7.0 support
* New: Item quantity shipping rule
* Improvement: Allow manually adding tracking number even for automatic integrations
* Fix: Box packing rotation issue when packaging height is greater than width/length
* Fix: Variation shipping dimensions/weight fallback

= 5.0.2 =
* Improvement: Order withdrawal button compatibility
* Fix: Shipping provider placeholder availability

= 5.0.1 =
* Improvement: Register endpoints during install before flushing permalinks
* Improvement: Allow filtering returns costs html
* Improvement: Increase default max weight for boxes in case empty
* Improvement: WP 7.0 admin css updates

= 5.0.0 =
* New: Option to allow self-arranged returns at no cost
* New: Return request rejection UI
* New: Support experimental WooCommerce Fulfillment feature
* New: Register webhooks
* New: Shipping rule condition to include/exclude certain products
* Improvement: Order shipping status transition
* Improvement: Bundles support
* Improvement: OAuth heartbeat to prevent connection losses
* Fix: Potential infinite loop in case (parent) product does not exist any longer

= 4.8.6 =
* Improvement: Do not fire order shipped actions when order is in bad state, e.g. failed, cancelled
* Fix: Bundle weight calculation for assembled bundles
* Fix: Order status UI update when saving shipments

= 4.8.5 =
* Improvement: Woo 10.4 wc_enqueue_js replacement
* Fix: Fallback compatibility for wp_is_valid_utf8

= 4.8.4 =
* Improvement: Store alternate billing address in shipment
* Improvement: Use billing address as default return shipper address
* Improvement: WooCommerce Shipment Tracking compatibility
* Fix: Default shipping provider list + tracking url

= 4.8.3 =
* Improvement: Add optional shipping weight
* Improvement: Add US customs MID-code

= 4.8.2 =
* Improvement: Add bridging to Woo bundled shipping provider list to improve defaults
* Fix: Address splitter edge cases

= 4.8.1 =
* Fix: Pickup location select for existing customers
* Fix: Reset shipper return address in case not used

= 4.8.0 =
* Improvement: WPML (Email) compatibility
* Improvement: Do not remove local pickup for separately shipped products
* Improvement: Extend shipment data schema to allow manually supplying tracking URL, instructions and provider title
* Improvement: Parse Sendcloud order notes and update shipment(s)
* Improvement: Persist the order return status just like the shipping status

= 4.7.1 =
* Fix: Fallback to default shipping provider for orders

= 4.7.0 =
* New: Support return costs
* New: Create refunds based on returns
* New: Support multiple shipping packages (cart, checkout)
* New: Allow certain products to be shipped separately via a certain provider
* Improvement: Prevent multiple validation events from triggering while saving the order
* Improvement: Heuristic to determine whether house number is stored in address_2
* Improvement: Encode API body args by converting HTML special chars to utf-8 first
* Fix: Bundle container weight

= 4.6.0 =
* New: Setup wizard
* Improvement: Default shipping service provider handling

= 4.5.5 =
* Fix: Remote status tracking
* Fix: Standalone translation

= 4.5.4 =
* Fix: Shipment tracking URL in admin view

= 4.5.3 =
* Fix: Status transitions for ready-for-shipping status
* Improvement: Add tracking link for latest shipment to my account order table

= 4.5.2 =
* Fix: Prevent infinite loops when triggering order shipping status events

= 4.5.1 =
* Fix: Block-based checkout pickup location customer number

= 4.5.0 =
* New: Support remote tracking for shipments
* New: Introduce new shipment status ready-for-shipping
* Improvement: Persist the order shipping status to improve performance and reliability

= 4.4.0 =
* New: Allow choosing single-use only option for packaging in shipping rules
* New: Allow disabling shipping method based on other shipping provider availability
* Improvement: Backend performance in shipping settings context
* Fix: Bundles error when order item product is not found

= 4.3.11 =
* Improvement: Woo 9.9 support
* Fix: Do not pass retry parameter in body args to prevent API error messages
* Fix: Boxpacker expects the max weight to include empty packaging weight

= 4.3.10 =
* New: Shipping rule condition to target subtotals before discount
* Improvement: Assembled Bundles compatibility
* Improvement: Pickup location modal fallback for themes/pagebuilders that do not fire Woo hooks

= 4.3.9 =
* Improvement: Support WC E-Mail previews
* Improvement: Pass shipping provider to pickup location code
* Improvement: Recalculate weight/dimensions in case return units differ from shipment
* Fix: Check if provider supports pickup locations before querying

= 4.3.8 =
* Improvement: Indicate UPS shipping service provider integration availability

= 4.3.7 =
* Fix: Woo backwards compatibility

= 4.3.6 =
* Fix: Make sure that package shipping classes are unique

= 4.3.5 =
* Improvement: Allow sorting main shipments meta box via drag & drop
* Improvement: Prevent errors when deserializing shipping method data
* Improvement: Allow overriding pickup location replacement fields with empty values
* Improvement: Bump template versions
* Improvement: Do only register shipping methods for enabled providers

= 4.3.4 =
* Improvement: Added new filters to allow adjusting default label services
* Fix: Prevent pickup location error in case of empty cache and missing address data

= 4.3.3 =
* Improvement: Cache pickup location data instead of objects

= 4.3.2 =
* Fix: Table per page option

= 4.3.1 =
* Fix: Potential infinite loop when using with WPML
* Fix: Prevent empty location codes

= 4.3.0 =
* Initial version release