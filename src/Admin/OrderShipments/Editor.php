<?php

namespace Vendidero\Shiptastic\Admin\OrderShipments;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the changes made within the order shipments app (REST or saving the order): shipment fields and item
 * quantities/return reasons, keyed by shipment id. Same rules as the former meta box: fields of shipments not being
 * editable (e.g. shipped) are only changed in case the new status is an editable one, items only of editable shipments.
 */
class Editor {

	/**
	 * Shipment fields editable within the app (props passed to Shipment::sync()).
	 */
	const FIELDS = array( 'weight', 'length', 'width', 'height', 'packaging_id', 'shipping_method', 'shipping_provider', 'tracking_id', 'inbound_label_type' );

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return string Version of the order's shipments (editable data). Changes made based on another version are rejected.
	 */
	public static function get_version( $order_shipment ) {
		$data = array();

		foreach ( $order_shipment->get_shipments() as $shipment ) {
			$items = array();

			foreach ( $shipment->get_items() as $item ) {
				$items[ $item->get_id() ] = array( $item->get_quantity(), is_callable( array( $item, 'get_return_reason_code' ) ) ? $item->get_return_reason_code() : '' );
			}

			$data[ $shipment->get_id() ] = array(
				$shipment->get_status(),
				$shipment->get_weight( 'edit' ),
				$shipment->get_length( 'edit' ),
				$shipment->get_width( 'edit' ),
				$shipment->get_height( 'edit' ),
				$shipment->get_packaging_id(),
				$shipment->get_shipping_method(),
				$shipment->get_shipping_provider(),
				$shipment->get_tracking_id(),
				$items,
			);
		}

		ksort( $data );

		return md5( wp_json_encode( $data ) );
	}

