<?php
/**
 * Return shipment. Counterparts to simple shipments. Return
 * shipments serve to handle retoure/return shipments from customers to the shop owner.
 *
 * @package Vendidero/Shiptastic
 * @version 1.0.0
 */
namespace Vendidero\Shiptastic;

use Exception;
use Vendidero\Shiptastic\Utilities\NumberUtil;
use WC_Order;
use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Return Shipment Class.
 */
class ReturnShipment extends Shipment {

	/**
	 * The corresponding order object.
	 *
	 * @var null|Order
	 */
	private $order_shipment = null;

	/**
	 * The corresponding order object.
	 *
	 * @var null|WC_Order
	 */
	private $order = null;

	/**
	 * The corresponding order object.
	 *
	 * @var null|\WC_Order_Refund
	 */
	private $refund_order = null;

	protected $extra_data = array(
		'order_id'                 => 0,
		'is_customer_requested'    => false,
		'is_self_arranged'         => false,
		'refund_order_id'          => 0,
		'request_rejection_reason' => '',
		'sender_address'           => array(),
		'return_costs'             => '',
	);

	/**
	 * Returns the shipment type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'return';
	}

	/**
	 * Returns the order id belonging to the shipment.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return integer
	 */
	public function get_order_id( $context = 'view' ) {
		return $this->get_prop( 'order_id', $context );
	}

	/**
	 * Returns the refund order id belonging to the shipment.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return integer
	 */
	public function get_refund_order_id( $context = 'view' ) {
		return $this->get_prop( 'refund_order_id', $context );
	}

	/**
	 * Returns whether the current return was requested by a customer or not.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return boolean
	 */
	public function get_is_customer_requested( $context = 'view' ) {
		return $this->get_prop( 'is_customer_requested', $context );
	}

	public function is_customer_requested() {
		return $this->get_is_customer_requested();
	}

	/**
	 * Returns whether the current return is self-arranged or not.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return boolean
	 */
	public function get_is_self_arranged( $context = 'view' ) {
		return $this->get_prop( 'is_self_arranged', $context );
	}

	public function is_self_arranged() {
		return $this->get_is_self_arranged();
	}

