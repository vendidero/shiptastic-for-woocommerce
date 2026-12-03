<?php

namespace Vendidero\Shiptastic\Fulfillments;

use Automattic\WooCommerce\Internal\Admin\Settings\Exceptions\ApiException;
use Vendidero\Shiptastic\Emails;
use Vendidero\Shiptastic\SimpleShipment;

class FulfillmentsRestController extends \Automattic\WooCommerce\Admin\Features\Fulfillments\OrderFulfillmentsRestController {

	/**
	 * Get the fulfillments for the order.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The fulfillments for the order, or an error if the request fails.
	 */
	public function get_fulfillments( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id     = (int) $request->get_param( 'order_id' );
		$fulfillments = array();
		$query        = new \Vendidero\Shiptastic\ShipmentQuery(
			array(
				'order_id'      => $order_id,
				'shipment_type' => 'simple',
				// All shipments of the order (the query defaults to 10).
				'limit'         => -1,
			)
		);
		$shipments    = $query->get_shipments();

		foreach ( $shipments as $shipment ) {
			$fulfillments[] = new Fulfillment( $shipment );
		}

		// Return the fulfillments.
		return new \WP_REST_Response(
			array_map(
				function ( $fulfillment ) {
					return self::prepare_response_data( $fulfillment->get_raw_data() ); },
				$fulfillments
			),
			\WP_Http::OK
		);
	}

