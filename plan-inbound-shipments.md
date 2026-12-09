## Inbound shipments (repair, buy-back, trade-in)

Branch: `feature/inbound-shipments` (from `feature/order-shipments-ui`). Nothing is released yet, so classes, settings
and endpoints may change freely.

Some shops reverse the shipment process: the customer sends an item to the shop first (repair, buy-back, trade-in,
calibration, engraving...) and the shop (maybe) sends it back afterwards. Returns don't fit: they require shipped items,
carry refund/return reason/return cost semantics and are counted in the order's return status.

### Decisions (2026-12-08)

- **Separate shipment type `inbound`** (`InboundShipment extends ReturnShipment`): same direction as a return (sender =
  customer, recipient = return address/warehouse, return labels, self-arranged), but never part of
  `get_return_shipments()`, the return status, refunds, return costs or return requests.
- **Labels**: the label type of an inbound shipment is `return` (`wc_stc_get_label_type_by_shipment()`), so providers
  use their return products (DHL Retoure, UPS/USPS returns) and the return configuration sets. Checks of the direction
  (sender/recipient, return label products) use `Shipment::is_incoming()` instead of `'return' === get_type()`.
- **Product setting "Customer sends item in"** (`_inbound_mode`, parent product, like non-returnable):
  - `''` - no inbound shipment (default),
  - `send_back` - repair etc.: the item needs an inbound shipment and is sent back afterwards (shippable, even if the
    product is virtual, e.g. a repair service),
  - `keep` - buy-back/trade-in: the item needs an inbound shipment and is never shipped to the customer.
- **Quantities**: inbound quantity left = order item quantity (minus refunded) - quantity within inbound shipments.
  Outbound quantity of `send_back` items is capped by the quantity received (inbound shipments delivered). An item
  dropped off in person: mark it received (self-arranged inbound shipment, status delivered).
- **Order inbound status** (`_inbound_status`): not-received, partially-shipped, shipped, partially-received,
  received, no-inbound-needed (like the return status).
- **Automation** (settings section "Inbound"):
  - create inbound shipments automatically on order statuses (default: processing), labels via the provider's label
    automation for return labels,
  - create the outbound shipment for received `send_back` items: when the items are received, on order statuses
    (e.g. a custom "repaired" status) or manually.
- WooCommerce fulfillments: inbound shipments are not mapped.

### Phases

1. Core: type, product setting, quantities, order API (`get_inbound_shipments()`, `needs_inbound()`,
   `create_inbound_shipments()`), labels/direction checks, order shipments app + REST (create/edit inbound shipments),
   admin table.
2. Automation + order inbound status, outbound gating, settings.
3. Customer side: emails ("Please send in your item" incl. label, "Item received"), My Account (label download,
   tracking, instructions).

### Status

Status (2026-12-08): ✅ Phase 1 implemented and tested (CLI flow test: repair round trip, drop-off, buy-back,
validation; order screen + inbound table in the browser). `InboundShipment`, `Inbound` (checkout snapshot of the mode
as `_stc_inbound_mode` item meta, `woocommerce_product_needs_shipping`: `keep` = false, `send_back` = true, usage flag
showing the "Inbound" menu), `Admin\InboundTable`, REST `orders/{id}/inbound` (items, received), order inbound status
(`_inbound_status`, actions `woocommerce_shiptastic_order_inbound_status_{to}`). Open:
- Status names for inbound shipments ("Delivered" → "Received"), packing slip offered for inbound shipments.
- Phase 3.

Status (2026-12-08): ✅ Phase 2 implemented and tested (CLI: automation, holding back, buy-back; browser: order screen,
settings). Settings section "Sent in by customers" (General): create inbound shipments automatically on order statuses
(default processing, shipment status processing), other items (`together` default / `immediately`), send back
(`received` default / `status` + statuses / `manual`). `Order::get_inbound_hold()` caps outbound quantities: `send_back`
items by the quantity received, other items to 0 while items to send back are awaited (`ships_items_with_inbound()`,
filter `woocommerce_shiptastic_shipment_order_ship_items_with_inbound`); units within shipments already are kept.
`ignore_inbound` arg of `get_item_quantity_left_for_shipping()`. App: "Shipped once the items sent in are received"
list. Buy-back orders are completed once received (with the "Mark order as completed" automation, nothing to ship).

