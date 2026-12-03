<?php
/**
 * Shipment label HTML for meta box.
 * @var \Vendidero\Shiptastic\Shipment $shipment
 * @var $settings
 * @var $shipment
 * @var $provider
 */
defined( 'ABSPATH' ) || exit;

$missing_div_closes = 0;
?>
<div class="wc-stc-shipment-label-admin-fields" id="wc-stc-shipment-label-admin-fields-<?php echo esc_attr( $provider->get_name() ); ?>">
	<?php if ( $customs_notice = $shipment->get_missing_customs_data_notice() ) : ?>
		<div class="notice notice-warning inline wc-stc-shipment-label-customs-notice"><p><?php echo esc_html( $customs_notice ); ?></p></div>
	<?php endif; ?>
	<?php \Vendidero\Shiptastic\Admin\Settings::render_label_fields( $settings, $shipment, true ); ?>

	<input type="hidden" name="shipment_id" id="wc-stc-shipment-label-admin-shipment-id" value="<?php echo esc_attr( $shipment->get_id() ); ?>" />
</div>