	/**
	 * Prepare an error response.
	 *
	 * @param string $code The error code.
	 * @param string $message The error message.
	 * @param int    $status The HTTP status code.
	 *
	 * @return \WP_REST_Response The error response.
	 */
	private function prepare_error_response( $code, $message, $status ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
			$status
		);
	}

	/**
	 * Create a new fulfillment with the given data for the order.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The created fulfillment, or an error if the request fails.
	 */
	public function create_fulfillment( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id        = (int) $request->get_param( 'order_id' );
		$fulfillment_id  = (int) $request->get_param( 'id' );
		$notify_customer = (bool) $request->get_param( 'notify_customer' );

		// Create a new fulfillment (or fulfill a draft).
		try {
			$shipment = false;

			if ( ! empty( $fulfillment_id ) ) {
				$shipment = wc_stc_get_shipment( $fulfillment_id );

				// Drafts of this order only: a shipment of another order (or a return) must not be moved to this order.
				if ( ! $shipment || 'simple' !== $shipment->get_type() || (int) $shipment->get_order_id() !== $order_id ) {
					return $this->prepare_error_response(
						'woocommerce_fulfillment_invalid_fulfillment',
						_x( 'Invalid fulfillment ID.', 'shipments', 'shiptastic-for-woocommerce' ),
						\WP_Http::NOT_FOUND
					);
				}
			}

			if ( ! $shipment ) {
				$shipment = new SimpleShipment();
			}

			$shipment->set_order_id( $order_id );

			$fulfillment = new Fulfillment( $shipment );
			$fulfillment->set_entity_type( \WC_Order::class );
			$fulfillment->set_entity_id( "$order_id" );
			$fulfillment->sync();

			$fulfillment->set_props( $request->get_json_params() );
			$fulfillment->set_meta_data( $request->get_json_params()['meta_data'] );

			Emails::prevent_notifications();
			$fulfillment->save();

			if ( $fulfillment->get_is_fulfilled() && $notify_customer ) {
				do_action( 'woocommerce_shiptastic_shipment_notify_customer', $fulfillment->get_id() );
			}

			Emails::reset_notifications();
		} catch ( ApiException $ex ) {
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				\WP_Http::BAD_REQUEST
			);

		} catch ( \Exception $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				\WP_Http::BAD_REQUEST
			);
		}

		return new \WP_REST_Response( self::prepare_response_data( $fulfillment->get_raw_data() ), \WP_Http::CREATED );
	}

	/**
	 * Get a specific fulfillment for the order.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The fulfillment for the order, or an error if the request fails.
	 *
	 * @throws \Exception If the fulfillment is not found or is deleted.
	 */
	public function get_fulfillment( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id       = (int) $request->get_param( 'order_id' );
		$fulfillment_id = (int) $request->get_param( 'fulfillment_id' );

		// Fetch the fulfillment for the order.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
		} catch ( \Exception $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				\WP_Http::BAD_REQUEST
			);
		}

		return new \WP_REST_Response(
			self::prepare_response_data( $fulfillment->get_raw_data() ),
			\WP_Http::OK
		);
	}

	/**
	 * Update a specific fulfillment for the order.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The updated fulfillment, or an error if the request fails.
	 */
	public function update_fulfillment( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id        = (int) $request->get_param( 'order_id' );
		$fulfillment_id  = (int) $request->get_param( 'fulfillment_id' );
		$notify_customer = (bool) $request->get_param( 'notify_customer' );

		// Update the fulfillment for the order.
		try {
			$fulfillment    = new Fulfillment( $fulfillment_id );
			$previous_state = $fulfillment->get_is_fulfilled();
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );

			$fulfillment->set_props( $request->get_json_params() );
			$next_state = $fulfillment->get_is_fulfilled();

			if ( isset( $request->get_json_params()['meta_data'] ) && is_array( $request->get_json_params()['meta_data'] ) ) {
				// Update the meta data keys that exist in the request.
				foreach ( $request->get_json_params()['meta_data'] as $meta ) {
					$fulfillment->update_meta_data( $meta['key'], $meta['value'], $meta['id'] ?? 0 );
				}

				// Remove the meta data keys that don't exist in the request, by matching their keys.
				$existing_meta_data = $fulfillment->get_meta_data();
				foreach ( $existing_meta_data as $meta ) {
					if ( ! in_array( $meta->key, array_column( $request->get_json_params()['meta_data'], 'key' ), true ) ) {
						$fulfillment->delete_meta_data( $meta->key );
					}
				}
			}

			Emails::prevent_notifications();
			$fulfillment->save();

			if ( $notify_customer ) {
				if ( ! $previous_state && $next_state ) {
					do_action( 'woocommerce_shiptastic_shipment_notify_customer', $fulfillment->get_id() );
				} elseif ( $next_state ) {
					do_action( 'woocommerce_shiptastic_shipment_notify_customer', $fulfillment->get_id(), true );
				}
			}

			Emails::reset_notifications();
		} catch ( ApiException $ex ) {
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				\WP_Http::BAD_REQUEST
			);
		} catch ( \Exception $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				\WP_Http::BAD_REQUEST
			);
		}

		return new \WP_REST_Response(
			self::prepare_response_data( $fulfillment->get_raw_data() ),
			\WP_Http::OK
		);
	}

	/**
	 * Delete a specific fulfillment for the order.
	 *
	 * @param \WP_REST_Request $request The request object.
	 *
	 * @return \WP_REST_Response The deleted fulfillment, or an error if the request fails.
	 */
	public function delete_fulfillment( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id        = (int) $request->get_param( 'order_id' );
		$fulfillment_id  = (int) $request->get_param( 'fulfillment_id' );
		$notify_customer = (bool) $request->get_param( 'notify_customer' );
		$is_fulfilled    = false;

		// Delete the fulfillment for the order.
		try {
			$fulfillment = new Fulfillment( $fulfillment_id );
			$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );
			$is_fulfilled = $fulfillment->get_is_fulfilled();
			$fulfillment->delete( true );
		} catch ( ApiException $ex ) {
			return $this->prepare_error_response(
				$ex->getErrorCode(),
				$ex->getMessage(),
				\WP_Http::BAD_REQUEST
			);
		} catch ( \Exception $e ) {
			return $this->prepare_error_response(
				$e->getCode(),
				$e->getMessage(),
				\WP_Http::BAD_REQUEST
			);
		}

		if ( $is_fulfilled && $notify_customer ) {
			/**
			 * Trigger the fulfillment deleted notification.
			 */
			do_action( 'woocommerce_shiptastic_shipment_deleted_notify_customer', $fulfillment->get_shipment() );
		}

		return new \WP_REST_Response(
			array(
				'message' => _x( 'Fulfillment deleted successfully.', 'shipments', 'shiptastic-for-woocommerce' ),
			),
			\WP_Http::OK
		);
	}

	/**
	 * Dates are UTC and formatted as ISO 8601 (with Z), like the fulfillments of WooCommerce (10.8+).
	 *
	 * @param array $data Raw fulfillment data.
	 *
	 * @return array
	 */
	protected static function prepare_response_data( $data ) {
		foreach ( array( 'date_updated', 'date_deleted', 'date_fulfilled' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$data[ $key ] = self::format_date( $data[ $key ] );
			}
		}

		if ( isset( $data['meta_data'] ) && is_array( $data['meta_data'] ) ) {
			$data['meta_data'] = self::prepare_meta_data( $data['meta_data'] );
		}

		return $data;
	}

	/**
	 * @param array $meta_data
	 *
	 * @return array
	 */
	protected static function prepare_meta_data( $meta_data ) {
		foreach ( $meta_data as $index => $meta ) {
			if ( is_array( $meta ) && isset( $meta['key'] ) && '_date_fulfilled' === $meta['key'] ) {
				$meta_data[ $index ]['value'] = self::format_date( $meta['value'] );
			}
		}

		return $meta_data;
	}

	/**
	 * @param string|null $date UTC date (Y-m-d H:i:s)
	 *
	 * @return string|null
	 */
	protected static function format_date( $date ) {
		if ( empty( $date ) || ! is_string( $date ) ) {
			return null;
		}

		$timestamp = strtotime( $date . ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', $date ) ? '' : ' UTC' ) );

		return false === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * The meta data of a fulfillment (shipment). WooCommerce reads its own fulfillments otherwise.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function get_fulfillment_meta( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$fulfillment = $this->get_request_fulfillment( $request );
		} catch ( \Exception $e ) {
			return $this->prepare_error_response( 'woocommerce_fulfillment_invalid_fulfillment', $e->getMessage(), \WP_Http::BAD_REQUEST );
		}

		return new \WP_REST_Response( self::prepare_meta_data( $fulfillment->get_raw_meta_data() ), \WP_Http::OK );
	}

	/**
	 * Updates the meta data of a fulfillment (shipment): keys missing within the request are removed.
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function update_fulfillment_meta( \WP_REST_Request $request ): \WP_REST_Response {
		try {
			$fulfillment = $this->get_request_fulfillment( $request );
			$params      = $request->get_json_params();
			$meta_data   = isset( $params['meta_data'] ) && is_array( $params['meta_data'] ) ? $params['meta_data'] : array();
			$keys        = array();

			foreach ( $meta_data as $meta ) {
				$meta = (array) $meta;

				if ( ! isset( $meta['key'] ) || '' === (string) $meta['key'] ) {
					continue;
				}

				$key    = sanitize_text_field( (string) $meta['key'] );
				$value  = isset( $meta['value'] ) ? $meta['value'] : '';
				$keys[] = $key;

				if ( '_date_fulfilled' === $key ) {
					$fulfillment->set_date_fulfilled( (string) $value );
				} else {
					$fulfillment->update_meta_data( $key, $value, isset( $meta['id'] ) ? absint( $meta['id'] ) : 0 );
				}
			}

			// Skip removing in case all entries were malformed (avoids accidental data loss).
			if ( empty( $meta_data ) || ! empty( $keys ) ) {
				foreach ( $fulfillment->get_meta_data() as $meta ) {
					if ( ! in_array( $meta->key, $keys, true ) ) {
						$fulfillment->delete_meta_data( $meta->key );
					}
				}
			}

			$fulfillment->save();
		} catch ( \Exception $e ) {
			return $this->prepare_error_response( 'woocommerce_fulfillment_invalid_fulfillment', $e->getMessage(), \WP_Http::BAD_REQUEST );
		}

		return new \WP_REST_Response( self::prepare_meta_data( $fulfillment->get_raw_meta_data() ), \WP_Http::OK );
	}

	/**
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function delete_fulfillment_meta( \WP_REST_Request $request ) {
		try {
			$fulfillment = $this->get_request_fulfillment( $request );

			$fulfillment->delete_meta_data( sanitize_text_field( wp_unslash( (string) $request->get_param( 'meta_key' ) ) ) );
			$fulfillment->save();
		} catch ( \Exception $e ) {
			return $this->prepare_error_response( 'woocommerce_fulfillment_invalid_fulfillment', $e->getMessage(), \WP_Http::BAD_REQUEST );
		}

		return new \WP_REST_Response( self::prepare_meta_data( $fulfillment->get_raw_meta_data() ), \WP_Http::OK );
	}

	/**
	 * @param \WP_REST_Request $request
	 *
	 * @return Fulfillment
	 * @throws \Exception In case the fulfillment does not belong to the order.
	 */
	protected function get_request_fulfillment( $request ) {
		$order_id       = (int) $request->get_param( 'order_id' );
		$fulfillment_id = (int) $request->get_param( 'fulfillment_id' );
		$fulfillment    = new Fulfillment( $fulfillment_id );

		$this->validate_fulfillment( $fulfillment, $fulfillment_id, $order_id );

		return $fulfillment;
	}

	/**
	 * Validate the fulfillment.
	 *
	 * @param Fulfillment $fulfillment The fulfillment object.
	 * @param int         $fulfillment_id The fulfillment ID.
	 * @param int         $order_id The order ID.
	 *
	 * @throws \Exception If the fulfillment ID is invalid.
	 */
	private function validate_fulfillment( Fulfillment $fulfillment, int $fulfillment_id, int $order_id ) {
		if ( $fulfillment->get_id() !== $fulfillment_id || $fulfillment->get_entity_type() !== \WC_Order::class || $fulfillment->get_entity_id() !== "$order_id" ) {
			throw new \Exception( esc_html_x( 'Invalid fulfillment ID.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}
	}
}
