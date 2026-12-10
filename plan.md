## Bulk fulfillments

In this branch we are working on the new bulk fulfillments feature. This feature should allow
fulfilling all relevant WooCommerce orders (orders that are actually ready to be shipped) in multiple steps/actions.

Nothing is released yet, so the DB schema, scripts and classes may be replaced freely.

---

## New before release

- We'd like to rework the warehouse implementation on a per-product basis. Products should be able to "live" in multiple
  warehouses. Allow warehouses to be  bound to shipping zones. The default woo stock product option should be treated as the stock
  available for the default warehouse. Optionally, allow setting up stock on a per-warehouse basis for the product. The location need
  to be set on a per-warehouse basis too.

### Multi-warehouse products (design, replaces §3.6 groups and the single product warehouse; all in free)

Decisions: Woo stock = total across warehouses; one line ships from one warehouse (first with enough stock); warehouse
groups are removed; everything in the free plugin.

- **Warehouses** (no groups): each warehouse is a location of its own: sender address (optional override of the shipper
  address), backorder setting, storage location schema, **priority** (the existing sort order) and **shipping zones**
  it serves (none selected = all zones). One warehouse is the **default warehouse** (setting, created on install as
  "Main warehouse" from the shipper address); shipments and orders without a warehouse (`''`) resolve to it.
