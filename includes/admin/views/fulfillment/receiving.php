<?php
/**
 * Receiving within the overview (receiving.js): incoming shipments (returns, inbound shipments) expected, arrived and on
 * hold, a scan field finding them (tracking number, shipment or order number, name) and the sheet checking a shipment
 * (OK/damaged units per item, unexpected items), creating a return for parcels without one and refunding (managers).
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="stc-receiving" data-wp-on-document--keydown="actions.receiving.onDocumentKeydown">
	<div class="stc-scan stc-receiving-scan">
		<label class="screen-reader-text" for="stc-receiving-code"><?php echo esc_html_x( 'Scan the label or enter a tracking, return or order number', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
		<input id="stc-receiving-code" class="stc-input" type="search" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" placeholder="<?php echo esc_attr_x( 'Scan the label or enter a tracking, return or order number', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--value="state.receiving.code" data-wp-on--input="actions.receiving.setCode" data-wp-on--keydown="actions.receiving.onScanKeydown" />
		<button type="button" class="stc-button" data-wp-on--click="actions.receiving.search" data-wp-bind--disabled="!state.canReceivingSearch" data-wp-class--is-loading="state.receiving.searching"><?php echo esc_html_x( 'Find', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
	</div>
	<p class="stc-hint" role="status" data-wp-bind--hidden="!state.receiving.notice" data-wp-class--stc-error-text="state.receiving.error" data-wp-text="state.receiving.notice"></p>

	<?php /* Checks made offline: waiting for the connection, the ones which could not be saved (e.g. checked on another device meanwhile). */ ?>
	<div class="stc-sync-conflicts" role="alert" data-wp-bind--hidden="!state.hasReceivingConflicts">
		<ul>
			<template data-wp-each--conflict="state.receivingConflicts" data-wp-each-key="context.conflict.id">
				<li><strong data-wp-text="context.conflict.title"></strong> <span data-wp-text="context.conflict.message"></span></li>
			</template>
		</ul>
		<button type="button" class="stc-button is-small" data-wp-on--click="actions.receiving.dismissConflicts"><?php echo esc_html_x( 'Dismiss', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
	</div>
	<div class="stc-sync-waiting" role="status" data-wp-bind--hidden="!state.hasReceivingPending">
		<div class="stc-sync-waiting-header">
			<span data-wp-text="state.receivingPendingText"></span>
			<button type="button" class="stc-button is-small" data-wp-on--click="actions.sync" data-wp-bind--hidden="!state.online" data-wp-bind--disabled="state.sync.running"><?php echo esc_html_x( 'Sync now', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
		</div>
	</div>

	<?php /* Search results: several shipments (e.g. several returns of an order) or an order without a prepared return. */ ?>
	<section class="stc-receiving-results" data-wp-bind--hidden="!state.hasReceivingResults">
		<div class="stc-panel-toolbar">
			<strong><?php echo esc_html_x( 'Found', 'shipments', 'shiptastic-for-woocommerce' ); ?></strong>
			<button type="button" class="stc-button is-small is-tertiary" data-wp-on--click="actions.receiving.clearResults"><?php echo esc_html_x( 'Clear', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
		</div>
		<ul class="stc-cards">
			<template data-wp-each--receiving_item="state.receiving.results" data-wp-each-key="context.receiving_item.id">
				<li class="stc-card stc-receiving-card" data-wp-class--is-loading="state.isReceivingCardOpening">
					<button type="button" class="stc-card-body stc-card-button" data-wp-on--click="actions.receiving.open">
						<strong class="stc-card-title" data-wp-text="context.receiving_item.title"></strong>
						<span class="stc-card-meta" data-wp-text="state.receivingItemMeta"></span>
					</button>
					<span class="stc-badge stc-status-badge" data-wp-bind--hidden="state.isReceivingItemPending" data-wp-bind--data-status="context.receiving_item.status" data-wp-text="context.receiving_item.status_title"></span>
				<span class="stc-badge is-warning" data-wp-bind--hidden="!state.isReceivingItemPending"><?php echo esc_html_x( 'Waiting for sync', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				</li>
			</template>
		</ul>
		<div class="stc-card stc-receiving-order" data-wp-bind--hidden="!state.receiving.order">
			<div class="stc-card-body">
				<strong class="stc-card-title" data-wp-text="state.receivingOrderTitle"></strong>
				<span class="stc-card-meta" data-wp-text="state.receiving.order.customer"></span>
				<span class="stc-hint" data-wp-bind--hidden="state.receivingOrderHasItems"><?php echo esc_html_x( 'All items of this order are part of returns already.', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			</div>
			<div class="stc-card-actions" data-wp-bind--hidden="!state.receivingOrderHasItems">
				<button type="button" class="stc-button" data-wp-on--click="actions.receiving.openCreate"><?php echo esc_html_x( 'Create return and check it', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
		</div>
	</section>

	<?php /* Lists, tabs like the ones of the queue. */ ?>
	<nav class="stc-tabs stc-receiving-lists" role="tablist" aria-label="<?php echo esc_attr_x( 'Incoming shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?>">
		<?php
		foreach ( array(
			'arrived'  => _x( 'Arrived', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
			'expected' => _x( 'Expected', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
			'on_hold'  => _x( 'On hold', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
		) as $receiving_list => $receiving_list_title ) :
			?>
			<button type="button" role="tab" class="stc-tab" data-wp-context='<?php echo wp_json_encode( array( 'receiving_list' => $receiving_list ) ); ?>' data-wp-on--click="actions.receiving.setList" data-wp-class--is-active="state.isReceivingListActive" data-wp-bind--aria-selected="state.isReceivingListActive">
				<?php echo esc_html( $receiving_list_title ); ?> <span class="stc-count" data-wp-text="state.receivingListCount"></span>
			</button>
		<?php endforeach; ?>
	</nav>

	<ul class="stc-list stc-skeleton-list" aria-hidden="true" data-wp-bind--hidden="!state.showReceivingSkeleton">
		<?php for ( $i = 0; $i < 3; $i++ ) : ?>
			<li class="stc-list-item stc-skeleton"><span class="stc-skeleton-line is-short"></span><span class="stc-skeleton-line"></span></li>
		<?php endfor; ?>
	</ul>
	<ul class="stc-cards">
		<template data-wp-each--receiving_item="state.receivingItems" data-wp-each-key="context.receiving_item.id">
			<li class="stc-card stc-receiving-card" data-wp-class--is-loading="state.isReceivingCardOpening">
				<button type="button" class="stc-card-body stc-card-button" data-wp-on--click="actions.receiving.open">
					<strong class="stc-card-title" data-wp-text="context.receiving_item.title"></strong>
					<span class="stc-card-meta" data-wp-text="state.receivingItemMeta"></span>
					<span class="stc-card-meta" data-wp-bind--hidden="!context.receiving_item.check.hold_title" data-wp-text="state.receivingHoldText"></span>
				</button>
				<span class="stc-badge stc-status-badge" data-wp-bind--hidden="state.isReceivingItemPending" data-wp-bind--data-status="context.receiving_item.status" data-wp-text="context.receiving_item.status_title"></span>
				<span class="stc-badge is-warning" data-wp-bind--hidden="!state.isReceivingItemPending"><?php echo esc_html_x( 'Waiting for sync', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			</li>
		</template>
	</ul>
	<p class="stc-empty" data-wp-bind--hidden="!state.showReceivingEmpty" data-wp-text="state.receivingEmptyText"></p>
	<p class="stc-hint" data-wp-bind--hidden="state.online"><?php echo esc_html_x( 'Offline: parcels stored on this device can be checked, they are synced once online.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
</div>

<div class="stc-sheet stc-receiving-sheet" role="dialog" aria-modal="true" aria-labelledby="stc-receiving-title" data-wp-bind--hidden="!state.receiving.sheet.open">
	<div class="stc-sheet-backdrop" data-wp-on--click="actions.receiving.closeSheet"></div>
	<div class="stc-sheet-panel">
		<header class="stc-sheet-header">
			<h2 id="stc-receiving-title" class="stc-sheet-title" data-wp-text="state.receivingSheetTitle"></h2>
			<div class="stc-sheet-actions">
				<button type="button" class="stc-icon-button stc-sheet-close" data-stc-sheet-close data-wp-on--click="actions.receiving.closeSheet" aria-label="<?php echo esc_attr_x( 'Close', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
			</div>
		</header>

		<div class="stc-sheet-body">
			<p class="stc-hint" data-wp-bind--hidden="!state.isReceivingLoading"><?php echo esc_html_x( 'Loading…', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<p class="stc-hint" data-wp-text="state.receivingSheetMeta"></p>

			<?php /* Check: units per item, OK by scanning (SKU/GTIN), "All OK" or the steppers, damaged units via the second stepper. */ ?>
			<div class="stc-receiving-check" data-wp-bind--hidden="!state.isReceivingCheck">
				<?php /* Same layout as the check list of the steps (pick, pack): progress, scan field, items (swipe: right +1 OK, left -1), "all" below. */ ?>
				<div class="stc-checklist-progress">
					<span class="stc-checklist-progress-text" aria-live="polite" data-wp-text="state.receivingProgressText"></span>
					<span class="stc-progress-bar" aria-hidden="true"><span class="stc-progress-bar-value" data-wp-bind--style="state.receivingProgressStyle"></span></span>
				</div>
				<div class="stc-scan">
					<label class="screen-reader-text" for="stc-receiving-item-code"><?php echo esc_html_x( 'Scan or enter SKU/GTIN', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
					<input id="stc-receiving-item-code" class="stc-input" type="text" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" enterkeyhint="done" placeholder="<?php echo esc_attr_x( 'Scan or enter SKU/GTIN', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-on--keydown="actions.receiving.onItemScanKeydown" />
				</div>
				<ul class="stc-item-list">
					<template data-wp-each--line="state.receiving.sheet.shipment.items" data-wp-each-key="context.line.id">
						<li class="stc-item stc-receiving-line is-swipeable" data-stc-swipe data-wp-on--stcswipe="actions.receiving.onSwipe" data-wp-class--is-complete="state.receivingLine.isComplete" data-wp-class--is-damaged="state.receivingLine.hasDamage" data-wp-class--is-scanned="state.receivingLine.isScanned">
							<span class="stc-item-thumb" aria-hidden="true"><img alt="" loading="lazy" data-wp-bind--hidden="!context.line.image" data-wp-bind--src="context.line.image" /></span>
							<div class="stc-item-body">
								<strong data-wp-text="context.line.name"></strong>
								<span class="stc-meta" data-wp-bind--hidden="!context.line.meta" data-wp-text="context.line.meta"></span>
								<span class="stc-meta" data-wp-text="state.receivingLine.metaText"></span>
							</div>
							<div class="stc-receiving-counts">
								<div class="stc-receiving-count">
									<span class="stc-label"><?php echo esc_html_x( 'OK', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></span>
									<div class="stc-stepper">
										<button type="button" class="stc-stepper-button" data-count="ok" data-wp-on--click="actions.receiving.decrement" data-wp-bind--disabled="state.receivingLine.isOkMin" data-wp-bind--aria-label="state.receivingLine.okLessLabel">&minus;</button>
										<span class="stc-stepper-value" data-wp-text="state.receivingLine.ok"></span>
										<button type="button" class="stc-stepper-button" data-count="ok" data-wp-on--click="actions.receiving.increment" data-wp-bind--disabled="state.receivingLine.isFull" data-wp-bind--aria-label="state.receivingLine.okMoreLabel">+</button>
									</div>
								</div>
								<div class="stc-receiving-count is-damaged">
									<span class="stc-label"><?php echo esc_html_x( 'Damaged', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></span>
									<div class="stc-stepper">
										<button type="button" class="stc-stepper-button" data-count="damaged" data-wp-on--click="actions.receiving.decrement" data-wp-bind--disabled="state.receivingLine.isDamagedMin" data-wp-bind--aria-label="state.receivingLine.damagedLessLabel">&minus;</button>
										<span class="stc-stepper-value" data-wp-text="state.receivingLine.damaged"></span>
										<button type="button" class="stc-stepper-button" data-count="damaged" data-wp-on--click="actions.receiving.increment" data-wp-bind--disabled="state.receivingLine.isDamagedMax" data-wp-bind--aria-label="state.receivingLine.damagedMoreLabel">+</button>
									</div>
								</div>
								<?php /* Units not within the parcel (units not counted at all count as missing as well). */ ?>
								<div class="stc-receiving-count is-missing">
									<span class="stc-label"><?php echo esc_html_x( 'Missing', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></span>
									<div class="stc-stepper">
										<button type="button" class="stc-stepper-button" data-count="missing" data-wp-on--click="actions.receiving.decrement" data-wp-bind--disabled="state.receivingLine.isMissingMin" data-wp-bind--aria-label="state.receivingLine.missingLessLabel">&minus;</button>
										<span class="stc-stepper-value" data-wp-text="state.receivingLine.missing"></span>
										<button type="button" class="stc-stepper-button" data-count="missing" data-wp-on--click="actions.receiving.increment" data-wp-bind--disabled="state.receivingLine.isMissingMax" data-wp-bind--aria-label="state.receivingLine.missingMoreLabel">+</button>
									</div>
								</div>
							</div>
							<?php /* Missing units: still expected (default) or not returned, decided right away (admins/shop managers). */ ?>
							<div class="stc-receiving-issue-row stc-receiving-missing-row" data-wp-bind--hidden="!state.receivingLine.showMissingDecision">
								<select class="stc-input" data-wp-on--change="actions.receiving.setMissingDecision" data-wp-bind--aria-label="state.receivingLine.missingDecisionLabel">
									<option value="expected" data-wp-bind--selected="!state.receivingLine.isMissingNotReturned"><?php echo esc_html_x( 'Missing units: still expected (new return)', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></option>
									<option value="not_returned" data-wp-bind--selected="state.receivingLine.isMissingNotReturned"><?php echo esc_html_x( 'Missing units: not returned (no refund)', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></option>
								</select>
							</div>
							<?php /* Details per damaged unit: what is wrong (note) and photos, decided on per unit afterwards. */ ?>
							<ul class="stc-receiving-units" data-wp-bind--hidden="!state.receivingLine.hasDamage">
								<template data-wp-each--unit="state.receivingLine.damagedUnits" data-wp-each-key="context.unit.key">
									<li class="stc-receiving-unit">
										<span class="stc-label" data-wp-text="context.unit.label"></span>
										<input class="stc-input" type="text" placeholder="<?php echo esc_attr_x( 'What is damaged?', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--data-issue="context.unit.key" data-wp-bind--value="state.receivingUnitNote" data-wp-on--input="actions.receiving.setUnitNote" data-wp-bind--aria-label="context.unit.label" />
										<?php /* Decided right away (admins/shop managers): the shipment is not put on hold. */ ?>
										<div class="stc-receiving-issue-row" data-wp-bind--hidden="!state.receiving.canDecide">
											<select class="stc-input" data-wp-bind--data-issue="context.unit.key" data-wp-on--change="actions.receiving.setCheckDecision" aria-label="<?php echo esc_attr_x( 'Decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="state.receivingUnitDecisionLabel">
												<option value="" data-wp-bind--selected="state.receivingUnitUndecided"><?php echo esc_html_x( 'Decide later (on hold)', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></option>
												<template data-wp-each--choice="state.receivingUnitChoices" data-wp-each-key="context.choice.value">
													<option data-wp-bind--value="context.choice.value" data-wp-bind--selected="context.choice.selected" data-wp-text="context.choice.label"></option>
												</template>
											</select>
											<span class="stc-receiving-money" data-wp-class--is-unused="!state.receivingUnitHasDeduction">
												<span class="stc-receiving-money-label" aria-hidden="true"><?php echo esc_html_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
												<input class="stc-input" type="text" inputmode="decimal" autocomplete="off" data-wp-bind--placeholder="state.receivingZeroPrice" aria-label="<?php echo esc_attr_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="state.receivingUnitDeductionLabel" data-wp-bind--data-issue="context.unit.key" data-wp-bind--disabled="!state.receivingUnitHasDeduction" data-wp-bind--value="state.receivingUnitDeduction" data-wp-on--input="actions.receiving.setCheckDeduction" />
												<span class="stc-receiving-currency" data-wp-text="state.receiving.sheet.shipment.currency_symbol"></span>
											</span>
										</div>
										<span class="stc-hint stc-receiving-unit-refund" data-wp-class--is-unused="!state.receivingUnitHasDeduction" data-wp-text="state.receivingUnitRefundText"></span>
										<ul class="stc-receiving-photo-list">
											<template data-wp-each--photo="state.receivingUnitPhotos" data-wp-each-key="context.photo.key">
												<li class="stc-receiving-photo">
													<a target="_blank" data-wp-bind--href="context.photo.url"><img alt="<?php echo esc_attr_x( 'Photo of the check', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--src="context.photo.url" /></a>
													<button type="button" class="stc-icon-button" data-wp-on--click="actions.receiving.removePhoto" aria-label="<?php echo esc_attr_x( 'Remove photo', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
												</li>
											</template>
											<li>
												<label class="stc-button is-small stc-receiving-photo-add">
													<input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" multiple class="screen-reader-text" data-wp-bind--data-issue="context.unit.key" data-wp-on--change="actions.receiving.addPhotos" />
													<span><?php echo esc_html_x( 'Photo', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
												</label>
											</li>
										</ul>
									</li>
								</template>
							</ul>
						</li>
					</template>
				</ul>

				<button type="button" class="stc-button stc-receiving-all-ok" data-wp-on--click="actions.receiving.allOk" data-wp-bind--aria-pressed="state.isReceivingAllOk" data-wp-class--is-pressed="state.isReceivingAllOk"><?php echo esc_html_x( 'All OK', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>

				<?php /* Items not part of the shipment (scanned codes or typed names): the shipment is put on hold. */ ?>
				<section class="stc-receiving-unexpected" data-wp-bind--hidden="!state.hasReceivingUnexpected">
					<span class="stc-label" data-wp-text="state.receivingNotPartTitle"><?php echo esc_html_x( 'Not part of the return', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<ul class="stc-item-list">
						<template data-wp-each--unexpected="state.receiving.sheet.unexpected" data-wp-each-key="context.unexpected.key">
							<li class="stc-item stc-receiving-unexpected-item">
								<div class="stc-item-body"><strong data-wp-text="context.unexpected.name"></strong></div>
								<span class="stc-quantity">&times; <span data-wp-text="context.unexpected.quantity"></span></span>
								<button type="button" class="stc-icon-button" data-wp-on--click="actions.receiving.removeUnexpected" aria-label="<?php echo esc_attr_x( 'Remove', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
								<div class="stc-receiving-issue-row" data-wp-bind--hidden="!state.receiving.canDecide">
									<select class="stc-input" data-wp-bind--data-issue="context.unexpected.key" data-wp-on--change="actions.receiving.setCheckDecision" aria-label="<?php echo esc_attr_x( 'Decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="state.receivingUnexpectedDecisionLabel">
										<option value="" data-wp-bind--selected="state.receivingUnexpectedUndecided"><?php echo esc_html_x( 'Decide later (on hold)', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></option>
										<template data-wp-each--choice="state.receivingUnexpectedChoices" data-wp-each-key="context.choice.value">
											<option data-wp-bind--value="context.choice.value" data-wp-bind--selected="context.choice.selected" data-wp-text="context.choice.label"></option>
										</template>
									</select>
									<input class="stc-input" type="text" inputmode="numeric" placeholder="<?php echo esc_attr_x( 'Order number', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Number of the other order', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--data-issue="context.unexpected.key" data-wp-class--is-unused="!state.receivingUnexpectedHasOtherOrder" data-wp-bind--disabled="!state.receivingUnexpectedHasOtherOrder" data-wp-bind--value="state.receivingUnexpectedOtherOrder" data-wp-on--input="actions.receiving.setCheckOtherOrder" />
								</div>
							</li>
						</template>
					</ul>
				</section>
				<div class="stc-field-row stc-receiving-add-unexpected">
					<label class="stc-field">
						<span class="screen-reader-text"><?php echo esc_html_x( 'Other item within the parcel', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
						<input class="stc-input" type="text" placeholder="<?php echo esc_attr_x( 'Other item within the parcel (name)', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-field="unexpected_name" data-wp-bind--value="state.receiving.sheet.unexpected_name" data-wp-on--input="actions.receiving.setField" data-wp-on--keydown="actions.receiving.onUnexpectedKeydown" />
					</label>
					<button type="button" class="stc-button" data-wp-on--click="actions.receiving.addUnexpected"><?php echo esc_html_x( 'Add', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				</div>

				<?php /* Photos (e.g. of damages): taken with the camera or chosen, uploaded right away (shrunk), shown within the order. */ ?>
				<section class="stc-receiving-photos">
					<span class="stc-label"><?php echo esc_html_x( 'Photos', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<ul class="stc-receiving-photo-list">
						<template data-wp-each--photo="state.receivingParcelPhotos" data-wp-each-key="context.photo.key">
							<li class="stc-receiving-photo">
								<a target="_blank" data-wp-bind--href="context.photo.url"><img alt="<?php echo esc_attr_x( 'Photo of the check', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--src="context.photo.url" /></a>
								<button type="button" class="stc-icon-button" data-wp-on--click="actions.receiving.removePhoto" aria-label="<?php echo esc_attr_x( 'Remove photo', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
							</li>
						</template>
						<li>
							<label class="stc-button stc-receiving-photo-add" data-wp-class--is-loading="state.receiving.sheet.uploading">
								<input type="file" accept="image/jpeg,image/png,image/webp" capture="environment" multiple class="screen-reader-text" data-wp-on--change="actions.receiving.addPhotos" />
								<span><?php echo esc_html_x( 'Add photo', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
							</label>
						</li>
					</ul>
				</section>

				<label class="stc-field" data-wp-bind--hidden="!state.isReceivingInbound">
					<span class="stc-label"><?php echo esc_html_x( 'Received with', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<input class="stc-input" type="text" placeholder="<?php echo esc_attr_x( 'e.g. charger, case', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-field="received_with" data-wp-bind--value="state.receiving.sheet.received_with" data-wp-on--input="actions.receiving.setField" />
				</label>
				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Note', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<textarea class="stc-input" rows="2" data-field="note" data-wp-bind--value="state.receiving.sheet.note" data-wp-on--input="actions.receiving.setField"></textarea>
				</label>
				<?php /* Problems put the parcel on hold (customer service decides), e.g. a wrong variant although all items are OK. */ ?>
				<details class="stc-receiving-problem" data-wp-bind--open="state.isReceivingHold" data-wp-bind--hidden="state.isReceivingDecidingInApp">
					<summary><?php echo esc_html_x( 'Problem with this parcel?', 'shipments', 'shiptastic-for-woocommerce' ); ?></summary>
				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Put on hold because of', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="hold_reason" data-wp-on--change="actions.receiving.setField">
						<option value="" data-wp-bind--disabled="state.isReceivingHoldForced" data-wp-bind--selected="state.isReceivingNoHoldSelected"><?php echo esc_html_x( 'No problem (not on hold)', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
						<template data-wp-each--hold_reason="state.receiving.holdReasons" data-wp-each-key="context.hold_reason.value">
							<option data-wp-bind--value="context.hold_reason.value" data-wp-bind--selected="state.isReceivingHoldReasonSelected" data-wp-text="context.hold_reason.label"></option>
						</template>
					</select>
				</label>
				</details>
				<label class="stc-toggle-field" data-wp-bind--hidden="!state.isReceivingReturn">
					<input type="checkbox" data-field="restock" data-wp-bind--checked="state.receiving.sheet.restock" data-wp-on--change="actions.receiving.setField" />
					<span><?php echo esc_html_x( 'Restock OK units', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				</label>
				<p class="stc-hint" role="status" data-wp-text="state.receivingSummary"></p>
				<?php /* Still expected (e.g. the missing units of a parcel checked before): the customer keeps the items. */ ?>
				<button type="button" class="stc-button is-small is-tertiary is-destructive" data-wp-bind--hidden="!state.canReceivingMarkNotReturned" data-wp-on--click="actions.receiving.markNotReturned"><?php echo esc_html_x( 'Mark as not returned', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>

			<?php /* Parcel without a prepared return: the items of the order to create the return for. */ ?>
			<div class="stc-receiving-create" data-wp-bind--hidden="!state.isReceivingCreate">
				<p class="stc-hint"><?php echo esc_html_x( 'Choose the items within the parcel. The return is created and checked afterwards.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<ul class="stc-item-list">
					<template data-wp-each--line="state.receiving.order.items" data-wp-each-key="context.line.id">
						<li class="stc-item">
							<span class="stc-item-thumb" aria-hidden="true"><img alt="" loading="lazy" data-wp-bind--hidden="!context.line.image" data-wp-bind--src="context.line.image" /></span>
							<div class="stc-item-body">
								<strong data-wp-text="context.line.name"></strong>
								<span class="stc-meta" data-wp-bind--hidden="!context.line.meta" data-wp-text="context.line.meta"></span>
							</div>
							<div class="stc-stepper">
								<button type="button" class="stc-stepper-button" data-wp-on--click="actions.receiving.createDecrement" aria-label="<?php echo esc_attr_x( 'Decrease', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&minus;</button>
								<span class="stc-stepper-value" data-wp-text="state.receivingCreateQuantity"></span>
								<button type="button" class="stc-stepper-button" data-wp-on--click="actions.receiving.createIncrement" data-wp-bind--disabled="state.isReceivingCreateMax" aria-label="<?php echo esc_attr_x( 'Increase', 'shipments', 'shiptastic-for-woocommerce' ); ?>">+</button>
							</div>
						</li>
					</template>
				</ul>
			</div>

			<?php /* On hold: the decision per issue (unit) for admins/shop managers, read-only for others. */ ?>
			<div class="stc-receiving-details" data-wp-bind--hidden="!state.isReceivingDetails">
				<p><strong data-wp-text="state.receivingHoldTitle"></strong></p>
				<p class="stc-hint" data-wp-bind--hidden="!state.receiving.sheet.shipment.check.note" data-wp-text="state.receiving.sheet.shipment.check.note"></p>
				<?php /* Items with their check results, the issues (units) of an item and their decisions beneath it. */ ?>
				<ul class="stc-item-list stc-receiving-decision-items">
					<template data-wp-each--line="state.receiving.sheet.shipment.items" data-wp-each-key="context.line.id">
						<li class="stc-receiving-decision-item">
							<div class="stc-item-body">
								<strong data-wp-text="context.line.name"></strong>
								<span class="stc-meta" data-wp-text="state.receivingLine.resultText"></span>
							</div>
							<ul class="stc-cards stc-receiving-issues" data-wp-bind--hidden="!state.receivingLineIssues.length">
								<template data-wp-each--issue="state.receivingLineIssues" data-wp-each-key="context.issue.key">
							<?php require __DIR__ . '/receiving-issue.php'; ?>
								</template>
							</ul>
						</li>
					</template>
				</ul>
				<section class="stc-receiving-unexpected-issues" data-wp-bind--hidden="!state.receivingUnexpectedIssues.length">
					<span class="stc-label" data-wp-text="state.receivingNotPartTitle"><?php echo esc_html_x( 'Not part of the return', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<ul class="stc-cards stc-receiving-issues">
						<template data-wp-each--issue="state.receivingUnexpectedIssues" data-wp-each-key="context.issue.key">
							<?php require __DIR__ . '/receiving-issue.php'; ?>
						</template>
					</ul>
				</section>
				<label class="stc-field" data-wp-bind--hidden="!state.receiving.canDecide">
					<span class="stc-label"><?php echo esc_html_x( 'Note (internal)', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<textarea class="stc-input" rows="2" data-field="resolve_note" data-wp-bind--value="state.receiving.sheet.resolve_note" data-wp-on--input="actions.receiving.setField"></textarea>
				</label>
				<p class="stc-hint" data-wp-bind--hidden="state.receiving.canDecide"><?php echo esc_html_x( 'Shop managers decide on shipments on hold.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<a class="stc-button is-tertiary" target="_blank" data-wp-bind--href="state.receiving.sheet.shipment.edit_url"><?php echo esc_html_x( 'Open order', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
			</div>

			<?php /* Result of the check, followed by the refund (admins/shop managers, returns). */ ?>
			<div class="stc-receiving-result" data-wp-bind--hidden="!state.isReceivingResult">
				<p class="stc-receiving-result-title"><span class="stc-badge stc-status-badge" data-wp-bind--data-status="state.receiving.sheet.shipment.status" data-wp-text="state.receiving.sheet.shipment.status_title"></span></p>
				<ul class="stc-receiving-result-list">
					<template data-wp-each--result_line="state.receivingResultLines" data-wp-each-key="context.result_line.key">
						<li data-wp-text="context.result_line.text"></li>
					</template>
				</ul>
			</div>

			<div class="stc-receiving-refund" data-wp-bind--hidden="!state.isReceivingRefund">
				<p class="stc-hint" data-wp-bind--hidden="!state.receiving.sheet.refundLoading"><?php echo esc_html_x( 'Calculating the refund…', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<table class="stc-receiving-refund-table" data-wp-bind--hidden="!state.receiving.sheet.refund">
					<tbody>
						<template data-wp-each--refund_line="state.receivingRefundLines" data-wp-each-key="context.refund_line.item_id">
							<tr><td data-wp-text="state.receivingRefundLineName"></td><td class="is-amount" data-wp-text="context.refund_line.total_formatted"></td></tr>
							<tr data-wp-bind--hidden="!context.refund_line.deduction"><td class="is-deduction"><?php echo esc_html_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?></td><td class="is-amount" data-wp-text="state.receivingRefundLineDeduction"></td></tr>
						</template>
						<tr data-wp-bind--hidden="!state.hasReceivingReturnCosts"><td><?php echo esc_html_x( 'Return costs', 'shipments', 'shiptastic-for-woocommerce' ); ?></td><td class="is-amount" data-wp-text="state.receivingReturnCostsText"></td></tr>
					</tbody>
					<tfoot>
						<tr><th><?php echo esc_html_x( 'Refund', 'shipments', 'shiptastic-for-woocommerce' ); ?></th><th class="is-amount" data-wp-text="state.receiving.sheet.refund.total_formatted"></th></tr>
					</tfoot>
				</table>
				<p class="stc-hint" data-wp-bind--hidden="!state.receiving.sheet.refund" data-wp-text="state.receivingRefundMethodText"></p>
				<p class="stc-receiving-refunded" role="status" data-wp-bind--hidden="!state.receiving.sheet.refunded" data-wp-text="state.receivingRefundedText"></p>
			</div>

			<?php /* Errors look like the ones of the steps. */ ?>
			<div class="stc-step-error" role="alert" data-wp-bind--hidden="!state.receiving.sheet.error"><p data-wp-text="state.receiving.sheet.error"></p></div>
		</div>

		<footer class="stc-sheet-footer">
			<p class="stc-hint stc-receiving-offline" data-wp-bind--hidden="state.online" data-wp-text="state.receivingFooterHint"></p>
			<button type="button" class="stc-button stc-sheet-cancel" data-wp-on--click="actions.receiving.closeSheet" data-wp-text="state.receivingCancelText"></button>
			<?php /* Deciding (shipments on hold): accept all next to saving the decision, like within the order. */ ?>
			<button type="button" class="stc-button is-large" data-wp-bind--hidden="!state.showReceivingAcceptAll" data-wp-on--click="actions.receiving.acceptAll" data-wp-bind--disabled="!state.canReceivingPrimary"><?php echo esc_html_x( 'Accept all and lift the hold', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			<button type="button" class="stc-button is-primary is-large" data-wp-bind--hidden="!state.showReceivingPrimary" data-wp-on--click="actions.receiving.primary" data-wp-bind--disabled="!state.canReceivingPrimary" data-wp-class--is-loading="state.receiving.sheet.saving" data-wp-text="state.receivingPrimaryText"></button>
		</footer>
	</div>
</div>
