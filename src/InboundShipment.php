<?php
/**
 * Inbound shipment. Items the customer sends to the shop before the order is fulfilled,
 * e.g. a device sent in for repair (sent back afterwards) or an item sold to the shop (buy-back, trade-in).
 *
 * Inbound shipments share the direction of returns (sender = customer, recipient = return address) and
 * use return labels, but are not returns: no refunds, return costs, return reasons or return requests.
 *
 * @package Vendidero/Shiptastic
 */
namespace Vendidero\Shiptastic;

use Exception;

defined( 'ABSPATH' ) || exit;

class InboundShipment extends ReturnShipment {

	/**
	 * Returns the shipment type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'inbound';
	}

	public function needs_refund() {
		return false;
	}

	/**
	 * Inbound shipments are not linked to refunds.
	 *
	 * @param array $refund_args
	 *
	 * @return \WP_Error
	 */
	public function create_refund( $refund_args = array() ) {
		return new \WP_Error( 'inbound_shipment_refund', _x( 'Inbound shipments cannot be refunded.', 'shipments', 'shiptastic-for-woocommerce' ) );
	}

	public function get_is_customer_requested( $context = 'view' ) {
		return false;
	}

	public function set_is_customer_requested( $is_requested ) {
		parent::set_is_customer_requested( false );
	}

	public function confirm_customer_request() {
		return false;
	}

	public function reject_customer_request( $reason = '' ) {
		return false;
	}

	public function get_return_costs( $context = 'view' ) {
		return 'view' === $context ? 0.0 : '';
	}

	public function has_return_costs() {
		return false;
	}

	public function calculate_return_costs() {}

	/**
	 * The return address is shown to the customer as long as the shipment is not yet received.
	 *
	 * @return bool
	 */
	public function hide_return_address() {
		$hide_return_address = $this->has_status( array( 'delivered', 'deleted' ) );

		if ( $provider = $this->get_shipping_provider_instance() ) {
			if ( $provider->hide_return_address() ) {
				$hide_return_address = true;
			}
		}

		return apply_filters( "{$this->get_general_hook_prefix()}hide_return_address", $hide_return_address, $this );
	}

	/**
	 * Label types supported by the shipping provider for inbound shipments (`return` and/or `simple`).
	 *
	 * @return string[]
	 */
	public function get_supported_inbound_label_types() {
		$provider = $this->get_shipping_provider_instance();

		return $provider && is_callable( array( $provider, 'get_supported_inbound_label_types' ) ) ? $provider->get_supported_inbound_label_types() : array();
	}

