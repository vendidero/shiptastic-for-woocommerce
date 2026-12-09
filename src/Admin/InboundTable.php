<?php

namespace Vendidero\Shiptastic\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Inbound shipments: items customers send in, e.g. for repair or buy-back (see InboundShipment).
 */
class InboundTable extends ReturnTable {

	protected function custom_filters() {}

	protected function get_custom_query_args( $args ) {
		return $args;
	}

	protected function render_item_details( $item, $shipment ) {}

	protected function get_custom_columns() {
		$columns = parent::get_custom_columns();

		unset( $columns['return_reason'] );

		return $columns;
	}

	public function get_page_option() {
		return 'woocommerce_page_wc_stc_inbound_shipments_per_page';
	}

	/**
	 * @param \Vendidero\Shiptastic\InboundShipment $shipment
	 * @param array $actions
	 *
	 * @return array
	 */
	protected function get_custom_actions( $shipment, $actions ) {
		unset( $actions['shipped'] );

		if ( ! $shipment->has_status( 'delivered' ) ) {
			$actions['received'] = array(
				'url'    => wp_nonce_url( admin_url( 'admin-ajax.php?action=woocommerce_stc_update_shipment_status&status=delivered&shipment_id=' . $shipment->get_id() ), 'update-shipment-status' ),
				'name'   => _x( 'Received', 'shipments', 'shiptastic-for-woocommerce' ),
				'action' => 'delivered',
			);
		}

		return $actions;
	}

	public function get_main_page() {
		return 'admin.php?page=' . \Vendidero\Shiptastic\Inbound::ADMIN_PAGE;
	}

	protected function get_custom_bulk_actions( $actions ) {
		return $actions;
	}
}
