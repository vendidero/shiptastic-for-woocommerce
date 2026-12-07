## Order shipments UI (Interactivity API)

Branch: `feature/order-shipments-ui` (from `dev`). Goal: replace the jQuery/AJAX shipments meta box on the edit order
screen with an Interactivity API app with a modern UI. Nothing is released yet, so endpoints and classes may change freely.

### Current state (what has to be replaced)

- `Admin\MetaBox` + `includes/admin/views/html-order-*.php` (~800 lines of views), `assets/js/static/admin-shipments.js`,
  `admin-shipment.js`, `admin-shipment-modal.js`, `admin-shipment-label.js`, `admin-shipment-attachments.js` (~2,100 lines).
- `Ajax.php`: ~30 handlers for the meta box (add/remove shipment, add/remove/limit items, sync items, validate
  quantities, status, packaging refresh, save, labels, attachments, return request confirm/decline/notify/refund, return
  costs). Most return rendered HTML fragments (`get_shipments_html`, `get_item_count_html`...), not data.
- Saving: AJAX "Save" in the meta box and the order's own "Update" button (fields are posted with the order form,
  `MetaBox::save`).

### Decisions (2026-12-05)

- **No backwards compatibility**: no legacy meta box fallback. The plugin requires WordPress **6.7** (script modules +
  Interactivity state printed in wp-admin via `script_module_data_@wordpress/interactivity`; 6.5/6.6 print it on the
  frontend only). The old views, scripts and meta box AJAX handlers are removed once replaced.
- Extension hooks of the old views (`woocommerce_shiptastic_meta_box_*`, label modal JS events) are not kept 1:1; the
  integrations (Storeabill packing slip/commercial invoice, Germanized, Pro cloud printing, DHL Deutsche Post) are
  adapted to new extension points (phase 5).
- **Saving with the order** stays supported: the app keeps its unsaved layout in one hidden input within the order
  form (`stc_order_shipments`, JSON: shipments with items + fields, temp ids for new shipments, plus the version of the
  state it is based on). `MetaBox::save` (`woocommerce_process_shop_order_meta`) applies it through the same layout
  service as the REST endpoint. The input is only filled while there are unsaved changes, so updating the order never
  overwrites shipment changes already saved via REST; a stale version (shipments changed meanwhile) is rejected with
  an admin notice instead of overwriting. Order changes that affect shipments (items added/removed) keep syncing as
  today (`Order::validate_shipments()`).

### Building blocks to reuse

- Interactivity setup of the fulfillment app: own script module instance (`BulkFulfillments\Scripts`), SSR via
  `wp_interactivity_process_directives`, `plural.js`, `units.js`/`weight.js`, `api.js` (nonce refresh).
- `ShipmentLayout::apply()` (shipments + items with temp ids, `id_map`): the same "edit a layout, apply it" model fits the
  meta box (create/split/merge shipments, move items).
- `Rest\ShipmentsController` (labels), `CreateLabel::get_form_html`, `Documents` actions (attachments).

### Architecture

- `Admin\OrderShipments\App` (namespace `shiptastic/order-shipments`): renders inside the existing meta box (both the HPOS
  and the posts order screen), `wp_interactivity_state` holds the order's shipments, the order items still to ship/return,
  providers, packaging, statuses; core's script modules (`wp_enqueue_script_module`), served from
  `assets/js/order-shipments/` (SCRIPT_DEBUG) or `build/order-shipments/` (minified copies, webpack).
- REST `shiptastic/v1/orders/{id}/shipments` (JSON): `GET` state, `PUT` layout (shipments, items, fields, temp ids),
  `POST .../{shipment_id}/status`, label form/create/delete, attachments, returns (add, confirm, decline, notify,
  refund, costs). Responses include the order's shipping/return status (for the order header) and the slot HTML of the
  changed shipments.
- UI: one card per shipment (status pill, provider, tracking, packaging + dimensions, label/documents panel), items with
  quantity steppers, move items between shipments, "ship remaining items", return requests as their own section.
  Validation errors inline (per item/field), not as alerts.

