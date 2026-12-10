<?php
/**
 * Order shipments (edit order screen). Rendered with the Interactivity API (shiptastic/order-shipments), see
 * Admin\OrderShipments\App.
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="stc-os" data-wp-interactive="shiptastic/order-shipments" data-wp-init="callbacks.init" data-wp-bind--aria-busy="state.isBusy" data-wp-class--is-busy="state.isBusy" data-wp-class--is-syncing="state.isSyncing">
	<?php /* Unsaved changes are saved with the order (MetaBox::save()). */ ?>
	<input type="hidden" name="stc_order_shipments" value="" data-wp-bind--value="state.pendingJson" />

	<header class="stc-os-header">
		<div class="stc-os-header-title">
			<h2><?php echo esc_html_x( 'Shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?></h2>
			<span class="stc-os-pill" data-wp-bind--data-status="state.shippingStatus.status" data-wp-text="state.shippingStatus.title"></span>
			<?php /* Requests taking longer (shown after a short delay, see the styles). */ ?>
			<span class="stc-os-spinner" aria-hidden="true"></span>
		</div>
		<div class="stc-os-progress" data-wp-bind--hidden="!state.progress.total">
			<div class="stc-os-progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" data-wp-bind--aria-valuenow="state.progress.percent">
				<span data-wp-bind--style="state.progress.style"></span>
			</div>
			<span class="stc-os-progress-text" data-wp-text="state.progress.text"></span>
		</div>
	</header>

	<div class="stc-os-notices" aria-live="polite">
		<template data-wp-each--notice="state.notices">
			<div class="stc-os-notice" data-wp-bind--data-type="context.notice.type">
				<p data-wp-text="context.notice.message"></p>
				<button type="button" class="stc-os-notice-dismiss" data-wp-on--click="actions.dismissNotice" aria-label="<?php echo esc_attr_x( 'Dismiss', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
			</div>
		</template>
	</div>

	<?php /* Items the customer sends in first, e.g. for repair (shipped back once received) or buy-back, see InboundShipment. */ ?>
	<section class="stc-os-inbound" data-wp-bind--hidden="!state.hasInboundItems">
		<div class="stc-os-inbound-header">
			<h3 class="stc-section-title"><?php echo esc_html_x( 'Sent in by the customer', 'shipments', 'shiptastic-for-woocommerce' ); ?></h3>
			<span class="stc-os-pill" data-wp-bind--data-status="state.inboundStatus.status" data-wp-text="state.inboundStatus.title"></span>
		</div>

		<template data-wp-each--shipment="state.inbound" data-wp-each-key="context.shipment.key">
			<?php require __DIR__ . '/shipment.php'; ?>
		</template>

		<div class="stc-os-awaiting" data-wp-bind--hidden="!state.hasItemsAwaiting">
			<div class="stc-os-awaiting-header">
				<p class="stc-os-awaiting-title" data-wp-text="state.awaitingTitle"><?php echo esc_html_x( 'Shipped once the items sent in are received', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<?php /* Other items (e.g. accessories) may be shipped right away, items sent back only once received. */ ?>
				<button type="button" class="button button-small" data-wp-on--click="actions.shipNow" data-wp-bind--hidden="!state.canShipNow" data-wp-bind--disabled="state.isBusy" data-wp-class--is-loading="state.isLoading.shipNow" title="<?php echo esc_attr_x( 'Ship the other items right away instead of along with the items sent back', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><?php echo esc_html_x( 'Ship other items now', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
			<ul class="stc-os-items">
				<template data-wp-each--item="state.itemsAwaiting" data-wp-each-key="context.item.id">
					<li class="stc-os-item">
						<span class="stc-os-item-image"><img alt="" loading="lazy" data-wp-bind--src="context.item.image" data-wp-bind--hidden="!context.item.image" /></span>
						<span class="stc-os-item-name">
							<span data-wp-text="context.item.name"></span>
							<small data-wp-text="context.item.meta" data-wp-bind--hidden="!context.item.meta"></small>
						</span>
						<span class="stc-os-item-quantity">&times; <span data-wp-text="context.item.awaiting"></span></span>
					</li>
				</template>
			</ul>
		</div>

		<div class="stc-os-add-inbound" data-wp-bind--hidden="!state.isAddingInbound">
			<ul class="stc-os-items">
				<template data-wp-each--item="state.inboundItems" data-wp-each-key="context.item.id">
					<li class="stc-os-item stc-os-item-no-image">
						<span class="stc-os-item-name" data-wp-text="context.item.name"></span>
						<span class="stc-os-item-quantity">
							<input type="number" class="stc-os-quantity" min="0" step="1" data-wp-bind--max="context.item.max" data-wp-bind--value="context.item.quantity" data-wp-on--input="actions.setInboundQuantity" aria-label="<?php echo esc_attr_x( 'Quantity', 'shipments', 'shiptastic-for-woocommerce' ); ?>" />
							<span class="stc-os-max">/ <span data-wp-text="context.item.max"></span></span>
						</span>
					</li>
				</template>
			</ul>
			<label class="stc-os-checkbox">
				<input type="checkbox" data-wp-bind--checked="state.inboundReceived" data-wp-on--change="actions.setInboundReceived" />
				<?php echo esc_html_x( 'Received already (e.g. dropped off in person)', 'shipments', 'shiptastic-for-woocommerce' ); ?>
			</label>
			<div class="stc-os-inline-actions">
				<button type="button" class="button button-primary" data-wp-on--click="actions.createInbound" data-wp-bind--disabled="state.isBusy" data-wp-class--is-loading="state.isLoading.createInbound"><?php echo esc_html_x( 'Add', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.toggleAddInbound"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
		</div>

		<button type="button" class="button stc-os-has-icon" data-wp-on--click="actions.toggleAddInbound" data-wp-bind--hidden="!state.needsInbound" data-wp-class--is-hidden="state.isAddingInbound" data-wp-bind--disabled="state.isBusy"><svg class="stc-os-plus" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg><?php echo esc_html_x( 'Add inbound shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
	</section>

	<?php /* Items not yet in a shipment (pool), drop target to remove items from shipments. */ ?>
	<section class="stc-os-left" data-stc-drop="pool" data-wp-bind--hidden="!state.hasItems" data-wp-class--is-empty="!state.hasItemsLeft">
		<h3 class="stc-section-title"><?php echo esc_html_x( 'Not yet in a shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?></h3>
		<ul class="stc-os-items">
			<template data-wp-each--item="state.itemsLeft" data-wp-each-key="context.item.id">
				<li class="stc-os-item stc-item is-swipeable" data-stc-swipe data-stc-draggable data-stc-drag-anywhere data-wp-on--stcswipe="actions.poolSwipe" data-wp-on--stcdrop="actions.poolDrop">
					<span class="stc-drag-handle" data-stc-drag-handle aria-hidden="true">&#x2807;</span>
					<span class="stc-os-item-image"><img alt="" loading="lazy" data-wp-bind--src="context.item.image" data-wp-bind--hidden="!context.item.image" /></span>
					<span class="stc-os-item-name">
						<span data-wp-text="context.item.name"></span>
						<small data-wp-text="context.item.meta" data-wp-bind--hidden="!context.item.meta"></small>
					</span>
					<span class="stc-os-item-quantity">&times; <span data-wp-text="context.item.left"></span></span>
					<button type="button" class="stc-stepper-button" data-wp-on--click="actions.poolAdd" title="<?php echo esc_attr_x( 'Add to the shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Add to the shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg></button>
				</li>
			</template>
		</ul>
		<p class="stc-drop-hint"><?php echo esc_html_x( 'Drop items here to remove them from the shipment.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
	</section>

	<section class="stc-os-shipments">
		<p class="stc-os-empty" data-wp-bind--hidden="!state.showEmpty"><?php echo esc_html_x( 'No shipments created yet.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>

		<?php /* Creates shipments for the items left, drop target to put a new shipment together (created at once). */ ?>
		<div class="stc-os-new-shipment" data-stc-drop="new" data-wp-bind--hidden="!state.hasItems" data-wp-class--is-idle="!state.showNewShipment" data-wp-class--has-draft="state.hasDraft">
			<?php /* New shipments put together (several at once): items added with + go into the active one. */ ?>
			<div class="stc-os-drafts" data-wp-bind--hidden="!state.hasDraft">
				<template data-wp-each--draft="state.drafts" data-wp-each-key="context.draft.key">
					<article class="stc-os-shipment stc-os-draft is-expanded" data-wp-bind--data-stc-drop="context.draft.dropKey" data-wp-class--is-active="context.draft.isActive" data-wp-class--is-selectable="state.hasSeveralDrafts" data-wp-on--click="actions.selectDraft">
						<div class="stc-os-shipment-header">
							<span class="stc-os-shipment-summary">
								<span class="stc-os-shipment-title" data-wp-text="context.draft.title"></span>
								<span class="stc-os-pill" data-status="draft"><?php echo esc_html_x( 'Draft', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
							</span>
							<span class="stc-os-shipment-count" data-wp-text="context.draft.countText"></span>
							<button type="button" class="stc-os-icon-button stc-os-draft-remove" data-wp-on--click="actions.removeDraft" data-wp-bind--hidden="!state.hasSeveralDrafts" aria-label="<?php echo esc_attr_x( 'Remove this new shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?>" title="<?php echo esc_attr_x( 'Remove this new shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
						</div>
						<div class="stc-os-shipment-body">
							<ul class="stc-os-items stc-os-items-editable" data-wp-bind--hidden="!context.draft.items.length">
								<template data-wp-each--item="context.draft.items" data-wp-each-key="context.item.id">
									<li class="stc-os-item">
										<span class="stc-os-item-image"><img alt="" loading="lazy" data-wp-bind--src="context.item.image" data-wp-bind--hidden="!context.item.image" /></span>
										<span class="stc-os-item-name">
											<span data-wp-text="context.item.name"></span>
											<small data-wp-text="context.item.sku" data-wp-bind--hidden="!context.item.sku"></small>
										</span>
										<span class="stc-stepper">
											<button type="button" class="stc-stepper-button" data-wp-on--click="actions.draftDecrement" aria-label="<?php echo esc_attr_x( 'Decrease', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 11.25h12v1.5H6z"/></svg></button>
											<span class="stc-stepper-value" data-wp-text="context.item.quantity"></span>
											<button type="button" class="stc-stepper-button" data-wp-on--click="actions.draftIncrement" data-wp-bind--disabled="!context.item.canIncrement" aria-label="<?php echo esc_attr_x( 'Increase', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg></button>
										</span>
									</li>
								</template>
							</ul>
							<p class="stc-drop-hint" data-wp-bind--hidden="context.draft.items.length"><?php echo esc_html_x( 'Add items with + or drop them here.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
						</div>
					</article>
				</template>
				<footer class="stc-os-draft-footer">
					<button type="button" class="stc-os-draft-discard" data-wp-on--click="actions.discardDraft" data-wp-bind--disabled="state.isBusy"><?php echo esc_html_x( 'Discard', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="button stc-os-has-icon" data-wp-on--click="actions.addDraft" data-wp-bind--hidden="!state.hasItemsLeft" data-wp-bind--disabled="state.isBusy"><svg class="stc-os-plus" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg><?php echo esc_html_x( 'Add shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="button button-primary" data-wp-on--click="actions.createDraft" data-wp-bind--disabled="!state.canCreateDrafts" data-wp-class--is-loading="state.isLoading.draft" data-wp-text="state.createDraftsText"><?php echo esc_html_x( 'Create shipment', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				</footer>
			</div>
			<button type="button" class="button stc-os-has-icon" data-wp-on--click="actions.createShipments" data-wp-class--is-loading="state.isLoading.createShipments" data-wp-bind--hidden="!state.hasItemsLeft" data-wp-class--is-hidden="state.hasDraft" data-wp-bind--disabled="state.isBusy"><svg class="stc-os-plus" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg><?php echo esc_html_x( 'Create shipment(s)', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			<span class="stc-os-new-shipment-hint" data-wp-class--is-hidden="state.hasDraft"><?php echo esc_html_x( 'Drop items here to create a new shipment.', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
		</div>

		<template data-wp-each--shipment="state.shipments" data-wp-each-key="context.shipment.key">
			<?php require __DIR__ . '/shipment.php'; ?>
		</template>

	</section>

	<section class="stc-os-returns" data-wp-bind--hidden="!state.hasReturns">
		<h3 class="stc-section-title"><?php echo esc_html_x( 'Returns', 'shipments', 'shiptastic-for-woocommerce' ); ?></h3>

		<template data-wp-each--shipment="state.returns" data-wp-each-key="context.shipment.key">
			<?php require __DIR__ . '/shipment.php'; ?>
		</template>
	</section>

	<section class="stc-os-add-return" data-wp-bind--hidden="!state.isAddingReturn">
		<h3 class="stc-section-title"><?php echo esc_html_x( 'Add Return', 'shipments', 'shiptastic-for-woocommerce' ); ?></h3>
		<ul class="stc-os-items">
			<template data-wp-each--item="state.returnableItems" data-wp-each-key="context.item.id">
				<li class="stc-os-item stc-os-item-no-image">
					<span class="stc-os-item-name" data-wp-text="context.item.name"></span>
					<span class="stc-os-item-quantity">
						<input type="number" class="stc-os-quantity" min="0" step="1" data-wp-bind--max="context.item.max" data-wp-bind--value="context.item.quantity" data-wp-on--input="actions.setReturnQuantity" aria-label="<?php echo esc_attr_x( 'Quantity', 'shipments', 'shiptastic-for-woocommerce' ); ?>" />
						<span class="stc-os-max">/ <span data-wp-text="context.item.max"></span></span>
					</span>
				</li>
			</template>
		</ul>
		<div class="stc-os-inline-actions">
			<button type="button" class="button button-primary" data-wp-on--click="actions.createReturn" data-wp-bind--disabled="state.isBusy" data-wp-class--is-loading="state.isLoading.createReturn"><?php echo esc_html_x( 'Add', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			<button type="button" class="button-link stc-os-cancel-link" data-wp-on--click="actions.toggleAddReturn"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
		</div>
	</section>

	<footer class="stc-os-footer">
		<span class="stc-os-slot" data-slot="actions" data-slot-scope="app" data-wp-watch="callbacks.renderSlot" hidden></span>
		<button type="button" class="button-link stc-os-has-icon" data-wp-on--click="actions.toggleAddReturn" data-wp-bind--hidden="!state.needsReturn" data-wp-bind--disabled="state.isBusy"><svg class="stc-os-plus" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M11 12.5V17.5H12.5V12.5H17.5V11H12.5V6H11V11H6V12.5H11Z"/></svg><?php echo esc_html_x( 'Add return', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
		<div class="stc-os-footer-save" data-wp-bind--hidden="!state.isDirty">
			<span class="stc-os-dirty"><?php echo esc_html_x( 'Unsaved changes', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			<button type="button" class="button button-primary" data-wp-on--click="actions.save" data-wp-bind--disabled="state.isBusy" data-wp-class--is-loading="state.isLoading.save"><?php echo esc_html_x( 'Save', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
		</div>
	</footer>
</div>