- **Products** (`_stc_warehouses` meta: warehouse name => stock, location): every shipping product lives in the default
  warehouse plus any number of additional warehouses, each with an optional **stock** (empty = not tracked, i.e.
  available) and a **storage location** (validated against that warehouse's schema). Variations have their own stock
  per warehouse, storage locations inherit from the parent unless overridden (as today).
- **Stock**: WooCommerce's stock stays the **total**. The default warehouse's share is derived: total minus the stock of
  the other (tracked) warehouses, never below 0 (saving a total lower than the other warehouses' sum shows a notice).
  Products not managing stock: every warehouse counts as available.
- **Allocation** (`Warehouse\Allocation`): candidates = the product's warehouses serving the destination's shipping
  zone (Woo's zone matching), by priority; the first having the line's full quantity ships the line, otherwise the
  highest-priority candidate (the rest is a backorder, §3.7). No candidate serves the zone: the default warehouse.
  Filterable.
- **Cart/checkout**: packages are split by allocated warehouse (instead of location/group), then by provider as today.
  The allocated warehouse is stored on the order item (`_stc_warehouse`) and the shipping line (`_location`).
- **Stock changes**: Woo reduces/restores the total as usual; additionally the allocated (non-default, tracked)
  warehouse's stock is reduced on `woocommerce_reduce_order_item_stock` and restored when Woo restores stock.
- **Orders/shipments/fulfillment**: `split_items_by_location()` uses the order item's warehouse (admin/REST/legacy orders
  without one: allocation against the shipping address). Shipment `location` = warehouse name, shipment items keep
  their warehouse snapshot. Pick lists, queue location filters and the app use the item's warehouse and its storage
  location.
- **Migration** (dev data only, nothing released): `_warehouse_name` + `_warehouse_location` become the product's
  warehouse entry; grouped warehouses take over their group's address and backorder setting; groups are deleted;
  shipments/queue rows with a group as location point to its first warehouse.
- **UI**: Warehouses list (priority by drag & drop, default marker, zones), warehouse page (zones, address, backorders,
  schema); product "Inventory" tab: table of warehouses (default first: stock derived/read-only, location; additional:
  add/remove, stock, location); variations: stock per warehouse.

Order of work: 1. model + migration (warehouses, default, zones, product meta), 2. stock + allocation, 3. cart/order/
shipment integration, 4. admin UI (warehouses, product, variations), 5. fulfillment/pick list adjustments, 6. tests.

Status (2026-11-23): ✅ 1-4 and the pick list (5) implemented and tested (`Warehouse\Stock`, `Warehouse\Allocation`,
`Warehouse\Orders`, `Warehouse\Migration`, tests/unit-tests/warehouses.php). The default warehouse keeps the location
key `''` (packages, shipments, queue), so single-warehouse shops are unchanged. Open:
- ✅ Admin UI checked in the browser (warehouse list/page, product + variation tables; the warehouse page without a
  valid warehouse redirects to the list).
- ✅ Import/export + REST (2026-11-30): product/variation REST field `warehouses` (effective entries: name, title,
  default, stock, location; updating replaces the entries, variations store overrides only and live in the parent's
  warehouses), read-only `wc/v3/shiptastic/warehouses`, product CSV columns per warehouse ("Warehouse: {title}":
  empty/yes/stock, "Storage location: {title}") via `Warehouse\ProductData` / `Warehouse\ProductCsv`.
- ✅ Review fixes (2026-11-30): copied order item stock records (e.g. renewals) are dropped, clones adopted, refund
  items ignored; cart lines sharing a stock claim warehouse stock one after another; variation entries for warehouses
  the parent does not live in are ignored; the tracking import matches exact shipment numbers and external/dropship
  shipments only; returns use the warehouse the items shipped from; deleted shipping zones do not count; the
  migration is retried in case it did not finish.
- ✅ Atomic warehouse stock (like WooCommerce's `_stock`): `_stc_warehouses` holds the warehouses and locations, the
  stock per warehouse is a meta row of its own (`_stc_warehouse_stock_{name}`, `Product::get_stock_meta_key()`).
  Orders change it via a relative SQL update (`Stock::update_stock()`, action
  `woocommerce_shiptastic_warehouse_stock_updated`), saving a product loaded before keeps the change. The stock may
  become negative (a warehouse shipped more than it held), read as 0 (the rest came from the default). The order item
  record (`_stc_warehouse_reduced`: item id, reduced) is applied fully to the line's warehouse. Product form: like
  WooCommerce (`original_stock`): unchanged values keep the current stock, edited values changed meanwhile are not
  saved (error). Deleting a warehouse deletes its stock rows. No migration (nothing released).
- ✅ Switching the default warehouse (warning + choice within the warehouse list, `Warehouse\DefaultSwitch`):
  - Only change the default (preselected, `DefaultSwitch::set_default()`): products of the previous default only
    move along, the new default's stock rows are dropped (derived).
  - Keep the products and stock of the previous default (opt-in, `DefaultSwitch::start()`): the previous default keeps
    its share as tracked stock (explicit entries), the new default's share is derived, products live in the new
    default in case they had an entry for it. Prepared in the background (Action Scheduler, 50 products per batch,
    `_stc_warehouses_next`/`_stc_exclude_default_next`/`_stc_warehouse_stock_next`, recalculated on product/stock
    changes meanwhile), then swapped at once. Cancellations of orders placed before restore to the previous default.
- ✅ Products may leave the default warehouse (default row unchecked, `_stc_exclude_default_warehouse` on the parent,
  variations follow; only while the product lives in another warehouse): no default stock, never allocated there,
  zones none of its warehouses serve fall back to its highest-priority warehouse.
- ✅ Warehouse stock follows WooCommerce's stock record of each order item (`_reduced_stock`, synced whenever an order
  item is saved): placing, cancelling, admin quantity edits/removed lines, restocked refunds. Allocating at the first
  reduction counts the line's quantity as still available (WooCommerce reduced the total already).
- ✅ Warehouse fulfillment type (the former "Type": self → Internal fulfillment, external → External fulfillment, new:
  Dropship), `Warehouse::is_internal()`. External fulfillment/dropship packages are not queued (no fulfillment app,
  pick lists, picking list PDFs); changing a type re-syncs the queue. Hand-off (`Warehouse\Handoff`): once an order
  needs fulfillment their shipments are created (processing) and handed off asynchronously: "Warehouse hand-off"
  e-mail (`WC_STC_Email_Warehouse_Handoff`, items + shipping address, dropship wording) to the warehouse's hand-off
  recipients, order note, shipment → ready for shipping, once per shipment (`_handoff_date`). Manually created
  shipments are handed off once processing/ready for shipping. No storage locations for non-internal warehouses.
  Reporting back (`Handoff::report_shipped()`: tracking number, provider, shipped, order note, customer notified as
  usual): a no-login report link per shipment in the hand-off e-mail (`Warehouse\ShipmentReport`,
  `?stc-shipment-report={id}&token={secret}`), a CSV tracking import (`Admin\TrackingImport`, WooCommerce →
  Shipments → "Import tracking numbers": shipment or order number, tracking number, provider; header row optional),
  REST (`wc/v3/shipments?warehouse={name}&status=ready-for-shipping`, `warehouse` field; update via the existing
  shipment endpoint). Returns (`Warehouse\Returns`): your return address by default (also dropship); warehouses may
  receive their returns themselves ("Returns go to this warehouse", requires a custom address), applied once all
  items of a return come from such a warehouse. Labels: while a label form is built or a label created
  (`Warehouse\Returns::with_label_shipment()`, entry points Shipment::get_label_settings_html()/create_label() and the
  app's create label step) the provider's return address (filter `woocommerce_shiptastic_shipping_provider_address_data`,
  e.g. DHL inlay returns) is the warehouse's address for shipments whose returns go to their warehouse. Later:
  carrier/3PL API connectors.
- ✅ Shiptastic Pro: picking list PDFs have one line per warehouse and product (the shipment item's warehouse) with
  the product's storage location within that warehouse. Inner boxes are stored in the product's box warehouse (its
  first internal fulfillment warehouse, `Helper::get_product_box_warehouse_name()`): box locations are validated
  there and only used when picking there (app pick lists and picking lists).
- ✅ Fulfillment app: pick lines name their warehouse in case an order's lines come from several warehouses (online and
  offline pick lists); queue/report labels name the default warehouse once there are several warehouses.

### US/UK support (2026-11-30)

- ✅ Customs areas (`Package`): Northern Ireland (BT postcodes) belongs to the EU customs area for goods and stays
  domestic within the UK, Monaco belongs to the EU customs area (domestic from France), domestic territories
  (`get_domestic_territories()`: US territories, Isle of Man from GB) are domestic, domestic routes with customs
  (`requires_domestic_customs()`: US Virgin Islands, Guam, American Samoa, Northern Mariana Islands, minor outlying
  islands, military states AA/AE/AP), `Shipment::is_shipping_international()` = needs a customs declaration.
- ✅ Missing customs data (`Shipment::get_missing_customs_data()`, HS code/explicit country of origin) pointed out
  within the label form and the app's create label step (not blocking), e.g. US imports (no de minimis).
- ✅ Holidays calculated by rule (`Holidays`: US federal, UK bank holidays per region via the base postcode, Canada
  Post, Australia national), merged into `Package::get_holidays()` (filter `woocommerce_shiptastic_holidays`).
- ✅ Carrier suggestions: the setup wizard offers the popular carriers of the base country (US, GB, CA, AU,
  `Helper::get_popular_provider_slugs()`, filterable) as tracking-only carriers, based on WooCommerce's known carriers
  plus fallbacks (`get_fallback_providers()`, e.g. Yodel or older WooCommerce versions). Fixed: placeholders ignored
  `countries_supported` (e.g. DHL Germany offered to US shops); tracking-only carriers stay searchable for all
  countries (dropship warehouses abroad).
- ✅ Packaging presets by base country: US (or imperial units) US boxes, GB Royal Mail formats (Large Letter, Small
  and Medium Parcel).
- ✅ Packing buffer entered in inches for imperial units (stored in mm, `Tabs\Packaging::sanitize_fixed_buffer()`).
- ✅ Postcode/city labels of the shipper/return address follow WooCommerce's locale of the base country (e.g. ZIP
  Code), customs reference hint per country (EIN for the US, EORI GB/XI for the UK, BN for Canada).
- ✅ Fulfillment app: weights in pounds shown as pounds and ounces (`units.js`).
- ✅ Pro: picking lists and carrier manifests on Letter paper in the US, Canada, Mexico and the Philippines (filter
  `woocommerce_shiptastic_fulfillment_documents_paper_format`, via StoreaBill's `storeabill_mpdf_setup_args`).
- Later: carrier label integrations for the US/UK (USPS, FedEx, Royal Mail Click & Drop or a multi-carrier API).

### Handovers (replaces dispatches, decided 2026-12-01)

A **handover** = the parcels handed over to a shipping provider at one address (warehouse) on one day. It replaces the
USPS-shaped dispatch (open → close day → manifest, pickup as a dispatch prop). "Pickup" keeps its meaning: booking a
collection, one optional part of a handover. "Manifest" means the carrier close-out only (USPS SCAN Form, Austrian
Post Tagesabschluss); Pro's printable list for the driver is the **handover list**.

- **Methods** (how parcels get to the carrier, provider default setting, changeable per handover):
  - `booked`: a collection is booked via API (UPS on-call, USPS Carrier Pickup, DHL Express pickup request), with a
    confirmation number. Only offered in case the provider `supports_pickups()`.
  - `regular`: the carrier collects daily by contract (nothing to book).
  - `drop_off`: the parcels are brought to a counter/access point (nothing to book).
  Manifests and handover lists work for all methods (e.g. a SCAN Form for a drop-off at the post office).
- **Model** `Handovers\Handover` (tables `stc_handovers` + `stc_handovermeta`, nothing released - the dispatch
  tables are dropped): provider, address key (hash of the normalized handover address), location (warehouse name in
  case all shipments belong to one warehouse, `''` = default or several warehouses), method, status (`open` →
  `closed`), date (the handover day), date created/closed; meta: shipment ids + tracking numbers, address (snapshot of
  the sender address), pickup (status scheduled/cancelled, confirmation, parcel location, instructions, ready/close
  time, provider data), manifest (number, file). Shipments point to their handover (`_handover_id`).
- **Assignment**: a shipment's label of a provider supporting handovers (`supports_pickups() || supports_manifests()`,
  filter) assigns the shipment to the open handover of (provider, sender address, handover date), created on demand.
  Bundled per address, not per warehouse: warehouses without an address of their own (shipper address) or sharing an
  address share the handover - one pickup, one manifest, one handover list.
  Handover date = today in case it is a handover day (provider setting "Handover days", ISO weekdays, default
  `get_default_handover_weekdays()`: Mon-Fri, USPS Mon-Sat - e.g. Mon + Thu for a collection twice a week), no holiday
  (`Package::is_holiday()`) and before the close time, otherwise the next such day - labels are bundled to the next
  handover day. Deleting the label removes the shipment from its (open) handover. Shipments without a handover (older
  labels) can be added via the shipments bulk action.
- **Carry-over** (`Helper::can_carry_over()`, `carry_over()`, decided 2026-12-02): an open handover of a past day
  which may not have been handed over (drop-off, booked without a pickup - regular pickups take place on every
  handover day) - it moves to the next handover day incl. its shipments (merged into an
  open handover of that day, the empty past one is deleted). Happens when a new label is assigned (no second handover
  is created) and in the hourly housekeeping. Incl. handovers waiting for a manifest: it is created when closing on the
  day the parcels are actually handed over (a late USPS SCAN Form/Austrian Post Tagesabschluss would be wrong).
- **Pickups** (`booked`): booked from the handovers page, from the label form ("Book pickup" checkbox, default via
  setting "Book automatically" - shown while the handover has no pickup) or Pro's fulfillment step. Booking today needs
  `get_pickup_lead_time()` minutes before the close time (UPS 60, DHL Express 120). Adding shipments to a booked
  handover calls `update_pickup()` (USPS updates the package count, UPS/DHL Express: no-op, the driver collects all).
  UPS returns the same confirmation for the same address: handovers sharing a confirmation are flagged when cancelling.
- **Manifest** = an optional step when closing a handover (checkbox, default via setting "Create manifest"). Scope per
  provider (`get_manifest_scope()`): `handover` (USPS, several per day possible) or `day` (Austrian Post: closes all
  labels of the account for the day). A manifested handover is closed; later labels go to a new handover.
- **DHL Paket** (2026-12-02): manifests via `POST /manifests` (Tagesabschluss per shipment number, max. 30 per
  request, 207 = status per shipment) instead of the automatic closing of the business customer portal - setting off by
  default (`get_default_handover_manifest()`). Manifest number = day of the closing, file = `GET /manifests` PDF of the
  day per billing number (merged). Labels get `shipDate` = next handover day (filter
  `woocommerce_shiptastic_dhl_label_api_ship_date`; past dates are rejected by DHL, future ones accepted).
- **Closing**: from the handovers page, automatically or via Pro's fulfillment step. "Close automatically" (free since
  2026-12-02, provider setting, default on for regular/booked pickups, off for drop-offs -
  `get_default_handover_automation()`): the hourly housekeeping closes the handovers of the day (incl. the manifest, in
  case enabled) once the close time passed - one cutoff, labels created afterwards belong to the next handover day
  already. Failed closings are retried hourly. Open handovers of past days: regular and booked pickups were handed over
  and are closed (unless the manifest is still to be created - the user decides), drop-offs and booked handovers
  without a pickup are carried over (`can_carry_over()`, filter `woocommerce_shiptastic_handover_can_carry_over`).
- **Provider API** (`Auto`): `supports_pickups()`, `supports_manifests()`, `supports_handovers()`,
  `get_manifest_scope()`, `get_handover_methods()`, `get_handover_method()`, `get_handover_dates()`,
  `get_pickup_lead_time()`, `get_pickup_location_options()`, `schedule_pickup( $handover )`, `update_pickup()`,
  `cancel_pickup()`, `create_manifest( $handover )`. Settings section "Handover": method, book automatically, parcel
  location, instructions, handover days, close time, create manifest, close automatically.
- **Free vs Pro** (decided): free = handovers page, label form, bulk action, fulfillment app panel and closing
  automatically at the close time (moved from Pro 2026-12-02). Pro = the fulfillment step "Hand over" (end of run: assign the
  run's labelled shipments, optionally book the pickup and/or close with manifest; confirmation + manifest PDF in the
  run report/files).
- **Pro handover lists**: `create_carrier_manifest`/`carrier_manifest` renamed to `create_handover_list`/
  `handover_list` (nothing released). Lists are grouped by handover (incl. method, date, pickup confirmation) where
  shipments have one; "Print handover list" on the handovers page.
- **Integrations** (moved over now): UPS (booked/regular/drop-off, no manifest), USPS (all methods + SCAN Form,
  scope handover), DHL Express Pro (booked/drop-off; replaces the provider-level `_pickup_request` and the label's
  pickup request fields), Austrian Post Pro (regular/drop-off + Tagesabschluss, scope day).
- **Fulfillment app**: handovers panel (today's handovers per provider/location: shipments, method, pickup state, book,
  close/manifest, handover list in Pro) via REST (`handovers`, `handovers/{id}/pickup|close`).

Order of work: 1. core model/helper/admin/provider API + tests, 2. UPS/USPS, 3. Pro (DHL Express, Austrian Post,
handover lists, automation + fulfillment step), 4. REST + app panel.

Status (2026-12-01): ✅ 1-3 (`Handovers\Handover`, `Handovers\Helper`, `Handovers\Admin` + `Table`,
`DataStores\Handover`, tests/unit-tests/handovers.php; Pro: `Automation\HandOver`, handover lists incl. data migration
of carrier manifests (`FulfillmentDocuments\Install`), "Handover list" button on the handovers page). Verified against
sandboxes: UPS book/cancel, Austrian Post Tagesabschluss PDF. Open:
- ✅ DHL Express: booked (PRG261202000934) and cancelled via the fulfillment app in the sandbox (earlier next-day
  attempts failed with the generic sandbox error 100101, same-day ones with the cutoff error 5001).
- ✅ Austrian Post: closing fails in case the day was closed already (SN#10120) - closed without manifest then
  (`AustrianPost::create_manifest()` matches "10120" within the error, not verified against the API yet).
- ✅ 4. REST + fulfillment app (2026-12-01): `Rest\HandoversController` (wc/v3/shiptastic/fulfillment/handovers: GET open
  + closed today, POST {id}/pickup, DELETE {id}/pickup, POST {id}/close; read: edit_shop_orders, changes:
  edit_others_shop_orders like the handovers page). Prepared data: title/method text (shared with the admin table via
  `Helper::get_title()`, `get_method_text()`, `get_pickup_details()`), `can` (book/cancel/close), `booking` (dates,
  times, parcel locations), `manifest` (supported, default, covers_day), `links` (manifest; filter
  `woocommerce_shiptastic_fulfillment_handover`, Pro adds the handover list). App: overview section "Handovers"
  (handovers.js, view handovers.php) between workflows and finished runs - cards (title, method incl. booked pickup,
  shipment count linking to the filtered shipments table, links, status), Book pickup / Close in a sheet, Cancel pickup;
  disabled while offline. Tests: `HandoversTest::test_rest`.
- ✅ App overview with tabs (2026-12-01): Workflows · Queue · History · Handovers (last, providers supporting handovers only) ·
  runs = "History" (DE: "Verlauf", title via the `runsListTitle` hook), counts in the tabs (workflows, open orders, open handovers), one panel each
  with a toolbar for its actions (new workflow, queue workflow filter, all handovers). The tab follows the URL (`&tab=`,
  replaced, not a history entry), rendered server side (`App::get_overview_tabs()`, filter
  `woocommerce_shiptastic_fulfillment_app_overview_tabs`, state `overviewTabs`/`overviewTab`). Switching to handovers,
  runs or the queue refreshes the list. The workflow editor sheet stays outside the panels.
- ✅ Admin UI (2026-12-01): no menu entry - Shipments > "Handovers" (title action, hidden sub page like the tracking
  import), laid out like the shipments table (status views, provider filter, title + meta line, status marks, icon
  actions: book pickup / close (modals), cancel pickup, manifest download, Pro: print handover list via
  `woocommerce_shiptastic_handovers_table_actions`). Shipments are not listed nor removable: the count links to the
  shipments table filtered by `handover_id` (filter label within the table filters). Title = "day via provider
  (warehouse)" (warehouse non-default only, no id), method below ("Booked pickup: day, window (confirmation)"), sorted by day (newest first, sortable: title/day, status), screen options (columns,
  per page), the method below the title incl. the booked pickup (day, window, confirmation), which is also the tooltip
  of the "Booked" badge. Header/footer cells get the shipments table's row height (40px, no checkbox column).

### Receiving incoming parcels (proposed 2026-12-08, after the inbound shipments feature)

Receiving a parcel is the same for returns and inbound shipments (items customers send in, e.g. for repair, see
plan-inbound-shipments.md): find the expected shipment, verify its contents, mark it received. Only the follow-up
differs. One generic feature for all incoming shipments (`Shipment::is_incoming()`, filterable for future types,
e.g. supplier deliveries) instead of an inbound-only one.

- **Core** (PHP, shared by the fulfillment app, the "Received" row actions of the returns/inbound tables, REST and
  later tracking updates): find expected incoming shipments by code (tracking number = label barcode, shipment
  number, order number, customer name), receive (quantities per item, optional note), mark `delivered`.
- **Fulfillment app**: overview tab "Receiving" (next to queue, handovers, runs): expected incoming parcels
  (not yet delivered), scan/search field (keyboard wedge scanners like the pack step), item verification reusing the
  pack checklist (`checklist.js`: SKU/GTIN scans, swipe, count), note, confirm. No match: search by name (unexpected
  parcels later).
- **Follow-ups by type** (hook after receiving): inbound → released for sending back (queue, or waiting for the send
  back status); return → "needs refund" hint (existing `create_refund()`).
- Standalone mode first, not a workflow (single step); an "after receiving" hook keeps an inspection step possible.
- Open decisions: partial receipt (recommended: split into received + still expected shipment, or note only),
  restocking returned items as part of receiving, whether unconfirmed return requests are listed as expected.

#### Status "Checked" (decided and built 2026-12-09)

Carrier status updates mark incoming shipments `delivered` although the shop has not processed them yet. New status
`checked` (title "Checked"): the shop checked the parcel and its contents, a manual step.

- Only for incoming shipments (`Shipment::supports_check()` = `is_incoming()`): not selectable for outgoing shipments,
  `set_status( 'checked' )` maps to `delivered` there; excluded from the label automation and default status settings.
- Treated as delivered: `has_status( 'delivered' )` (and arrays containing `delivered`) is true for checked
  shipments, so existing checks of Shiptastic, Pro, Germanized and extensions keep working (needs refund, order
  return status "returned", is shipped, emails). Part of `wc_stc_get_shipment_sent_statuses()`.
- Always passes delivered: checking a shipment which was not delivered before (e.g. handed over in person) runs the
  hooks of `{from}_to_delivered` first, then `delivered_to_checked` (one save), so delivered hooks (e.g. the
  customer email "return delivered", Germanized's legacy hooks) run once for each delivered shipment.
- Helpers: `is_checked()`, `needs_check()` (incoming, delivered, not checked = the receiving list).
- Carriers never move a checked shipment back (`update_remote_status()`; the scheduled pull only queries
  shipped/ready-for-shipping shipments anyway, DPD's push updates went through it).
- Set by: the "Checked" row action of the returns/inbound tables (formerly "Delivered"/"Received", key `received`
  kept for the screen options), the bulk action "Change status to checked", linking a refund to a return (formerly
  delivered, filter `woocommerce_shiptastic_set_return_to_delivered_on_refund` kept), creating an inbound shipment as
  received (order shipments app), later the receiving screen.
- Inbound shipments: received = checked (order inbound status, received quantities, sending back, the email
  "items received" on `delivered_to_checked`, also for parcels dropped off in person). The status title "Received"
  for delivered inbound shipments was removed (delivered = the carrier's delivery).
- Email notifications registered for `return/inbound delivered_to_checked` (no return email yet).
- Compatibility: REST/webhooks/exports return the new status value `checked` (changelog note for external systems
  expecting `delivered`); queries filtering by `status => delivered` do not include checked shipments (core: only the
  review notice, simple shipments). Existing delivered returns are not migrated: they keep counting as processed.
- Later: optional automatic refunds of checked returns (setting, existing `create_refund()`).

#### Partial receipts, escalation, refund & restock (decided 2026-12-09, not built yet)

No "partially checked" status: shipments have no partial statuses (partial statuses exist on order level only and are
derived from the shipments), a partial receipt is a split. One escalation status "On hold" instead.

- **Check per item** (receiving tool step): quantities per shipment item as OK (restockable), damaged (received, not
  restockable as new), missing (not in the parcel), plus wrong item (note). Stored on the shipment items, with a note,
  checked by (user) and date on the shipment. Photos (damage claims) later.
- **Outcome**:
  - All OK: `checked`, continue with refund & restock (returns) or release sending back (inbound).
  - Missing items, chosen per shipment: "still expected" splits the missing quantity into a new shipment of the same
    type which stays expected (shipped, no tracking), the checked part continues (order return status "partially
    returned" exists already); "not returned" removes the missing quantity (items count as not returned, returnable
    again).
  - Damaged items or unclear cases: escalate (decided: damaged items always escalate by default, no direct accept).
- **Status `on-hold` ("On hold")** for incoming shipments, decided over a flag on delivered shipments:
  - The parcel arrived but someone has to decide (customer service, shop owner): reason (damaged, missing, wrong
    item, other) + note.
  - Visible/filterable: returns/inbound tables, the receiving tool (tab "Needs decision"), the order shipments app.
  - Not treated as delivered (unlike `checked`): `needs_refund()` is false, refund automation cannot run.
    Passes the delivered hooks once (the parcel arrived), like `checked`. Carrier status updates never change it.
  - Resolutions, each ending in `checked` (or a split into checked + still expected): accept (full refund, damaged
    units not restocked), accept with a deduction (partial refund, reduced amount per item, reason within the refund),
    reject items (no refund for them; sending them back to the customer needs outgoing shipments of items shipped
    before, not supported yet: recorded as "returned to customer" only, later), still expected / not returned
    (missing items, as above).
  - Inbound shipments use the same route (e.g. a device sent in without its charger): the resolution releases sending
    back instead of refunding.
- **Refund & restock** (one step, returns):
  - Refund per item: accepted quantities, optional deduction, minus return costs; amount previewed before
    confirming; through the payment gateway if supported, otherwise a manual refund (as today). Builds on
    `ReturnShipment::create_refund()` (per item quantities/amounts instead of all items).
  - Restock per item: only OK units by default, adjustable per item. The refund is created with `restock_items` false,
    OK quantities are restocked via WooCommerce's `wc_restock_refunded_items()` (per item quantities, keeps
    `_reduced_stock` / `_restock_refunded_items` of the order items correct, no double restocking).
  - Permissions (decided): refunds through the payment gateway within the app for admins and shop managers only
    (`manage_woocommerce`, filterable); others may check, escalate and restock.
  - Settings: restock OK items by default (on); later automatic refunds of checked returns without issues.
  - The existing refund dialog of the admin keeps working (refunds all items of checked returns).

#### Revised after the reviews (2026-12-09, decided)

Two independent reviews (process/UX, refunds/stock) changed the design; decisions:

- **Hybrid refund**: OK units are restocked when checking (everyone, works offline). The refund step follows in the
  app for admins/shop managers while online only (`manage_woocommerce`); otherwise the refund happens later in
  wp-admin (order screen, returns table) or by automation.
- **On hold is resolved in wp-admin**: decision panel within the order shipments box, "On hold" view of the returns
  table (customer service). The app lists on-hold shipments read-only.
- **Warehouse records facts, customer service decides**: the app offers Checked (all OK), missing → still expected
  (default: split), On hold (anything else, reason + note). "Not returned", deductions, rejections: wp-admin.
- **Parcels without a prepared return** (v1): scanning an order number offers "Create return and check it";
  requested returns are expected and confirmed implicitly when checked. A scan hitting a checked shipment shows
  "already checked on <date> by <user>".
- **Partial acceptance splits the return**: rejected units move to their own return (status rejected), so each
  return's items match its refund (one refund per return stays).
- **Split parts**: parent reference (`_split_from`), shipment title "Rest of #123", no tracking/label (stays on the
  checked part), status shipped (still expected); scanning the parent's tracking/order number finds the open part.
  Return costs stay on the first part.
- **Receiving list**: segments Expected (processing, ready for shipping, shipped, requested), Arrived (delivered =
  needs check), On hold.
- **Checklist**: a receiving mode of the item checklist (OK/damaged counts, over-quantity and unknown codes as
  "unexpected item" lines), not the pick/pack checklist as is.
- **Restock**: per return item, capped: min(OK qty, `_reduced_stock` of the order item, item qty - already
  restocked); recorded as `_restocked_qty` per return item (safe to retry); via `wc_restock_refunded_items()` with
  per item quantities (fresh order object); not stock-managed / stock never reduced is reported, not silently
  skipped. Refunds created by the receiving flow use `restock_items` false. Warehouse: WooCommerce stock is per
  product (no per-warehouse stock yet).
- **Refund correctness** (fixes of the existing refund sync, `Order::sync_returns_with_refunds()`):
  - refunds created for a return carry `_shiptastic_return_id` (set within `woocommerce_create_refund`, before
    saving): linked to that return only, never re-matched by the sync;
  - refund quantities are negative within `get_refunds_map()` (bug: a refund of 2 units linked one return of 1 only);
  - the sync never changes the status of on-hold returns (links only);
  - only our own `woocommerce_create_refund` callback is removed (not all at priority 9999);
  - amounts: the last units of a line refund the remainder (no rounding drift), capped by the remaining refund amount;
    deductions are gross and split into net/tax by the item's tax ratio;
  - refund total <= 0 (free items, return costs/deductions >= value): "refund waived" (meta), `needs_refund()` false;
  - idempotency: request key stored on the refund (`_stc_refund_request_key`) and a pending marker on the return;
    retries reconcile, never create a second refund; gateway refunds never queued offline.
- **Emails**: inbound "items received" also on `on-hold_to_checked`.
- **Not in v1**: bundles/composites (child items) are refunded/restocked as WooCommerce does for the container only
  (documented), shipping is never refunded, photos, B-stock, sending rejected items back.

#### Built (2026-12-09, uncommitted)

- Core: `Receiving` (lists, find, check, split, resolve, create_return, restock bookkeeping), status `on-hold`,
  `ReturnShipment::get_refund_preview()` / `create_refund()` (per item, deductions, request key, lock, re-check after
  the lock, refuses returns not arrived/waived) / `restock_items()`, refund waived, refund sync rewritten
  (`Order::sync_returns_with_refunds()`), `ShipmentQuery` date queries fixed (used `wp_posts.post_date` before).
- No double restocks: units restocked when checking are recorded per order item (`_stc_restocked_before_refund`);
  refunds of WooCommerce restocking items (`woocommerce_can_restock_refunded_items`) skip them, refunds of returns
  restock via the return (OK units only, `_restocked_qty`).
- Rejected after checking (`_resolution` rejected, status rejected): counts as finished (returned/received);
  "not returned" (`_resolution` not_returned): does not count at all (items returnable/needed again).
- Delivered hooks run once per incoming shipment (`_delivered_hooks_fired`), also after being kept expected.
- Arrived list: delivered shipments created up to 30 days before receiving was used first
  (`woocommerce_shiptastic_receiving_since`); expected newest first, arrived/on hold oldest first.
- REST `wc/v3/shiptastic/fulfillment/receiving` (lists, find, item, check, orders/{id}/return, refund preview/refund),
  order shipments app: check results, decision panel (accept computed, reject, still expected, not returned) and
  `shipments/{id}/resolve`.
- App: receiving tab (scan field, keyboard wedge scanners anywhere incl. routing by mode, Enter never triggers the
  focused button), check sheet (OK/damaged steppers, damaged takes OK units, unexpected items by scan or name,
  "Problem with this parcel?" incl. putting all-OK parcels on hold, confirmation before discarding counts), result,
  refund (admins/shop managers, online), happy path closes automatically with a notice. **Online only in v1** (finding
  parcels is a server search); offline queueing of checks later.
- Settings: Returns → Receiving → restock OK units by default.
- Reviews: process/UX and refund/stock reviews of the plan, code and UI/UX reviews of the build; findings applied.
- Open: POT strings.

#### Email, photos, automatic refunds, decisions per unit (2026-12-10, uncommitted)

- Email "Order return checked" (`customer_return_shipment_checked`, on delivered/on-hold to checked of returns checked
  within receiving): items accepted, items rejected (contact follows), items still expected, refund (refunded amount,
  in progress, follows). Replaces "return delivered" in case a return is checked right away.
- Photos: per parcel or per issue (damaged unit), shrunk in the browser (1600px JPEG), stored within the protected
  upload directory (`_check_photos`), served to users able to edit orders only (`action=wc-stc-check-photo`).
- Automatic refunds (Returns → Receiving: toggle, optional limit): checked returns (incl. decided ones) refunded via
  the payment gateway in the background (Action Scheduler, request key `auto-{id}`), gateways without automatic refunds
  are skipped, failures noted within the order (`_auto_refund_error`). Status shown within the app and the order.
- Issues per unit (`_check_issues`): each damaged unit (note, photos entered while checking), missing unit (hold) and
  unexpected item line is an issue with its own decision: damaged → accept (refund, no restock), accept and restock,
  reject (no refund); missing → still expected, not returned; unexpected → noted. Deductions per accepted unit
  (refund). "Accept all" lifts the hold (defaults). `Receiving::resolve_issues()`, quantities via `resolve()`.
- Deciding: admins/shop managers (`manage_woocommerce`, filter `woocommerce_shiptastic_receiving_user_can_decide`),
  within the app (on hold sheet) and the order shipments box.
- Unexpected items: keep or dispose, send back to the customer (order note, "Return checked" email), belongs to another
  order (order number, notes within both orders). "Accept all" keeps them.
- Decisions right while checking (app, admins/shop managers): a decision per damaged unit/unexpected item; complete
  decisions skip the hold (`check( decisions )`, `prepare_decisions()` / `apply_decisions()`).
- Still expected parts: "Mark as not returned" (app, order screen; `mark_not_returned()`), reminder email "Return items
  missing" after X days and closing after X more days (Returns → Receiving, daily action, off by default).
- UI: decisions beneath their item (unit labels), compact rows (select + reserved detail field, no jumps) in the order
  screen and the app; app URLs `&tab=receiving&shipment={id}` (rendered open while loading, no overview flash).

## 1. Goals (original brief)

- **One loop**: a single, regularly synced, FIFO queue of orders that are ready to ship. All workflows work on this queue,
  and multiple users work on the same queue simultaneously. Orders currently being fulfilled are **locked** so no other
  user/worker can fulfill them at the same time.
- An order may pass through **several workflows** (e.g. "Pick & Pack" by one user, later "DHL Labels" by another).
  It stays in the queue until it is shipped; it is only unavailable while locked by someone else.
- **Warehouses & locations**: warehouses may belong to a **group** (= physical location). Splitting happens per
  location in the **shipping packages** (cart → shipping lines → shipments): warehouses of the same group ship together,
  an ungrouped warehouse is a location of its own, products without a warehouse form the default location.
  A shipment may contain items of multiple warehouses. Workflows can be filtered to one or more locations/warehouses.
- **Backorders**: backordered units are never put into shipments automatically, users are warned (see §3.7).
- **Storage locations**: a per-warehouse location schema defines how locations are sorted for picking (see §3.8).
- **Batch picking** is part of v1.
- **Offline by default**: every step works offline unless it needs external server data (carrier APIs, documents).
- **Workflows**: users create/edit multiple workflows. A workflow = *filters* (which orders, e.g. shipping provider/method)
  + *ordered steps* (Pick, Pack, Create labels, Print documents, custom). Steps may run in the background and only
  surface on errors; a workflow made only of background-capable steps runs fully in the background.
- **Actions**: registrable by third parties. Each declares a *phase* (before queue / per item / after queue) and a
  *scope* (order or shipment). Shipments get created (auto or manual) first, then per-shipment steps run.
- **UI**: a SPA, fast, mobile/touch-first, drag & drop, works **offline** and syncs. Uses the WP Interactivity API so
  PHP hooks/filters can change the markup (especially per-action views). Does not load wp-admin scripts/styles
  (custom `Scripts` loader). DataViews/DataForm serves as visual reference:
  https://wordpress.github.io/gutenberg/?path=/docs/dataviews-dataform--docs

---

## 2. Current state (branch `fulfillments`)

What exists:

- Tables `stc_bulk_fulfillments(+meta)`, `stc_bulk_fulfillment_orders(+meta)`, `stc_warehouses(+meta)`.
- `BulkFulfillment` = a *batch*: on `initialize()` it copies matching orders (shipping status filter, date range)
  into `bulk_fulfillment_orders` in pages of 50. Navigation is prev/next by row id.
- `BulkFulfillmentOrder` builds an *action loop* per order (order-scope actions first, then shipment-scope actions
  expanded per shipment, with `must_run_before` dependencies injected). Step state is stored as JSON in `action_data`.
- Actions: `CreateShipments` (most complete: client-side shipment editing, DnD, bin packing via binpackingjs),
  `Pick` and `Pack` (stubs).
- UI: standalone page `admin.php?page=wc-shiptastic-fulfillment` rendered outside the wp-admin chrome, own script
  loader (`Scripts`, `FulfillmentScripts`, `FulfillmentScriptModules`), iAPI store `shiptastic/fulfillments`,
  iAPI router navigation between orders/actions. Saving goes through admin-ajax (`save_bulk_fulfillment`), which returns
  the full HTML of the next step. Local drafts are kept in `localStorage`.
- `Rest/BulkFulfillmentsController` (wc/v3/bulk-fulfillments) is a skeleton.

Where the current model doesn't fit the goals:

| Goal | Current | Gap |
|---|---|---|
| One shared, synced loop | One snapshot per batch, built once | No sync; same order can be in several batches; FIFO by row id, not by order date |
| Locking | `locked_by`/`date_locked` columns only | No claim/release/expiry logic |
| Workflows (reusable definitions) | Filters/actions live on the batch | No separation between workflow *definition* and *execution* |
| Background steps | Not implemented | No runner, no error inbox |
| Run phases (before/after queue) | Declared in `get_supported_run_contexts()` but unused | — |
| Offline | `localStorage` draft for the current order | Each step needs a server HTML round-trip; no outbox, no prefetch, no SW |
| Single transport | admin-ajax + half REST + placeholder `my-plugin/v1` endpoint | Should be one REST API |

Smaller bugs noticed while reading (to fix during refactor):

- `FulfillmentAction` uses `self::get_supported_types()` / `self::get_supported_contexts()` /
  `self::get_supported_run_contexts()` — needs `static::`, otherwise subclass overrides are ignored.
- `Factory::get_bulk_fulfillment()` reads cache group `bulk-fulfillment` but writes `bulk-fulfillments`.
- `BulkFulfillmentOrder` imports `Vendidero\Germanized\Shipments\Order` (should be `Vendidero\Shiptastic\Order`).
- `BulkFulfillmentsController::prepare_fulfillment()` calls a non-existent `BulkFulfillment::get_current_action()`.
- `Ajax::save_bulk_fulfillment()` silently returns (no response) on `WP_Error`; there is no lock/ownership check.

---

## 3. Target architecture

### 3.1 Data model (replaces the bulk_fulfillment tables)

```
stc_fulfillment_queue            -- THE loop: one row per (order, package) that is (or was recently) ready to ship
  queue_id            PK
  order_id
  package_key         {location}|{shipping method id}, e.g. "nord|flat_rate:1" ('' location = default location)
  location            location of the package (group or ungrouped warehouse name, '' = default location)
  UNIQUE (order_id, package_key)
  date_queued_gmt     FIFO key (date paid, fallback date created)
  status              pending | locked | error | done | removed
  is_stale            1 = lost its eligibility while locked (e.g. order cancelled during fulfillment)
                      (done = order shipped / no longer needs fulfillment; NOT "a workflow finished")
  workflow_id         workflow of the current lock holder (0 = not locked); informational only
  locked_by           user id (scheduled/background runs: the configured run-as admin, see §3.4)
  lock_source         interactive | background | scheduled
  lock_token          random token for the claim (used for idempotent writes)
  lock_expires_gmt    lock TTL, extended via heartbeat
  version             int, ++ on every write (optimistic concurrency for offline sync)
  last_error          text
  -- denormalized filter columns, refreshed on sync, so claiming is pure SQL:
  shipping_provider, shipping_method, country, item_count, weight, has_backorders
  (weight = content weight without packaging, store weight unit, recomputed on each sync of the order — e.g. for
  "small parcels" / "freight" workflows; item_count e.g. for "single-item orders" workflows)
  KEY (status, location, date_queued_gmt), KEY (workflow_id, status), KEY (lock_expires_gmt)

stc_fulfillment_workflows        -- definitions
  workflow_id, name, status (active|inactive), priority, mode (interactive|background),
  filters (json), steps (json: [{action, scope, phase, settings}]), date_created/modified
  (+ meta table)

stc_fulfillment_steps            -- per-ORDER action state (replaces action_data JSON); shared across workflows
  step_log_id, queue_id, action, shipment_id (0 for order scope),
  status (open|done|error|skipped), data (json),
  workflow_id + user_id (who did it, for audit), date_done_gmt, error
  UNIQUE (queue_id, action, shipment_id)
```

Step state is keyed by **action**, not by workflow step: if workflow A already ran `create_shipments` for an order,
workflow B sees it as done and skips it (unless the action is repeatable, see §3.5). Shipment-scope state is keyed by
shipment, so a shipment added later (e.g. partial shipping) gets its own open steps.

Notes:
- Denormalized filter columns are the key to performance: claiming the next N orders for a workflow is a single indexed
  `UPDATE … WHERE status='pending' AND <filters> ORDER BY date_queued_gmt LIMIT N`, without loading WC orders.
  Filters that cannot be expressed in SQL are allowed (filter hook) but evaluated in PHP after claiming; non-matching
  rows are released immediately.
- **Queue unit = order × package** (shipping line). The location split itself happens earlier in the shipping
  packages (§3.6); the queue just mirrors the packages. Locks are per row, so two packages of one order can be
  fulfilled by different users/workflows at the same time.
  - Each queue item only "sees" its package's items: `create_shipments` only offers/packs those.
  - A queue item is `done` when its package is fully shipped; the order is shipped when all its queue items are.

### 3.2 Queue sync

- **Event-driven upsert**: hook into order status/payment changes, shipment create/status changes, order edits
  → recompute eligibility + denormalized columns for that order (deferred to shutdown/Action Scheduler to keep
  checkout fast).
- **Periodic reconcile** (Action Scheduler, e.g. every 5 min + on app open if stale): cursor over orders modified since
  last run; insert new eligible orders, mark no-longer-eligible ones `removed` (unless locked → flag for the user).
- Eligibility = filterable (`woocommerce_shiptastic_fulfillment_order_is_eligible`), default: paid statuses + shipping
  status in `not-shipped | partially-shipped | ready-for-shipping`, has shippable items.
- Retention: purge `done/removed` rows after X days.

### 3.3 Locking

- A lock belongs to a **user/device session**, not to a workflow. Many users claim from the same queue in parallel;
  the atomic UPDATE guarantees each order is handed to exactly one of them at a time.
- `claim( workflow, n )`: atomic UPDATE setting `status=locked, workflow_id, locked_by, lock_token, lock_expires_gmt`
  on the next N `pending` rows that match the workflow's filters **and still have open steps for that workflow**
  (subquery/anti-join on `stc_fulfillment_steps`); returns the claimed rows. Expired locks are claimable again.
- **Defaults** (filterable + setting):
  - Lock TTL **30 min**. Heartbeat every **2 min** while online resets expiry to now + 30 min for all items the
    device holds. Covers short offline periods (up to ~30 min after the last heartbeat) while an abandoned tab blocks
    orders for at most 30 min.
  - Claim window **10** queue items per device (item-by-item workflows); refill (claim 10 more) when **5** are left.
    At ~1–2 min per order, 10 items ≈ the TTL, so a device never holds more than it can finish offline. Payload is
    ~5–20 KB JSON per item + small thumbnails → cheap to prefetch on mobile; larger windows would mostly block
    other users.
  - Batch picking: batch size **20** (per-workflow setting, max 50); same TTL/heartbeat.
  - Background/scheduled runs: claim chunks of **25**, lock TTL 10 min, released after each chunk.
- `release( queue_id, token )` on skip/close **and when the workflow's last step finishes**: status goes back to
  `pending` (other workflows can pick it up), or `done` if the order is now fully shipped.
- All writes for a queue item require a matching `lock_token` (or a still-valid re-claim) and the expected `version`;
  otherwise → 409 conflict, the client shows the conflict and refetches.
- Admin can force-unlock from the queue overview.

### 3.4 Workflows

- CRUD via REST, UI built with the same SPA (list + DataForm-like editor).
- Filters: warehouse(s) (multi-select; most workflows will be per warehouse), shipping provider, country/zone, item count/weight ranges, order date,
  custom (filter hook registering extra filter types with SQL + PHP evaluators).
- Steps: ordered list of actions with per-action settings (schema provided by the action → rendered as a form).
- An order matching several workflows can go through all of them, one at a time (whoever claims it first holds the
  lock). A workflow only claims orders that still have open steps for it, so finished orders don't reappear.
- `priority` decides the order in which the background runner processes workflows.
- **Schedules**: background-only workflows can run on a schedule (interval, e.g. every 15 min, or fixed times, e.g.
  daily 13:30 before carrier pickup), via Action Scheduler.
  - **Run as admin**: a "run as" user setting (default: the admin who saved the workflow; must have
    `manage_woocommerce`). The job calls `wp_set_current_user()` for that user, re-checks the capability at run time
    (if missing → skip run + admin notice). Audit/step log records the user + `lock_source = scheduled`.
  - One run per workflow at a time (unique AS action), processed in chunks of 25 queue items per AS job, re-queued
    until no matching items are left — avoids timeouts and keeps lock contention low.
- **Error handling** (per-workflow setting `on_error`, applies to **scheduled runs only**):
  - `continue` (default for scheduled workflows): the failed item is marked `error` (lock released, step log keeps the
    error) and lands in the exception inbox; the run continues with the next item. Optional summary notification
    (admin notice + e-mail digest) after the run if errors occurred.
  - `stop`: the run halts at the first failed item; remaining items stay `pending`; the schedule is paused until an
    admin resolves the error and resumes; admin notice + e-mail immediately.
  - **Runs with a user present** (interactive steps, or background steps started from the UI) never fail silently,
    regardless of `on_error`: the run stops at the failed item and shows the error to the user, who can fix + retry,
    skip the item (→ `error`/exception inbox) or abort. Background steps started from the UI keep processing other
    items only after the user chose "skip".
- **Dependencies are auto-injected**: when a workflow claims an order and a step's `requires` are not done yet (by any
  workflow), the required actions are prepended to that order's step list. Most actions require `create_shipments`,
  so a "DHL Labels" workflow claiming an order without shipments creates them first.
  - The injected step's mode follows the workflow configuration: if the workflow lists `create_shipments` explicitly,
    its settings/mode (background = auto by packaging rules, interactive = manual editor) are used; otherwise a
    workflow-level default ("create missing shipments: automatically | manually") applies.
  - Injected steps that run in the background only surface in the UI on error (e.g. items don't fit any packaging),
    falling back to the interactive editor for that order.
  - The editor shows injected dependencies as implicit (greyed) steps so users see what will happen.
- Validation on save: dependencies (`requires`) satisfied, scope/phase supported, background-only workflow only if every
  step supports background mode.

### 3.5 Actions API

```php
abstract class FulfillmentAction {
    static function get_name(): string;
    static function get_title(): string;
    static function get_description(): string;
    static function get_scopes(): array;          // ['order'] | ['shipment'] | both
    static function get_phases(): array;          // ['before_queue', 'item', 'after_queue']
    static function get_modes(): array;           // ['interactive', 'background']
    static function get_requires(): array;        // default ['create_shipments']; satisfied if done by ANY workflow,
                                                  // otherwise auto-injected before this step (see §3.4)
    static function is_repeatable(): bool;        // default false: done state is shared across workflows; true = runs each time (e.g. print)
    static function requires_network(): bool;     // default false (offline-capable); true for carrier APIs, documents
    static function get_settings_schema(): array; // JSON-schema-ish, drives the workflow editor form

    function run( StepContext $ctx ): StepResult;                 // background mode
    function get_view_data( StepContext $ctx ): array;            // interactive: JSON payload for the client
    function process( StepContext $ctx, array $data ): StepResult;// interactive: submit
    static function get_template(): string;                       // iAPI markup (server-rendered once per app load)
    static function get_script_module(): ?string;                 // optional iAPI store module for this action
}
```

- Registration: `woocommerce_shiptastic_fulfillment_actions` filter (name ⇒ class); third parties ship their own
  template + script module, which the SPA shell loads.
- Phases:
  - `before_queue`: runs once over the claimed batch (e.g. **pick list / wave picking** aggregated across orders).
  - `item`: per order or per shipment (create shipments, pack, label, documents).
  - `after_queue`: once over the finished batch (e.g. **print all labels as one PDF**, carrier manifest/close-out).
- **Batch picking (v1)** — `pick` supports two phases:
  - `item` phase: pick per order (simple stores, small batches).
  - `before_queue` phase: after claiming a batch (e.g. 20 queue items of one warehouse), build one **pick list**
    aggregated by product (sum of quantities across all orders), sorted by pick sequence (§3.8, fallback: SKU). The picker walks once through the warehouse, confirms each line by
    tap or scan.
  - **Sort to orders**: after picking, the run continues per order (pack step); the pack view shows which picked units
    belong to which order (optionally a tote/bin number assigned per order at claim time, printed on the pick list).
  - ✅ Short picks within a run: leave the missing units out of the shipment (Edit shipments), the pick step reopens
    with the new totals. Once the shipped part left the package, the units left out are a package of their own
    again (its step log is reset, `QueueSync`), fulfilled by the next run.
  - **Short picks**: a line picked with less than the required quantity → affected orders are marked (`error` with
    reason "short pick"), released from the batch and land in the exception inbox; the rest continues.
  - Pick state is stored per queue item (step log), so a batch-picked order counts as picked for any later workflow.
- Built-in actions (v1): `create_shipments` (auto by packaging rules or manual), `pick` (per order or batch), `pack` (scan-to-verify),
  `create_label`, `print_documents` (label/packing slip/invoice via existing attachment/document APIs),
  `mark_shipped`.
- Background runner: Action Scheduler job per chunk of queue items; on error writes `last_error`, sets status
  `error` and behaves according to §3.4 (scheduled: per-workflow `on_error`; user present: always surfaced). Items in
  `error` show up in the **exception inbox**, where a user resolves them interactively and resumes.

### 3.6 Warehouses, locations & shipping packages (implemented in milestone 1)

- **Model**: warehouses and **warehouse groups** live in `stc_warehouses` (groups have `type = group`). A warehouse
  references its group by name (`_group` meta). The **location** of a warehouse is its group, or the warehouse itself
  if ungrouped (or the group was deleted). Products without (an existing) warehouse belong to the **default location**
  (`''`, shipper address, global settings).
- **Location settings**: backorder handling (§3.7) on the group or an ungrouped warehouse. **Sender address**: only
  groups may override it (toggle "Custom address" + address fields); ungrouped warehouses and the default location
  always use the shipper address. The storage location schema (§3.8) is a *warehouse* setting, not a location setting.
- **UI**: Pick & Pack → Warehouses: group list (title, warehouse count), warehouse list (title, type, group), global
  backorder default; edit page per group/warehouse (`admin.php?page=shipment-warehouse&warehouse={id}`). Grouped
  warehouses link to their group for location settings.
- **Cart**: `split_cart_packages()` splits by **location** first, then the existing "ship separately via provider" split
  runs *inside* each location package. Package key = location + provider (e.g. `nord`, `nord:dhl`, `berlin`, `:dhl`).
  Packages get a `location` key; coupons are kept for location packages, removed for provider packages (as before).
- **Checkout**: `MethodHelper::register_rate_meta()` stores `_packaged_items` (now summing quantities of the same product
  across cart items) and `_location`; Woo copies rate meta onto the shipping line.
- **Orders**: `Order::get_packages()` splits each shipping line package by location: lines with `_packaged_items` use the
  line's `_location`; otherwise (admin/REST/legacy orders) items are split by product location
  (`Order::split_items_by_location()`, filterable). Package keys: `{method_id}` or `{method_id}@{location}`.
- **Shipments**: `location` prop (column `shipment_location`, `ShipmentQuery` arg `location`) set from the package;
  shipments created without explicit location derive it from their items (mixed locations → default).
  Each **shipment item** stores its `warehouse` (snapshot of the product warehouse), so a shipment can contain items of
  several warehouses: `Shipment::get_warehouses()`. Sender address comes from the shipment's location if it has an address.

### 3.7 Backorders (implemented — warnings only)

1. **Record** the backordered quantity per order item when Woo reduces stock, in our own meta `_stc_backordered_qty`
   (Woo's `Backordered` meta key is translated and unreliable to read back). Restoring stock (e.g. cancelled order)
   clears it.
2. **Backordered units are never added by default**: automatic packing/shipment creation, "Create shipment(s)" and
   "Sync items" (and `wc_stc_create_shipment()` / REST without explicit items) leave them out. After creating/syncing
   shipments in the order screen, a warning lists the units left out. Users add them manually (raise the quantity
   within a shipment or "Add item", where they are labelled "(n on backorder)"); a later sync keeps them.
3. **No automatic release ("refill")** and **no hold handling**: allocating restocked units to orders is a stock
   management concern for Woo core, not Shiptastic (decided against it). As backorders are never released
   automatically, a "hold until complete" setting would block packages forever, so it was removed as well (global,
   location and per-order settings). Integrations may adjust the quantity via the filter
   `woocommerce_shiptastic_order_item_backordered_quantity`.
4. Fulfillment queue (later): show packages with backordered units with a warning; do not hold them.

### 3.8 Storage locations (implemented)

- **Per-warehouse schema** (not per group — storage locations are physically inside a warehouse), edited on the
  warehouse page (`Warehouse\LocationSchema`, stored in `_location_schema`):
  - separator (default `-`) and an ordered list of **levels** (e.g. Zone → Aisle → Rack → Bin), each with type
    *Number*, *Letters* or *List*, direction asc/desc and **Snake** (reverse the direction for every
    other value of the previous level, e.g. aisle 1 front→back, aisle 2 back→front).
  - **List orders**: one drag & drop table per List level ("Order: Zone", "Order: Floor"), created/renamed live
    while editing the levels. New warehouses default to Aisle + Rack (snake).
  - **Overrides**: location → "sort like" another location (for spots outside the pattern).
  - **Preview** (not saved, re-rendered via AJAX from the unsaved settings on every change):
    - *Walking path*: numbered order of example codes generated from the levels (2 × 3 × 2 × 1 grid) plus entered codes
      (highlighted) — shows direction and snake at a glance; no products are loaded.
- **Pick sequence**: each level is encoded as a fixed-width 6-digit segment (descending/snake = reversed, unknown values
  = 999999 → sorted last, missing trailing levels = 0 → first within their parent). Without levels: natural sort.
  Sequences are plain strings, sortable in SQL.
- **Products**: "Storage location" field next to the warehouse select (variations may override, otherwise inherit the
  parent location); validated against the schema on save (error notice, stored anyway). Also fixed: the product
  warehouse select was never saved.
- **No lookup table** (decided against it): pick sequences are computed on demand from product meta + schema, so they
  can never be stale (imports/direct DB writes) and schema changes apply immediately. Pick lists load their products
  anyway; sorting is a few string operations per product. Zone-based selection in SQL (later) will use denormalized
  columns on the fulfillment queue rows instead (§3.1).
- **API**: `StorageLocations::sort_product_ids()` (warehouse order, then pick sequence, products without location last),
  `get_product_locations()`, `Warehouse::get_pick_sequence()` / `validate_location_code()`. Invalid codes are reported
  when saving a product (no bulk check of existing product locations in the settings — decided against it).
- Later: zone picking (split pick lists per zone/first level), several locations per product.

### 3.9 REST API (single transport, replaces admin-ajax)

Namespace `wc/v3/shiptastic/fulfillment` (or own `shiptastic/v1`):

- `GET/POST/PUT/DELETE workflows`
- `GET queue` (overview: counts per status/workflow, paginated items)
- `POST workflows/{id}/claim` → claimed items incl. full view payloads (enables prefetch/offline)
- `POST queue/{id}/heartbeat`, `POST queue/{id}/release`
- `POST queue/{id}/steps/{step}` → submit step data (`lock_token`, `version`, `idempotency_key`)
- `POST batch` → replay many queued mutations in one request (offline sync)
- nonce refresh → WordPress core `admin-ajax.php?action=rest-nonce` (REST routes are unauthenticated with an expired nonce)

### 3.10 SPA / UI

- **Shell**: one HTML document (existing standalone page + own script loader). Server renders, once per load, the shell
  plus all action templates (`<template>` per action, with iAPI directives, filterable via PHP hooks). After that,
  moving between orders/steps is **client-side state change only** — no HTML round-trip. This is what makes offline
  and instant navigation possible while keeping PHP-side extensibility of the markup.
  (Today every step re-fetches full HTML via the iAPI router; the router can still be used for the coarse screens
  — queue overview, workflow editor, run view — but not per order/step.)
- **Screens**: Queue overview → Workflow list/editor → Run (claimed batch; current order; step view) → Exception inbox.
- **Look**: mimic DataViews/DataForm styling (list/grid/table layouts, filters, fields) with our own CSS; do **not**
  import `@wordpress/dataviews` (React) — too heavy for this app.
- **Input**: touch targets ≥ 44px, swipe for next/prev/skip, DnD for items between shipments (existing), barcode scanner
  support (keyboard-wedge scanners: global key buffer, match SKU/GTIN `globalUniqueId`) for pick/pack verification.
- **Performance budget**: shell + core store < ~50 kB gz JS, no wp-admin CSS; payload per order JSON only.

### 3.11 Offline & sync

- **Storage**: IndexedDB (replaces `localStorage`): claimed queue items + view payloads, packaging list, outbox.
- **Prefetch**: claim current + next N (configurable) so the next orders are available without network.
- **Outbox**: every mutation is stored with `idempotency_key`, `lock_token`, base `version`; replayed via `POST batch`
  when online (`online` event + periodic retry). Server dedupes by idempotency key so retries never create duplicate
  shipments.
- **Temp IDs**: shipments created offline get client UUIDs; server returns the id mapping on sync.
- **Conflicts**: `version` mismatch / lost lock → mark item conflicted, show diff/"reload from server" choice.
- **Offline is the default**: every step works offline unless `requires_network()` is true. Offline-capable in v1:
  create shipments (manual editor; auto packing runs client-side via binpackingjs, the result is synced), pick
  (per order and batch), pack, skip/notes. Requires network: label creation, document generation/printing, anything
  calling carrier or third-party APIs.
- **Network steps while offline**: the order's offline steps are completed and queued in the outbox; the network
  steps are marked "waiting for connection" and the user moves on to the next order. Once online the outbox is
  replayed, then the network steps run — in the background if the action supports it (errors → exception inbox),
  otherwise the order is shown again in a "ready to finish" list.
- **Locks while offline**: 30 min TTL after the last heartbeat (§3.3); longer offline periods are handled by conflict
  detection rather than longer locks. If a lock expired and someone else claimed the item, sync reports a conflict
  for that item instead of overwriting.
- **Service worker** for the app shell: register it from a URL under `/wp-admin/` (e.g. served by a dedicated endpoint
  with `Content-Type: application/javascript`) so its scope covers the fulfillment page; its fetch handler must only
  handle fulfillment-page/asset/REST requests and pass everything else through untouched.
- Nonces: REST nonce expires (12–24h) → refresh via `POST nonce` before replaying the outbox.

---

## 4. Milestones

1. ✅ **Warehouse packages + backorders** (§3.6, §3.7): warehouse groups/locations + settings UI, cart/order package split,
   shipping line meta, shipment `location` + item `warehouse`, backorder recording + warnings. Valuable on its own (also
   without bulk fulfillment) and the queue depends on it.
2. ✅ **Data model + sync + locking** (PHP only): tables `stc_fulfillment_queue`, `stc_fulfillment_steps`,
   `stc_fulfillment_workflows(+meta)`; classes `BulkFulfillments\Queue` (atomic FIFO claim via single
   `UPDATE … ORDER BY … LIMIT`, heartbeat, verify_lock/version, release, mark_error, reset, expired lock reset),
   `QueueItem`, `QueueSync` (events → Action Scheduler, 5 min reconcile with modification cursor, only while an active
   workflow exists), `StepLog`, `Workflow` + data store. Queue package key = `{location}|{shipping method}`; packages
   come from items not yet in shipments plus shipments not yet shipped. Old `BulkFulfillment(Order)` model, tables,
   data stores, REST controller and AJAX handler removed; the legacy page is no longer loaded — its action classes,
   View and Scripts stay in the repo (unloaded) as source for porting in milestones 3 and 5.
   Open for M3: shipment-scope steps (claim currently checks order-scope step entries only), PHP-evaluated filters.
3. ✅ **Actions API v2 + runner**: `Action` base (scopes, phases, modes, requires, repeatable, requires_network,
   settings schema; `run()` / `get_view_data()` / `process()`), `ActionRegistry` (filter
   `woocommerce_shiptastic_fulfillment_actions`), `Step`/`StepContext`/`StepResult`, `Runner` (step plan with injected
   dependencies + shipment scope expansion, execute until input/error/completion, order scope roll-up for shipment
   steps, `process_chunk()` with scheduled continue/stop and user-started stop-and-keep-locked, `skip()`), `Scheduler`
   (interval/daily schedules in site timezone via single actions, one run at a time, chunks of 25, run as user with
   capability check, pause + admin notice + e-mail, resume). Workflow: paused state, `validate()` (`create_shipments_mode` removed in M5: shipments are edited via the overlay).
   Ported `create_shipments` (per package, background + interactive layout with temp ids), `pick` (sorted pick list,
   short pick error), `pack` (shipment scope, packaging/measures; the status is changed by the separate `mark_ready` step). `Order::create_shipments()`
   can be restricted to a package. §2 bugs are gone with the removed legacy classes.
   Not yet: before/after queue phases are declared but only the item phase is executed (batch picking: M8), templates /
   script modules (M5), e-mail digest for continued scheduled runs, PHP-evaluated claim filters.
4. ✅ **REST API** (§3.9): `Rest\FulfillmentController` under `wc/v3/shiptastic/fulfillment`: workflows CRUD (+ validate,
   run_as = the user who saved last) + `claim` (runs each item until its first interactive step → prefetch payload)
   + `resume`; queue list (+ counts), item (+ steps/log for a workflow), `heartbeat` (token), `run`, `steps/{key}`
   (token, version, data), `release`, `skip`, `reset` (managers); `batch` (queue mutations only, max 50, independent).
   Idempotency via body `idempotency_key` / header `Idempotency-Key` (`BulkFulfillments\Idempotency`, 24 h, replayed
   responses carry `Idempotent-Replayed: true`). Lock errors → 409/403/404, step errors → 200 with `current.status =
   error`. Permissions: fulfill = `edit_shop_orders`, manage = `manage_woocommerce` (filterable). Nonce refresh after
   long offline periods: WordPress core `admin-ajax.php?action=rest-nonce` (a REST route cannot work with an expired
   nonce). The legacy admin-ajax handler was already removed in M2.
5. ✅ **SPA refactor**: `BulkFulfillments\App` (page `admin.php?page=wc-shiptastic-fulfillment`, submenu WooCommerce →
   Fulfillment, standalone document, no wp-admin CSS/JS) replaces the legacy `View` + `admin-fulfillments.js`. Shell
   `includes/admin/views/fulfillment/app.php` + one template per action (`Action::get_template()`, default
   `views/fulfillment/actions/{name}.php`, filter `woocommerce_shiptastic_fulfillment_action_template`; partials
   `partials/check-list.php`, `partials/shipment-fields.php`), processed once via `wp_interactivity_process_directives`.
   Script modules are served unbuilt from `assets/js/fulfillment/` (`app.js` store `shiptastic/fulfillment`, `api.js`
   fetch + nonce refresh, `db.js` IndexedDB kv, `gestures.js` pointer-based swipe (`data-stc-swipe` → `stcswipe`) and
   drag & drop (`data-stc-drag-handle` / `data-stc-drop` → `stcdrop`), `checklist.js` item verification shared by
   pick/pack (scan, swipe right +1 / left −1, steppers, all), `shipments.js` overlay; per action `actions/{name}.js` via
   `Action::get_script_module()` contributing `callbacks.initForm_{name}` / `collect_{name}`).
   **Shipments overlay** (`views/fulfillment/shipments.php`): available during the whole run (button in the order
   header, also in step errors) instead of a create-shipments step — `create_shipments` is background-only (default
   layout by packaging rules, backorders never added automatically). Pool of items not in a shipment (incl.
   backordered units) + shipments; items are added/removed/moved via drag & drop, swipe or steppers; per shipment
   packaging, shipping provider, content weight (empty = calculated) and dimensions (locked while a packaging is
   chosen). Saved via `POST queue/{id}/shipments` (`BulkFulfillments\ShipmentLayout::apply()`), which continues the
   run: changed shipments reopen their shipment-scope steps (+ roll-ups), changed totals reopen order-scope steps of
   actions with `Action::resets_on_shipment_changes()` (pick). Packed (ready-for-shipping) shipments without label
   stay editable and go back to the default status when their items change; shipped/labelled ones are locked
   (filter `woocommerce_shiptastic_fulfillment_can_edit_shipment`). The run payload carries `layout` per item.
   Pack verifies the shipment items (`packed`, error `short_pack`) and shows the packaging + package dimensions to use
   (read-only, "Change" opens the overlay where shipment details are edited).
   "Add shipment" is offered only while items are not part of a shipment (one empty shipment at a time).
   **Back navigation**: done interactive steps of the current order can be reopened (step bar or Back button,
   `POST queue/{id}/steps/{key}/reopen`, `Runner::reopen()`): the log entry becomes `open` and keeps its data, which is
   passed as `view_data.previous` to prefill the form (also after failed submits). Finished orders are released and
   cannot be reopened from the run.
   **Header**: no fixed top bar; a page header following the WordPress admin UI page header (light, breadcrumbs
   "Fulfillment / workflow / #order" — the root navigates back to the overview —, subtitle "Order x of y", actions
   Shipments + Exit). The overlay uses the same light header. Below the WordPress mobile breakpoint (782px) the run
   header collapses to "← #order" with "workflow · Order x of y" as subtitle (Exit only on the overview).
   **Native feel on phones** (2026-12-06, ≤ 781px, larger screens unchanged): installable as a home screen app (web app
   manifest via admin-ajax `stc_fulfillment_manifest`, standalone, icon `assets/icons/fulfillment-app.svg` or the site
   icon, filter `woocommerce_shiptastic_fulfillment_app_manifest`; apple-mobile-web-app tags, theme color = header),
   overview tabs as a bottom tab bar (icons, counts), large title + blurred sticky header, queue statuses as scrollable
   chips (the chosen one scrolled into view), cards/lists inset grouped, workflow cards with actions below the title,
   sheets slide up, sheet footers with 3 actions put the primary one on its own row, chevron back button, pressed
   states instead of hover (`hover: none`), no tap highlight/text selection on controls, no pull-to-refresh, rounded
   controls, scan field without autocorrect/capitalization (`enterkeyhint="done"`).
   **Dark mode** (follows the system, all screen sizes): semantic color tokens (`--stc-color-*`, light values in
   `.stc-fulfillment`, dark palette in `prefers-color-scheme: dark`, shared partials keep their former colors as
   fallbacks for wp-admin), dark theme-color/`color-scheme`. **Sheets on phones** = native page sheets: dimmed app
   behind, rounded top, grabber, round close button (`.stc-sheet-close`, `[data-stc-sheet-close]`), footer Cancel
   buttons hidden (`.stc-sheet-cancel`), slide up; **swipe down to close** (`sheet-gestures.js`, touch events: header
   always, content while scrolled to the top, not on draggable/swipeable items or form fields; released far/fast
   enough it closes via the close button, sheets with unsaved changes (`.is-dirty`) snap back and ask).
   **Confirmations** (`dialog.js`, instead of `window.confirm()`): action sheet on phones, centered dialog otherwise
   (discard changes of shipments/address/workflow, delete workflow); the close actions are generators now
   (`workflowEditor.close()` resolves to whether it closed, the router awaits it).
   **App settings** (2026-12-06, `AppSettings`, option `woocommerce_shiptastic_fulfillment_app_settings`): settings
   which are not workflow specific, global for the shop, changed by managers via the gear of the overview header
   (`settings.php`/`settings.js`: a dialog on larger screens, a sheet on phones; `GET|PUT fulfillment/settings`, PUT
   requires manage_woocommerce). Sections + fields (toggle, choice; `depends` shows a field while a toggle is on) are
   filterable (`woocommerce_shiptastic_fulfillment_app_settings_sections|_fields`). Items: product images (on by
   default, small 40px / large 64px, 48px within the shipments sheet; a box placeholder without an image) within the
   pick/pack lists and the shipments sheet, SKU, weight (`state.itemDisplay`).
   **Run on phones**: the header subtitle (order x of y · address) wraps to two lines instead of the workflow name;
   Back/Put back moved into a more menu (⋯, action sheet via `dialog.js` `actionSheet()`), the primary action gets
   the row; the step list is raised in dark mode.
   **Step navigation** (scales to many steps, e.g. per-shipment label/document steps): "Step x of y" + current step
   title, a segmented progress bar (one segment per interactive step) and a step list on demand (done steps can be
   redone, upcoming ones are disabled; closes on outside click or Escape).
   **Validation**: steps may register `callbacks.validate_{action}()` (client side, nothing is sent while invalid; the
   message and highlighted rows update live). Pick/pack use `callbacks.validateChecklist()` and show "x/y items" + a
   progress bar. The shipments overlay covers the full viewport (content centered at the app width).
   **Queue overview**: skeleton rows while loading (stale responses are ignored), paginated (25 per page, `total`/`pages` + `X-WP-Total`), FIFO like claims, filterable by
   workflow (`workflow_id`: its filters + open steps), open orders per workflow (`open_count`, `open_counts`).
   Styles `assets/css/fulfillment.scss` → `build/static/fulfillment-styles.css`. Screens: overview (workflows, queue
   tabs with counts, reset of exceptions) and run (claim → current order → steps; refill at ≤ 5 left, heartbeat every
   2 min, put back = release + excluded from further claims of the run (`claim` arg `exclude`), back = batch release).
   The current run is stored in IndexedDB and refreshed via `run` after a reload. Errors of interactive steps (e.g.
   short pick) keep the form for corrections; background step errors offer retry / move to exceptions.
   Filters: `woocommerce_shiptastic_fulfillment_app_config`, `…_app_state`; actions `…_app_register_modules`,
   `…_fulfillment_head`, `…_fulfillment_print_footer_scripts`.
   ✅ Relative imports are versioned via the import map (`App::get_versioned_module_urls()`).
5b. ✅ **Automation runs** (`BulkFulfillments\Run`, `RunProcessor`, tables `stc_fulfillment_runs` + `_run_errors`):
   a run automates a whole workflow (all steps support the background) or one automatable step of a workflow
   (`Queue::get_scope_conditions()`: earlier listed steps done, step open; injected dependencies run too) for all
   orders of the workflow. `RunProcessor::tick()` = one step (claim 1 → next step in scope → `Runner::run_step()`).
   Modes: **autonomous** (errors recorded per order + step, order → exceptions, run continues; report afterwards,
   retry per error = back to the queue) and **supervised** (stops at the first error, order stays locked for the run;
   retry / skip (→ exceptions) / stop). Runs are always processed in the background (Action Scheduler jobs, 20 s time
   box; the async queue runner is dispatched explicitly since runs are started/polled via REST, stalled runs are
   kicked on status requests). The automation screen in the app opens right after starting (progress, current
   order/step, pause/continue/stop, retry/skip, report; polled every 2 s, leaving it keeps the run going). Other admin
   pages show a minimal overlay for the starting user (`AutomationOverlay`, `assets/js/static/fulfillment-automation.js`:
   status, progress, current order/step, link to the screen, dismiss when finished). Scheduled workflows start runs
   as well (on_error continue → autonomous, stop → supervised + paused schedule); `Runner::process_chunk()` removed.
   **Fixing**: when a supervised run stops, the app jumps into the failed order (order screen with the failed step
   and its error, `GET runs/{id}/item` — the run keeps the lock): fix it (e.g. "Edit shipments", saved with
   `continue: false` so the order is not continued on its own, or within the order), then "Continue automation"
   (= resume/retry), "Skip order" or "Stop automation" → back to the automation's progress.
   Errors of the report (autonomous runs) can be fixed the same way: "Fix" locks the order from the exception
   inbox (`POST runs/{id}/errors/{error_id}/fix`, `Queue::lock_exception()`) and opens it at the failed step;
   "Retry" (`/retry-fix`) runs the run's (scope) steps for the order — on success it moves back to the queue, the error
   is marked fixed and the run counts it as succeeded, on a new error the order stays open; "Back to report"
   (`/abandon-fix`) returns it to the exception inbox.
   Retries happen automatically after a fix: saving the shipments (overlay) continues a stopped run / retries the order
   of a report error, the same happens when returning to the app after "Open order" (window focus/visibility). The
   Retry/Continue buttons remain as fallback.
   Run lists (app "Automations", admin overlay) only show active runs and finished runs with unresolved errors
   (`open_errors`: open or skipped). The admin overlay additionally hides finished runs 10 minutes after they finished
   (filter `woocommerce_shiptastic_fulfillment_overlay_finished_ttl`, runs carry `finished_at`).
   **Order details**: the order number in the header opens a full overlay (`views/fulfillment/order.php`, `order.js`)
   with fulfillment relevant data (date, status, shipping/payment method, customer note, link to the order) and the
   editable shipping address incl. email. Read/saved via the WooCommerce core REST API (`wc/v3/orders/{id}`,
   permissions checked by WooCommerce, e.g. `read_private_shop_orders` / `edit_shop_order`). The address form renders
   the edit order page's shipping fields incl. custom fields (`woocommerce_admin_shipping_fields`, with the order as
   context): `stc_address_fields=1` adds `stc_shipping_fields` (key, label, type, options, value, wide, required) to
   the core order response, `stc_shipping` (key => value) on update is saved like the edit order page does (update
   callback, setter or meta). Countries/states are loaded on demand from `wc/v3/data/countries`. Shiptastic syncs editable shipments on order updates;
   `OrderDetails` additionally updates packed (ready for shipping) shipments without label once the shipping address
   changed. While fixing an automation error, saving the address retries automatically.
   REST: `runs` (list/start), `runs/{id}` (incl. errors + `url` of its screen), `/pause|resume|skip|cancel|dismiss`,
   `runs/{id}/errors/{error_id}/retry`; workflows expose `can_automate` (background workflows run as a whole, no step scopes). App: "Automate" panel per workflow
   (autonomous/supervised, hidden while no orders are waiting), "Automations" list, automation screen/report (`?run=ID`).
   New automatable action `mark_ready` ("Mark as ready for shipping": validates items, shipping provider (setting),
   packaging (setting), filter `woocommerce_shiptastic_fulfillment_validate_ready_for_shipping`).
6. ✅ **Workflow editor** (managers, `workflows.js`, `views/fulfillment/workflow-editor.php`): "+ New workflow" and
   "Edit" in the overview (managers see inactive workflows as well), full overlay with General (title,
   interactive/background; no active/inactive status, no priority field: the list order is stored as `priority` (new
   workflows at the end), `POST workflows/sort` (managers) changes it - no sort UI for now (arrows on the overview
   cards were removed again, too much space), the editor's
   header shows the workflow title), Steps (actions in order, reorder/remove/add, settings forms from
   `Action::get_settings_schema()`, mode/scope choice for actions supporting several, dependency hints; in background mode,
   steps requiring interaction are hidden, not offered and not saved, switching back restores them), Orders (locations, shipping providers,
   countries, items, weight, backorders) and Automation (schedule, scheduled runs on errors). Saved via the
   existing workflow CRUD (server-side validation messages are shown), delete with confirmation. Choices are loaded on
   demand: `GET workflows/editor` (actions incl. settings, locations, providers, users), countries
   (`wc/v3/data/countries`) from WooCommerce core. The Automation section shows up for background workflows and for
   interactive workflows with at least one step running automatically. No shipping method filter (removed).
   Step order follows the dependencies (`Workflow::sort_steps()` on save, `get_required_actions()` transitive): a
   required action (e.g. create_shipments) is inserted before the first step requiring it and steps cannot be moved
   across their dependencies. Interactive workflows always stop at the first error (`get_on_error()` = stop); "on
   errors" setting for background workflows only. No "run as" choice: scheduled runs execute as the user who saved the workflow last (`run_as` is set on save,
   the schedule pauses in case the user lost `manage_woocommerce`), filter
   `woocommerce_shiptastic_fulfillment_scheduled_run_user`.
   List filters (locations, shipping providers, countries) share one control: "All …" (default, empty filter) or
   "Only selected" (chips + add list); switching back to "All" clears the selection.
   Item count/weight: "from – to" inputs with unit, empty bound = no limit, summary text below; "from" > "to" blocks
   saving (also validated server-side: `workflow_invalid_item_range`/`workflow_invalid_weight_range`).
   Step mode/scope: each action declares its modes (first = default, `Action::get_default_mode()`) and scopes
   (default `order` if supported). Actions supporting both modes get an "Automatically / Interactive" switch per
   step (stored as step setting `mode`, set explicitly when the step is added), actions supporting both scopes a
   "Once per order / Once per shipment" switch (setting `scope`); single values are shown as hints. Background capable
   actions without a dedicated view use the generic review screen (`views/fulfillment/actions/confirm.php`, `process()`
   runs `run()`), e.g. `mark_ready` (modes background, interactive). Automation runs execute background capable steps
   regardless of the step mode.
6b. ✅ **Run exports** (`BulkFulfillments\RunExport`): actions add files to their result
   (`StepResult::add_file( $path, $name )`, `add_file_content( $name, $content )`), automation runs collect them in one
   zip per run (`fulfillment-exports/run-{id}-{random}.zip` within the Shiptastic upload dir, columns `run_export`,
   `run_export_files`), one folder per step (`02-create-label/`), files prefixed with order number + shipment id,
   duplicate names suffixed. Collected during tick and the error fix retries. Download via
   `admin-post.php?action=stc_fulfillment_run_export` (nonce, run user or shop managers) during and after the run:
   automation screen ("Download files (zip)") and the admin overlay (↓). REST run data: `export_files`, `export_url`.
   Exports of runs finished more than 7 days ago are removed daily (Action Scheduler,
   `woocommerce_shiptastic_fulfillment_export_retention_days`). Not yet: web server rules for nginx (the folder relies
   on `.htaccess` + random file names, like labels).
6c. ✅ **Interactive runs + URLs/history**: working through a workflow in the app is a server-side run (source/mode
   `interactive`, `RunProcessor::start_interactive()` returns the user's active run of the workflow instead of a
   second one). All claims of the run share the run's lock token (`Queue::claim( token )`), so the server attributes
   step results to it (`Runner::execute( run )`: export files, processed/succeeded counts; skip → failed, put back →
   total-1) and returns its locked orders for resuming (`GET runs/{id}/items`, e.g. reload without IndexedDB or
   another device). `POST runs/{id}/finish` ends it (orders released, export kept); idle runs (12 h,
   `woocommerce_shiptastic_fulfillment_interactive_run_idle_hours`) are finished by the daily cleanup. Interactive
   runs are excluded from automation lists/checks (`GET runs?source=interactive`), the workflow card shows
   "Continue" for an active one, the run screen offers "Download files (n)", ending a run with files shows its
   report; finished runs with files are listed in the overview for a day.
   URLs (`router.js`, query args of the admin page): `&workflow={id|new}` (editor), `&run={id}` (interactive run or
   automation screen/report), `&run={id}&item={queue id}&step={key}` (current order/step, replaceState only). Screens
   push history entries; back/forward/reload apply the URL (`actions.applyRoute`); browser back from a run ends it
   (like the header back button) without showing the report. Unsaved editor changes keep the editor on back.
6d. ✅ **Automatic steps within interactive work**: interactive workflows cannot be automated (no "Automate" button,
   `Processor::can_automate()` false → `POST runs` 400), only background workflows run as automation runs. Steps set
   to "Automatically" run within the app while working through an order (`Runner::execute()` runs them right after
   the preceding interactive step, `current.automated` lists the ones which succeeded). App: automatic steps are part
   of the step bar ("Automatic" tag, striped segment, not redoable), the action bar names the steps running
   automatically after the current one ("Then automatically: …" / "Running automatically: …" while submitting), a
   notice confirms them afterwards ("Done automatically: …", with the order number in case the order finished). A
   failed automatic step stops the order at that step (error + Retry / Move to exceptions).
   **One by one**: the app runs automatic steps one request each (`auto_steps` arg of `queue/{id}/steps/{key}` and
   `queue/{id}/run`: number of the workflow's automatic steps to run, 0 = return the next one with status
   `automatic`; injected dependencies always run). Progress panel (`actions.runAutomaticSteps()`): steps with their
   descriptions as waiting/running/done, "keep this window open" (longer hint after 5 s per step), check marks for a
   moment once done, then a notice. **Pause at errors**: the error shows inline at the step; Retry (runs the failed
   step again, then the remaining ones), "Open step" (actions supporting the interactive mode: `manual` arg =
   step key → the step is handled interactively with the error as hint, submitting it continues the automation) or
   "Show details" (error view incl. Edit shipments / Open order / Retry), Move to exceptions. Resuming (reload)
   continues pending automatic steps the same way. Notices on the run screen show in the bottom right corner.
6e. ✅ **Free/Pro split**: automations are part of **Shiptastic for WooCommerce Pro**
   (`~/dev/wp/plugins/shiptastic-for-woocommerce-pro`, github vendidero/shiptastic-for-woocommerce-pro, symlinked into
   the test site), similar to Germanized/Germanized Pro. Shiptastic (free) supports interactive workflows only: steps
   of actions supporting user interaction run interactively (no "Automatically" choice), actions without user
   interaction (e.g. creating shipments, injected dependencies) run automatically (one by one with progress panel),
   interactive runs incl. exports/report screen, URLs. Pro adds: background workflows, "Automatically" per step,
   automation runs (`Pro\Automation\Processor`, autonomous/supervised, Action Scheduler), schedules
   (`Pro\Automation\Scheduler`), workflow automation settings as workflow meta (`_on_error`, `_schedule`, `_run_as`,
   `_paused`, `_paused_reason` - same keys as before, `Pro\Automation\Settings`), run errors (table
   `woocommerce_stc_fulfillment_run_errors`, installed by pro), REST routes (`Pro\Automation\RestController` extends
   `FulfillmentController`: workflows/{id}/resume, runs/{id}/pause|resume|skip|cancel, runs/{id}/item,
   runs/{id}/errors/{id}/fix|retry-fix|abandon-fix|retry), the admin overlay and the app module/views/styles.
   **Extension points (free)**:
   - PHP filters: `woocommerce_shiptastic_fulfillment_workflow_modes`, `_workflow_mode_hints`, `_action_modes`
     (`Workflow::get_action_modes()`), `_workflow_step_mode`, `_validate_workflow` (action), `_rest_prepare_workflow`,
     `_rest_before_save_workflow` (action), `_rest_workflow_editor_data`, `_rest_run_modes`, `_rest_start_run`,
     `_rest_prepare_run`, `_rest_get_run` (action), existing `_app_config`, `_app_state`, `_app_register_modules`,
     `_head`.
   - Template actions: `woocommerce_shiptastic_fulfillment_app_workflow_card_actions`, `_workflow_card_after`,
     `_app_screens`, `_report_summary`, `_report_after`, `_step_error_before`, `_step_error_actions`,
     `_step_error_after`, `_workflow_editor_after_steps`, `_workflow_editor_after`.
   - JS: `hooks.js` (filters, sync/async), exported by the app module with `api`: `import { hooks, api } from
     'shiptastic/fulfillment'` (see the list of filters in hooks.js). `automation.js` became `report.js` (run list +
     report screen: `state.report`, screen `report`).
   - REST defaults changed: `POST runs` mode defaults to `interactive`, `GET runs` source defaults to `interactive`.
   Tests: automation tests live in the pro repo (`tests/`, run with Shiptastic's test container and bootstrap).
   **Pro markers** (like Germanized's pro markers): without Pro (`App::has_automation()` = no background mode), the
   workflow editor presents the "Background" mode and "Automatically" per step (actions supporting both modes, REST
   `pro_modes`) disabled with a "pro" badge (`App::get_pro_badge()`, `.stc-pro-badge`) linking to
   `App::get_pro_url()` (filter `woocommerce_shiptastic_fulfillment_pro_url`). Config `pro.automation`/`pro.url`.
7. ✅ **Offline**: queue items carry the view data of their open offline
   capable steps (`views`, `Runner::get_offline_views()`, filter `woocommerce_shiptastic_fulfillment_prefetch_views`;
   steps flag `offline` = interactive and `! Action::requires_network()`). Offline (or when a submit fails with a
   network error) the app stores the submit in the **outbox** (`outbox.js`, IndexedDB `outbox-{userId}`, entry id =
   idempotency key) and continues with the next step locally; orders reaching a step which needs the server
   (automatic steps, network steps, end of the workflow) wait for the connection (`run.waiting`, "n orders waiting for
   the connection") and the next order is shown. Skip/put back are queued as well. Once an order has unsynced entries,
   all its mutations go through the outbox (ordering). Back/redo of steps done offline reopens them locally (the
   step's entry and the following ones are discarded, the form is prefilled). **Replay** (`actions.sync`, on the
   `online` event, every 30 s, after offline submits, before ending a run; one request per entry, without
   `auto_steps` so automatic steps run on the server): completed orders leave the waiting list, orders needing input
   or failing on the server come back to the run ("needs your attention", failed: the item's later entries are
   discarded), lost locks (403/404/409) → **conflicts** list ("could not be saved"), network/5xx errors stop the
   replay (retried), an expired session (401/invalid nonce after the refresh) stops it with a notice (entries kept).
   Versions are not sent on replay (lock token only, own sequential submits would conflict). Header badge "n change(s)
   waiting to sync"/"Syncing…"; the shipments overlay and the order's server actions need a connection; ending a run
   requires an empty outbox. Reloading without connection resumes the locally stored run (`openRun`/`init`
   fallback). **Service worker** (`service-worker.js`, served via `admin-ajax.php?action=stc_fulfillment_sw&v=…`,
   scope = the app page URL so it controls the app only, filter `woocommerce_shiptastic_fulfillment_service_worker`):
   app page network first (offline fallback = last response, login redirects are not cached), same-origin
   scripts/styles/images/fonts network first with 4 s timeout, everything else untouched; old caches removed on
   activation. Service workers need a secure context: not active on http test sites.
   **Shipments offline** (`offline-layout.js`): saving the overlay offline stores the layout in the outbox (`type
   shipments`, same idempotency key in case the connection dropped mid-request) and applies it locally like
   `ShipmentLayout::apply()`: empty shipments removed, locked ones kept, shipment scope steps planned per shipment
   (new shipments use their temporary key `new-n-xxxxxxxx`, e.g. `pack:new-1-ab12cd34`), steps of changed shipments
   reopened, order scope steps of actions with `resets` reopened when the totals changed (steps carry `scope` +
   `resets`). Views of open offline steps are rebuilt by `callbacks.offlineView_{action}` (pick: totals of the
   layout, sorted by the server's `sort` key — layout items carry `location`/`warehouse`/`sort`, see
   `Pick::get_line_locations()`, `StorageLocations::get_sort_key()`; pack: shipment items, packaging, dimensions);
   actions without a builder lose their view (the order waits for the connection at that step). On replay the
   response's `id_map` replaces temporary keys in the item's later outbox entries and its local state
   (`mapShipmentIds`). Rejected entries (4xx other than lost locks, e.g. an invalid layout): the item's entries are
   discarded and it comes back with its server state and the error (`recoverItem`).
   **Ready to finish**: orders waiting for the connection stay listed after syncing in case they need the user
   (a step needing input or a failed step): "n order(s) ready to finish" with "Finish" (becomes the current order;
   automatically when nothing else is left). Orders moved to the waiting list without changes (their next step needs
   the server) return to the run once online (`restoreWaiting`). Orders resumed from the server without their current
   step load it once shown (`ensureCurrent`, offline: derived from the prefetched views).
   **Logout**: the login screen after logging out (`loggedout`, `login_footer`, filter
   `woocommerce_shiptastic_fulfillment_clear_local_data_on_logout`) removes the cached app page (service worker
   caches) and the stored runs (IndexedDB `run-*`); unsynced outboxes are kept (synced when that user opens the app
   again), empty ones removed. Sessions expiring without logging out keep the data.
8. ✅ **Batch picking** (storage location sorting ✅ done early, §3.8) (before_queue phase, pick list, sort-to-order, short picks) + **more actions**: labels, documents,
   mark shipped, after-queue (bulk print, manifest). Tote/bin numbers: see §5 (future, optional).
8b. ✅ **Packaging suggestions (bin packing)** (with M8 or after 6d): when shipments are edited in the app (shipments
   overlay, Pack step), suggest the best fitting packaging per shipment instead of the full packaging list; staff
   confirm or change it. Splitting into several shipments only happens when the shipments are first created (decided).
   **Client-side packing:** shipments are composed client-side (moving items between shipments in the overlay,
   offline-capable), so suggestions are computed in the browser with **binpackingjs** (npm `binpackingjs` ^4.1.0,
   MIT, ESM build vendored in `assets/js/static/binpackingjs/`, added in 877bf3f for the original fulfillment
   implementation; the 3D entry `binpackingjs/3d/index.js` exports `pack3D( { bins, items } )` →
   `{ packedBins, unfitItems }`; bins: name/width/height/depth/maxWeight, items: name/width/height/depth/weight).
   The app imports it relatively (`../static/binpackingjs/3d/index.js`, like the other app modules - no build step).
   The original attempt (877bf3f `admin-fulfillments.js` `getBestPackagingForShipment()`) stayed unfinished
   (console output only) and passed the outer packaging dimensions.
   **Server side stays for server-side creation:** `Order::create_shipments()` (Create shipments step, background
   automation) keeps using `src/Packing` (dvdoug/boxpacker, `Packing\Helper::pack()`, `PackagingSorter`,
   `Shipment::get_default_packaging()`) in case auto packing is enabled - a step setting "Packaging: best fit /
   default packaging / shop setting" may override the global option. Decided: the PHP packer stays the reference
   for server-side creation (no shared ranking definition); the client mirrors its ranking. Client and server should rank alike
   (mirror `PackagingSorter`: shipping class restricted boxes first, smallest volume, smallest empty weight, max
   weight, costs; prefer the default packaging setting on ties like `find_best_match_for_shipment()`). Decided: costs
   stay the last criterion.
   **To do:**
   - Layout data (`ShipmentLayout`): packaging with **inner** dimensions, max content weight, empty weight, costs,
     restrictions (shipping classes, providers) and the default packaging id; items with dimensions + weight
     (+ shipping class). All converted to one unit (packaging units: `wc_stc_get_packaging_dimension_unit()` /
     `wc_stc_get_packaging_weight_unit()`), products without dimensions flagged.
   - `assets/js/fulfillment/packing.js`: wraps `pack3D` - per shipment the fitting packaging (one `pack3D` call per
     candidate box with a single bin: all items packed, no unfit items; naive volume/weight pre-check first), ranked
     like the server; the suggestion = first fitting; fill rate (volume, weight) per option. Split (first creation
     only, see below): distribute the package items into several shipments (pack3D places each bin once - repeat the
     candidate bins as needed, prefer the fewest packages). Memoize per shipment composition (item ids + quantities), cap the item count
     (weight-only heuristic above, like `get_max_qty_to_pack()`).
   - Overlay + Pack step: the suggestion is **applied automatically** (decided): the shipment's packaging is set to the
     best fitting one whenever its items change, marked "Suggested"; the user may select any other option (fitting
     options first with fill indicator, others marked "does not fit"). A manual choice is kept while the items change
     as long as it still fits; otherwise the suggestion is applied again with a hint ("Box S no longer fits, changed
     to Box M").
   - Splitting only on first creation (decided): server-side by the Create shipments step (PHP packer, auto packing);
     client-side in the overlay when the package has no shipments yet and its items are assigned from the pool for
     the first time (packing.js split → the proposed shipments with their packaging, saved via `POST
     queue/{id}/shipments`). Afterwards no automatic splitting and no "Repack": moving items between existing
     shipments or adding a shipment manually only updates the packaging suggestion per shipment. Items fitting no
     packaging: warning ("Item too large for all packaging"), the Pack step requires a manual choice. Products
     without dimensions: weight only + hint.
   - Tests: JS unit tests for `packing.js` (single item fits / doesn't fit, split on first creation only, max weight,
     missing dimensions, ranking incl. default packaging, restrictions and costs last, keeping a fitting manual
     choice, memoization) + PHP test for the layout data (inner dimensions,
     units, item dimensions).
   **Done:**
   - `ShipmentLayout::get_item_packing_data()` / `get_packaging_packing_data()`: items (`packing`: width, length,
     depth, weight, shippingClass) and packaging (`packing`: inner width/length/depth, emptyWeight, maxWeight =
     content, 0 = no limit, costs, shippingClasses) in **mm/g** - the units of the server-side packer
     (`Packing\OrderItem`, `PackagingBox` incl. the inner buffer setting and its filters) instead of the packaging
     units. Filter `woocommerce_shiptastic_fulfillment_packaging_packing_data`. Config `packing`: defaultPackaging,
     maxItems (filter `woocommerce_shiptastic_fulfillment_packing_max_items`, 100), dimensionUnit.
   - `assets/js/fulfillment/packing.js` (pure, no store): `getPackagingOptions()` (availability: provider + shipping
     class restrictions, naive checks, `pack3D` with one bin per candidate, fill rates, tooLarge, missingDimensions),
     `compare()` (PackagingSorter), `proposeShipments()` (one shipment if possible, otherwise as few packages of the
     largest available packaging as possible, then the best packaging per package; split by shipping class in case
     no packaging holds all; too large items as a separate shipment without packaging), `choosePackaging()`
     (keep a fitting manual choice), memoized by composition incl. packing data. Above maxItems units: volume +
     weight only.
   - Default packaging: preferred whenever it fits (like `find_best_match_for_shipment()`, which prefers it among all
     fitting packaging - not only on ties).
   - Costs: depend on the shipping method rules (cart), not available in the app (0), the criterion is supported.
   - Overlay (`shipments.js`): suggestion applied whenever items/provider change ("Suggested" tag), stored packaging
     treated as a manual choice (kept while it fits), replaced manual choice → hint; select lists fitting options
     first with fill rate, others "(does not fit)"; warnings for too large items / items without dimensions.
     No shipments yet → shipments proposed on open (hint, dirty), no automatic splitting afterwards.
   - Pack step (`actions/pack.js`, view `packagingId`/`provider`): packaging select; stored packaging kept while it
     fits, otherwise the suggestion (submitted as `packaging_id` with the step); no packaging fits → validation
     requires a manual choice.
   - Tests: `npm run test:js` (node --test, `tests/js/packing.test.mjs`, 18 tests), PHP
     `tests/unit-tests/fulfillment-packing.php`.
   - Lists rendered client-side only (wp-each within selects) must be empty while the page hydrates, otherwise
     Preact reports "Expected a DOM node of type option but found template" (the Pack select's options are empty
     unless a pack step is shown).
8d. ✅ **Queue overview**: tab **Ready for shipping** between "In progress" and "Exceptions": pending queue items whose
   package is processed - all items are part of shipments, all unshipped shipments have the status ready for
   shipping (`queue_is_ready`, computed by `QueueSync::get_order_packages()`, updated with each sync, e.g. shipment
   status changes; only backordered units left do not count). "Open" lists pending items which are not ready.
   REST `GET queue?status=ready` (status `pending` excludes ready items), `counts.ready`, items carry `is_ready`.
   Workflows still claim ready items (e.g. a label workflow), only the overview groups them. **In progress** items
   show who holds them, for which workflow and until when ("Maria · Pick & Pack · until 14:32", automations:
   "Automation (Maria)", expired: "Reservation expired, available again shortly"), REST `locked_by_name`,
   `workflow_title`, `lock_source`. No "Done" tab: shipped packages are handed over to the shipping provider (status
   `done` is kept internally to tell shipped from removed packages and to reopen them).
   **Finished runs** (overview, replaces "Recent runs"; `GET runs?finished=1`: status completed/cancelled and orders
   processed or files created - active runs and runs where nothing happened are not listed, no "Finished" badge,
   cancelled runs are marked): app runs and automations, newest first,
   10 per page ("Show more"), managers see the runs of all users (`GET runs?source=all&page&per_page&all_users`,
   `X-WP-Total`), each with its period (start – end), user (others' runs), mode, progress, files. Clicking a run
   opens its report (own active app runs are continued). Report: breadcrumb "Run #12 · date, time", summary, run level steps, **orders** of the run (queue list layout) (`GET runs/{id}/orders`: outcome completed/moved to exceptions/put back/in progress, the steps executed for
   the order within the run, grouped: order steps/files on the order, shipment steps (`action:shipment id`) and files
   (`{order}-{shipment}-…`) under the order's shipments (`shipments`: id, status, provider, tracking id, packaging) -
   recorded per run and order in `run_items.run_item_steps` by `Runner::record_result()`
   for runs sharing the lock token, latest result per step shown -, the error of failed orders, the order's files of
   the export with single file downloads (`admin-post.php?action=stc_fulfillment_run_export&run&file`)). Exports
   removed after the retention period keep the file count (`export_expired`: "files were removed"). Counts: total =
   orders claimed, processed = done + failed + **put back** (`run_released`, "Put back" and orders still reserved when
   an app run ends), shown in the report ("2 done, 1 failed, 1 put back"), the history and as segmented progress bar
   (green done, red failed, grey put back). Deep links (`&run=`) render a loading view (`routeLoading`) instead of
   the overview until the run is opened, `&workflow=` renders the editor (loading) right away. Runs started
   before the per order records show no orders.
   **Module cache busting**: app modules import each other relatively (no version); the import map now maps each
   module URL to `?ver={plugin version}-{filemtime}` (`App::get_versioned_module_urls()`,
   `FulfillmentScriptModules::print_import_map()`), registered modules use the same version.
8c. ✅ **Run phases** (prerequisite for the Shiptastic Pro plugin `plugins/fulfillment-documents`: StoreaBill based
   picking lists + carrier manifests per provider, requested 2026-11-18). Steps run in one of five phases
   (`RunPhases`, step setting `phase`, actions declare `Action::get_phases()`, first = default, `supports_phase()`):
   - `before_queue` **Start of batch**: once per batch, before its orders are worked on. A batch is one claim of a run
     (interactive: each claim/refill, automations: each claimed chunk, `Queue::get_claim_limit()`). Item steps the
     batch steps require (e.g. creating shipments) run for the batch's orders first (`RunSteps::prepare_batch()`).
   - `item` **Per order**: the regular steps.
   - `after_shipment` **After each shipment**: shipments are processed one after another - each shipment's shipment
     scope steps, then its after_shipment steps, then the next shipment (Pack 1 → Label 1 → Pack 2 → Label 2; this also
     changed the plan for all shipment scope steps, `Runner::get_steps()`: order steps before the block (+ the ones
     required by shipment steps), the per shipment block, remaining order steps, `after_item` steps).
   - `after_item` **After each order**: after all other steps of the order.
   - `after_queue` **End of run**: once when the run ends, for the orders completed within it (`RunItems` status
     `completed`) - also for ended/stopped/cancelled runs, skipped ("No order was completed.") without completed orders.
   Run level phases (`before_queue`, `after_queue`) always run automatically (validation: background mode required),
   their actions get a `RunContext` (run, phase, batch, queue_ids, `get_queue_items()`, `get_order_shipments()`,
   `get_shipments( provider, status, has_label )`) in `run()`. `after_shipment` needs the shipment scope, `after_item`
   the order scope. Workflows need at least one per order step; run level actions do not count as open steps of
   orders (`Workflow::get_item_actions()`, used by claims). Steps are sorted by phase (`Workflow::sort_steps()`).
   - **Data**: tables `stc_fulfillment_run_items` (run, queue id, batch, status claimed/completed/failed/released) and
     `stc_fulfillment_run_steps` (run, batch (0 = end of run), phase, action, status pending/done/error/skipped,
     queue ids, data, error) - a step never runs twice for the same batch.
   - **Errors**: a failed step stops its phase. Start of batch: the batch's orders are blocked
     (`RunSteps::get_blocking()`, `Runner::execute()` returns `run_step_pending`) until retried or skipped. Interactive
     runs: the claim response carries `batch` (status, message, entry), the app shows a panel instead of the order
     (Retry/Skip, `POST runs/{id}/run-steps/{entry}/retry|skip`, also after reloads). Automations (Pro
     `Processor`): autonomous → run error (queue 0) + step skipped, the run continues; supervised → stopped
     (`current_step` `run_step:{id}`), resume = retry, skip = skip; end of run errors likewise (cancelled runs:
     recorded). Action `woocommerce_shiptastic_fulfillment_run_step_resolved` resumes stopped automations.
   - **Results**: files → run export (prefix `batch-{n}` / `run`), REST run data `run_steps` (title, phase, batch,
     status, message, order count), report section "Batch and run steps" (Retry/Skip for failed ones); ending a run
     shows the report in case run steps failed.
   - **Editor**: phase choice per step for actions supporting several phases (segmented, description below), phase
     tag otherwise; run level steps show "Automatically", no mode/scope choice; steps stay within their phase when
     moved. Editor data: `phases` (value, label, description, run_level) + `default_phase`. Run screen: steps after
     each shipment/order are tagged within the step list. Offline layout planning mirrors the per shipment block.
   - **Built-in**: `mark_ready` supports `item` and `after_shipment`.
   - **Editor: one "When" choice** (phase + scope combined, `RunPhases::get_choices()`, editor data `when` +
     `default_when`): Start of batch (`before_queue`), Per order (`item` + order), Per shipment (`item` + shipment),
     After each order (`after_item`), End of run (`after_queue`) - only the ones an action supports, a badge for a
     single choice. "How often" (scope choice) is gone. `after_shipment` is not offered anymore: per shipment steps
     run shipment by shipment anyway (only difference: placed last within each shipment's block). Saved
     `after_shipment` steps are shown as "Per shipment" and become `item` + `shipment` on save
     (`Workflow::sanitize_steps()`), the runner still supports the phase (e.g. Pro's print documents declares it).
     Per order steps listed after the first per shipment step run after all shipments.
   - `mark_ready`/`create_label`: phase `item` only (shipment scope), i.e. "Per shipment".
   - **Several steps of an action** (`Action::allows_multiple()`, defaults to `is_repeatable()`, e.g. Pro's print
     documents: a picking list at the start of the batch, labels per shipment, a carrier manifest at the end of the run):
     further steps of an action carry an `instance` (stored with the workflow step, assigned in
     `Workflow::sanitize_steps()`, kept once assigned - also if the first step is removed); duplicates of other
     actions are dropped. Their results are logged with the log key `{action}--{instance}` (`Step::get_log_key()`:
     StepLog, RunSteps, claims via `Workflow::get_item_actions()`, export folders), step keys become
     `{action}--{instance}:{shipment_id}`. The first step of an action keeps the plain action name (existing logs
     stay valid). `ActionRegistry::get()` resolves log keys. Editor: `multiple` per action, such actions stay
     addable. Test: `FulfillmentRunnerTest::test_several_steps_of_an_action`.
   - **Hooks**: `woocommerce_shiptastic_fulfillment_before_run_step`, `_after_run_step`, `_run_step_resolved`.
   - Uninstall now drops the fulfillment tables (queue, steps, workflows(+meta), runs, run items, run steps).
   - Tests: `tests/unit-tests/fulfillment-run-phases.php` (free), `tests/unit-tests/run-phases-automation.php` (Pro).
   **Usage by `fulfillment-documents` (Pro)**, waiting for the above:
   - `create_picking_list` (phase `before_queue`, background + interactive confirm, repeatable, setting: include
     the per-shipment breakdown): one numbered StoreaBill document for the batch's shipments - aggregated pick lines
     (product / inner box, location, quantity, orders) sorted along the walking path + per-shipment section; PDF added
     to the run export (later: cloud printing).
   - `create_carrier_manifest` (renamed from `create_shipment_list`, phase `after_queue`, background, requires `create_label`, settings: providers,
     only shipments with tracking number): one numbered StoreaBill document (`carrier_manifest`) per shipping provider of the run's
     shipments (shipment, order, recipient, packages, weight, dimensions, tracking number, signature fields);
     PDFs added to the run export.
   - Both are also available as bulk actions within the shipments table (no run needed).
   Decided: end of run steps run for stopped/cancelled runs too (completed orders), a batch is one claim (chunk).
8d. ✅ **Create label step** (`Actions\CreateLabel`, `create_label`): shipment scope ("Per shipment"),
   modes interactive (default) + background, requires network. `Shipment::create_label()` with the provider's defaults
   or the props of the label form. Setting `shipping_providers` (multiselect, empty = all): shipments of other providers
   are skipped, so are shipments of providers without label support or not needing a label (tracking number); no
   provider → error. Existing labels count as done. The label file is added to the run's files.
   - Interactive: review (product/print format from the label fields' selected options, checked services, weight,
     dimensions, packaging) + "Create label" (submit label via `callbacks.submitLabel_{action}`). "Edit label
     settings" loads the provider's label form (`GET queue/{id}/shipments/{shipment_id}/label-form`, same markup as
     the admin label modal) into the step; `create_label.js` mirrors the modal's behavior (more services toggle,
     `data-products-supported`, `data-exclude-if-checked`, `data-show-if-*`, `show-if-trigger`) and submits visible
     fields as `props`.
   - Labels created within a request (incl. automatic steps) are returned as `labels` with step responses and offered
     for printing (bottom right "Print label", opens the PDF in a new tab) until dismissed or replaced.
   - Shipments stay unshipped during fulfillment: filter `woocommerce_shiptastic_shipment_mark_shipped_after_label_creation`
     (Labels\Automation), `QueueSync::prevent_shipped_during_fulfillment()` returns false while the package's queue
     item is locked, so later steps of the shipment keep running.
   - Tests: `tests/unit-tests/fulfillment-create-label.php`.
8e. ✅ **Shipping documents step** (`create_shipping_documents`, "Shipping documents", per shipment, interactive):
   optional uploads in Shiptastic, document creation in Pro (Pro replaces the action by name via
   `woocommerce_shiptastic_fulfillment_actions`, e.g. extending the free class, and adds the per order invoice step
   `create_invoice` - Pro only, incl. an `invoice` attachment type if needed).
   - Packing slip + commercial invoice (setting `documents`, empty = both; commercial invoices for exports only, i.e.
     the attachment type is supported) and - grouped with them - the export declaration (`abd`) when
     `Documents::needs_export_declaration()` (base country supports ABD, export, goods value `get_total()` above
     setting `abd_threshold`, default 1000, filter `woocommerce_shiptastic_fulfillment_needs_export_declaration`).
   - All documents are optional (rows may be marked `required`, e.g. by Pro: shown as "Required", checked on
     continue). Existing attachments count (e.g. StoreaBill packing slips; only `Attachment` interface methods used).
   - Upload: `POST queue/{id}/documents` (multipart: token, type, shipment_id - 0 = all package shipments, file; PDF
     only; types `Documents::get_types()`, filter `woocommerce_shiptastic_fulfillment_document_types`),
     `documents.js` uploads when a file is chosen; `api.request()` sends FormData as multipart. Uploaded files are
     added to the run's files. Tests: `tests/unit-tests/fulfillment-documents.php`.
8f. ✅ **Steps not applying** (`Action::is_applicable( StepContext|RunContext )`, default true): e.g. Pro's print
   documents applies only in case documents exist (unless cloud printing is not configured). Planned steps not
   applying are flagged `hidden` (not shown in the app's step list, re-evaluated with every plan, e.g. once a label was
   created by a previous step); once reached and still not applying, they are skipped silently (StepLog/RunSteps
   entry `skipped` with data `not_applicable`, no automated/report entry, run level ones not listed in the report).
8g. ✅ **Queue tags** (`BulkFulfillments\QueueTags`, table `stc_fulfillment_queue_tags`: queue_tag_queue_id + queue_tag):
   workflow filters on data which is not a queue column stay SQL. Tags are computed whenever the queue syncs an order
   (`QueueSync::sync_order()`, per package: its order items incl. the items of unshipped shipments):
   `cat:{slug}` (product categories incl. parents, variations: parent's), `class:{slug}` (shipping classes),
   `pay:{gateway}` (payment method), extensions via `woocommerce_shiptastic_fulfillment_queue_item_tags` (+ editor
   choices via `woocommerce_shiptastic_fulfillment_queue_tag_choices`). Workflow filters `tags` ("Including": any of)
   and `exclude_tags` ("Excluding": none of) → `EXISTS`/`NOT EXISTS` conditions within claims and counts. The editor
   offers both filters with Shiptastic Pro only (`woocommerce_shiptastic_fulfillment_workflow_tag_filters_enabled`,
   `QueueTags::has_editor_filters()`, enabled by Pro's Automation module); tags are maintained and saved filters apply
   in any case. Backfill:
   `QueueTags::maybe_backfill()` (installer, versioned option) resets the reconcile cursor, the reconcile re-syncs the
   eligible orders. Test: `tests/unit-tests/fulfillment-queue-tags.php`.
8h. ✅ **Status steps + pro markers**:
   - `update_shipment_status` ("Update shipment status", replaces `mark_ready`): per shipment, setting `status`
     (processing, ready for shipping (default), shipped, delivered; filter
     `woocommerce_shiptastic_fulfillment_update_shipment_statuses`) + the former validations (shipping provider,
     packaging, filter `woocommerce_shiptastic_fulfillment_validate_shipment_status`). Saved `mark_ready` steps are
     migrated when read/saved (`Workflow::migrate_steps()`, status ready for shipping), logged `mark_ready` results count
     for it (`Runner::get_log()`). Shipped/delivered shipments leave the process (no further steps for them).
   - `update_order_status` ("Update order status"): per order, "After each order" by default, automatic, setting
     `status` (order statuses except pending/failed/refunded/checkout-draft, default completed), order note naming the
     workflow.
   - Pro markers (outlined, border/text follow the surrounding text color, `App::get_pro_badge()`): background workflow
     mode, automatic step mode, Pro steps within the step picker (`App::get_pro_actions()`, editor data `pro_actions`,
     not selectable) and the including/excluding filters (disabled) in case Shiptastic Pro is not active. The add step
     select became a picker (title + description per step).
9. **Polish** (docs for third-party actions: later):
   - ✅ Scanner: keyboard wedge scanners work without focusing the scan field (check list: characters typed within
     < 50 ms, ≥ 3, finished with Enter, only the visible check list reacts, not within fields). Feedback: the scanned
     item flashes + short vibration, unknown codes and items complete already are pointed out (+ longer vibration).
   - ✅ A11y: Escape closes the top-most sheet (documents, order details, shipments, workflow editor; elements handling
     Escape themselves - step picker, autocomplete, step list - prevent it), focus moves into opened sheets and returns
     to the opener, visible keyboard focus (`:focus-visible`), reduced motion (no animations, static scan highlight),
     check list progress as polite live region, autocomplete as combobox (arrow keys, Enter adds the first result).
   - ✅ Performance budget (measured 2026-11-20): JS at app load ≤ 100 KB gzip (70 KB, 24 modules, unminified),
     CSS ≤ 15 KB gzip (8 KB), REST list endpoints < 150 ms (queue 98 ms first call, others 3-25 ms, CLI without
     Xdebug). ✅ Modules are minified per file into build/fulfillment/ (terser via
     copy-webpack-plugin, incl. the bin packing library in build/static/binpackingjs/), served unless SCRIPT_DEBUG
     (filter `woocommerce_shiptastic_fulfillment_use_module_sources`): 65 → 31 KB gzip. Possible later: load
     workflows.js/report.js on demand.
   - Gestures: swipe (± 1), drag & drop, steppers exist; nothing changed.

10. ✅ **App review fixes (2026-12-02/03)**:
   - Orders cancelled meanwhile: checked before every step and via the heartbeat (prefetched orders leave the run).
   - Run counts: an order counts once (completed when actually released, claimed again within a run: total
     unchanged), steps of actions not available (e.g. of an inactive extension) do not keep orders claimable.
   - Offline/multi-tab: the app stops sending requests in case another user logged in meanwhile (cached page of the
     previous user, `api.js`), locks of other users are refused by release/skip/heartbeat as well; the outbox is
     changed within one IndexedDB transaction per change (several tabs); responses only update the order they were
     made for (going back while a request runs); queued shipment changes reference created shipments by id, the
     server maps temporary keys of created shipments (`_fulfillment_key`).
   - Run screen: customer note, product images and variation attributes; form drafts of steps left without
     submitting (e.g. going back while packing) are restored.
   - Handovers: cancelling a pickup is confirmed (naming the handovers sharing it), errors shown as errors.
   - REST: WooCommerce fulfillments may not move shipments of other orders and list all shipments, an unknown
     `warehouse` filter is an error (400); download links are renewed hourly/when the app is shown again; the
     queue list and the run report load their orders at once (`Queue::prime_orders()`).
   - Polish: plural forms (`plural.js`, texts as [one, other]), the reason of exceptions (step error, default
     translated when shown), end of run summary + "Finish and show report", queue rows (order link, date, address),
     background badge, mode label of background runs without Pro, touch sizes (`pointer: coarse`), the documents
     step waits for running uploads, the fulfillment menu entry below the orders.

---

## 5. Open questions

- ~~Packaging suggestions (8b): remember manual overrides per product combination?~~ Decided 2026-12-03: no, not for now.
- Future (optional, not planned now, decided 2026-12-03): **tote/bin numbers for batch picking**. Each order of a
  batch gets a numbered container at claim time (1-N per batch), the pick list names the tote per line (e.g. "2× →
  tote 3, 1× → tote 7") and the pack step shows the order's tote, so items are put into the right tote while
  picking instead of being sorted at the packing table. Later: tote barcodes (scanning a tote opens its order).
  Mainly for larger warehouses batch-picking many multi-item orders (Pro candidate).