Status (2026-12-08): ✅ "Ship other items now" (order meta `_stc_inbound_ship_now`, `Order::ships_items_now()`, REST
`orders/{id}/inbound/ship-now`, button within the held items of the app). ✅ Phase 3 tested (CLI with captured mails,
browser): emails `customer_inbound_shipment` ("Please send in your items", label attached, instructions, address; on
ready-for-shipping, on processing for inbound shipments without labels) and `customer_inbound_shipment_received`
(not for drop-offs: draft to delivered), preview (`Admin\Preview\InboundShipment`), setting "Instructions" (fallback:
provider return instructions, `wc_stc_get_inbound_shipment_instructions()`), My Account: "Items you send in" list,
instructions/address/label on the shipment page, status "Received" (`wc_stc_get_shipment_status_name( $status, $type )`).
Templates changed (6.0.0): myaccount/order-shipments.php, shipments.php, view-shipment.php,
emails/email-shipment-address.php (+ plain); new: emails/customer-inbound-shipment(-received).php (+ plain),
emails/email-inbound-shipment-instructions.php (+ plain), shipment/shipment-inbound-instructions.php.
Open: see below.

Status (2026-12-08): ✅ Fulfillment app checked. Queue/pick/pack use `Order::get_packages()` (holds respected), runs use
simple shipments only. Adjusted: queue syncs on inbound shipment changes (`QueueSync::queue_shipment_order()`),
send back mode `status` holds received items until the order has a send back status (`Order::is_send_back_released()`,
filter `woocommerce_shiptastic_shipment_order_send_back_released`) and adds these statuses to the queue's eligible
statuses, `wc_stc_get_order_shipping_provider()` ignores inbound shipments, app title of held items names the status.
Receiving incoming parcels (returns + inbound) is planned as a generic feature, see plan.md ("Receiving incoming
parcels"). Idea: hint on pick lists for items received from the customer (picked from the repair bench, not storage).

Status (2026-12-08): ✅ PHPUnit tests `tests/unit-tests/inbound-shipments.php` (12 tests: product modes, repair round
trip, not a return, holding/ship now/immediately, sending back together, shipments kept while held, send back on
status incl. queue, buy-back, validation, regular orders, emails, provider selection); full suite and JS tests pass.
Open before release:
- POT update via the release process (a local make-pot drops strings of the fulfillment app build).
- Real label creation for an inbound shipment (DHL Retoure etc.) against the provider API.

### Labels (2026-12-08)

- Label type (kind) of an inbound shipment: `return` (provider's return products, e.g. UPS RS1/RS3 pickups) or
  `simple` (regular label with the customer as sender). `wc_stc_get_label_type_by_shipment()` returns it (label class,
  API path), `InboundShipment::get_inbound_label_type()`: per shipment (meta `_inbound_label_type`, app select in case
  the provider supports both, not changeable once a label exists), provider default otherwise.
- Configuration type `inbound` (`wc_stc_get_label_configuration_type_by_shipment()`): provider settings section
  "Inbound shipment labels" (label type select if several are supported, zones with products/services of the label
  type), created as a copy of the label type's settings; `Shipment::get_label_configuration_set()` looks up inbound
  sets (packaging, method, provider) first, the label type's sets otherwise. `ConfigurationSet::get_label_type()` maps
  inbound sets to the label type (product/service filters, provider checks like the UPS return service). Changing
  the provider's inbound label type resets the inbound sets. Own automation (`label_inbound_auto_enable`, status).
- Opt-in per provider: `Auto::supports_inbound_return_labels()` (default false), regular inbound labels via
  `get_supported_inbound_label_types()`. Bundled DHL, Deutsche Post, UPS, USPS opt in (return labels).
- No fallback for providers not opting in (decided 2026-12-08): no inbound labels until their label code decides by
  the label type (a regular label fallback or treating inbound shipments as returns would mix return and regular
  code paths). Shops may enable types via `{provider hook prefix}supported_inbound_label_types`.
- Fixed along the way: `Simple::apply_changes()` replaces array props (WC_Data merges recursively, reset
  configuration sets came back within the instance after saving).
- ✅ Shiptastic Pro (main, uncommitted, 2026-12-08): Austrian Post, DHL Express, DPD, GLS, Hermes opt in; their
  return decisions use `wc_stc_get_label_type_by_shipment()` (since 4.3.0), GLS' return option the set's label type
  (`is_callable` guard), DPD's tracking push lookup includes inbound shipments (types known to the core only), cloud
  printing chooses return labels/slips by the label type. Older cores behave as before (label type = shipment type).
  Pro test suite: 28/29, `PickingListLocationsTest::test_lines_per_warehouse` fails before these changes too.