	public function needs_refund() {
		if ( $this->has_status( 'delivered' ) && ! $this->get_refund_order() && ! $this->is_refund_waived() ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether the shop decided not to refund the return (e.g. nothing left to refund after return costs/deductions).
	 *
	 * @return bool
	 */
	public function is_refund_waived() {
		return '' !== (string) $this->get_meta( '_refund_waived', true );
	}

	/**
	 * @param string $note
	 */
	public function set_refund_waived( $note = '' ) {
		if ( false === $note ) {
			$this->delete_meta_data( '_refund_waived' );
		} else {
			$this->update_meta_data( '_refund_waived', '' === $note ? 'yes' : wp_strip_all_tags( $note ) );
		}
	}

	/**
	 * Refund amounts of the return's items: per item quantity (default: the item's quantity) and an optional deduction
	 * (gross amount, e.g. for damages), split into net and taxes by the item's tax ratio. The last units of an order item
	 * refund what is left of the line (no rounding drift).
	 *
	 * @param array $items shipment item id => array( 'quantity' => int, 'deduction' => float ) (default: all items)
	 *
	 * @return array|\WP_Error lines (order item id => qty, refund_total, refund_tax, deduction), items_total, return_costs, total
	 */
	public function get_refund_preview( $items = array() ) {
		$order = $this->get_order();

		if ( ! $order ) {
			return new \WP_Error( 'refund_order_error', _x( 'There was an error creating a refund for this return.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$order_taxes       = $order->get_taxes();
		$lines             = array();
		$stored_deductions = Receiving::get_item_deductions( $this );
		$items_total       = 0.0;
		$precision         = wc_get_rounding_precision();

		foreach ( $this->get_items() as $item ) {
			$order_item = $order->get_item( $item->get_order_item_id() );

			if ( ! $order_item ) {
				continue;
			}

			$quantity = $item->get_quantity();
			// Deductions decided on (accepted damaged units), see Receiving::resolve_issues().
			$deduction = empty( $items ) && isset( $stored_deductions[ $item->get_id() ] ) ? (float) $stored_deductions[ $item->get_id() ] : 0.0;

			if ( ! empty( $items ) ) {
				if ( ! isset( $items[ $item->get_id() ] ) ) {
					continue;
				}

				$args      = is_array( $items[ $item->get_id() ] ) ? $items[ $item->get_id() ] : array( 'quantity' => $items[ $item->get_id() ] );
				$quantity  = min( $quantity, absint( isset( $args['quantity'] ) ? $args['quantity'] : $quantity ) );
				$deduction = max( 0.0, (float) wc_format_decimal( isset( $args['deduction'] ) ? $args['deduction'] : 0 ) );
			}

			$quantity_left = $order_item->get_quantity() - absint( $order->get_qty_refunded_for_item( $order_item->get_id() ) );
			$quantity      = min( $quantity, max( 0, $quantity_left ) );

			if ( $quantity <= 0 ) {
				continue;
			}

			$is_rest    = $quantity === $quantity_left;
			$line_total = (float) $order_item->get_total();
			$tax_data   = $order_item->get_taxes();

			if ( $is_rest ) {
				$net = $line_total - (float) $order->get_total_refunded_for_item( $order_item->get_id() );
			} else {
				$net = (float) $order->get_item_total( $order_item, false, false ) * $quantity;
			}

			$net   = NumberUtil::round( max( 0.0, $net ), $precision );
			$taxes = array();

			foreach ( $order_taxes as $tax_item ) {
				$rate_id = $tax_item->get_rate_id();

				if ( ! isset( $tax_data['total'][ $rate_id ] ) || '' === $tax_data['total'][ $rate_id ] ) {
					continue;
				}

				if ( $is_rest ) {
					$tax = (float) $tax_data['total'][ $rate_id ] - (float) $order->get_tax_refunded_for_item( $order_item->get_id(), $rate_id );
				} else {
					$tax = (float) $tax_data['total'][ $rate_id ] / $order_item->get_quantity() * $quantity;
				}

				$taxes[ $rate_id ] = NumberUtil::round( max( 0.0, $tax ), $precision );
			}

			$gross     = $net + array_sum( $taxes );
			$deduction = min( $deduction, $gross );

			// Deductions are gross amounts: reduce net and taxes by the same ratio.
			if ( $deduction > 0 && $gross > 0 ) {
				$ratio = ( $gross - $deduction ) / $gross;
				$net   = NumberUtil::round( $net * $ratio, $precision );

				foreach ( $taxes as $rate_id => $tax ) {
					$taxes[ $rate_id ] = NumberUtil::round( $tax * $ratio, $precision );
				}
			}

			$lines[ $order_item->get_id() ] = array(
				'qty'          => $quantity,
				'refund_total' => $net,
				'refund_tax'   => $taxes,
				'deduction'    => $deduction,
				'name'         => $item->get_name(),
				'item_id'      => $item->get_id(),
			);

			$items_total += $net + array_sum( $taxes );
		}

		$return_costs = (float) $this->get_return_costs();
		$total        = (float) wc_format_decimal( $items_total - $return_costs, wc_get_price_decimals() );
		$total        = min( $total, (float) $order->get_remaining_refund_amount() );

		return array(
			'lines'        => $lines,
			'items_total'  => (float) wc_format_decimal( $items_total, wc_get_price_decimals() ),
			'return_costs' => $return_costs,
			'total'        => $total,
		);
	}

	/**
	 * Creates a refund for the return, linked to it (`_shiptastic_return_id`). Supports per item quantities and
	 * deductions (`items`, see get_refund_preview()) and a request key (`request_key`) making retries safe: an existing
	 * refund created with the same key is returned instead of a second one.
	 *
	 * @param array $refund_args WooCommerce refund args plus `items` and `request_key`.
	 *
	 * @return \WC_Order_Refund|\WP_Error
	 */
	public function create_refund( $refund_args = array() ) {
		$request_key = isset( $refund_args['request_key'] ) ? sanitize_key( $refund_args['request_key'] ) : '';
		$items       = isset( $refund_args['items'] ) ? (array) $refund_args['items'] : array();

		unset( $refund_args['request_key'], $refund_args['items'] );

		if ( $request_key && ( $existing = $this->get_refund_by_request_key( $request_key ) ) ) {
			if ( (int) $this->get_refund_order_id() !== (int) $existing->get_id() ) {
				$this->set_refund_order_id( $existing->get_id() );
				$this->save();
			}

			return $existing;
		}

		if ( $this->get_refund_order() ) {
			return new \WP_Error( 'refund_order_exists', _x( 'This return is already linked to a refund.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $this->is_on_hold() ) {
			return new \WP_Error( 'refund_on_hold', _x( 'This return is on hold. Please decide on it before refunding.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $this->has_status( 'delivered' ) || $this->is_refund_waived() ) {
			return new \WP_Error( 'refund_not_due', _x( 'This return does not need a refund (not arrived yet, rejected or refund waived).', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$order = $this->get_order();

		if ( ! $order ) {
			return new \WP_Error( 'refund_order_error', _x( 'There was an error creating a refund for this return.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$preview = $this->get_refund_preview( $items );

		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		if ( $preview['total'] <= 0 || empty( $preview['lines'] ) ) {
			return new \WP_Error( 'refund_order_empty', _x( 'There is nothing left to refund for this return.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		// One refund at a time per return (e.g. retries of the fulfillment app).
		$lock = "woocommerce_shiptastic_refund_lock_{$this->get_id()}";

		if ( ! add_option( $lock, time(), '', false ) ) {
			// Locks of requests which died (e.g. timeouts) expire, after the longest gateway request possible.
			if ( (int) get_option( $lock ) > time() - 10 * MINUTE_IN_SECONDS ) {
				return new \WP_Error( 'refund_in_progress', _x( 'A refund for this return is already in progress.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			update_option( $lock, time(), false );
		}

		// Another request may have refunded the return while waiting for the lock.
		$fresh = wc_stc_get_shipment( $this->get_id() );

		if ( ( $fresh && $fresh->get_refund_order_id() && $fresh->get_refund_order() ) || ( $request_key && $this->get_refund_by_request_key( $request_key ) ) || $this->get_own_refund() ) {
			delete_option( $lock );

			return new \WP_Error( 'refund_order_exists', _x( 'This return is already linked to a refund.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$shipment_order = $this->get_order_shipment();
		$return_costs   = $preview['return_costs'];
		$return_id      = $this->get_id();
		$refund_reason  = sprintf( _x( 'Refund to your return #%1$s.', 'shipments', 'shiptastic-for-woocommerce' ), $this->get_shipment_number() );

		// Deductions decided on (stored ones, see Receiving::resolve_issues()) with their reason.
		if ( empty( $items ) && ( $deductions = Receiving::get_deduction_lines( $this ) ) ) {
			/* translators: %s list of deductions */
			$refund_reason .= ' ' . sprintf( _x( 'Deductions: %s.', 'shipments', 'shiptastic-for-woocommerce' ), implode( '; ', $deductions ) );
		}
		$line_items = array();

		foreach ( $preview['lines'] as $order_item_id => $line ) {
			$line_items[ $order_item_id ] = array(
				'qty'          => $line['qty'],
				'refund_total' => $line['refund_total'],
				'refund_tax'   => $line['refund_tax'],
			);
		}

		$refund_args = wp_parse_args(
			$refund_args,
			array(
				'reason'         => apply_filters( "{$this->get_general_hook_prefix()}refund_reason", $refund_reason, $this ),
				'refund_payment' => null,
				'restock_items'  => true,
			)
		);

		/*
		 * Restocking is done by the return (restock_items()): units restocked when checking are not restocked twice,
		 * only units checked as OK are restocked.
		 */
		$restock                      = (bool) $refund_args['restock_items'];
		$refund_args['restock_items'] = false;

		$refund_args = array_replace(
			$refund_args,
			array(
				'amount'     => $preview['total'],
				'order_id'   => $this->get_order_id(),
				'line_items' => $line_items,
			)
		);

		if ( null === $refund_args['refund_payment'] ) {
			$refund_args['refund_payment'] = false;

			if ( $payment_gateway = wc_get_payment_gateway_by_order( $order ) ) {
				if ( $payment_gateway->can_refund_order( $order ) ) {
					$refund_args['refund_payment'] = true;
				}
			}
		}

		$on_create_refund = function ( $refund, $args ) use ( $return_costs, $shipment_order, $return_id, $request_key ) {
			if ( (int) $args['order_id'] !== (int) $shipment_order->get_id() ) {
				return;
			}

			// Belongs to this return only (see Order::sync_returns_with_refunds()).
			$refund->update_meta_data( '_shiptastic_return_id', $return_id );

			if ( $request_key ) {
				$refund->update_meta_data( '_stc_refund_request_key', $request_key );
			}

			if ( $return_costs > 0 ) {
				$refund_costs_tax_rates  = $shipment_order->get_return_costs_tax_rates();
				$refund_costs_incl_taxes = $shipment_order->return_costs_include_taxes();

				$refund_fee = new \WC_Order_Item_Fee();
				$refund_fee->set_name( _x( 'Return costs', 'shipments', 'shiptastic-for-woocommerce' ) );
				$refund_fee->update_meta_data( '_is_refund_return_costs_fee', 'yes' );

				if ( ! empty( $refund_costs_tax_rates ) ) {
					$taxes     = \WC_Tax::calc_tax( $return_costs, $refund_costs_tax_rates, $refund_costs_incl_taxes );
					$tax_total = array_sum( $taxes );

					if ( $refund_costs_incl_taxes ) {
						$return_costs = NumberUtil::round( $return_costs - $tax_total, wc_get_rounding_precision() );
					}

					$refund_fee->set_tax_class( array_values( $refund_costs_tax_rates )[0]['tax_class'] );
					$refund_fee->set_tax_status( 'taxable' );
					$refund_fee->set_taxes( array( 'total' => $taxes ) );
				}

				$refund_fee->set_total( $return_costs );

				do_action( "{$this->get_general_hook_prefix()}before_create_refund_fee", $refund_fee, $refund, $shipment_order->get_order(), $this );

				$refund->add_item( $refund_fee );

				do_action( "{$this->get_general_hook_prefix()}after_create_refund_fee", $refund, $shipment_order->get_order(), $this );

				$refund->update_taxes();
				$refund->calculate_totals( false );
			}
		};

		add_action( 'woocommerce_create_refund', $on_create_refund, 9999, 2 );

		try {
			$refund = wc_create_refund( apply_filters( "{$this->get_general_hook_prefix()}refund_args", $refund_args, $this ) );
		} catch ( \Exception $e ) {
			$refund = new \WP_Error( $e->getCode(), $e->getMessage() );
		}

		remove_action( 'woocommerce_create_refund', $on_create_refund, 9999 );

		if ( is_wp_error( $refund ) ) {
			delete_option( $lock );

			return $refund;
		}

		$this->set_refund_order_id( $refund->get_id() );
		$this->save();

		// Released once the refund is linked: requests waiting for the lock see it.
		delete_option( $lock );

		// Units restocked before (when checking) are covered by this refund now.
		Receiving::consume_restocked_units( $this->get_order_id(), wp_list_pluck( $preview['lines'], 'qty' ) );

		if ( $restock ) {
			$check      = Receiving::get_check_data( $this );
			$quantities = array();

			foreach ( $preview['lines'] as $line ) {
				$quantities[ $line['item_id'] ] = isset( $check['items'][ $line['item_id'] ] ) ? min( $line['qty'], $check['items'][ $line['item_id'] ]['ok'] ) : $line['qty'];
			}

			$this->restock_items( $quantities, false );
		}

		return $refund;
	}

	/**
	 * A refund of the order created for this return (`_shiptastic_return_id`, saved before the payment gateway is
	 * requested), even if not linked to the return yet, e.g. while the gateway request of another request is pending.
	 *
	 * @return \WC_Order_Refund|false
	 */
	protected function get_own_refund() {
		if ( $order = wc_get_order( $this->get_order_id() ) ) {
			foreach ( $order->get_refunds() as $refund ) {
				if ( (int) $refund->get_meta( '_shiptastic_return_id', true ) === $this->get_id() ) {
					return $refund;
				}
			}
		}

		return false;
	}

	/**
	 * @param string $request_key
	 *
	 * @return \WC_Order_Refund|false
	 */
	protected function get_refund_by_request_key( $request_key ) {
		if ( $order = wc_get_order( $this->get_order_id() ) ) {
			foreach ( $order->get_refunds() as $refund ) {
				// Keys belong to the return they were used for.
				if ( $request_key === $refund->get_meta( '_stc_refund_request_key', true ) && (int) $refund->get_meta( '_shiptastic_return_id', true ) === $this->get_id() ) {
					return $refund;
				}
			}
		}

		return false;
	}

	/**
	 * Restocks units of the return (e.g. the ones checked as OK). Quantities are capped by the units of the order item
	 * which reduced stock and the ones of the return item not yet restocked (`_restocked_qty`), safe to retry.
	 *
	 * @param array $quantities shipment item id => quantity
	 * @param bool  $before_refund Whether the units are restocked before being refunded (e.g. when checking): a refund
	 *                             of WooCommerce restocking items does not restock these units again.
	 *
	 * @return array restocked (shipment item id => quantity), skipped (shipment item id => reason: not_managed, not_reduced, restocked)
	 */
	public function restock_items( $quantities, $before_refund = true ) {
		$result = array(
			'restocked' => array(),
			'skipped'   => array(),
		);

		$order = wc_get_order( $this->get_order_id() );

		if ( ! $order ) {
			return $result;
		}

		foreach ( $quantities as $item_id => $quantity ) {
			$item     = $this->get_item( $item_id );
			$quantity = absint( $quantity );

			if ( ! $item || $quantity <= 0 ) {
				continue;
			}

			$order_item = $order->get_item( $item->get_order_item_id() );
			$product    = $order_item ? $order_item->get_product() : false;
			$restocked  = absint( $item->get_meta( '_restocked_qty', true ) );
			$reduced    = $order_item ? absint( $order_item->get_meta( '_reduced_stock', true ) ) : 0;

			if ( ! $product || ! $product->managing_stock() ) {
				$result['skipped'][ $item_id ] = 'not_managed';
				continue;
			}

			$quantity = min( $quantity, $item->get_quantity() - $restocked, $reduced );

			if ( $quantity <= 0 ) {
				$result['skipped'][ $item_id ] = $reduced <= 0 ? 'not_reduced' : 'restocked';
				continue;
			}

			Receiving::restock_order_item( $order, $order_item, $quantity, $before_refund );

			$item->update_meta_data( '_restocked_qty', $restocked + $quantity );
			$item->save();

			// WooCommerce adds a note to the order (stock increased).
			$result['restocked'][ $item_id ] = $quantity;
		}

		return $result;
	}

	public function confirm_customer_request() {
		if ( $this->is_customer_requested() && $this->has_status( 'requested' ) ) {
			/**
			 * In case this shipment/provider does not support label creation (or already has tracking data)
			 * use the status ready-for-shipping to trigger the confirmation email.
			 */
			if ( ! $this->supports_label() || $this->get_tracking_id() ) {
				$this->set_status( 'ready-for-shipping' );
			} else {
				$this->set_status( 'processing' );
			}

			if ( $this->save() ) {
				/**
				 * Action that fires after a return request has been confirmed to the customer.
				 *
				 * @param integer        $shipment_id The return shipment id.
				 * @param ReturnShipment $shipment The return shipment object.
				 *
				 * @package Vendidero/Shiptastic
				 */
				do_action( 'woocommerce_shiptastic_return_shipment_customer_confirmed', $this->get_id(), $this );

				return true;
			} else {
				return false;
			}
		}

		return false;
	}

	public function reject_customer_request( $reason = '' ) {
		if ( $this->is_customer_requested() && $this->has_status( 'requested' ) ) {
			$this->set_request_rejection_reason( $reason );
			$this->set_status( 'rejected' );

			if ( $this->save() ) {
				/**
				 * Action that fires after a return request has been rejected to the customer.
				 *
				 * @param integer        $shipment_id The return shipment id.
				 * @param ReturnShipment $shipment The return shipment object.
				 *
				 * @package Vendidero/Shiptastic
				 */
				do_action( 'woocommerce_shiptastic_return_shipment_customer_request_rejected', $this->get_id(), $this );

				return true;
			} else {
				return false;
			}
		}

		return false;
	}

	public function hide_return_address() {
		$hide_return_address = ! $this->has_status( 'processing' );

		if ( $provider = $this->get_shipping_provider_instance() ) {
			if ( $provider->hide_return_address() ) {
				$hide_return_address = true;
			}
		}

		return apply_filters( "{$this->get_general_hook_prefix()}hide_return_address", $hide_return_address, $this );
	}

	/**
	 * Returns the address of the sender e.g. customer.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string[]
	 */
	public function get_sender_address( $context = 'view' ) {
		$address = $this->get_prop( 'sender_address', $context );

		if ( 'view' === $context ) {
			$address = wp_parse_args( $address, $this->get_default_address_fields( 'sender' ) );
		}

		return $address;
	}

	/**
	 * Returns the billing address properties.
	 *
	 * @param  string $context What the value is for. Valid values are 'view' and 'edit'.
	 * @return string[]
	 */
	public function get_billing_address( $context = 'view' ) {
		return $this->get_sender_address( $context );
	}

	/**
	 * @param $context
	 *
	 * @return string
	 */
	public function get_request_rejection_reason( $context = 'view' ) {
		return $this->get_prop( 'request_rejection_reason', $context );
	}

	/**
	 * @param $context
	 *
	 * @return string
	 */
	public function get_return_costs( $context = 'view' ) {
		$costs = $this->get_prop( 'return_costs', $context );

		if ( 'view' === $context && '' === $costs ) {
			$costs = 0.0;
		}

		return $costs;
	}

	public function has_return_costs() {
		$costs = $this->get_return_costs( 'edit' );

		if ( '' === $costs ) {
			return false;
		} elseif ( (float) $costs > 0 ) {
			return true;
		} else {
			return false;
		}
	}

	public function needs_label( $check_status = true ) {
		$needs_label = parent::needs_label( $check_status );

		if ( $this->is_self_arranged() ) {
			$needs_label = false;
		}

		return $needs_label;
	}

	public function calculate_return_costs() {
		$costs         = 0.0;
		$applied_costs = false;

		if ( ! $this->is_self_arranged() ) {
			if ( $method = $this->get_shipping_method_instance() ) {
				if ( $method->has_return_costs() ) {
					$costs         = (float) $method->get_return_costs();
					$applied_costs = true;
				}
			}

			if ( ! $applied_costs && ( $provider = $this->get_shipping_provider_instance() ) ) {
				$costs = (float) $provider->get_return_costs();
			}
		}

		$costs = apply_filters( "{$this->get_general_hook_prefix()}calculated_return_costs", wc_format_decimal( $costs, wc_get_price_decimals() ), $this );

		$this->set_return_costs( $costs );
	}

	/**
	 * Set shipment order id.
	 *
	 * @param string $order_id The order id.
	 */
	public function set_order_id( $order_id ) {
		// Reset order object
		$this->order = null;

		$this->set_prop( 'order_id', absint( $order_id ) );
	}

	/**
	 * Set shipment refund order id.
	 *
	 * @param string $order_id The order id.
	 */
	public function set_refund_order_id( $order_id ) {
		// Reset order object
		$this->refund_order = null;

		$this->set_prop( 'refund_order_id', absint( $order_id ) );
	}

	public function set_return_costs( $return_costs ) {
		$this->set_prop( 'return_costs', wc_format_decimal( $return_costs, wc_get_price_decimals() ) );
	}

	public function set_request_rejection_reason( $reason ) {
		$this->set_prop( 'request_rejection_reason', $reason );
	}

	/**
	 * Set if the current return was requested by the customer or not.
	 *
	 * @param string $is_requested Whether or not it is requested by the customer.
	 */
	public function set_is_customer_requested( $is_requested ) {
		$this->set_prop( 'is_customer_requested', wc_string_to_bool( $is_requested ) );
	}

	/**
	 * Set if the current return is self-arranged or not.
	 *
	 * @param string $is_requested Whether or not it is self-arranged.
	 */
	public function set_is_self_arranged( $is_self_arranged ) {
		$this->set_prop( 'is_self_arranged', wc_string_to_bool( $is_self_arranged ) );
	}

	/**
	 * Set shipment order.
	 *
	 * @param Order $order_shipment The order shipment.
	 */
	public function set_order_shipment( &$order_shipment ) {
		$this->order_shipment = $order_shipment;
	}

	/**
	 * Returns shipment order.
	 *
	 * @return Order|null The order shipment.
	 */
	public function get_order_shipment() {
		if ( is_null( $this->order_shipment ) ) {
			$order                = $this->get_order();
			$this->order_shipment = ( $order ? wc_stc_get_shipment_order( $order ) : false );
		}

		return $this->order_shipment;
	}

	/**
	 * Returns the shippable item count.
	 *
	 * @return int
	 */
	public function get_shippable_item_count() {
		if ( $order_shipment = $this->get_order_shipment() ) {
			return $order_shipment->get_returnable_item_count();
		}

		return 0;
	}

	/**
	 * Set the order instance for this shipment, e.g. to re-use an order object loaded in a batch.
	 * The order instance is only set in case it matches the shipment's order id.
	 *
	 * @param WC_Order|\WC_Abstract_Order $order
	 *
	 * @return bool
	 */
	public function set_order_instance( $order ) {
		if ( is_a( $order, 'WC_Abstract_Order' ) && (int) $order->get_id() === (int) $this->get_order_id() ) {
			$this->order = $order;

			return true;
		}

		return false;
	}

	/**
	 * Tries to fetch the order for the current shipment.
	 *
	 * @return bool|WC_Order|null
	 */
	public function get_order() {
		if ( is_null( $this->order ) ) {
			$this->order = ( $this->get_order_id() > 0 ? wc_get_order( $this->get_order_id() ) : false );
		}

		return $this->order;
	}

	/**
	 * Tries to fetch the refund order for the current shipment.
	 *
	 * @return bool|\WC_Order_Refund|null
	 */
	public function get_refund_order() {
		if ( is_null( $this->refund_order ) ) {
			$this->refund_order = ( $this->get_refund_order_id() > 0 ? wc_get_order( $this->get_refund_order_id() ) : false );
		}

		return $this->refund_order;
	}

	/**
	 * Returns available shipment methods by checking the corresponding order.
	 *
	 * @return string[]
	 */
	public function get_available_shipping_methods() {
		$methods                                 = array();
		$methods[ $this->get_shipping_method() ] = '';

		return $methods;
	}

	/**
	 * Returns a sender address prop.
	 *
	 * @param string $prop
	 * @param string $context
	 *
	 * @return null|string
	 */
	protected function get_sender_address_prop( $prop, $context = 'view' ) {
		return $this->get_address_prop_by_type( $prop, 'sender_address', $context );
	}

	/**
	 * Set sender address.
	 *
	 * @param string[] $address The address props.
	 */
	public function set_sender_address( $address ) {
		$this->set_prop( 'sender_address', empty( $address ) ? array() : (array) $address );
	}

	/**
	 * Syncs the return shipment with the corresponding parent shipment.
	 *
	 * @param array $args
	 *
	 * @return bool
	 */
	public function sync( $args = array() ) {
		try {
			if ( ! $order_shipment = $this->get_order_shipment() ) {
				throw new Exception( esc_html_x( 'Invalid shipment order', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			$return_address = wc_stc_get_shipment_return_address( $order_shipment );
			$order          = $order_shipment->get_order();

			/**
			 * Use the billing address as sender address as this address is the main address
			 * and may differ from the sole shipping address (e.g. to a pickup location).
			 */
			$sender_address_data = array_merge(
				$order->get_address( 'billing' ),
				array(
					'email' => $order->get_billing_email(),
					'phone' => $order->get_billing_phone(),
				)
			);

			// Prefer shipping phone in case exists
			if ( is_callable( array( $order, 'get_shipping_phone' ) ) && $order->get_shipping_phone() ) {
				$sender_address_data['phone'] = $order->get_shipping_phone();
			}

			$args = wp_parse_args(
				$args,
				array(
					'order_id'                => $order->get_id(),
					'country'                 => $return_address['country'],
					'shipping_method'         => $this->get_shipping_method( 'edit' ) ? $this->get_shipping_method( 'edit' ) : $order_shipment->get_shipping_method_id(),
					'address'                 => $return_address,
					'sender_address'          => $sender_address_data,
					'weight'                  => $this->get_weight( 'edit' ),
					'length'                  => $this->get_length( 'edit' ),
					'width'                   => $this->get_width( 'edit' ),
					'height'                  => $this->get_height( 'edit' ),
					'is_self_arranged'        => $this->get_is_self_arranged( 'edit' ),
					'shipping_provider_title' => $this->get_shipping_provider_title( 'edit' ),
				)
			);

			if ( true === $args['is_self_arranged'] ) {
				$args['shipping_method'] = $this->get_shipping_method( 'edit' );
			}

			/**
			 * Make sure that manually adjusted providers are not overridden by syncing.
			 */
			$default_provider_instance = wc_stc_get_order_shipping_provider( $order, $args['shipping_method'] );
			$default_provider          = $default_provider_instance ? $default_provider_instance->get_name() : '';
			$provider                  = $this->get_shipping_provider( 'edit' );

			$args = wp_parse_args(
				$args,
				array(
					'shipping_provider' => ( ! empty( $provider ) || ! empty( $args['shipping_provider_title'] ) ) ? $provider : $default_provider,
				)
			);

			/**
			 * Filter to allow adjusting the return shipment props synced from the corresponding order.
			 *
			 * @param mixed          $args The properties in key => value pairs.
			 * @param ReturnShipment $shipment The shipment object.
			 * @param Order          $order_shipment The shipment order object.
			 *
			 * @package Vendidero/Shiptastic
			 */
			$args = apply_filters( "{$this->get_general_hook_prefix()}sync_props", $args, $this, $order_shipment );

			$this->set_props( $args );

			/**
			 * Action that fires after a return shipment has been synced. Syncing is used to
			 * keep the shipment in sync with the corresponding parent shipment.
			 *
			 * @param ReturnShipment $shipment The return shipment object.
			 * @param Order          $order_shipment The shipment order object.
			 * @param array          $args Array containing properties in key => value pairs to be updated.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( "{$this->get_general_hook_prefix()}synced", $this, $order_shipment, $args );

		} catch ( Exception $e ) {
			return false;
		}

		return true;
	}

	/**
	 * Keeps items in sync with the parent shipment items.
	 * Limits quantities and removes non-existent items.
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

			$args = wp_parse_args(
				$args,
				array(
					'items' => array(),
				)
			);

			$available_items = $order_shipment->get_selectable_items_for_return(
				array(
					'shipment_id'              => $this->get_id(),
					'exclude_current_shipment' => true,
				)
			);

			foreach ( $available_items as $order_item_id => $item_data ) {
				if ( $item = $order_shipment->get_simple_shipment_item( $order_item_id ) ) {
					$quantity           = $item_data['max_quantity'];
					$return_reason_code = '';

					if ( ! empty( $args['items'] ) ) {
						if ( isset( $args['items'][ $order_item_id ] ) ) {
							if ( is_array( $args['items'][ $order_item_id ] ) ) {
								$default_item_data = wp_parse_args(
									$args['items'][ $order_item_id ],
									array(
										'quantity' => 1,
										'return_reason_code' => '',
									)
								);
							} else {
								$default_item_data = array(
									'quantity'           => absint( $args['items'][ $order_item_id ] ),
									'return_reason_code' => '',
								);
							}

							$new_quantity       = $default_item_data['quantity'];
							$return_reason_code = $default_item_data['return_reason_code'];

							if ( $new_quantity < $quantity ) {
								$quantity = $new_quantity;
							}
						} else {
							continue;
						}
					}

					if ( $quantity <= 0 ) {
						continue;
					}

					$sync_data = array(
						'quantity' => $quantity,
					);

					if ( ! empty( $return_reason_code ) ) {
						$sync_data['return_reason_code'] = $return_reason_code;
					}

					if ( ! $shipment_item = $this->get_item_by_order_item_id( $order_item_id ) ) {
						$shipment_item = wc_stc_create_return_shipment_item( $this, $item, $sync_data );

						$this->add_item( $shipment_item );
					} else {
						$shipment_item->sync( $sync_data );
					}

					if ( $item->has_children() ) {
						$children = $item->get_children();

						foreach ( $children as $child_item ) {
							$child_order_item_id = $child_item->get_order_item_id();
							$sync_child_data     = array(
								'quantity'       => $child_item->get_quantity(),
								'item_parent_id' => $shipment_item->get_id(),
							);

							if ( ! $shipment_child_item = $this->get_item_by_order_item_id( $child_order_item_id ) ) {
								$shipment_child_item = wc_stc_create_return_shipment_item( $this, $child_item, $sync_child_data );

								$this->add_item( $shipment_child_item );
							} else {
								$shipment_child_item->sync( $sync_child_data );
							}
						}
					}
				}
			}

			foreach ( $this->get_items() as $item ) {
				// Remove non-existent items
				if ( ! $shipment_item = $order_shipment->get_simple_shipment_item( $item->get_order_item_id() ) ) {
					$this->remove_item( $item->get_id() );
				}
			}

			// Sync packaging
			$this->sync_packaging();

			/**
			 * Action that fires after items of a shipment have been synced.
			 *
			 * @param SimpleShipment $shipment The shipment object.
			 * @param Order          $order_shipment The shipment order object.
			 * @param array          $args Array containing additional data e.g. items.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( 'woocommerce_shiptastic_return_shipment_items_synced', $this, $order_shipment, $args );

		} catch ( Exception $e ) {
			return false;
		}

		return true;
	}

	/**
	 * Returns whether the Shipment needs additional items or not.
	 *
	 * @param bool|integer[] $available_items
	 *
	 * @return bool
	 */
	public function needs_items( $available_items = false ) {
		if ( ! $available_items && ( $order_shipment = $this->get_order_shipment() ) ) {
			$available_items = array_keys( $order_shipment->get_available_items_for_return() );
		}

		return ( $this->is_editable() && ! $this->contains_order_item( $available_items ) );
	}

	/**
	 * Returns the edit shipment URL.
	 *
	 * @return mixed|string|void
	 */
	public function get_edit_shipment_url() {
		/**
		 * Filter to adjust the edit Shipment admin URL.
		 *
		 * The dynamic portion of this hook, `$this->get_hook_prefix()` is used to construct a
		 * unique hook for a shipment type.
		 *
		 * Example hook name: woocommerce_shiptastic_shipment_get_edit_url
		 *
		 * @param string   $url  The URL.
		 * @param Shipment $this The shipment object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( "{$this->get_hook_prefix()}edit_url", get_admin_url( null, 'post.php?post=' . $this->get_order_id() . '&action=edit&shipment_id=' . $this->get_id() ), $this );
	}

	public function save() {
		if ( $this->is_editable() && '' === $this->get_return_costs( 'edit' ) && version_compare( $this->get_version(), '4.7.0', '>=' ) ) {
			$this->calculate_return_costs();
		}

		return parent::save();
	}
}
