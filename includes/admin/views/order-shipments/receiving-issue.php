<?php
/**
 * An issue (damaged/missing unit, unexpected item) of a check (context.issue) with its decision, within the order
 * shipments app. Used beneath the items and for items not part of the return.
 */
defined( 'ABSPATH' ) || exit;
?>
<li class="stc-os-issue" data-wp-bind--data-type="context.issue.type" data-wp-class--is-incomplete="state.isIssueIncomplete">
	<div class="stc-os-issue-main">
		<span class="stc-os-pill" data-wp-bind--data-type="context.issue.type" data-wp-text="context.issue.typeTitle"></span>
		<strong data-wp-bind--hidden="!context.issue.label" data-wp-text="context.issue.label"></strong>
		<span class="stc-os-issue-amount" data-wp-bind--hidden="!context.issue.unitTotal" data-wp-text="state.issueAmountText"></span>
		<strong data-wp-bind--hidden="context.issue.itemId" data-wp-text="context.issue.name"></strong>
		<span class="stc-os-issue-note" data-wp-bind--hidden="!context.issue.note" data-wp-text="context.issue.note"></span>
		<span class="stc-os-issue-photos" data-wp-bind--hidden="!context.issue.hasPhotos">
			<template data-wp-each--photo="context.issue.photos" data-wp-each-key="context.photo.key">
				<a target="_blank" data-wp-bind--href="context.photo.url"><img alt="<?php echo esc_attr_x( 'Photo of the issue', 'shipments', 'shiptastic-for-woocommerce' ); ?>" loading="lazy" data-wp-bind--src="context.photo.url" /></a>
			</template>
		</span>
	</div>
	<?php /* Decision: a select and one slot for its detail (deduction, other order), reserved so nothing jumps. */ ?>
	<span class="stc-os-issue-decision-text" data-wp-bind--hidden="context.shipment.receiving.isDeciding" data-wp-text="context.issue.decisionText"></span>
	<select class="stc-os-issue-select" data-wp-bind--hidden="!context.shipment.receiving.isDeciding" data-wp-on--change="actions.setIssueDecision" aria-label="<?php echo esc_attr_x( 'Decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="context.issue.ariaDecision" data-wp-bind--aria-invalid="state.isIssueIncomplete">
		<option value="" data-wp-bind--selected="!context.issue.decision"><?php echo esc_html_x( 'Choose a decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></option>
		<template data-wp-each--choice="context.issue.choices" data-wp-each-key="context.choice.value">
			<option data-wp-bind--value="context.choice.value" data-wp-bind--selected="state.isIssueChoiceSelected" data-wp-text="context.choice.title"></option>
		</template>
	</select>
	<span class="stc-os-issue-detail" data-wp-bind--hidden="!context.shipment.receiving.isDeciding">
		<span class="stc-os-issue-money" data-wp-class--is-unused="!context.issue.hasDeduction" data-wp-bind--hidden="context.issue.hasOtherOrder">
			<?php /* Visible on small screens only: the column titles are hidden there. */ ?>
			<span class="stc-os-issue-field-label" aria-hidden="true"><?php echo esc_html_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
			<input type="text" class="wc_input_price stc-os-issue-input" placeholder="<?php echo esc_attr( wc_format_localized_price( wc_format_decimal( 0, wc_get_price_decimals() ) ) ); ?>" aria-label="<?php echo esc_attr_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="context.issue.ariaDeduction" data-wp-bind--disabled="!context.issue.hasDeduction" data-wp-bind--value="context.issue.deduction" data-wp-on--input="actions.setIssueDeduction" />
			<span class="stc-os-issue-currency" data-wp-text="context.shipment.receiving.currencySymbol"></span>
		</span>
		<input type="text" class="stc-os-issue-input" placeholder="<?php echo esc_attr_x( 'Order number', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Number of the other order', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--hidden="!context.issue.hasOtherOrder" data-wp-bind--aria-invalid="state.isIssueIncomplete" data-wp-bind--value="context.issue.otherOrder" data-wp-on--input="actions.setIssueOtherOrder" />
	</span>
</li>
