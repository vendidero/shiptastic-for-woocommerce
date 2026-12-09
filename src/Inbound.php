<?php

namespace Vendidero\Shiptastic;

defined( 'ABSPATH' ) || exit;

/**
 * Items the customer sends in before the order is fulfilled, e.g. for repair (shipped back afterwards) or
 * buy-back/trade-in (kept by the shop), see InboundShipment and Product::get_inbound_mode().
 */
class Inbound {

	const ITEM_META = '_stc_inbound_mode';

	// The inbound shipments table (Admin\InboundTable).
	const ADMIN_PAGE = 'wc-stc-inbound-shipments';

	public static function init() {
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'store_checkout_inbound_mode' ), 10, 4 );
		add_filter( 'woocommerce_product_needs_shipping', array( __CLASS__, 'product_needs_shipping' ), 10, 2 );

		if ( 'yes' === Package::get_setting( 'inbound_auto_enable', 'yes' ) ) {
			foreach ( self::get_statuses( 'inbound_auto_statuses', array( 'wc-processing' ) ) as $status ) {
				add_action( "woocommerce_order_status_{$status}", array( __CLASS__, 'maybe_create_inbound_shipments' ), 10, 1 );
			}
		}

		$send_back = self::get_send_back_mode();

		if ( 'received' === $send_back ) {
			add_action( 'woocommerce_shiptastic_order_inbound_status_changed', array( __CLASS__, 'on_inbound_status_changed' ), 10, 4 );
		} elseif ( 'status' === $send_back ) {
			foreach ( self::get_send_back_statuses() as $status ) {
				add_action( "woocommerce_order_status_{$status}", array( __CLASS__, 'maybe_send_back' ), 20, 1 );
			}

			// Orders reaching a send back status (e.g. repaired) are fulfilled within the fulfillment app.
			add_filter( 'woocommerce_shiptastic_fulfillment_queue_eligible_order_statuses', array( __CLASS__, 'add_send_back_statuses' ) );
		}

		// Orders without anything to ship back (e.g. buy-back) are completed once the items were received.
		if ( 'yes' === Package::get_setting( 'auto_order_shipped_completed_enable' ) ) {
			add_action( 'woocommerce_shiptastic_order_inbound_status_received', array( __CLASS__, 'maybe_mark_order_completed' ), 20, 2 );
		}
	}

	/**
	 * @return string `received` (send items back once received), `status` (on order statuses) or `manual`.
	 */
	public static function get_send_back_mode() {
		$mode = Package::get_setting( 'inbound_send_back', 'received' );

		return in_array( $mode, array( 'received', 'status', 'manual' ), true ) ? $mode : 'received';
	}

	/**
	 * @return string[] Order statuses (without the wc- prefix) sending back items received, see get_send_back_mode().
	 */
	public static function get_send_back_statuses() {
		return self::get_statuses( 'inbound_send_back_statuses', array() );
	}

	/**
	 * @param string[] $statuses
	 *
	 * @return string[]
	 */
	public static function add_send_back_statuses( $statuses ) {
		return array_values( array_unique( array_merge( (array) $statuses, self::get_send_back_statuses() ) ) );
	}

	/**
	 * @param string $setting
	 * @param string[] $default_value
	 *
	 * @return string[] Order statuses without the wc- prefix.
	 */
	protected static function get_statuses( $setting, $default_value ) {
		$statuses = (array) Package::get_setting( $setting, $default_value );

		$clean = array();

		foreach ( $statuses as $status ) {
			$status = trim( preg_replace( '/^wc-/', '', wc_clean( (string) $status ) ) );

			if ( '' !== $status && ! in_array( $status, $clean, true ) ) {
				$clean[] = $status;
			}
		}

		return $clean;
	}

	/**
	 * Creates the inbound shipment for the items the customer sends in once the order reaches a status.
	 *
	 * @param int|\WC_Order $order_id
	 */
	public static function maybe_create_inbound_shipments( $order_id ) {
		$order_id = is_a( $order_id, 'WC_Order' ) ? $order_id->get_id() : absint( $order_id );

		// Edit order screen: after the shipments posted along with the order were saved (MetaBox::save()).
		if ( Automation::is_admin_edit_order_request() ) {
			add_action(
				'woocommerce_process_shop_order_meta',
				function ( $posted_order_id ) use ( $order_id ) {
					if ( (int) $posted_order_id === $order_id ) {
						self::create_inbound_shipments( $order_id );
					}
				},
				70
			);
		} else {
			self::create_inbound_shipments( $order_id );
		}
	}

	/**
	 * @param int $order_id
	 *
	 * @return InboundShipment|\WP_Error|null
	 */
	public static function create_inbound_shipments( $order_id ) {
		$order_shipment = wc_stc_get_shipment_order( $order_id );

		if ( ! $order_shipment || ! $order_shipment->needs_inbound() ) {
			return null;
		}

		/**
		 * Filter to disable automatically creating inbound shipments for a specific order.
		 *
		 * @param bool      $enable Whether to create inbound shipments.
		 * @param int       $order_id The order id.
		 * @param \WC_Order $order The order.
		 *
		 * @package Vendidero/Shiptastic
		 */
		if ( ! apply_filters( 'woocommerce_shiptastic_auto_create_inbound_shipments_for_order', true, $order_shipment->get_id(), $order_shipment->get_order() ) ) {
			return null;
		}

		$status = Package::get_setting( 'inbound_auto_default_status', 'processing' );
		$status = wc_stc_is_shipment_status( $status ) ? $status : 'processing';

		$shipment = $order_shipment->create_inbound_shipment( array(), array( 'status' => $status ) );

		if ( is_wp_error( $shipment ) ) {
			Package::log( sprintf( 'Error while creating inbound shipment for order #%1$d: %2$s', $order_shipment->get_id(), $shipment->get_error_message() ) );
		}

		return $shipment;
	}

	/**
	 * Items received: create the shipment sending them back (along with other items held back). In case other items
	 * are shipped right away, items partially received are sent back too.
	 *
	 * @param int       $order_id
	 * @param string    $old_status
	 * @param string    $new_status
	 * @param \WC_Order $order
	 */
	public static function on_inbound_status_changed( $order_id, $old_status, $new_status, $order ) {
		if ( 'received' === $new_status ) {
			self::maybe_send_back( $order_id );
		} elseif ( 'partially-received' === $new_status && ( $order_shipment = wc_stc_get_shipment_order( $order_id ) ) && ! $order_shipment->ships_items_with_inbound() ) {
			self::maybe_send_back( $order_id );
		}
	}

	/**
	 * Creates shipments for the items received (and other items held back) unless the shop still waits for items
	 * of the order.
	 *
	 * @param int|\WC_Order $order_id
	 */
	public static function maybe_send_back( $order_id ) {
		$order_id       = is_a( $order_id, 'WC_Order' ) ? $order_id->get_id() : absint( $order_id );
		$order_shipment = wc_stc_get_shipment_order( $order_id );

		if ( ! $order_shipment || ! $order_shipment->has_inbound_items() || ! $order_shipment->needs_shipping() ) {
			return;
		}

		if ( Automation::is_admin_edit_order_request() ) {
			add_action(
				'woocommerce_process_shop_order_meta',
				function ( $posted_order_id ) use ( $order_id ) {
					if ( (int) $posted_order_id === $order_id ) {
						Automation::create_shipments( $order_id );
					}
				},
				70
			);
		} else {
			Automation::create_shipments( $order_id );
		}
	}

	/**
	 * @param int       $order_id
	 * @param \WC_Order $order
	 */
	public static function maybe_mark_order_completed( $order_id, $order ) {
		$order_shipment = wc_stc_get_shipment_order( $order );

		if ( ! $order_shipment || $order_shipment->needs_shipping( array( 'sent_only' => true ) ) ) {
			return;
		}

		// Shipments still to be shipped (e.g. created manually).
		foreach ( $order_shipment->get_simple_shipments() as $shipment ) {
			if ( ! $shipment->is_shipped() ) {
				return;
			}
		}

		if ( ! empty( $order_shipment->get_simple_shipments() ) ) {
			return; // Completed once shipped (Automation::mark_order_completed()).
		}

		Automation::mark_order_completed( $order_id, $order );
	}

	/**
	 * Whether inbound shipments are used by the shop (a product was set up to be sent in or an inbound
	 * shipment was created), e.g. to show the inbound shipments table.
	 *
	 * @return bool
	 */
	public static function is_used() {
		return (bool) apply_filters( 'woocommerce_shiptastic_inbound_is_used', 'yes' === get_option( 'woocommerce_shiptastic_inbound_used', 'no' ) );
	}

	public static function mark_used() {
		if ( 'yes' !== get_option( 'woocommerce_shiptastic_inbound_used', 'no' ) ) {
			update_option( 'woocommerce_shiptastic_inbound_used', 'yes', false );
		}
	}

	/**
	 * Stores the inbound mode of the product while placing the order, later changes of the product
	 * do not affect existing orders.
	 *
	 * @param \WC_Order_Item_Product $item
	 * @param string $cart_item_key
	 * @param array $values
	 * @param \WC_Order $order
	 */
	public static function store_checkout_inbound_mode( $item, $cart_item_key, $values, $order ) {
		if ( ! is_callable( array( $item, 'get_product' ) ) || ! ( $product = $item->get_product() ) ) {
			return;
		}

		if ( $s_product = wc_shiptastic_get_product( $product ) ) {
			$mode = $s_product->get_inbound_mode();

			if ( '' !== $mode ) {
				$item->update_meta_data( self::ITEM_META, $mode );
			}
		}
	}

	/**
	 * Products the shop keeps (e.g. buy-back) are never shipped to the customer: no shipping (address, costs)
	 * at checkout. Products sent back afterwards (e.g. a repair service) are shipped, even if virtual.
	 *
	 * @param bool        $needs_shipping
	 * @param \WC_Product $product
	 *
	 * @return bool
	 */
	public static function product_needs_shipping( $needs_shipping, $product ) {
		if ( ! is_a( $product, 'WC_Product' ) ) {
			return $needs_shipping;
		}

		$s_product = wc_shiptastic_get_product( $product );

		if ( ! $s_product ) {
			return $needs_shipping;
		}

		$mode = $s_product->get_inbound_mode();

		if ( 'keep' === $mode ) {
			$needs_shipping = false;
		} elseif ( 'send_back' === $mode ) {
			$needs_shipping = true;
		}

		return $needs_shipping;
	}
}
