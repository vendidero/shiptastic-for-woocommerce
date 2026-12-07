<?php
/**
 * Item check list (pick, pack): scan, swipe (right: +1, left: -1) or count items of `state.view.items`.
 *
 * @var string $all_label Label of the button checking all items.
 */
defined( 'ABSPATH' ) || exit;

$scan_id = 'stc-scan-' . wp_unique_id();
?>
<div class="stc-checklist-progress" data-wp-on-document--keydown="actions.checklist.onDocumentKeydown">
	<span class="stc-checklist-progress-text" aria-live="polite"><span data-wp-text="state.checklist.progressText"></span><span class="stc-checklist-weight" data-wp-bind--hidden="!state.checklist.weightText" data-wp-text="state.checklist.weightText"></span></span>
	<span class="stc-progress-bar" aria-hidden="true"><span class="stc-progress-bar-value" data-wp-bind--style="state.checklist.progressStyle"></span></span>
</div>
<div class="stc-scan">
	<label class="screen-reader-text" for="<?php echo esc_attr( $scan_id ); ?>"><?php echo esc_html_x( 'Scan or enter SKU/GTIN', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
	<input id="<?php echo esc_attr( $scan_id ); ?>" class="stc-input" type="text" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" enterkeyhint="done" placeholder="<?php echo esc_attr_x( 'Scan or enter SKU/GTIN', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-on--keydown="actions.checklist.onScanKeydown" />
</div>
<ul class="stc-item-list">
	<template data-wp-each--item="state.view.items" data-wp-each-key="context.item.id">
		<li class="stc-item is-swipeable" data-stc-swipe data-wp-on--stcswipe="actions.checklist.onSwipe" data-wp-class--is-complete="state.checklist.isItemComplete" data-wp-class--is-missing="state.checklist.isItemMissing" data-wp-class--is-scanned="state.checklist.isItemScanned" data-wp-class--is-ambiguous="state.checklist.isItemAmbiguous">
			<span class="stc-location" data-wp-bind--hidden="!context.item.location" data-wp-text="context.item.location"></span>
			<?php /* Product image (app setting item_images, placeholder without an image). */ ?>
			<span class="stc-item-thumb" aria-hidden="true"><img alt="" loading="lazy" data-wp-bind--hidden="!context.item.image" data-wp-bind--src="context.item.image" /></span>
			<div class="stc-item-body">
				<span class="stc-item-warehouse" data-wp-bind--hidden="!context.item.warehouse_title" data-wp-text="context.item.warehouse_title"></span>
				<strong data-wp-text="context.item.name"></strong>
				<span class="stc-item-attributes" data-wp-bind--hidden="!context.item.meta" data-wp-text="context.item.meta"></span>
				<span class="stc-meta" data-wp-text="state.checklist.itemMeta"></span>
			</div>
			<div class="stc-stepper">
				<button type="button" class="stc-stepper-button" data-wp-on--click="actions.checklist.decrement" aria-label="<?php echo esc_attr_x( 'Decrease', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&minus;</button>
				<span class="stc-stepper-value"><span data-wp-text="state.checklist.count"></span>/<span data-wp-text="context.item.quantity"></span></span>
				<button type="button" class="stc-stepper-button" data-wp-on--click="actions.checklist.increment" aria-label="<?php echo esc_attr_x( 'Increase', 'shipments', 'shiptastic-for-woocommerce' ); ?>">+</button>
			</div>
		</li>
	</template>
</ul>
<button type="button" class="stc-button" data-wp-on--click="actions.checklist.all"><?php echo esc_html( $all_label ); ?></button>
