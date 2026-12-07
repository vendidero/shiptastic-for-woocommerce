<?php
/**
 * Handovers within the overview (handovers.js): open handovers (parcels handed over to a provider at an address on a
 * day) and the ones closed today, booking a pickup and closing a handover (sheet).
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="stc-handovers">
	<div class="stc-panel-toolbar">
		<a class="stc-button is-small is-tertiary" target="_blank" href="<?php echo esc_url( \Vendidero\Shiptastic\Handovers\Helper::get_admin_url() ); ?>"><?php echo esc_html_x( 'All handovers', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
	</div>
	<p class="stc-hint" role="status" data-wp-bind--hidden="!state.handovers.notice" data-wp-class--stc-error-text="state.handovers.error" data-wp-text="state.handovers.notice"></p>
	<ul class="stc-list stc-skeleton-list" aria-hidden="true" data-wp-bind--hidden="!state.showHandoversSkeleton">
		<?php for ( $i = 0; $i < 2; $i++ ) : ?>
			<li class="stc-list-item stc-skeleton"><span class="stc-skeleton-line is-short"></span><span class="stc-skeleton-line"></span></li>
		<?php endfor; ?>
	</ul>
	<ul class="stc-cards">
		<template data-wp-each--handover="state.handovers.items" data-wp-each-key="context.handover.id">
			<li class="stc-card stc-handover">
				<div class="stc-card-body">
					<strong class="stc-card-title" data-wp-text="context.handover.title"></strong>
					<span class="stc-card-meta" data-wp-text="context.handover.method_text"></span>
					<span class="stc-handover-links">
						<a target="_blank" data-wp-bind--href="context.handover.shipments_url" data-wp-text="state.handoverShipmentsText"></a>
						<template data-wp-each--link="context.handover.links" data-wp-each-key="context.link.id">
							<a target="_blank" data-wp-bind--href="context.link.url" data-wp-text="context.link.label"></a>
						</template>
					</span>
				</div>
				<span data-wp-bind--class="state.handoverStatusClass" data-wp-bind--hidden="!state.showHandoverStatus" data-wp-text="state.handoverStatusText"></span>
				<?php /* Cancelling a pickup is confirmed first (it may be shared with other handovers, e.g. UPS). */ ?>
				<div class="stc-handover-confirm" role="alert" data-wp-bind--hidden="!state.isConfirmingCancel">
					<p data-wp-text="state.cancelConfirmText"></p>
					<div class="stc-button-row">
						<button type="button" class="stc-button is-small" data-wp-on--click="actions.handovers.keepPickup" data-wp-bind--disabled="state.handovers.sheet.saving"><?php echo esc_html_x( 'Keep pickup', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
						<button type="button" class="stc-button is-small is-destructive" data-wp-on--click="actions.handovers.confirmCancelPickup" data-wp-bind--disabled="!state.canHandoverActions"><?php echo esc_html_x( 'Yes, cancel pickup', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					</div>
				</div>
				<div class="stc-card-actions" data-wp-bind--hidden="state.isConfirmingCancel">
					<button type="button" class="stc-button is-tertiary" data-wp-on--click="actions.handovers.cancelPickup" data-wp-bind--hidden="!context.handover.can.cancel" data-wp-bind--disabled="!state.canHandoverActions"><?php echo esc_html_x( 'Cancel pickup', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="stc-button" data-wp-on--click="actions.handovers.openPickup" data-wp-bind--hidden="!context.handover.can.book" data-wp-bind--disabled="!state.canHandoverActions"><?php echo esc_html_x( 'Book pickup', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					<button type="button" class="stc-button is-primary" data-wp-on--click="actions.handovers.openClose" data-wp-bind--hidden="!context.handover.can.close" data-wp-bind--disabled="!state.canHandoverActions"><?php /* translators: Button finalizing a handover (no more shipments are added, the manifest may be created) - not closing a dialog, e.g. "Abschließen" in German. */ echo esc_html_x( 'Close', 'shipments-handover-action', 'shiptastic-for-woocommerce' ); ?></button>
				</div>
			</li>
		</template>
	</ul>
	<p class="stc-empty" data-wp-bind--hidden="!state.showHandoversEmpty"><?php echo esc_html_x( 'There are no open handovers. Shipments with labels are added to handovers automatically.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
	<p class="stc-hint" data-wp-bind--hidden="state.online"><?php echo esc_html_x( 'Pickups can be booked and handovers closed while online only.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
</div>

<div class="stc-sheet stc-handover-sheet" role="dialog" aria-modal="true" aria-labelledby="stc-handover-title" data-wp-bind--hidden="!state.isHandoverSheetOpen">
	<div class="stc-sheet-backdrop" data-wp-on--click="actions.handovers.closeSheet"></div>
	<div class="stc-sheet-panel">
		<header class="stc-sheet-header">
			<h2 id="stc-handover-title" class="stc-sheet-title">
				<span data-wp-bind--hidden="!state.isHandoverPickupSheet"><?php echo esc_html_x( 'Book pickup', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				<span data-wp-bind--hidden="!state.isHandoverCloseSheet"><?php echo esc_html_x( 'Close handover', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			</h2>
			<div class="stc-sheet-actions">
				<button type="button" class="stc-icon-button stc-sheet-close" data-stc-sheet-close data-wp-on--click="actions.handovers.closeSheet" aria-label="<?php echo esc_attr_x( 'Close', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
			</div>
		</header>

		<div class="stc-sheet-body">
			<p class="stc-card-title" data-wp-text="state.handoverSheetItem.title"></p>
			<p class="stc-hint" data-wp-text="state.handoverSheetItem.address"></p>

			<div class="stc-handover-form" data-wp-bind--hidden="!state.isHandoverPickupSheet">
				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Date', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="date" data-wp-on--change="actions.handovers.setField">
						<template data-wp-each--pickup_date="state.handoverSheetItem.booking.dates" data-wp-each-key="context.pickup_date.value">
							<option data-wp-bind--value="context.pickup_date.value" data-wp-bind--selected="state.isHandoverDateSelected" data-wp-text="context.pickup_date.label"></option>
						</template>
					</select>
				</label>
				<div class="stc-field-row">
					<label class="stc-field">
						<span class="stc-label"><?php echo esc_html_x( 'Ready from', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
						<input class="stc-input" type="time" data-field="ready_time" data-wp-bind--value="state.handovers.sheet.form.ready_time" data-wp-on--input="actions.handovers.setField" />
					</label>
					<label class="stc-field">
						<span class="stc-label"><?php echo esc_html_x( 'Until', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
						<input class="stc-input" type="time" data-field="close_time" data-wp-bind--value="state.handovers.sheet.form.close_time" data-wp-on--input="actions.handovers.setField" />
					</label>
				</div>
				<label class="stc-field" data-wp-bind--hidden="!state.hasHandoverLocations">
					<span class="stc-label"><?php echo esc_html_x( 'Parcel location', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<select class="stc-input" data-field="location" data-wp-on--change="actions.handovers.setField">
						<template data-wp-each--pickup_location="state.handoverSheetItem.booking.locations" data-wp-each-key="context.pickup_location.value">
							<option data-wp-bind--value="context.pickup_location.value" data-wp-bind--selected="state.isHandoverLocationSelected" data-wp-text="context.pickup_location.label"></option>
						</template>
					</select>
				</label>
				<label class="stc-field">
					<span class="stc-label"><?php echo esc_html_x( 'Instructions for the driver', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
					<input class="stc-input" type="text" maxlength="100" data-field="instructions" data-wp-bind--value="state.handovers.sheet.form.instructions" data-wp-on--input="actions.handovers.setField" />
				</label>
			</div>

			<div class="stc-handover-form" data-wp-bind--hidden="!state.isHandoverCloseSheet">
				<label class="stc-toggle-field" data-wp-bind--hidden="!state.handoverSheetItem.manifest.supported">
					<input type="checkbox" data-field="manifest" data-wp-bind--checked="state.handovers.sheet.form.manifest" data-wp-on--change="actions.handovers.setField" />
					<span><?php echo esc_html_x( 'Create the manifest', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				</label>
				<p class="stc-hint" data-wp-bind--hidden="!state.handoverSheetItem.manifest.covers_day"><?php echo esc_html_x( 'The manifest covers all labels of your account created on the day of the handover - other open handovers of the day are closed as well.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<p class="stc-hint"><?php echo esc_html_x( 'Shipments with labels created afterwards are added to a new handover.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			</div>

			<p class="stc-error-text" role="alert" data-wp-bind--hidden="!state.handovers.sheet.error" data-wp-text="state.handovers.sheet.error"></p>
		</div>

		<footer class="stc-sheet-footer">
			<button type="button" class="stc-button stc-sheet-cancel" data-wp-on--click="actions.handovers.closeSheet"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			<button type="button" class="stc-button is-primary is-large" data-wp-on--click="actions.handovers.submit" data-wp-bind--disabled="!state.canSubmitHandoverSheet" data-wp-class--is-loading="state.handovers.sheet.saving">
				<span data-wp-bind--hidden="!state.isHandoverPickupSheet"><?php echo esc_html_x( 'Book pickup', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				<span data-wp-bind--hidden="!state.isHandoverCloseSheet"><?php echo esc_html_x( 'Close handover', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			</button>
		</footer>
	</div>
</div>