	/**
	 * @param mixed $changes
	 *
	 * @return array shipment id => (array) changes
	 */
	public static function parse_changes( $changes ) {
		if ( is_string( $changes ) ) {
			$changes = json_decode( $changes, true );
		}

		$parsed = array();

		foreach ( (array) $changes as $shipment_id => $data ) {
			if ( absint( $shipment_id ) > 0 && ( is_array( $data ) || is_object( $data ) ) ) {
				$parsed[ absint( $shipment_id ) ] = json_decode( wp_json_encode( $data ), true );
			}
		}

		return $parsed;
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param array $changes shipment id => status, fields (see FIELDS), items (item id => quantity, return_reason_code)
	 * @param array $args validate: quantities (limit item quantities, e.g. saving within the app) or shipments
	 *                    (sync editable shipments with the order, e.g. saving the order), save: whether to save.
	 *
	 * @return true|WP_Error
	 */
	public static function apply( $order_shipment, $changes, $args = array() ) {
		$args    = wp_parse_args(
			$args,
			array(
				'validate' => 'quantities',
				'save'     => true,
			)
		);
		$changes = self::parse_changes( $changes );
		$status  = array();

		foreach ( $order_shipment->get_shipments() as $shipment ) {
			$id = $shipment->get_id();

			if ( ! isset( $changes[ $id ] ) ) {
				continue;
			}

			$data       = $changes[ $id ];
			$new_status = isset( $data['status'] ) ? wc_clean( (string) $data['status'] ) : $shipment->get_status();

			if ( ! wc_stc_is_shipment_status( $new_status ) ) {
				return new WP_Error( 'invalid_status', _x( 'The shipment status is invalid.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
			}

			if ( isset( $data['status'] ) ) {
				$status[ $id ] = $new_status;
			}

			if ( ! $shipment->is_editable() && ! in_array( $new_status, wc_stc_get_shipment_editable_statuses(), true ) ) {
				continue;
			}

			if ( ! empty( $data['items'] ) && is_array( $data['items'] ) ) {
				foreach ( $shipment->get_items() as $item ) {
					if ( ! isset( $data['items'][ $item->get_id() ] ) ) {
						continue;
					}

					$item_data = (array) $data['items'][ $item->get_id() ];
					$props     = array();

					if ( isset( $item_data['quantity'] ) && ! $item->is_readonly() ) {
						$props['quantity'] = max( 1, absint( $item_data['quantity'] ) );
					}

					if ( isset( $item_data['return_reason_code'] ) && 'return' === $shipment->get_type() ) {
						$props['return_reason_code'] = wc_clean( (string) $item_data['return_reason_code'] );
					}

					if ( ! empty( $props ) ) {
						$item->sync( $props );
					}
				}
			}

			$props = self::get_props( $shipment, $data );

			if ( is_wp_error( $props ) ) {
				return $props;
			}

			/*
			 * Dimensions entered explicitly: removing the packaging resets dimensions not being changed (see
			 * Shipment::update_packaging()), e.g. a height entered equal to the height of the packaging removed.
			 */
			foreach ( array( 'length', 'width', 'height' ) as $dimension ) {
				if ( array_key_exists( $dimension, $props ) && is_callable( array( $shipment, "set_{$dimension}" ) ) ) {
					$shipment->{"set_{$dimension}"}( '' === (string) $props[ $dimension ] ? '0' : '' );
				}
			}

			$shipment->sync( $props );
		}

		if ( 'shipments' === $args['validate'] ) {
			$order_shipment->validate_shipments( array( 'save' => false ) );
		} else {
			$order_shipment->validate_shipment_item_quantities();
		}

		// Statuses are set after validating (adjusting quantities), see the former MetaBox::save().
		foreach ( $status as $shipment_id => $new_status ) {
			if ( $shipment = $order_shipment->get_shipment( $shipment_id ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				$shipment->set_status( $new_status );
			}
		}

		if ( $args['save'] ) {
			$order_shipment->save();
		}

		return true;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param array $data
	 *
	 * @return array|WP_Error
	 */
	protected static function get_props( $shipment, $data ) {
		$props = array();

		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $data ) ) {
				continue;
			}

			$value = wc_clean( (string) $data[ $field ] );

			if ( in_array( $field, array( 'weight', 'length', 'width', 'height' ), true ) ) {
				$value = '' === $value ? '' : wc_format_decimal( $value );
			} elseif ( 'packaging_id' === $field ) {
				$value = absint( $value );

				if ( $value && ! wc_stc_get_packaging( $value ) ) {
					return new WP_Error( 'invalid_packaging', _x( 'The packaging does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}
			} elseif ( 'shipping_provider' === $field ) {
				if ( '' !== $value && ! array_key_exists( $value, wc_stc_get_shipping_providers() ) ) {
					return new WP_Error( 'invalid_provider', _x( 'The shipping provider is not available.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}
			} elseif ( 'inbound_label_type' === $field ) {
				// Inbound shipments only (return label or regular label with the customer as sender).
				if ( 'inbound' !== $shipment->get_type() ) {
					continue;
				}

				if ( '' !== $value && ! array_key_exists( $value, wc_stc_get_inbound_label_types() ) ) {
					return new WP_Error( 'invalid_inbound_label_type', _x( 'The label type is not available.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}
			} elseif ( 'shipping_method' === $field ) {
				if ( '' !== $value && ! array_key_exists( $value, $shipment->get_available_shipping_methods() ) ) {
					return new WP_Error( 'invalid_shipping_method', _x( 'The shipping method is not available.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
				}
			}

			$props[ $field ] = $value;
		}

		return $props;
	}

	/**
	 * @param mixed $moves
	 *
	 * @return array[] Valid moves: from, to (pool, new or a shipment id), item_id, order_item_id, quantity (0: all units).
	 */
	public static function parse_moves( $moves ) {
		if ( is_string( $moves ) ) {
			$moves = json_decode( $moves, true );
		}

		$parsed = array();

		foreach ( (array) $moves as $move ) {
			$move = (array) $move;

			if ( ! isset( $move['from'], $move['to'] ) ) {
				continue;
			}

			$parsed[] = array(
				'from'          => (string) $move['from'],
				'to'            => (string) $move['to'],
				'item_id'       => isset( $move['item_id'] ) ? absint( $move['item_id'] ) : 0,
				'order_item_id' => isset( $move['order_item_id'] ) ? absint( $move['order_item_id'] ) : 0,
				'quantity'      => isset( $move['quantity'] ) ? absint( $move['quantity'] ) : 0,
			);
		}

		return $parsed;
	}

	/**
	 * Moves units of items (drag & drop, swipe or the steppers of the app) between the items not yet in a shipment
	 * (pool), editable shipments and new shipments, in the order given. The app sends several moves at once (moves
	 * made in a row, new shipments put together): moves to "new" fill a single new shipment, created by the first one,
	 * moves to "new:<ref>" a new shipment per reference (several shipments created at once).
	 * Items of shipments are identified by their id or, if missing (e.g. added by a move before), by the order item.
	 *
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param array $moves See parse_moves()
	 *
	 * @return true|WP_Error Moves before a failing one are kept (saved).
	 */
	public static function move_items( $order_shipment, $moves ) {
		$new_shipments = array();

		foreach ( self::parse_moves( $moves ) as $move ) {
			$result = self::move_item( $order_shipment, $move, $new_shipments );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 * @param string                      $id
	 *
	 * @return \Vendidero\Shiptastic\SimpleShipment|null An editable (simple) shipment of the order.
	 */
	public static function get_editable_simple_shipment( $order_shipment, $id ) {
		$shipment = is_numeric( $id ) ? $order_shipment->get_shipment( absint( $id ) ) : false;

		if ( ! $shipment || 'simple' !== $shipment->get_type() || ! $shipment->is_editable() ) {
			return null;
		}

		$shipment->set_order_shipment( $order_shipment );

		return $shipment;
	}

	/**
	 * @param \Vendidero\Shiptastic\Order                 $order_shipment
	 * @param array                                       $move
	 * @param \Vendidero\Shiptastic\SimpleShipment[]     $new_shipments Shipments created by moves before: reference => shipment.
	 *
	 * @return true|WP_Error
	 */
	protected static function move_item( $order_shipment, $move, &$new_shipments ) {
		$from = $move['from'];
		$to   = $move['to'];
		// New shipments: "new" or "new:<ref>".
		$ref = 'new' === $to || 0 === strpos( $to, 'new:' ) ? $to : null;

		if ( null !== $ref ) {
			$to = 'new';
		}
		$order = $order_shipment->get_order();
		$error = new WP_Error( 'move_item_failed', _x( 'The item cannot be moved.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );

		if ( $from === $to ) {
			return true;
		}

		$source    = null;
		$item      = null;
		$inner_box = '';

		if ( 'pool' === $from ) {
			$order_item = $order->get_item( $move['order_item_id'] );

			if ( ! $order_item ) {
				return $error;
			}

			$available = $order_shipment->get_item_quantity_left_for_shipping( $order_item );
		} else {
			$source = self::get_editable_simple_shipment( $order_shipment, $from );

			if ( $source ) {
				$item = $move['item_id'] ? $source->get_item( $move['item_id'] ) : $source->get_item_by_order_item_id( $move['order_item_id'], '' );
			}

			if ( ! $item || $item->is_readonly() || $item->get_item_parent_id() > 0 || ! ( $order_item = $order->get_item( $item->get_order_item_id() ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				return $error;
			}

			$available = (int) $item->get_quantity();
			$inner_box = (string) $item->get_inner_box();
		}

		$quantity = $move['quantity'] ? min( $move['quantity'], $available ) : $available;
		$target   = null;

		if ( $quantity <= 0 ) {
			return $error;
		}

		if ( 'new' === $to && isset( $new_shipments[ $ref ] ) ) {
			$target = $new_shipments[ $ref ];
		} elseif ( ! in_array( $to, array( 'pool', 'new' ), true ) ) {
			$target = self::get_editable_simple_shipment( $order_shipment, $to );

			if ( ! $target ) {
				return $error;
			}
		}

		// Remove the units from the source first: they are available for the target afterwards.
		if ( $source ) {
			if ( $quantity >= (int) $item->get_quantity() ) {
				$source->remove_item( $item->get_id() );
			} else {
				$item->sync( array( 'quantity' => (int) $item->get_quantity() - $quantity ) );
			}

			$source->save();
		}

		if ( 'new' === $to && ! $target ) {
			$shipment = wc_stc_create_shipment(
				$order_shipment,
				array(
					'items' => array( $order_item->get_id() => '' === $inner_box ? $quantity : array( $inner_box => $quantity ) ),
					'props' => array(
						'status'          => 'processing',
						'shipping_method' => $order_shipment->get_shipping_method_id(),
					),
				)
			);

			if ( is_wp_error( $shipment ) || ! $shipment->get_item_count() ) {
				if ( ! is_wp_error( $shipment ) ) {
					$shipment->delete( true );
				}

				return $error;
			}

			$order_shipment->add_shipment( $shipment );
			$new_shipments[ $ref ] = $shipment;
		} elseif ( $target ) {
			if ( $existing = $target->get_item_by_order_item_id( $order_item->get_id(), $inner_box ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				$existing->sync( array( 'quantity' => (int) $existing->get_quantity() + $quantity ) );
			} else {
				$args = array( 'quantity' => $quantity );

				if ( '' !== $inner_box ) {
					$args['inner_box'] = $inner_box;
				}

				$new_item = wc_stc_create_shipment_item( $target, $order_item, $args );

				if ( ! $new_item || is_wp_error( $new_item ) ) {
					return $error;
				}

				$target->add_item( $new_item );
			}

			$target->sync_packaging();
			$target->save();
		}

		if ( $source ) {
			$source->sync_packaging();
			$source->save();
		}

		return true;
	}
}
