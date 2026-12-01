<?php

namespace Vendidero\Shiptastic\USPS\ShippingProvider\Services;

use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShippingProvider\Service;

defined( 'ABSPATH' ) || exit;

/**
 * USPS insurance. The insured value is sent as packageDescription.packageOptions.packageValue together with the
 * insurance extra service code.
 */
class Insurance extends Service {

	public function __construct( $shipping_provider, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'id'    => 'insurance',
				'label' => _x( 'Insurance', 'usps', 'shiptastic-integration-for-usps' ),
			)
		);

		parent::__construct( $shipping_provider, $args );
	}

	public function get_default_value( $suffix = '' ) {
		$default_value = parent::get_default_value( $suffix );

		if ( 'amount' === $suffix ) {
			$default_value = '';
		}

		return $default_value;
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return array[]
	 */
	protected function get_additional_label_fields( $shipment ) {
		$label_fields = parent::get_additional_label_fields( $shipment );

		$label_fields = array_merge(
			$label_fields,
			array(
				array(
					'id'                => $this->get_label_field_id( 'amount' ),
					'class'             => 'wc_input_decimal',
					'data_type'         => 'price',
					'label'             => _x( 'Insured value', 'usps', 'shiptastic-integration-for-usps' ),
					'value'             => wc_format_localized_decimal( $shipment->get_total() ),
					'type'              => 'text',
					'custom_attributes' => array( 'data-show-if-service_insurance' => '' ),
					'is_required'       => true,
				),
			)
		);

		return $label_fields;
	}
}
