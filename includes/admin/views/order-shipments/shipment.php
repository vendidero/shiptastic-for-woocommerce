<?php
/**
 * A shipment card (context.shipment) of the order shipments app.
 */
defined( 'ABSPATH' ) || exit;
?>
<article class="stc-os-shipment" data-wp-bind--data-stc-drop="context.shipment.dropKey" data-wp-bind--data-status="context.shipment.status" data-wp-class--is-expanded="context.shipment.isExpanded" data-wp-class--is-locked="context.shipment.isLocked">
	<button type="button" class="stc-os-shipment-header" data-wp-on--click="actions.toggleShipment" data-wp-bind--aria-expanded="context.shipment.isExpanded">
		<span class="stc-os-shipment-summary">
			<span class="stc-os-shipment-title" data-wp-text="context.shipment.title"></span>
			<span class="stc-os-pill" data-wp-bind--data-status="context.shipment.status" data-wp-text="context.shipment.statusTitle"></span>
			<span class="stc-os-pill" data-wp-bind--hidden="!context.shipment.isSelfArranged"><?php echo esc_html_x( 'Self-arranged', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			<span class="stc-os-shipment-provider" data-wp-text="context.shipment.providerTitle"></span>
			<span class="stc-os-shipment-tracking" data-wp-text="context.shipment.trackingId" data-wp-bind--hidden="!context.shipment.trackingId"></span>
		</span>
		<span class="stc-os-shipment-count" data-wp-text="context.shipment.itemCountText"></span>
		<svg class="stc-os-chevron" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M17.5 11.6 12 16l-5.5-4.4.9-1.2L12 14l4.6-3.6 1 1.2z"/></svg>
	</button>

	<div class="stc-os-shipment-body" data-wp-bind--hidden="!context.shipment.isExpanded">
		<?php /* Slots: output of the template actions of the former meta box (extensions), see App::get_shipment_slots(). */ ?>
		<div class="stc-os-slot" data-slot="beforeColumns" data-wp-watch="callbacks.renderSlot" hidden></div>
		<?php /* Fields (shared form blocks of the fulfillment app): shipment, then the package (packaging, weight, dimensions). */ ?>
		<div class="stc-fields stc-os-fields">
			<div class="stc-field-row">
				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Status', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<?php /* On hold: the status follows the decision (Decide), changing it would skip the decision. */ ?>
					<select class="stc-input" data-field="status" data-wp-on--change="actions.setField" data-wp-bind--disabled="context.shipment.receiving.isOnHold" data-wp-bind--aria-describedby="state.statusLockedHintId">
						<template data-wp-each--option="context.shipment.statuses" data-wp-each-key="context.option.value">
							<option data-wp-bind--value="context.option.value" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.title"></option>
						</template>
					</select>
					<span class="description" data-wp-bind--id="state.statusLockedHintId" data-wp-bind--hidden="!context.shipment.receiving.isOnHold"><?php echo esc_html_x( 'Changes with the decision (Check).', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				</label>

				<label class="stc-field" data-wp-bind--hidden="!context.shipment.hasShippingMethods">
					<span class="stc-label"><?php echo esc_html_x( 'Shipping method', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="shippingMethod" data-wp-on--change="actions.setField" data-wp-bind--disabled="context.shipment.isLocked">
						<template data-wp-each--option="context.shipment.shippingMethods" data-wp-each-key="context.option.value">
							<option data-wp-bind--value="context.option.value" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.title"></option>
						</template>
					</select>
				</label>

				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Shipping Service Provider', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="provider" data-wp-on--change="actions.setField" data-wp-bind--disabled="context.shipment.isLocked">
						<template data-wp-each--option="context.shipment.providers" data-wp-each-key="context.option.value">
							<option data-wp-bind--value="context.option.value" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.title"></option>
						</template>
					</select>
				</label>

				<?php /* Inbound shipments: return label or regular label with the customer as sender (provider supporting both). */ ?>
				<label class="stc-field" data-wp-bind--hidden="!context.shipment.hasInboundLabelTypes">
					<span class="stc-label"><?php echo esc_html_x( 'Label type', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="inboundLabelType" data-wp-on--change="actions.setField" data-wp-bind--disabled="context.shipment.isLocked">
						<template data-wp-each--option="context.shipment.inboundLabelTypes" data-wp-each-key="context.option.value">
							<option data-wp-bind--value="context.option.value" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.title"></option>
						</template>
					</select>
				</label>

				<label class="stc-field" data-wp-bind--hidden="!context.shipment.showTracking">
					<span class="stc-label"><?php echo esc_html_x( 'Tracking Number', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<input class="stc-input" type="text" data-field="trackingId" data-wp-bind--value="context.shipment.trackingId" data-wp-on--input="actions.setField" data-wp-bind--disabled="context.shipment.isLocked" />
				</label>
			</div>
			<div class="stc-field-row">
				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Packaging', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="packagingId" data-wp-on--change="actions.setField" data-wp-bind--disabled="context.shipment.isLocked">
						<template data-wp-each--option="context.shipment.packagingOptions" data-wp-each-key="context.option.value">
							<option data-wp-bind--value="context.option.value" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.title"></option>
						</template>
					</select>
				</label>

				<label class="stc-field">
					<span class="stc-label" data-wp-text="context.shipment.weightLabel"></span>
					<input class="stc-input" type="text" inputmode="decimal" data-field="weightValue" data-wp-bind--value="context.shipment.weightValue" data-wp-bind--placeholder="context.shipment.contentWeight" data-wp-on--input="actions.setField" data-wp-bind--disabled="context.shipment.isLocked" />
				</label>

				<div class="stc-field">
					<span class="stc-label" data-wp-text="context.shipment.dimensionsLabel"></span>
					<span class="stc-dimensions">
						<input class="stc-input" type="text" inputmode="decimal" data-field="lengthValue" aria-label="<?php echo esc_attr_x( 'Length', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--value="context.shipment.lengthValue" data-wp-bind--placeholder="context.shipment.contentLength" data-wp-on--input="actions.setField" data-wp-bind--disabled="context.shipment.dimensionsLocked" />
						<input class="stc-input" type="text" inputmode="decimal" data-field="widthValue" aria-label="<?php echo esc_attr_x( 'Width', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--value="context.shipment.widthValue" data-wp-bind--placeholder="context.shipment.contentWidth" data-wp-on--input="actions.setField" data-wp-bind--disabled="context.shipment.dimensionsLocked" />
						<input class="stc-input" type="text" inputmode="decimal" data-field="heightValue" aria-label="<?php echo esc_attr_x( 'Height', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--value="context.shipment.heightValue" data-wp-bind--placeholder="context.shipment.contentHeight" data-wp-on--input="actions.setField" data-wp-bind--disabled="context.shipment.dimensionsLocked" />
					</span>
				</div>
			</div>
		</div>

		<div class="stc-os-slot" data-slot="afterLeftColumn" data-wp-watch="callbacks.renderSlot" hidden></div>

		<dl class="stc-os-details">
			<div data-wp-bind--hidden="!context.shipment.showTrackingDetail">
				<dt><?php echo esc_html_x( 'Track & Trace', 'shipments', 'shiptastic-for-woocommerce' ); ?></dt>
				<dd><a target="_blank" rel="noopener noreferrer" data-wp-bind--href="context.shipment.trackingUrl" data-wp-text="context.shipment.trackingId"></a></dd>
			</div>
			<div data-wp-bind--hidden="!context.shipment.weight">
				<dt><?php echo esc_html_x( 'Total weight', 'shipments', 'shiptastic-for-woocommerce' ); ?></dt>
				<dd data-wp-text="context.shipment.weight"></dd>
			</div>
			<div data-wp-bind--hidden="!context.shipment.warehouse">
				<dt><?php echo esc_html_x( 'Warehouse', 'shipments', 'shiptastic-for-woocommerce' ); ?></dt>
				<dd data-wp-text="context.shipment.warehouse"></dd>
			</div>
		</dl>

		<?php /* Items: steppers, swipe (right: +1, left: -1) and drag & drop (handle) like the fulfillment app. */ ?>
		<section class="stc-os-section stc-os-section-items">
			<h4 class="stc-section-title"><?php echo esc_html_x( 'Items', 'shipments', 'shiptastic-for-woocommerce' ); ?></h4>
			<ul class="stc-os-items stc-os-items-editable">
				<template data-wp-each--item="context.shipment.items" data-wp-each-key="context.item.id">
					<li class="stc-os-item stc-item" data-wp-class--is-child="context.item.isChild" data-wp-bind--data-stc-swipe="!context.item.isReadonly" data-wp-bind--data-stc-draggable="context.item.isMovable" data-stc-drag-anywhere data-wp-class--is-swipeable="!context.item.isReadonly" data-wp-on--stcswipe="actions.itemSwipe" data-wp-on--stcdrop="actions.itemDrop">
						<span class="stc-drag-handle" data-stc-drag-handle aria-hidden="true" data-wp-class--is-disabled="!context.item.isMovable">&#x2807;</span>
						<span class="stc-os-item-image"><img alt="" loading="lazy" data-wp-bind--src="context.item.image" data-wp-bind--hidden="!context.item.image" /></span>
						<span class="stc-os-item-name">
							<span data-wp-text="context.item.name"></span>
							<small data-wp-text="context.item.sku" data-wp-bind--hidden="!context.item.sku"></small>
							<span class="stc-os-slot" data-slot="name" data-slot-scope="item" data-wp-watch="callbacks.renderSlot" hidden></span>
						</span>
						<span class="stc-os-item-reason" data-wp-bind--hidden="!context.shipment.isReturn">
							<select data-wp-on--change="actions.setReturnReason" data-wp-bind--disabled="context.item.isReadonly" aria-label="<?php echo esc_attr_x( 'Return reason', 'shipments', 'shiptastic-for-woocommerce' ); ?>">
								<template data-wp-each--option="context.item.returnReasons" data-wp-each-key="context.option.value">
									<option data-wp-bind--value="context.option.value" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.title"></option>
								</template>
							</select>
							<span class="stc-os-slot" data-slot="return_reason" data-slot-scope="item" data-wp-watch="callbacks.renderSlot" hidden></span>
						</span>
						<span class="stc-stepper" data-wp-bind--hidden="context.item.isReadonly">
							<button type="button" class="stc-stepper-button" data-wp-on--click="actions.decrement" data-wp-bind--disabled="state.isBusy" aria-label="<?php echo esc_attr_x( 'Decrease', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 11.25h12v1.5H6z"/></svg></button>
							<input type="number" class="stc-stepper-value" min="1" step="1" data-wp-bind--max="context.item.max" data-wp-bind--value="context.item.quantity" data-wp-on--input="actions.setQuantity" aria-label="<?php echo esc_attr_x( 'Quantity', 'shipments', 'shiptastic-for-woocommerce' ); ?>" />
							<button type="button" class="stc-stepper-button" data-wp-on--click="actions.increment" data-wp-bind--disabled="!context.item.canIncrement" aria-label="<?php echo esc_attr_x( 'Increase', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg></button>
						</span>
						<span class="stc-os-item-quantity" data-wp-bind--hidden="!context.item.isReadonly">&times; <span data-wp-text="context.item.quantity"></span></span>
						<span class="stc-os-slot" data-slot="quantity" data-slot-scope="item" data-wp-watch="callbacks.renderSlot" hidden></span>
						<span class="stc-os-slot" data-slot="action" data-slot-scope="item" data-wp-watch="callbacks.renderSlot" hidden></span>
					</li>
				</template>
			</ul>
			<p class="stc-drop-hint" data-wp-bind--hidden="context.shipment.items.length"><?php echo esc_html_x( 'Drop items here or add them from the list above.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<div class="stc-os-item-links">
				<button type="button" class="button-link stc-os-has-icon" data-wp-on--click="actions.toggleAddItem" data-wp-bind--hidden="!context.shipment.addableItems.length" data-wp-class--is-hidden="context.shipment.isAdding" data-wp-bind--disabled="state.isBusy"><svg class="stc-os-plus" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg><?php echo esc_html_x( 'Add item', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				<span class="stc-os-slot" data-slot="itemActions" data-wp-watch="callbacks.renderSlot" hidden></span>
			</div>
			<div class="stc-os-add-item" data-wp-bind--hidden="!context.shipment.isAdding">
				<select class="stc-input" data-wp-on--change="actions.setAddItem" aria-label="<?php echo esc_attr_x( 'Item', 'shipments', 'shiptastic-for-woocommerce' ); ?>">
					<option value=""><?php echo esc_html_x( 'Choose an item', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
					<template data-wp-each--option="context.shipment.addableItems" data-wp-each-key="context.option.id">
						<option data-wp-bind--value="context.option.id" data-wp-bind--selected="context.option.selected" data-wp-text="context.option.name"></option>
					</template>
				</select>
				<input type="number" class="stc-os-quantity" min="1" step="1" data-wp-bind--value="context.shipment.addItemQuantity" data-wp-on--input="actions.setAddItemQuantity" aria-label="<?php echo esc_attr_x( 'Quantity', 'shipments', 'shiptastic-for-woocommerce' ); ?>" />
				<button type="button" class="button button-primary" data-wp-on--click="actions.addItem" data-wp-bind--disabled="state.isBusy" data-wp-class--is-loading="state.isLoading.addItem"><?php echo esc_html_x( 'Add', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				<button type="button" class="button-link stc-os-has-icon stc-os-cancel-link" data-wp-on--click="actions.toggleAddItem"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
		</section>

		<?php /* Receiving: still expected (e.g. missing units of a checked return), may be marked as not returned. */ ?>
		<p class="stc-os-not-returned" data-wp-bind--hidden="!context.shipment.receiving.canMarkNotReturned">
			<span class="description"><?php echo esc_html_x( 'Still expected. In case the customer keeps the items:', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			<button type="button" class="button" data-wp-on--click="actions.markNotReturned" data-wp-bind--hidden="context.shipment.receiving.isConfirmingNotReturned" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Mark as not returned', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			<span data-wp-bind--hidden="!context.shipment.receiving.isConfirmingNotReturned">
				<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.cancelNotReturned"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				<button type="button" class="button stc-os-delete-confirm" data-wp-on--click="actions.markNotReturned" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Yes, not returned (no refund)', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</span>
		</p>

		<?php /* Receiving: check results of incoming shipments and the decision on shipments on hold. */ ?>
		<section class="stc-os-section stc-os-section-receiving" data-wp-bind--hidden="!context.shipment.receiving.hasCheck">
			<h4 class="stc-section-title"><?php echo esc_html_x( 'Check', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></h4>
			<div class="stc-os-receiving-head" data-wp-bind--hidden="!context.shipment.receiving.isOnHold">
				<p class="stc-os-notice" data-type="warning"><span data-wp-text="context.shipment.receiving.holdTitle"></span></p>
				<button type="button" class="button" data-wp-on--click="actions.toggleDecision" data-wp-bind--hidden="!state.canStartDecision" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Decide', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
			<p class="description" data-wp-bind--hidden="!context.shipment.receiving.isDeciding"><?php echo esc_html_x( 'Decide per unit. A deduction (incl. tax) is subtracted from the refund of an accepted unit, its note is shown to the customer as the reason.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<?php /* Column titles of the issue rows while deciding (same columns as .stc-os-issue). */ ?>
			<div class="stc-os-issue stc-os-issue-columns" aria-hidden="true" data-wp-bind--hidden="!context.shipment.receiving.isDeciding">
				<span><?php echo esc_html_x( 'Unit', 'shipments-receiving-column', 'shiptastic-for-woocommerce' ); ?></span>
				<span><?php echo esc_html_x( 'Decision', 'shipments-receiving-column', 'shiptastic-for-woocommerce' ); ?></span>
				<span><?php echo esc_html_x( 'Deduction', 'shipments-receiving-column', 'shiptastic-for-woocommerce' ); ?></span>
			</div>
			<?php /* Items with their check results, the issues (units) of an item and their decisions beneath it. */ ?>
			<ul class="stc-os-receiving-results">
				<template data-wp-each--result="context.shipment.receiving.items" data-wp-each-key="context.result.id">
					<li data-wp-class--has-issue="context.result.hasIssue">
						<span data-wp-text="context.result.name"></span> <small data-wp-text="context.result.resultText"></small>
						<ul class="stc-os-issues" data-wp-bind--hidden="!context.result.issues.length">
							<template data-wp-each--issue="context.result.issues" data-wp-each-key="context.issue.key">
								<?php require __DIR__ . '/receiving-issue.php'; ?>
							</template>
						</ul>
					</li>
				</template>
			</ul>
			<div class="stc-os-unexpected" data-wp-bind--hidden="!context.shipment.receiving.hasUnexpectedIssues">
				<span class="stc-os-unexpected-title"><?php echo esc_html_x( 'Not part of the return', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				<ul class="stc-os-issues">
					<template data-wp-each--issue="context.shipment.receiving.unexpectedIssues" data-wp-each-key="context.issue.key">
								<?php require __DIR__ . '/receiving-issue.php'; ?>
					</template>
				</ul>
			</div>
			<p class="description" data-wp-bind--hidden="!context.shipment.receiving.summary" data-wp-text="context.shipment.receiving.summary"></p>
			<p class="description" data-wp-bind--hidden="!context.shipment.receiving.note" data-wp-text="context.shipment.receiving.note"></p>
			<ul class="stc-os-receiving-photos" data-wp-bind--hidden="!context.shipment.receiving.hasPhotos">
				<template data-wp-each--photo="context.shipment.receiving.photos" data-wp-each-key="context.photo.key">
					<li><a target="_blank" data-wp-bind--href="context.photo.url" data-wp-bind--title="context.photo.date"><img alt="<?php echo esc_attr_x( 'Photo of the check', 'shipments', 'shiptastic-for-woocommerce' ); ?>" loading="lazy" data-wp-bind--src="context.photo.url" /></a></li>
				</template>
			</ul>
			<p class="stc-os-notice" data-type="warning" data-wp-bind--hidden="!context.shipment.receiving.refundText" data-wp-text="context.shipment.receiving.refundText"></p>
			<p class="description" data-wp-bind--hidden="!state.isDecisionForbidden"><?php echo esc_html_x( 'Shop managers decide on shipments on hold.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>

			<div class="stc-os-decision" data-wp-bind--hidden="!context.shipment.receiving.isDeciding">
				<label class="stc-os-decision-note">
					<span><?php echo esc_html_x( 'Note (internal)', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<textarea rows="2" data-wp-bind--value="context.shipment.receiving.resolveNote" data-wp-on--input="actions.setDecisionNote"></textarea>
				</label>
				<p class="stc-os-notice" data-type="error" role="alert" data-wp-bind--hidden="!state.showDecisionError"><?php echo esc_html_x( 'Please decide on every damaged unit and unexpected item (incl. the number of the other order) or accept all.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<div class="stc-os-decision-actions">
					<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.toggleDecision"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="button" data-wp-on--click="actions.acceptAll" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Accept all and lift the hold', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="button button-primary" data-wp-on--click="actions.resolve" data-wp-bind--disabled="state.isBusy" data-wp-class--is-loading="state.isLoading.resolve"><?php echo esc_html_x( 'Save decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></button>
				</div>
			</div>
		</section>

		<div class="stc-os-slot" data-slot="afterFields" data-wp-watch="callbacks.renderSlot" hidden></div>

		<?php /* Documents (label, attachments) as compact chips with icon actions, the title opens the document or creates a missing one. */ ?>
		<section class="stc-os-section stc-os-section-documents" data-wp-bind--hidden="!context.shipment.hasDocuments">
			<h4 class="stc-section-title"><?php echo esc_html_x( 'Documents', 'shipments', 'shiptastic-for-woocommerce' ); ?></h4>
			<div class="stc-os-documents">
				<div class="stc-os-slot" data-slot="beforeLabel" data-wp-watch="callbacks.renderSlot" hidden></div>
				<div class="stc-os-document" data-wp-bind--hidden="!context.shipment.label.isSupported" data-wp-class--has-file="context.shipment.label.exists" data-wp-class--can-create="context.shipment.label.canCreate" data-wp-class--is-pending="context.shipment.label.isPending" data-wp-on--click="actions.labelCardClick">
					<span class="dashicons dashicons-tag stc-os-document-icon" aria-hidden="true"></span>
					<a class="stc-os-document-title" target="_blank" rel="noopener noreferrer" data-wp-on--click="actions.labelTitleClick" data-wp-bind--href="context.shipment.label.downloadUrl" data-wp-text="context.shipment.label.title" data-wp-bind--title="context.shipment.label.title"></a>
					<span class="stc-os-document-pending" data-wp-bind--hidden="!context.shipment.label.isPending"><?php echo esc_html_x( 'unsaved', 'shipments-label', 'shiptastic-for-woocommerce' ); ?></span>
					<span class="stc-os-document-actions" data-wp-class--is-hidden="context.shipment.label.isConfirmingDelete">
						<button type="button" class="button button-primary button-small stc-os-doc-button" data-wp-on--click="actions.createLabel" data-wp-bind--hidden="!context.shipment.label.canCreate" data-wp-bind--disabled="state.isBusy" title="<?php echo esc_attr_x( 'Create label', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Create label', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--title="state.createLabelTitle" data-wp-bind--aria-label="state.createLabelTitle"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></button>
						<button type="button" class="button button-small stc-os-doc-button stc-os-doc-delete" data-wp-on--click="actions.confirmDeleteLabel" data-wp-bind--hidden="!context.shipment.label.exists" title="<?php echo esc_attr_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
						<span class="stc-os-slot stc-os-document-slot" data-slot="actions" data-slot-scope="label" data-wp-watch="callbacks.renderSlot" hidden></span>
					</span>
					<span class="stc-os-confirm" data-wp-bind--hidden="!context.shipment.label.isConfirmingDelete">
						<button type="button" class="button button-small stc-os-delete-confirm" data-wp-on--click="actions.deleteLabel" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
						<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.confirmDeleteLabel"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					</span>
				</div>

				<template data-wp-each--attachment="context.shipment.attachments" data-wp-each-key="context.attachment.type">
					<div class="stc-os-document" data-wp-on--click="actions.attachmentCardClick" data-wp-bind--title="context.attachment.hint" data-wp-class--has-file="context.attachment.exists" data-wp-class--can-create="context.attachment.canCreate" data-wp-class--is-dragging="context.attachment.isDragging" data-wp-on--dragover="actions.dragAttachment" data-wp-on--dragleave="actions.dragAttachmentLeave" data-wp-on--drop="actions.dropAttachment">
						<span class="dashicons dashicons-media-document stc-os-document-icon" aria-hidden="true"></span>
						<a class="stc-os-document-title" target="_blank" rel="noopener noreferrer" data-wp-on--click="actions.attachmentTitleClick" data-wp-bind--href="context.attachment.downloadUrl" data-wp-text="context.attachment.title" data-wp-bind--title="context.attachment.title"></a>
						<span class="stc-os-document-actions" data-wp-class--is-hidden="context.attachment.isConfirmingDelete">
							<button type="button" class="button button-small stc-os-doc-button" data-wp-on--click="actions.createAttachment" data-wp-bind--hidden="!context.attachment.canCreate" data-wp-bind--disabled="state.isBusy" data-wp-bind--title="context.attachment.createName" data-wp-bind--aria-label="context.attachment.createName"><span class="dashicons" data-wp-class--dashicons-plus-alt2="!context.attachment.exists" data-wp-class--dashicons-update="context.attachment.exists" aria-hidden="true"></span></button>
							<span class="stc-os-slot stc-os-document-slot" data-slot="actions" data-slot-scope="attachment" data-wp-watch="callbacks.renderSlot" hidden></span>
							<label class="button button-small stc-os-doc-button stc-os-upload" data-wp-bind--hidden="!context.attachment.canUpload" title="<?php echo esc_attr_x( 'Upload', 'shipments', 'shiptastic-for-woocommerce' ); ?>">
								<span class="dashicons dashicons-upload" aria-hidden="true"></span>
								<span class="screen-reader-text"><?php echo esc_html_x( 'Upload', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
								<input type="file" class="screen-reader-text" data-wp-bind--accept="context.attachment.accept" data-wp-on--change="actions.uploadAttachment" data-wp-bind--disabled="state.isBusy" />
							</label>
							<button type="button" class="button button-small stc-os-doc-button stc-os-doc-delete" data-wp-on--click="actions.confirmDeleteAttachment" data-wp-bind--hidden="!context.attachment.canDelete" title="<?php echo esc_attr_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
						</span>
						<span class="stc-os-confirm" data-wp-bind--hidden="!context.attachment.isConfirmingDelete">
							<button type="button" class="button button-small stc-os-delete-confirm" data-wp-on--click="actions.deleteAttachment" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
							<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.confirmDeleteAttachment"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
						</span>
					</div>
				</template>
				<div class="stc-os-slot" data-slot="afterRightColumn" data-wp-watch="callbacks.renderSlot" hidden></div>
			</div>
		</section>

		<footer class="stc-os-shipment-footer">
			<span class="stc-os-slot stc-os-shipment-actions" data-slot="actions" data-wp-watch="callbacks.renderSlot" hidden></span>
			<span class="stc-os-shipment-delete" data-wp-bind--hidden="!context.shipment.canDelete">
				<button type="button" class="button-link button-link-delete" data-wp-on--click="actions.confirmDelete" data-wp-bind--hidden="context.shipment.isConfirmingDelete"><?php echo esc_html_x( 'Delete shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				<span class="stc-os-confirm" data-wp-bind--hidden="!context.shipment.isConfirmingDelete">
					<?php echo esc_html_x( 'Do you really want to delete the shipment?', 'shipments', 'shiptastic-for-woocommerce' ); ?>
					<button type="button" class="button button-small stc-os-delete-confirm" data-wp-on--click="actions.deleteShipment" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Delete', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.confirmDelete"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				</span>
			</span>
		</footer>
	</div>
</article>
