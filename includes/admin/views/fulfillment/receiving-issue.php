<?php
/**
 * An issue (damaged/missing unit, unexpected item) of a shipment on hold (context.issue) with its decision, within the
 * receiving sheet of the fulfillment app. Used beneath the items and for items not part of the shipment.
 */
defined( 'ABSPATH' ) || exit;
?>
<li class="stc-card stc-receiving-issue">
	<div class="stc-card-body">
		<span class="stc-receiving-issue-title"><span class="stc-badge" data-wp-bind--data-type="context.issue.type" data-wp-text="context.issue.type_title"></span> <strong data-wp-bind--hidden="!context.issue.label" data-wp-text="context.issue.label"></strong> <strong data-wp-text="state.receivingIssueName"></strong> <span class="stc-card-meta" data-wp-bind--hidden="!context.issue.unit_total_formatted" data-wp-text="context.issue.unit_total_formatted"></span></span>
		<span class="stc-card-meta" data-wp-bind--hidden="!context.issue.note" data-wp-text="context.issue.note"></span>
		<ul class="stc-receiving-photo-list" data-wp-bind--hidden="!context.issue.photos.length">
			<template data-wp-each--photo="context.issue.photos" data-wp-each-key="context.photo.key">
				<li class="stc-receiving-photo"><a target="_blank" data-wp-bind--href="context.photo.url"><img alt="<?php echo esc_attr_x( 'Photo of the issue', 'shipments', 'shiptastic-for-woocommerce' ); ?>" loading="lazy" data-wp-bind--src="context.photo.url" /></a></li>
			</template>
		</ul>
		<div class="stc-receiving-issue-row" data-wp-bind--hidden="!state.receiving.canDecide">
			<select class="stc-input" data-wp-on--change="actions.receiving.setDecision" aria-label="<?php echo esc_attr_x( 'Decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="state.receivingIssueDecisionLabel">
				<option value="" data-wp-bind--selected="state.receivingIssueUndecided"><?php echo esc_html_x( 'Choose a decision', 'shipments-receiving', 'shiptastic-for-woocommerce' ); ?></option>
				<template data-wp-each--choice="state.receivingIssueChoices" data-wp-each-key="context.choice.value">
					<option data-wp-bind--value="context.choice.value" data-wp-bind--selected="context.choice.checked" data-wp-text="context.choice.label"></option>
				</template>
			</select>
			<span class="stc-receiving-money" data-wp-bind--hidden="state.receivingIssueHasOtherOrder" data-wp-class--is-unused="!state.receivingIssueHasDeduction">
				<span class="stc-receiving-money-label" aria-hidden="true"><?php echo esc_html_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
				<input class="stc-input" type="text" inputmode="decimal" autocomplete="off" data-wp-bind--placeholder="state.receivingZeroPrice" aria-label="<?php echo esc_attr_x( 'Deduction', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--aria-label="state.receivingIssueDeductionLabel" data-wp-bind--disabled="!state.receivingIssueHasDeduction" data-wp-bind--value="state.receivingIssueDeduction" data-wp-on--input="actions.receiving.setDeduction" />
				<span class="stc-receiving-currency" data-wp-text="state.receiving.sheet.shipment.currency_symbol"></span>
			</span>
			<span class="stc-hint stc-receiving-unit-refund" data-wp-class--is-unused="!state.receivingIssueHasDeduction" data-wp-text="state.receivingIssueRefundText"></span>
			<input class="stc-input" type="text" inputmode="numeric" placeholder="<?php echo esc_attr_x( 'Order number', 'shipments', 'shiptastic-for-woocommerce' ); ?>" aria-label="<?php echo esc_attr_x( 'Number of the other order', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-wp-bind--hidden="!state.receivingIssueHasOtherOrder" data-wp-bind--value="state.receivingIssueOtherOrder" data-wp-on--input="actions.receiving.setOtherOrder" />
		</div>
	</div>
</li>