### Phases

0. ✅ Branch + spike (2026-12-05): `Admin\OrderShipments\App` renders the meta box (SSR + hydration): order shipping
   status, progress, items not yet in a shipment, shipment cards (status, provider, items, tracking, packaging,
   weight, dimensions, warehouse, label download), returns. Checked on germanized.test (HPOS): modules, state and
   styles load in wp-admin, no console errors. Posts order screen (non-HPOS) checked in phase 3.
1. ✅ REST controller + tests (2026-12-05): `Rest\OrderShipmentsController` (`wc/v3/shiptastic/orders/{id}/...`):
   `GET|PUT shipments` (state, save), `POST shipments` (create shipments, backorder notice), `POST shipments/validate`
   (order items changed), `DELETE shipments/{id}`, `POST shipments/{id}/items`, `DELETE shipments/{id}/items/{item}`,
   `POST returns` (`sync-items` removed, `items/move` added in 3a). Every request may carry the app's unsaved `changes` + `version`
   (applied first, 409 + current state if outdated); responses contain the new state. `OrderShipments\Editor` applies
   changes with the former meta box rules (fields of non-editable shipments only with an editable status, items only
   of editable shipments, quantities limited, statuses set after validating). tests/unit-tests/Rest/OrderShipmentsControllerTest.php.