	/**
	 * The label type created for the shipment: a return label (default) or a regular label with the customer as
	 * sender, chosen per shipment (in case the provider supports both) or by the provider's inbound label settings.
	 *
	 * @return string `return` or `simple`
	 */
	public function get_inbound_label_type() {
		$supported = $this->get_supported_inbound_label_types();
		$type      = (string) $this->get_meta( '_inbound_label_type' );

		if ( ! in_array( $type, $supported, true ) ) {
			$provider = $this->get_shipping_provider_instance();
			$type     = $provider && is_callable( array( $provider, 'get_inbound_label_type' ) ) ? $provider->get_inbound_label_type() : 'return';
		}

		/**
		 * Filter the label type created for an inbound shipment.
		 *
		 * @param string          $type `return` or `simple`.
		 * @param InboundShipment $shipment The shipment.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( "{$this->get_general_hook_prefix()}label_type", $type, $this );
	}

	/**
	 * Chooses the label type of the shipment ('' to use the provider's default). Not changeable once a label exists.
	 *
	 * @param string $type
	 */
	public function set_inbound_label_type( $type ) {
		$type = array_key_exists( (string) $type, wc_stc_get_inbound_label_types() ) ? (string) $type : '';

		if ( $this->has_label() ) {
			return;
		}

		if ( '' === $type ) {
			$this->delete_meta_data( '_inbound_label_type' );
		} else {
			$this->update_meta_data( '_inbound_label_type', $type );
		}

		$this->label_configuration_set = null;
	}

	/**
	 * Labels are available in case the provider supports labels for inbound shipments (see
	 * Auto::get_supported_inbound_label_types()).
	 *
	 * @return bool
	 */
	public function supports_label() {
		if ( ! in_array( $this->get_inbound_label_type(), $this->get_supported_inbound_label_types(), true ) ) {
			return false;
		}

		return parent::supports_label();
	}

	/**
	 * Whether the items were received by the shop, i.e. checked (not the carrier's delivery).
	 *
	 * @return bool
	 */
	public function is_received() {
		return $this->is_checked();
	}

	public function get_shippable_item_count() {
		if ( $order_shipment = $this->get_order_shipment() ) {
			return $order_shipment->get_inbound_item_count();
		}

		return 0;
	}

	/**
	 * Keeps items in sync with the order items the customer sends in.
	 * Limits quantities and removes items which do not (or no longer) need an inbound shipment.
	 *
	 * @param array $args
	 *
	 * @return bool
	 */
	public function sync_items( $args = array() ) {
		try {
			if ( ! $order_shipment = $this->get_order_shipment() ) {
				throw new Exception( esc_html_x( 'Invalid shipment order', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			$order = $order_shipment->get_order();
			$args  = wp_parse_args(
				$args,
				array(
					'items' => array(),
				)
			);

			$available_items = $order_shipment->get_available_items_for_inbound(
				array(
					'shipment_id'              => $this->get_id(),
					'exclude_current_shipment' => true,
				)
			);

			foreach ( $available_items as $order_item_id => $item_data ) {
				if ( ! $order_item = $order->get_item( $order_item_id ) ) {
					continue;
				}

				$quantity = $item_data['max_quantity'];

				if ( ! empty( $args['items'] ) ) {
					if ( ! isset( $args['items'][ $order_item_id ] ) ) {
						continue;
					}

					$requested = $args['items'][ $order_item_id ];
					$requested = is_array( $requested ) ? absint( isset( $requested['quantity'] ) ? $requested['quantity'] : 1 ) : absint( $requested );
					$quantity  = min( $quantity, $requested );
				}

				if ( $quantity <= 0 ) {
					continue;
				}

				if ( ! $shipment_item = $this->get_item_by_order_item_id( $order_item_id ) ) {
					$shipment_item = wc_stc_create_shipment_item( $this, $order_item, array( 'quantity' => $quantity ) );

					if ( ! is_wp_error( $shipment_item ) ) {
						$this->add_item( $shipment_item );
					}
				} else {
					$shipment_item->sync( array( 'quantity' => $quantity ) );
				}
			}

			foreach ( $this->get_items() as $item ) {
				$order_item = $order->get_item( $item->get_order_item_id() );

				if ( ! $order_item || ! $order_shipment->order_item_needs_inbound( $order_item ) ) {
					$this->remove_item( $item->get_id() );
				}
			}

			$this->sync_packaging();

			/**
			 * Action that fires after items of an inbound shipment have been synced.
			 *
			 * @param InboundShipment $shipment The shipment object.
			 * @param Order           $order_shipment The shipment order object.
			 * @param array           $args Array containing additional data e.g. items.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( 'woocommerce_shiptastic_inbound_shipment_items_synced', $this, $order_shipment, $args );
		} catch ( Exception $e ) {
			return false;
		}

		return true;
	}

	public function needs_items( $available_items = false ) {
		if ( ! $available_items && ( $order_shipment = $this->get_order_shipment() ) ) {
			$available_items = array_keys( $order_shipment->get_available_items_for_inbound() );
		}

		return ( $this->is_editable() && ! $this->contains_order_item( $available_items ) );
	}

	public function save() {
		return Shipment::save();
	}
}
