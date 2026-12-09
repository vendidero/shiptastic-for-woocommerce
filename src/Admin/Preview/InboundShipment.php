<?php

namespace Vendidero\Shiptastic\Admin\Preview;

use Vendidero\Shiptastic\ShipmentItem;

defined( 'ABSPATH' ) || exit;

/**
 * Inbound shipment used to preview the inbound emails (e.g. a device sent in for repair).
 */
class InboundShipment extends \Vendidero\Shiptastic\InboundShipment {

	public function __construct( $data = 0 ) {
		parent::__construct( 0 );

		$this->set_id( 1234 );
		$this->set_status( 'ready-for-shipping' );
		$this->set_sender_address(
			array(
				'first_name' => _x( 'John', 'shipments-email-preview-name', 'shiptastic-for-woocommerce' ),
				'last_name'  => _x( 'Doe', 'shipments-email-preview-name', 'shiptastic-for-woocommerce' ),
				'address_1'  => _x( '123 Sample Street', 'shipments-email-preview-address', 'shiptastic-for-woocommerce' ),
				'city'       => _x( 'Los Angeles', 'shipments-email-preview-city', 'shiptastic-for-woocommerce' ),
				'postcode'   => _x( '12345', 'shipments-email-preview-postcode', 'shiptastic-for-woocommerce' ),
				'country'    => _x( 'US', 'shipments-email-preview-country', 'shiptastic-for-woocommerce' ),
				'state'      => _x( 'CA', 'shipments-email-preview-state', 'shiptastic-for-woocommerce' ),
				'email'      => _x( 'john@company.com', 'shipments-email-preview-email', 'shiptastic-for-woocommerce' ),
			)
		);
		$this->set_address( wc_stc_get_shipment_return_address() );

		$item = new ShipmentItem( 0 );
		$item->set_name( _x( 'Sample item', 'shipments-email-preview-item', 'shiptastic-for-woocommerce' ) );
		$item->set_weight( 1 );
		$item->set_quantity( 1 );
		$item->set_total( 15 );

		$this->add_item( $item );
	}
}