2. ✅ Editing (2026-12-05), all fields of the former meta box: status, shipping method (if several), provider (fallback
   title of imported carriers), tracking number (hidden for labels of non-manual providers), packaging (incl. "Does not
   fit", default packaging; dimensions locked to the packaging, removing it resets them), content weight + dimensions
   (content values as placeholders), item quantities (max per item), return reasons, add item (incl. backorder
   info), delete item, sync items, delete shipment (inline confirmation), create shipments, add return. Unsaved
   changes: marker, save button, leave warning, saved with the order (hidden input, `MetaBox::save()`, version
   check; order save without changes only syncs shipments - no more status reset). Woo order item actions (ajax)
   trigger `shipments/validate`. The old meta box scripts are not loaded on the edit screen anymore.
   Checked on germanized.test (HPOS) with a test order (deleted afterwards).
3. ✅ Labels + attachments (2026-12-05): documents section per shipment (label + attachment types). Labels are
   created within the existing label modal (`admin-shipment-modal.js` + `admin-shipment-label.js`, opened by the app
   with a generated trigger; templates are part of the shipment state): provider form fields and scripts (DHL/Deutsche
   Post preview, address suggestion, show-if) keep working, the state is refreshed after the modal submit. Label
   download + delete (`DELETE shipments/{id}/label`). Attachments: download, upload (file input or drag & drop,
   `POST shipments/{id}/attachments/{type}` multipart, mime type checked, extension attachment classes not storing
   files fall back to default attachments), create (`.../create`) or create/refresh within the extension's modal
   (create_modal, e.g. Storeabill commercial invoices - templates of `woocommerce_shiptastic_shipment_after_attachment_actions`),
   delete (`DELETE shipments/{id}/attachments/{type}`), extra actions with URLs (filter
   `woocommerce_shiptastic_shipment_attachment_actions`). Unsaved changes are saved before label/attachment actions.
   Packaging, weight and dimensions form the second row of fields. Checked on germanized.test: HPOS (DHL sandbox
   label, Storeabill packing slip, upload) and the posts order screen (temporary mu-plugin, orders stored as posts
   for marked requests only); test data deleted. Open: cloud printing slot (`..._label_admin_after_download`,
   `..._meta_box_shipment_actions`) -> phase 5.
3a. ✅ Compact layout, gestures (2026-12-05): one column per shipment (a right column for fields did not work with many
   items): fields (2 full width rows: shipment, package), "Items" section (bordered list, "+ Add item" right beneath),
   "Documents" section (chips), footer (Delete shipment). Form blocks of the fulfillment app are shared
   (assets/css/partials/_fields.scss: section titles, .stc-fields/.stc-field-row/.stc-field/.stc-label/.stc-input,
   .stc-dimensions; used by fulfillment.scss too), sized down via custom properties. Container queries for narrow
   boxes (side column, mobile), 32px controls, larger targets on touch devices. Gestures of the fulfillment app:
   `shiptastic/gestures` (build/fulfillment/gestures.js registered as script module) + shared styles
   (assets/css/partials/_gestures.scss, used by fulfillment.scss too): drag handle, swipe (right +1, left -1), steppers.
   Drop targets: pool ("Not yet in a shipment", shown while dragging even if empty), editable shipments, "new shipment"
   tile (also "+ Create shipment(s)"). `POST items/move` (from pool|shipment id, to pool|new|shipment id, item_id or
   order_item_id, quantity 0 = all) is executed immediately, steppers/swipe move single units (pool stays in sync),
   typing a quantity stays an unsaved field change. Documents: chips with icon actions (create/refresh, download,
   upload, extra actions, delete with inline confirmation), file drop on a chip uploads. "Sync items" removed:
   `shipments/validate` gets `known_items` and adds new order items to the only editable shipment.
3b. ✅ Hooks + sync (2026-12-05):
   - Requests of the app run through admin-ajax (`App::ajax_request()`, action woocommerce_stc_order_shipments) which
     dispatches the REST endpoints: extensions register their order screen hooks within the admin only (e.g. cloud
     printing) - with plain REST requests their output vanished after the first refresh.
   - Template actions of the former meta box are fired again (same arguments) and rendered into slots
     (`callbacks.renderSlot`, jQuery event wc_shiptastic_order_shipments_slot_rendered): shipment_admin_before_columns,
     meta_box_shipment_after_left_column, _before_label, _after_right_column (Germanized maps its legacy gzd hooks),
     _item_actions, _after_fields, _actions (shipment footer), meta_box_actions (app footer),
     meta_box_shipment_item_after_{column}, shipment_label_admin_after_download, shipment_after_attachment_actions
     (templates to the page, core's file input removed). Attachment actions of extensions (e.g. print, url #) are
     rendered via wc_stc_render_shipment_action_buttons().
   - Verified by comparing the actions fired by the old Ajax handlers and the new endpoints for create, save, remove
     item, validate, ship, add/delete return: no old action missing. Fixed: deleting a shipment deleted the order's
     instance twice (a temporary return was re-created, new_return_shipment fired).
   - Order screen sync: the order status select/post_status and WooCommerce's header badges are updated in case
     shipment changes changed the order (e.g. completed once shipped) - like the former fragments, a stale select
     reverted the status on order save. Order items (save/remove/add items, delete refund): validate with the known
     quantities, added units (new items, increased quantities) go to the only editable shipment.
3c. ✅ Legacy markup of extensions modernized automatically (2026-12-06, CSS within slots, no extension changes):
   meta box grid (.columns/.column/col-*) replaced by the app layout, block slots stack their elements with
   fields (p.form-field of woocommerce_wp_*_input()) sharing rows like the app's fields (help tip next to the label,
   compact inputs/selects/textareas, checkboxes inline), h3/h4 as section titles, document boxes
   (.wc-stc-shipment-action-wrapper: h4 + action buttons, e.g. older StoreaBill packing slips) as document chips
   within the chip row (before_label/after_right_column slots moved into .stc-os-documents, the documents section is
   shown in case these slots render something), action buttons (wc_stc_render_shipment_action_buttons()) as 28px
   icon buttons, footer links (a.shipment-footer-action) like the app's links. Slots trigger init_tooltips and
   wc-enhanced-select-init after rendering.
4. Returns (add return, request confirm/decline, notify, refund + costs).
5. Extension slots, compatibility checks (Storeabill, Germanized, Pro, DHL, UPS), hook docs.
6. Remove the old meta box (views, admin-shipment(s)/modal/label/attachments JS, Ajax handlers) and its styles.
