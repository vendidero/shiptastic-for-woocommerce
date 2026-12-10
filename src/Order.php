<?php

namespace Vendidero\Shiptastic;

use Exception;
use Vendidero\Shiptastic\Admin\Settings;
use Vendidero\Shiptastic\Packing\Helper;
use Vendidero\Shiptastic\Packing\ItemList;
use Vendidero\Shiptastic\Packing\OrderItem;
use Vendidero\Shiptastic\ShippingMethod\MethodHelper;
use Vendidero\Shiptastic\ShippingMethod\ProviderMethod;
use Vendidero\Shiptastic\Utilities\NumberUtil;
use WC_DateTime;
use DateTimeZone;
use WC_Order;
use WC_Customer;
use WC_Order_Item;

defined( 'ABSPATH' ) || exit;

/**
 * Shipment Order
 *
 * @class       WC_STC_Shipment_Order
 * @version     1.0.0
 * @author      Vendidero
 */
class Order {

	/**
	 * The actual order item object
	 *
	 * @var WC_Order
	 */
	protected $order;

	protected $shipments = null;

	protected $package_data = null;

	protected $order_item_packages = null;

	protected $shipments_to_delete = array();

	/**
	 * @param WC_Customer $customer
	 */
	public function __construct( $order ) {
		$this->order = $order;
	}

	/**
	 * Returns the Woo WC_Order original object
	 *
	 * @return object|WC_Order
	 */
	public function get_order() {
		return $this->order;
	}

	public function get_id() {
		return $this->get_order()->get_id();
	}

	public function get_order_number() {
		return $this->get_order()->get_order_number();
	}

	/**
	 * @return WC_DateTime|null
	 */
	public function get_date_shipped() {
		return $this->get_datetime_from_timestamp( $this->get_order()->get_meta( '_date_shipped', true ) );
	}

	/**
	 * @return WC_DateTime|null
	 */
	public function get_date_delivered() {
		return $this->get_datetime_from_timestamp( $this->get_order()->get_meta( '_date_delivered', true ) );
	}

	private function get_datetime_from_timestamp( $timestamp ) {
		$date = null;

		if ( $timestamp ) {
			try {
				$date = new WC_DateTime( "@{$timestamp}" );

				// Set local timezone or offset.
				if ( get_option( 'timezone_string' ) ) {
					$date->setTimezone( new DateTimeZone( wc_timezone_string() ) );
				} else {
					$date->set_utc_offset( wc_timezone_offset() );
				}
			} catch ( Exception $e ) {
				$date = null;
			}
		} else {
			$date = null;
		}

		return $date;
	}

	public function is_shipped() {
		$shipping_status = $this->get_shipping_status();

		return apply_filters( 'woocommerce_shiptastic_shipment_order_shipping_status', ( in_array( $shipping_status, array( 'shipped', 'delivered' ), true ) || ( 'partially-delivered' === $shipping_status && ! $this->needs_shipping( array( 'sent_only' => true ) ) ) ), $this );
	}

	/**
	 * @return Shipment|false
	 */
	public function get_last_shipment_without_tracking() {
		$last_shipment = false;

		foreach ( array_reverse( $this->get_simple_shipments() ) as $shipment ) {
			if ( ! $shipment->has_tracking() && ! $shipment->is_shipped() ) {
				$last_shipment = $shipment;
				break;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_last_shipment_without_tracking', $last_shipment, $this );
	}

	/**
	 * @return Shipment|false
	 */
	public function get_last_shipment_with_tracking() {
		$last_shipment = false;

		foreach ( array_reverse( $this->get_simple_shipments( true ) ) as $shipment ) {
			if ( $shipment->has_tracking() && ! $shipment->has_status( 'delivered' ) ) {
				$last_shipment = $shipment;
				break;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_last_shipment_with_tracking', $last_shipment, $this );
	}

	public function get_last_tracking_id() {
		$tracking_id = '';

		if ( $last_shipment = $this->get_last_shipment_with_tracking() ) {
			$tracking_id = $last_shipment->get_tracking_id();
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_last_tracking_id', $tracking_id, $this );
	}

	public function update_shipping_status( $new_status, $save = true ) {
		$old_shipping_status = $this->get_shipping_status( 'edit' );

		if ( apply_filters( 'woocommerce_shiptastic_shipment_order_update_shipping_status', $new_status !== $old_shipping_status, $this, $new_status, $old_shipping_status ) && in_array( $new_status, array_keys( wc_stc_get_shipment_order_shipping_statuses() ), true ) ) {
			$this->get_order()->update_meta_data( '_shipping_status', $new_status );

			if ( 'shipped' === $new_status ) {
				$this->get_order()->update_meta_data( '_date_shipped', time() );
			} elseif ( 'delivered' === $new_status ) {
				$this->get_order()->update_meta_data( '_date_delivered', time() );
			}

			if ( ! in_array( $new_status, array( 'delivered' ), true ) ) {
				$this->get_order()->delete_meta_data( '_date_delivered' );
			}

			if ( ! in_array( $new_status, array( 'delivered', 'partially-delivered', 'shipped' ), true ) ) {
				$this->get_order()->delete_meta_data( '_date_shipped' );
			}

			$this->get_order()->update_meta_data(
				'_shipping_status_transition',
				array(
					'from' => $old_shipping_status,
					'to'   => $new_status,
				)
			);

			do_action( 'woocommerce_shiptastic_order_update_shipping_status', $this->get_order(), $new_status, $old_shipping_status );

			if ( $save ) {
				$this->get_order()->save();
			}

			return true;
		}

		return false;
	}

	public function has_differing_shipping_address() {
		$has_differing = false;

		if ( $this->get_order()->has_shipping_address() ) {
			$fields_to_check    = array_flip( array( 'postcode', 'country', 'address_1', 'address_2', 'first_name', 'last_name', 'company' ) );
			$billing            = array_intersect_key( (array) $this->get_order()->get_address( 'billing' ), $fields_to_check );
			$shipping           = array_intersect_key( (array) $this->get_order()->get_address( 'shipping' ), $fields_to_check );
			$formatted_billing  = WC()->countries->get_formatted_address( $billing, ', ' );
			$formatted_shipping = WC()->countries->get_formatted_address( $shipping, ', ' );
			$has_differing      = $formatted_billing !== $formatted_shipping;
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_has_differing_shipping_address', $has_differing, $this );
	}

	public function get_current_shipping_status() {
		$status                  = 'not-shipped';
		$shipments               = $this->get_simple_shipments();
		$all_shipments_delivered = false;
		$all_shipments_shipped   = false;
		$all_shipments_ready     = false;

		if ( ! empty( $shipments ) ) {
			$all_shipments_delivered = true;
			$all_shipments_shipped   = true;
			$all_shipments_ready     = true;

			foreach ( $shipments as $shipment ) {
				if ( ! $shipment->has_status( 'delivered' ) ) {
					$all_shipments_delivered = false;
				} else {
					$status = 'partially-delivered';
				}

				if ( ! $shipment->is_shipped() ) {
					$all_shipments_shipped = false;
				} elseif ( ! in_array( $status, array( 'partially-delivered' ), true ) ) {
					$status = 'partially-shipped';
				}

				if ( ! $shipment->has_status( 'ready-for-shipping' ) ) {
					$all_shipments_ready = false;
				}
			}
		}

		$needs_shipping_sent_only = $this->needs_shipping( array( 'sent_only' => true ) );

		if ( $all_shipments_delivered && ! $needs_shipping_sent_only ) {
			$status = 'delivered';
		} elseif ( ! in_array( $status, array( 'partially-delivered' ), true ) && ( $all_shipments_shipped && ! $needs_shipping_sent_only ) ) {
			$status = 'shipped';
		} elseif ( ! in_array( $status, array( 'partially-delivered', 'partially-shipped' ), true ) && ( $all_shipments_ready && ! $this->needs_shipping() ) ) {
			$status = 'ready-for-shipping';
		} elseif ( ! in_array( $status, array( 'partially-shipped', 'partially-ready-for-shipping', 'partially-delivered' ), true ) && ! $needs_shipping_sent_only ) {
			$status = 'no-shipping-needed';
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_shipping_status', $status, $this );
	}

	public function get_shipping_status( $context = 'view' ) {
		$shipping_status = $this->get_order()->get_meta( '_shipping_status', true, $context );

		if ( 'view' === $context && '' === $shipping_status ) {
			$shipping_status = $this->get_current_shipping_status();
		}

		return $shipping_status;
	}

	public function update_return_status( $new_status, $save = true ) {
		$old_return_status = $this->get_return_status( 'edit' );

		if ( apply_filters( 'woocommerce_shiptastic_shipment_order_update_return_status', $new_status !== $old_return_status, $this, $new_status, $old_return_status ) && in_array( $new_status, array_keys( wc_stc_get_shipment_order_return_statuses() ), true ) ) {
			$this->get_order()->update_meta_data( '_return_status', $new_status );

			if ( 'returned' === $new_status ) {
				$this->get_order()->update_meta_data( '_date_returned', time() );
			}

			if ( ! in_array( $new_status, array( 'returned' ), true ) ) {
				$this->get_order()->delete_meta_data( '_date_returned' );
			}

			$this->get_order()->update_meta_data(
				'_return_status_transition',
				array(
					'from' => $old_return_status,
					'to'   => $new_status,
				)
			);

			do_action( 'woocommerce_shiptastic_order_update_return_status', $this->get_order(), $new_status, $old_return_status );

			if ( $save ) {
				$this->get_order()->save();
			}

			return true;
		}

		return false;
	}

	/**
	 * Whether an incoming shipment is finished from the order's point of view: returns delivered (incl. checked),
	 * inbound shipments checked (received) and units rejected after checking (they are with the shop).
	 *
	 * @param Shipment $shipment
	 *
	 * @return bool
	 */
	public function is_incoming_shipment_finished( $shipment ) {
		if ( 'rejected' === $shipment->get_meta( '_resolution', true ) && $shipment->has_status( 'rejected' ) ) {
			return true;
		}

		return 'inbound' === $shipment->get_type() ? $shipment->is_checked() : $shipment->has_status( 'delivered' );
	}

	/**
	 * Incoming shipments decided as "not returned" (the customer kept the items) do not count: the items are returnable
	 * (or need to be sent in) again.
	 *
	 * @param Shipment $shipment
	 *
	 * @return bool
	 */
	public function is_incoming_shipment_void( $shipment ) {
		return 'not_returned' === $shipment->get_meta( '_resolution', true ) && $shipment->has_status( 'rejected' );
	}

	public function get_current_return_status() {
		$status                  = 'not-returned';
		$shipments               = $this->get_return_shipments();
		$all_shipments_delivered = false;
		$all_shipments_shipped   = false;
		$all_shipments_requested = false;

		if ( ! empty( $shipments ) ) {
			$all_shipments_delivered = true;
			$all_shipments_shipped   = true;
			$all_shipments_requested = true;

			foreach ( $shipments as $shipment ) {
				if ( $this->is_incoming_shipment_void( $shipment ) ) {
					continue;
				}

				if ( ! $this->is_incoming_shipment_finished( $shipment ) ) {
					$all_shipments_delivered = false;
				} else {
					$status = 'partially-returned';
				}

				if ( ! $shipment->is_shipped() && ! $this->is_incoming_shipment_finished( $shipment ) ) {
					$all_shipments_shipped = false;
				} elseif ( ! in_array( $status, array( 'partially-returned' ), true ) ) {
					$status = 'partially-shipped';
				}

				if ( ! $shipment->has_status( 'requested' ) ) {
					$all_shipments_requested = false;
				}
			}
		}

		$needs_return_delivered_only = $this->needs_return( array( 'shipped_only' => true ) );

		if ( $all_shipments_delivered && ! $needs_return_delivered_only ) {
			$status = 'returned';
		} elseif ( ! in_array( $status, array( 'partially-returned' ), true ) && ( $all_shipments_shipped && ! $needs_return_delivered_only ) ) {
			$status = 'shipped';
		} elseif ( ! in_array( $status, array( 'partially-returned', 'partially-shipped' ), true ) && ( $all_shipments_requested ) ) {
			$status = 'requested';
		} elseif ( ! in_array( $status, array( 'partially-returned', 'partially-shipped' ), true ) && ! $needs_return_delivered_only ) {
			$status = 'no-return-needed';
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_return_status', $status, $this );
	}

	public function get_return_status( $context = 'view' ) {
		$return_status = $this->get_order()->get_meta( '_return_status', true, $context );

		if ( 'view' === $context && '' === $return_status ) {
			$return_status = $this->get_current_return_status();
		}

		return $return_status;
	}

	public function update_inbound_status( $new_status, $save = true ) {
		$old_inbound_status = $this->get_inbound_status( 'edit' );

		// Do not store the status for orders without inbound shipments.
		if ( '' === $old_inbound_status && 'no-inbound-needed' === $new_status ) {
			return false;
		}

		if ( apply_filters( 'woocommerce_shiptastic_shipment_order_update_inbound_status', $new_status !== $old_inbound_status, $this, $new_status, $old_inbound_status ) && in_array( $new_status, array_keys( wc_stc_get_shipment_order_inbound_statuses() ), true ) ) {
			$this->get_order()->update_meta_data( '_inbound_status', $new_status );

			if ( 'received' === $new_status ) {
				$this->get_order()->update_meta_data( '_date_received', time() );
			} else {
				$this->get_order()->delete_meta_data( '_date_received' );
			}

			$this->get_order()->update_meta_data(
				'_inbound_status_transition',
				array(
					'from' => $old_inbound_status,
					'to'   => $new_status,
				)
			);

			do_action( 'woocommerce_shiptastic_order_update_inbound_status', $this->get_order(), $new_status, $old_inbound_status );

			if ( $save ) {
				$this->get_order()->save();
			}

			return true;
		}

		return false;
	}

	/**
	 * Returns whether the items the customer sends in (e.g. for repair) were received.
	 *
	 * @return string
	 */
	public function get_current_inbound_status() {
		$status    = 'no-inbound-needed';
		$shipments = $this->get_inbound_shipments();

		if ( $this->has_inbound_items() ) {
			$status                  = 'not-received';
			$all_shipments_delivered = ! empty( $shipments );
			$all_shipments_shipped   = ! empty( $shipments );

			foreach ( $shipments as $shipment ) {
				if ( $this->is_incoming_shipment_void( $shipment ) ) {
					continue;
				}

				// Received = checked by the shop (not the carrier's delivery), rejected units are with the shop too.
				if ( ! $this->is_incoming_shipment_finished( $shipment ) ) {
					$all_shipments_delivered = false;
				} else {
					$status = 'partially-received';
				}

				if ( ! $shipment->is_shipped() ) {
					$all_shipments_shipped = false;
				} elseif ( 'partially-received' !== $status ) {
					$status = 'partially-shipped';
				}
			}

			$needs_inbound_shipped_only  = $this->needs_inbound( array( 'shipped_only' => true ) );
			$needs_inbound_received_only = $this->needs_inbound( array( 'received_only' => true ) );

			if ( $all_shipments_delivered && ! $needs_inbound_received_only ) {
				$status = 'received';
			} elseif ( 'partially-received' !== $status && $all_shipments_shipped && ! $needs_inbound_shipped_only ) {
				$status = 'shipped';
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_inbound_status', $status, $this );
	}

	public function get_inbound_status( $context = 'view' ) {
		$inbound_status = $this->get_order()->get_meta( '_inbound_status', true, $context );

		if ( 'view' === $context && '' === $inbound_status ) {
			$inbound_status = $this->get_current_inbound_status();
		}

		return $inbound_status;
	}

	public function get_shipping_to_country( $context = 'view' ) {
		if ( $this->get_order()->has_shipping_address() ) {
			$country = $this->get_order()->get_shipping_country();
		} else {
			$country = $this->get_order()->get_billing_country();
		}

		return $country;
	}

	public function get_shipping_to_postcode( $context = 'view' ) {
		if ( $this->get_order()->has_shipping_address() ) {
			$country = $this->get_order()->get_shipping_postcode();
		} else {
			$country = $this->get_order()->get_billing_postcode();
		}

		return $country;
	}

	public function supports_third_party_email_transmission() {
		$supports_email_transmission = true;
		$is_third_country            = Package::is_shipping_international( $this->get_shipping_to_country(), array( 'postcode' => $this->get_shipping_to_postcode() ) );

		if ( Package::base_country_belongs_to_eu_customs_area() && ! $is_third_country ) {
			$supports_email_transmission = false;
		}

		/**
		 * Opted-in
		 */
		if ( 'yes' === $this->get_order()->get_meta( '_parcel_delivery_opted_in' ) ) {
			$supports_email_transmission = true;
		}

		/**
		 * Filter to adjust whether the email address may be transmitted to third-parties, e.g.
		 * the shipping provider (via label requests) or not.
		 *
		 * @param boolean $supports_email_transmission Whether the order supports email transmission or not.
		 * @param Order   $order The order instance.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_supports_email_transmission', $supports_email_transmission, $this );
	}

	public function get_min_age() {
		$min_age = '';

		/**
		 * Filter to adjust the minimum age needed for this order.
		 *
		 * @param string $min_age The minimum age.
		 * @param Order  $order The order instance.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_min_age', $min_age, $this );
	}

	public function has_shipped_shipments() {
		$shipments = $this->get_simple_shipments();

		foreach ( $shipments as $shipment ) {
			if ( $shipment->is_shipped() ) {
				return true;
			}
		}

		return false;
	}

	public function get_default_return_shipping_provider() {
		$default_provider_instance = $this->get_shipping_provider();
		$default_provider          = $default_provider_instance ? $default_provider_instance->get_name() : '';
		$shipments                 = $this->get_simple_shipments();

		foreach ( $shipments as $shipment ) {
			if ( $shipment->is_shipped() ) {
				$default_provider = $shipment->get_shipping_provider();
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_return_default_shipping_provider', $default_provider, $this );
	}

	/**
	 * @param \WC_Order_Item_Product $item
	 *
	 * @return Product|null
	 */
	public function get_order_item_product( $order_item ) {
		$s_product = null;

		if ( is_callable( array( $order_item, 'get_product' ) ) && ( $product = $order_item->get_product() ) ) {
			$s_product = wc_shiptastic_get_product( $product );
		}

		return apply_filters( 'woocommerce_shiptastic_order_item_product', $s_product, $order_item );
	}

	public function get_available_items_for_packing( $shipping_method_id = 'all' ) {
		return apply_filters( 'woocommerce_shiptastic_shipment_order_available_items_for_packing', $this->get_available_items_for_shipment( array( 'shipping_method_id' => $shipping_method_id ) ), $this );
	}

	public function get_available_return_items_for_packing( $shipping_method_id = 'all' ) {
		return apply_filters( 'woocommerce_shiptastic_shipment_order_available_return_items_for_packing', $this->get_available_items_for_return( array( 'shipping_method_id' => $shipping_method_id ) ), $this );
	}

	protected function get_return_packages( $items_requested = array() ) {
		$return_package_data = array();
		$method_ids          = array_keys( $this->get_order_item_packages( 'raw' ) );
		$all_items           = $this->get_available_items_for_return(
			array(
				'shipping_method_id' => 'all',
				'items_requested'    => $items_requested,
			)
		);

		foreach ( $method_ids as $method_id ) {
			$items = '' === $method_id ? $all_items : $this->get_available_items_for_return(
				array(
					'shipping_method_id' => $method_id,
					'items_requested'    => $items_requested,
				)
			);

			if ( empty( $items ) ) {
				continue;
			}

			$package_data = $this->get_package_data( $items );

			foreach ( $package_data['item_map'] as $order_item_id => $quantity ) {
				if ( ! empty( $method_id ) && array_key_exists( $order_item_id, $all_items ) ) {
					$all_items[ $order_item_id ]['max_quantity'] -= $quantity;

					if ( $all_items[ $order_item_id ]['max_quantity'] <= 0 ) {
						unset( $all_items[ $order_item_id ] );
					}
				}
			}

			$return_package_data[ $method_id ] = $package_data;
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_return_package_data', $return_package_data, $this );
	}

	protected function get_package_data( $items ) {
		$package_data = array(
			'total'                        => 0.0,
			'subtotal'                     => 0.0,
			'weight'                       => 0.0,
			'volume'                       => 0.0,
			'products'                     => array(),
			'shipping_classes'             => array(),
			'item_map'                     => array(),
			'inner_boxes'                  => array(),
			'has_missing_shipping_classes' => false,
			'item_count'                   => 0,
			'items'                        => Package::is_packing_supported() ? new ItemList() : array(),
		);

		foreach ( $items as $order_item_id => $item ) {
			if ( ! $order_item = $this->get_order()->get_item( $order_item_id, false ) ) {
				continue;
			}

			try {
				$line_total    = (float) $order_item->get_total();
				$line_subtotal = (float) $order_item->get_subtotal();

				if ( $this->get_order()->get_prices_include_tax() ) {
					$line_total    += (float) $order_item->get_total_tax();
					$line_subtotal += (float) $order_item->get_subtotal_tax();
				}

				$quantity    = (int) $item['max_quantity'];
				$inner_boxes = Packing\InnerBoxes::get_order_item_boxes( $order_item );
				$box_qtys    = array();

				foreach ( $inner_boxes as $box_key => $box ) {
					$box_qtys[ $box_key ] = isset( $item['inner_boxes'][ $box_key ] ) ? absint( $item['inner_boxes'][ $box_key ] ) : $quantity;
				}

				if ( $product = $this->get_order_item_product( $order_item ) ) {
					if ( ! empty( $inner_boxes ) ) {
						foreach ( $inner_boxes as $box_key => $box ) {
							$package_data['weight'] += $box['weight'] * $box_qtys[ $box_key ];
							$package_data['volume'] += ( $box['width'] * $box['length'] * $box['height'] ) * $box_qtys[ $box_key ];
						}
					} else {
						$width  = ( empty( $product->get_shipping_width() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_width() ) ) * $quantity;
						$length = ( empty( $product->get_shipping_length() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_length() ) ) * $quantity;
						$height = ( empty( $product->get_shipping_height() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_height() ) ) * $quantity;
						$weight = ( empty( $product->get_shipping_weight() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_weight() ) ) * $quantity;

						$package_data['weight'] += $weight;
						$package_data['volume'] += ( $width * $length * $height );
					}

					if ( ! array_key_exists( $product->get_id(), $package_data['products'] ) ) {
						$package_data['products'][ $product->get_id() ] = $product->get_product();

						if ( ! empty( $product->get_shipping_class_id() ) ) {
							$package_data['shipping_classes'][] = $product->get_shipping_class_id();
						} else {
							$package_data['has_missing_shipping_classes'] = true;
						}
					}
				}

				$package_data['total']      += $line_total;
				$package_data['subtotal']   += $line_subtotal;
				$package_data['item_count'] += $quantity;

				$package_data['item_map'][ $order_item_id ] = $quantity;

				if ( ! empty( $box_qtys ) ) {
					$package_data['inner_boxes'][ $order_item_id ] = $box_qtys;
				}

				if ( Package::is_packing_supported() ) {
					if ( ! empty( $inner_boxes ) ) {
						foreach ( $inner_boxes as $box_key => $box ) {
							if ( $box_qtys[ $box_key ] > 0 ) {
								$package_data['items']->insert( new Packing\OrderItem( $order_item, $box ), $box_qtys[ $box_key ] );
							}
						}
					} else {
						$box_item = new Packing\OrderItem( $order_item );
						$package_data['items']->insert( $box_item, $quantity );
					}
				}
			} catch ( \Exception $e ) {
				continue;
			}
		}

		return $package_data;
	}

	/**
	 * Returns the packages left for shipping. Packages are based on the order's shipping lines (in case the order
	 * contains multiple separate packages) and are further split by location (warehouse group or ungrouped warehouse).
	 *
	 * Each package contains the package data (see `get_package_data()`) and additionally:
	 * - method_id: The shipping line item id ('' for items not belonging to a separate shipping line)
	 * - location: The location name ('' for the default location)
	 * - has_backorders: Whether the package contains backordered units (which are excluded from items)
	 *
	 * Package keys equal the method id for packages of the default location, otherwise `{method_id}@{location}`.
	 *
	 * @return array
	 */
	public function get_packages() {
		$this->package_data  = array();
		$shipping_method_ids = array_keys( $this->get_order_item_packages( 'raw' ) );

		foreach ( $shipping_method_ids as $shipping_method_id ) {
			$items = $this->get_available_items_for_packing( $shipping_method_id );

			if ( empty( $items ) ) {
				continue;
			}

			foreach ( $this->split_items_by_location( $items, $shipping_method_id ) as $location_name => $location_items ) {
				$location_name  = (string) $location_name;
				$has_backorders = false;

				foreach ( $location_items as $item_id => $item_data ) {
					$backordered = min( $item_data['max_quantity'], $this->get_item_backordered_quantity( $item_id ) );

					if ( $backordered > 0 ) {
						$has_backorders = true;

						$location_items[ $item_id ]['max_quantity'] -= $backordered;

						if ( ! empty( $location_items[ $item_id ]['inner_boxes'] ) ) {
							foreach ( $location_items[ $item_id ]['inner_boxes'] as $box_key => $box_quantity ) {
								$location_items[ $item_id ]['inner_boxes'][ $box_key ] = max( 0, $box_quantity - $backordered );
							}
						}

						if ( $location_items[ $item_id ]['max_quantity'] <= 0 ) {
							unset( $location_items[ $item_id ] );
						}
					}
				}

				$package_data = array_merge(
					$this->get_package_data( $location_items ),
					array(
						'method_id'      => $shipping_method_id,
						'location'       => $location_name,
						'has_backorders' => $has_backorders,
					)
				);

				/**
				 * Keep packages consisting of backordered units only (e.g. for the fulfillment queue),
				 * shipment creation skips packages without items.
				 */
				if ( empty( $package_data['item_map'] ) && ! $has_backorders ) {
					continue;
				}

				$this->package_data[ self::get_package_key( $shipping_method_id, $location_name ) ] = $package_data;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_package_data', $this->package_data, $this );
	}

	/**
	 * @param string|int $method_id
	 * @param string $location_name
	 *
	 * @return string
	 */
	protected static function get_package_key( $method_id, $location_name = '' ) {
		$key = (string) $method_id;

		if ( '' !== $location_name ) {
			$key .= '@' . $location_name;
		}

		return $key;
	}

	/**
	 * Splits items (available for shipping) by location (warehouse, `''` for the default warehouse).
	 *
	 * Items store the warehouse they were allocated to (checkout, stock reduction). Otherwise the location of the
	 * shipping line (packages created during checkout) or, e.g. for manually created orders, the warehouse allocated
	 * against the order's shipping address is used.
	 *
	 * @param array $items item_id => item data
	 * @param string|int $method_id The shipping line item id or empty string.
	 *
	 * @return array location_name => items
	 */
	public function split_items_by_location( $items, $method_id = '' ) {
		$split       = array();
		$method_line = '' === $method_id ? ( $this->has_multiple_packages() ? false : $this->get_shipping_method_by_id( '' ) ) : $this->get_shipping_method_by_id( $method_id );

		$line_location = ( $method_line && ! empty( $method_line->get_meta( '_packaged_items', true ) ) ) ? (string) $method_line->get_meta( '_location', true ) : null;

		foreach ( $items as $item_id => $item_data ) {
			$location_name = is_null( $line_location ) ? '' : $line_location;
			$order_item    = $this->get_order()->get_item( $item_id );

			if ( $order_item && is_a( $order_item, 'WC_Order_Item_Product' ) ) {
				if ( '' !== (string) $order_item->get_meta( \Vendidero\Shiptastic\Warehouse\Orders::ITEM_META, true ) || is_null( $line_location ) ) {
					$location_name = \Vendidero\Shiptastic\Warehouse\Orders::get_item_location_name( $order_item, $this->get_order() );
				}
			}

			if ( ! isset( $split[ $location_name ] ) ) {
				$split[ $location_name ] = array();
			}

			$split[ $location_name ][ $item_id ] = $item_data;
		}

		/**
		 * Filter to adjust how items are split by location.
		 *
		 * @param array      $split location_name => items
		 * @param array      $items The items to split.
		 * @param string|int $method_id The shipping method (line) id.
		 * @param Order      $order The shipment order.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_split_items_by_location', $split, $items, $method_id, $this );
	}

	/**
	 * @param \WC_Order_Item|int $order_item
	 *
	 * @return int
	 */
	public function get_item_backordered_quantity( $order_item ) {
		if ( is_numeric( $order_item ) ) {
			$order_item = $this->get_order()->get_item( $order_item );
		}

		return $order_item ? Backorders::get_item_backordered_quantity( $order_item ) : 0;
	}

	/**
	 * Whether the order contains units on backorder which are still needed for shipping.
	 *
	 * @return bool
	 */
	public function has_backorders() {
		return ! empty( $this->get_backordered_items_left_for_shipping() );
	}

	/**
	 * Returns backordered units which are not yet part of a shipment.
	 *
	 * @return array item_id => [ item, quantity ]
	 */
	public function get_backordered_items_left_for_shipping() {
		$items = array();

		foreach ( $this->get_shippable_items() as $item ) {
			$quantity = min( $this->get_item_backordered_quantity( $item ), $this->get_item_quantity_left_for_shipping( $item ) );

			if ( $quantity > 0 ) {
				$items[ $item->get_id() ] = array(
					'item'     => $item,
					'quantity' => $quantity,
				);
			}
		}

		return $items;
	}

	/**
	 * @param $items
	 *
	 * @return float|\WP_Error
	 */
	public function get_return_costs( $items, $tax_display = '', $round = true, $self_arrange = false ) {
		$returns     = $this->create_returns_as_draft( $items, array( 'is_self_arranged' => $self_arrange ) );
		$tax_display = $tax_display ? $tax_display : get_option( 'woocommerce_tax_display_cart' );
		$costs       = 0.0;

		if ( is_wp_error( $returns ) ) {
			return $returns;
		} else {
			foreach ( $returns as $return_shipment ) {
				$costs += $return_shipment->get_return_costs();
			}

			$tax_rates = $this->get_return_costs_tax_rates();

			if ( ! empty( $tax_rates ) && wc_tax_enabled() ) {
				$incl_tax = $this->return_costs_include_taxes();

				if ( 'excl' === $tax_display && $incl_tax ) {
					$taxes     = \WC_Tax::calc_tax( $costs, $tax_rates, $incl_tax );
					$tax_total = array_sum( $taxes );
					$costs     = NumberUtil::round( $costs - $tax_total, wc_get_rounding_precision() );
				} elseif ( 'incl' === $tax_display && ! $incl_tax ) {
					$taxes     = \WC_Tax::calc_tax( $costs, $tax_rates, $incl_tax );
					$tax_total = array_sum( $taxes );
					$costs     = NumberUtil::round( $costs + $tax_total, wc_get_rounding_precision() );
				}
			}
		}

		$costs = apply_filters( 'woocommerce_shiptastic_shipment_order_return_costs', $costs, $items, $this );

		if ( $round ) {
			$costs = NumberUtil::round_to_precision( $costs, wc_get_price_decimals() );
		}

		return $costs;
	}

	public function return_costs_include_taxes() {
		return apply_filters( 'woocommerce_shiptastic_shipment_order_return_costs_include_taxes', $this->get_order()->get_prices_include_tax(), $this );
	}

	public function get_return_costs_tax_rates() {
		$taxes                = $this->get_order()->get_taxes();
		$main_tax_rate        = array();
		$main_tax_rate_amount = null;
		$tax_rates            = array();

		/**
		 * By default, use the highest total tax amount to determine
		 * the tax rate for the fee to be added.
		 */
		foreach ( $taxes as $tax_id => $tax_item ) {
			if ( is_null( $main_tax_rate_amount ) ) {
				$main_tax_rate_amount = $tax_item->get_tax_total();
			}

			if ( $tax_item->get_tax_total() >= $main_tax_rate_amount ) {
				$main_tax_rate = array(
					'rate_id'   => $tax_item->get_rate_id(),
					'rate'      => $tax_item->get_rate_percent(),
					'compound'  => wc_bool_to_string( $tax_item->get_compound() ),
					'tax_class' => $tax_item->get_tax_class(),
				);

				if ( $tax_rate = \WC_Tax::_get_tax_rate( $tax_item->get_rate_id() ) ) {
					$main_tax_rate['tax_class'] = $tax_rate['tax_rate_class'];

					if ( empty( $main_tax_rate['rate'] ) ) {
						$main_tax_rate['rate'] = $tax_rate['tax_rate'];
					}
				}
			}
		}

		if ( ! empty( $main_tax_rate ) && wc_tax_enabled() ) {
			$tax_rates = array( $main_tax_rate );
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_return_costs_tax_rates', $tax_rates, $this );
	}

	/**
	 * Creates draft returns based on items requested.
	 *
	 * @param array $return_items
	 * @param $props
	 *
	 * @return ReturnShipment[]|\WP_Error
	 */
	protected function create_returns_as_draft( $original_items, $props = array() ) {
		$shipments_created = array();
		$errors            = new \WP_Error();
		$return_items      = array();

		foreach ( $original_items as $order_item_id => $item ) {
			if ( is_array( $item ) ) {
				$item = wp_parse_args(
					$item,
					array(
						'quantity'           => 1,
						'return_reason_code' => '',
					)
				);
			} else {
				$item = array(
					'quantity'           => absint( $item ),
					'return_reason_code' => '',
				);
			}

			$return_items[ $order_item_id ] = $item;
		}

		$props = wp_parse_args(
			$props,
			array(
				'is_customer_requested' => false,
				'is_self_arranged'      => false,
				'default_status'        => 'processing',
			)
		);

		if ( true === $props['is_self_arranged'] ) {
			$props = array_merge(
				$props,
				array(
					'shipping_provider_title' => _x( 'Unknown', 'shipments-shipping-provider-title', 'shiptastic-for-woocommerce' ),
				)
			);
		}

		if ( $this->needs_return() ) {
			$packages = $this->get_return_packages( $return_items );

			if ( empty( $packages ) ) {
				$errors->add( 'return_items_missing', _x( 'Please choose one or more items from the list.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			if ( wc_stc_shipment_wp_error_has_errors( $errors ) ) {
				return $errors;
			}

			foreach ( $packages as $method_id => $package ) {
				$packaging_boxes       = array();
				$has_created_shipments = false;

				foreach ( $this->get_simple_shipments( true ) as $shipment ) {
					if ( ! empty( $method_id ) && $shipment->get_shipping_method() !== $this->get_shipping_method_id( $method_id ) ) {
						continue;
					}

					if ( $packaging = $shipment->get_packaging() ) {
						$packaging_boxes[ $shipment->get_packaging_id() ] = $packaging;
					}
				}

				if ( empty( $packaging_boxes ) && ( $method = $this->get_builtin_shipping_method( $method_id ) ) ) {
					$packaging_boxes = $method->get_method()->get_available_packaging_boxes( $package );
				}

				if ( empty( $packaging_boxes ) ) {
					$packaging_boxes = wc_stc_get_packaging_list();

					if ( $provider = $this->get_shipping_provider( $method_id ) ) {
						$packaging_boxes = wc_stc_get_packaging_list( array( 'shipping_provider' => $provider->get_name() ) );
					}
				}

				if ( $this->has_auto_packing( $method_id ) ) {
					$packed_boxes = Helper::pack( $package['items'], $packaging_boxes, 'order' );

					if ( 0 !== count( $packed_boxes ) ) {
						foreach ( $packed_boxes as $box ) {
							$packaging      = $box->getBox();
							$items          = $box->getItems();
							$shipment_items = array();

							foreach ( $items as $item ) {
								$order_item = $item->getItem();

								if ( ! isset( $shipment_items[ $order_item->get_id() ] ) ) {
									$shipment_items[ $order_item->get_id() ] = array(
										'quantity' => 1,
										'return_reason_code' => isset( $return_items[ $order_item->get_id() ] ) ? $return_items[ $order_item->get_id() ]['return_reason_code'] : '',
									);
								} else {
									++$shipment_items[ $order_item->get_id() ]['quantity'];
								}
							}

							$shipment = wc_stc_create_return_shipment(
								$this,
								array(
									'items' => $shipment_items,
									'props' => array_replace_recursive(
										$props,
										array(
											'packaging_id' => $packaging->get_id(),
											'shipping_method' => $props['is_self_arranged'] ? '' : $this->get_shipping_method_id( $method_id ),
										)
									),
									'save'  => false,
								)
							);

							if ( ! is_wp_error( $shipment ) ) {
								$shipments_created[]   = $shipment;
								$has_created_shipments = true;
							} else {
								$shipments_created = array();

								foreach ( $shipment->get_error_messages() as $code => $message ) {
									$errors->add( $code, $message );
								}
							}
						}
					}
				}

				if ( wc_stc_shipment_wp_error_has_errors( $errors ) ) {
					return $errors;
				}

				if ( ! $has_created_shipments ) {
					$shipment_items = array();

					foreach ( $package['item_map'] as $order_item_id => $quantity ) {
						$shipment_items[ $order_item_id ] = array(
							'quantity'           => $quantity,
							'return_reason_code' => isset( $return_items[ $order_item_id ] ) ? $return_items[ $order_item_id ]['return_reason_code'] : '',
						);
					}

					$shipment = wc_stc_create_return_shipment(
						$this,
						array(
							'props' => array_replace_recursive(
								$props,
								array(
									'shipping_method' => $props['is_self_arranged'] ? '' : $this->get_shipping_method_id( $method_id ),
								)
							),
							'items' => $shipment_items,
							'save'  => false,
						)
					);

					if ( ! is_wp_error( $shipment ) ) {
						$has_created_shipments = true;
						$shipments_created[]   = $shipment;
					} else {
						foreach ( $shipment->get_error_messages() as $code => $message ) {
							$errors->add( $code, $message );
						}
					}
				}
			}
		}

		if ( wc_stc_shipment_wp_error_has_errors( $errors ) ) {
			return $errors;
		} else {
			return $shipments_created;
		}
	}

	/**
	 * @param $items
	 * @param $props
	 *
	 * @return ReturnShipment[]|\WP_Error
	 */
	public function create_returns( $items, $props = array() ) {
		$map     = $this->create_returns_as_draft( $items, $props );
		$returns = array();

		if ( is_wp_error( $map ) ) {
			return $map;
		} else {
			foreach ( $map as $return_shipment ) {
				$return_shipment->save();

				$this->add_shipment( $return_shipment );

				$returns[ $return_shipment->get_id() ] = $return_shipment;
			}
		}

		return $returns;
	}

	/**
	 * Create shipments (if needed) based on current packing configuration.
	 *
	 * Backordered units are never included (see `get_packages()`).
	 *
	 * @param string $default_status
	 * @param array $args Optionally restrict to a package: location (location name), shipping_method (e.g. flat_rate:1).
	 *
	 * @return array|\WP_Error
	 */
	public function create_shipments( $default_status = 'processing', $args = array() ) {
		$shipments_created = array();
		$errors            = new \WP_Error();
		$args              = wp_parse_args(
			$args,
			array(
				'location'        => null,
				'shipping_method' => null,
			)
		);

		if ( $this->needs_shipping() ) {
			foreach ( $this->get_packages() as $package ) {
				$method_id = $package['method_id'];

				if ( empty( $package['item_map'] ) ) {
					continue;
				}

				if ( ! is_null( $args['location'] ) && (string) $args['location'] !== $package['location'] ) {
					continue;
				}

				if ( ! is_null( $args['shipping_method'] ) && (string) $args['shipping_method'] !== $this->get_shipping_method_id( $method_id ) ) {
					continue;
				}

				if ( $this->has_auto_packing( $method_id ) ) {
					if ( $method = $this->get_builtin_shipping_method( $method_id ) ) {
						$packaging_boxes = $method->get_method()->get_available_packaging_boxes( $package );
					} else {
						$available_packaging = wc_stc_get_packaging_list();

						if ( $provider = $this->get_shipping_provider( $method_id ) ) {
							$available_packaging = wc_stc_get_packaging_list( array( 'shipping_provider' => $provider->get_name() ) );
						}

						$packaging_boxes = Helper::get_packaging_boxes( $available_packaging );
					}

					$items          = $package['items'];
					$packed_boxes   = Helper::pack( $items, $packaging_boxes, 'order' );
					$unpacked_items = Helper::get_last_unpacked_items();

					if ( empty( $packaging_boxes ) && 0 === count( $packed_boxes ) ) {
						$shipment = wc_stc_create_shipment(
							$this,
							array(
								'items' => $package['item_map'],
								'props' => array(
									'status'          => $default_status,
									'shipping_method' => $this->get_shipping_method_id( $method_id ),
									'location'        => $package['location'],
								),
							)
						);

						if ( ! is_wp_error( $shipment ) ) {
							$this->add_shipment( $shipment );
							$shipments_created[ $shipment->get_id() ] = $shipment;
						} else {
							foreach ( $shipment->get_error_messages() as $code => $message ) {
								$errors->add( $code, $message );
							}
						}
					} elseif ( 0 === count( $packed_boxes ) ) {
						$errors->add( 404, sprintf( _x( 'Seems like none of your <a href="%1$s">packaging options</a> is available for this order.', 'shipments', 'shiptastic-for-woocommerce' ), Settings::get_settings_url( 'packaging' ) ) );
					} else {
						foreach ( $packed_boxes as $box ) {
							$packaging      = $box->getBox();
							$items          = $box->getItems();
							$shipment_items = array();

							foreach ( $items as $item ) {
								$packing_item  = $item->getItem();
								$order_item_id = $packing_item->get_id();
								$box_key       = $packing_item->get_inner_box_key();

								if ( '' !== $box_key ) {
									if ( ! isset( $shipment_items[ $order_item_id ] ) || ! is_array( $shipment_items[ $order_item_id ] ) ) {
										$shipment_items[ $order_item_id ] = array();
									}

									$shipment_items[ $order_item_id ][ $box_key ] = ( isset( $shipment_items[ $order_item_id ][ $box_key ] ) ? $shipment_items[ $order_item_id ][ $box_key ] : 0 ) + 1;
								} elseif ( ! isset( $shipment_items[ $order_item_id ] ) ) {
									$shipment_items[ $order_item_id ] = 1;
								} else {
									++$shipment_items[ $order_item_id ];
								}
							}

							$shipment = wc_stc_create_shipment(
								$this,
								array(
									'items' => $shipment_items,
									'props' => array(
										'packaging_id'    => $packaging->get_id(),
										'status'          => $default_status,
										'shipping_method' => $this->get_shipping_method_id( $method_id ),
										'location'        => $package['location'],
									),
								)
							);

							if ( ! is_wp_error( $shipment ) ) {
								$this->add_shipment( $shipment );

								$shipments_created[ $shipment->get_id() ] = $shipment;
							} else {
								foreach ( $shipments_created as $id => $shipment_created ) {
									$shipment_created->delete( true );
									$this->remove_shipment( $id );
								}

								foreach ( $shipment->get_error_messages() as $code => $message ) {
									$errors->add( $code, $message );
								}
							}
						}
					}

					/*
					 * No packaging is available but inner boxes with a fixed packaging have been packed into it: the other
					 * items are shipped without packaging (as in case nothing was packed).
					 */
					if ( empty( $packaging_boxes ) && count( $packed_boxes ) > 0 && count( $unpacked_items ) > 0 ) {
						$shipment_items = array();

						foreach ( $unpacked_items as $packing_item ) {
							$order_item_id = $packing_item->get_id();
							$box_key       = $packing_item->get_inner_box_key();

							if ( '' !== $box_key ) {
								if ( ! isset( $shipment_items[ $order_item_id ] ) || ! is_array( $shipment_items[ $order_item_id ] ) ) {
									$shipment_items[ $order_item_id ] = array();
								}

								$shipment_items[ $order_item_id ][ $box_key ] = ( isset( $shipment_items[ $order_item_id ][ $box_key ] ) ? $shipment_items[ $order_item_id ][ $box_key ] : 0 ) + 1;
							} elseif ( ! isset( $shipment_items[ $order_item_id ] ) ) {
								$shipment_items[ $order_item_id ] = 1;
							} else {
								++$shipment_items[ $order_item_id ];
							}
						}

						$shipment = wc_stc_create_shipment(
							$this,
							array(
								'items' => $shipment_items,
								'props' => array(
									'status'          => $default_status,
									'shipping_method' => $this->get_shipping_method_id( $method_id ),
									'location'        => $package['location'],
								),
							)
						);

						if ( ! is_wp_error( $shipment ) ) {
							$this->add_shipment( $shipment );
							$shipments_created[ $shipment->get_id() ] = $shipment;
						} else {
							foreach ( $shipment->get_error_messages() as $code => $message ) {
								$errors->add( $code, $message );
							}
						}
					}
				} else {
					$shipment = wc_stc_create_shipment(
						$this,
						array(
							'items' => $package['item_map'],
							'props' => array(
								'status'          => $default_status,
								'shipping_method' => $this->get_shipping_method_id( $method_id ),
								'location'        => $package['location'],
							),
						)
					);

					if ( ! is_wp_error( $shipment ) ) {
						$this->add_shipment( $shipment );
						$shipments_created[ $shipment->get_id() ] = $shipment;
					} else {
						foreach ( $shipment->get_error_messages() as $code => $message ) {
							$errors->add( $code, $message );
						}
					}
				}
			}
		}

		if ( wc_stc_shipment_wp_error_has_errors( $errors ) ) {
			return $errors;
		} else {
			$this->save();
		}

		return $shipments_created;
	}

	/**
	 * Links returns to the refunds of the order (one refund per return).
	 *
	 * Refunds created for a return (`_shiptastic_return_id`, e.g. by ReturnShipment::create_refund()) belong to that
	 * return only. Other refunds (e.g. created within WooCommerce) are matched by items (quantities) or totals.
	 * Returns on hold are linked only: their status is decided by the shop.
	 */
	public function sync_returns_with_refunds() {
		$refunds              = $this->get_refunds_map();
		$returns              = $this->get_return_shipments();
		$pending              = array();
		$dedicated_return_ids = array();

		// Refunds created for a certain return.
		foreach ( $refunds as $refund_id => $refund ) {
			if ( ! empty( $refund['return_id'] ) ) {
				$dedicated_return_ids[ $refund['return_id'] ] = $refund_id;

				foreach ( $returns as $return ) {
					if ( (int) $return->get_id() === (int) $refund['return_id'] && (int) $return->get_refund_order_id() !== (int) $refund_id ) {
						$this->link_return_to_refund( $return, $refund_id );
					}
				}

				unset( $refunds[ $refund_id ] );
			}
		}

		// Existing links: kept as long as the refund still covers the return (consumed from the refund).
		foreach ( $returns as $return ) {
			if ( isset( $dedicated_return_ids[ $return->get_id() ] ) ) {
				continue;
			}

			$refund_id = $return->get_refund_order_id();

			if ( $refund_id && array_key_exists( $refund_id, $refunds ) && $this->consume_refund_for_return( $refunds[ $refund_id ], $return ) ) {
				continue;
			}

			if ( $refund_id ) {
				$return->set_refund_order_id( 0 );
				$return->save();
			}

			// Rejected returns and returns without refund (waived) are not matched with refunds of WooCommerce.
			if ( $return->has_status( 'rejected' ) || $return->is_refund_waived() ) {
				continue;
			}

			$pending[ $return->get_id() ] = $return;
		}

		// Returns without a refund: matched by items first, totals of refunds without items afterwards.
		foreach ( array( 'items', 'total' ) as $match_by ) {
			foreach ( $pending as $return_id => $return ) {
				foreach ( $refunds as $refund_id => $refund ) {
					if ( 'items' === $match_by && empty( $refund['items'] ) ) {
						continue;
					} elseif ( 'total' === $match_by && ! empty( $refund['items'] ) ) {
						continue;
					}

					if ( $this->consume_refund_for_return( $refunds[ $refund_id ], $return ) ) {
						$this->link_return_to_refund( $return, $refund_id );
						unset( $pending[ $return_id ] );
						break;
					}
				}
			}
		}
	}

	/**
	 * Whether a refund (see get_refunds_map()) covers the return. Subtracts the return's items (or total) from the
	 * refund in case it does.
	 *
	 * @param array          $refund
	 * @param ReturnShipment $return_shipment
	 *
	 * @return bool
	 */
	protected function consume_refund_for_return( &$refund, $return_shipment ) {
		$return_shipment_items = $return_shipment->get_items();

		if ( empty( $return_shipment_items ) ) {
			return false;
		}

		if ( empty( $refund['items'] ) ) {
			if ( $refund['total'] > 0 && $return_shipment->get_total() <= $refund['total'] ) {
				$refund['total'] -= $return_shipment->get_total();

				return true;
			}

			return false;
		}

		foreach ( $return_shipment_items as $item ) {
			$order_item_id = $item->get_order_item_id();

			if ( ! array_key_exists( $order_item_id, $refund['items'] ) || $item->get_quantity() > $refund['items'][ $order_item_id ] ) {
				return false;
			}
		}

		foreach ( $return_shipment_items as $item ) {
			$refund['items'][ $item->get_order_item_id() ] -= $item->get_quantity();
		}

		$refund['items'] = array_filter(
			$refund['items'],
			function ( $quantity ) {
				return $quantity > 0;
			}
		);

		// Fully consumed: do not match it again by its total.
		if ( empty( $refund['items'] ) ) {
			$refund['total'] = 0;
		}

		return true;
	}

	/**
	 * @param ReturnShipment $return
	 * @param int            $refund_id
	 */
	protected function link_return_to_refund( $return_shipment, $refund_id ) {
		$return_shipment->set_refund_order_id( $refund_id );

		if ( ! $return_shipment->is_on_hold() && ! $return_shipment->is_checked() && apply_filters( 'woocommerce_shiptastic_set_return_to_delivered_on_refund', true, $return_shipment, $refund_id ) ) {
			$return_shipment->set_status( 'checked' );
		}

		$return_shipment->save();
	}

	public function validate_shipments( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'save' => true,
			)
		);

		do_action( 'woocommerce_shiptastic_before_validate_shipments', $this );

		foreach ( $this->get_simple_shipments() as $shipment ) {
			if ( $shipment->is_editable() ) {
				// Make sure we are working based on the current instance.
				$shipment->set_order_shipment( $this );
				$shipment->sync();

				$this->validate_shipment_item_quantities( $shipment->get_id() );
			}
		}

		foreach ( $this->get_inbound_shipments() as $shipment ) {
			if ( $shipment->is_editable() ) {
				$shipment->set_order_shipment( $this );
				$shipment->sync();

				$this->validate_inbound_item_quantities( $shipment );
			}
		}

		if ( $args['save'] ) {
			$this->save();
		}

		do_action( 'woocommerce_shiptastic_after_validate_shipments', $this );
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return float
	 */
	public function calculate_shipment_additional_total( $shipment ) {
		$fees_total = 0.0;

		foreach ( $this->get_order()->get_fees() as $item ) {
			$fees_total += ( (float) $item->get_total() + (float) $item->get_total_tax() );
		}

		$additional_total = $fees_total + (float) $this->get_order()->get_shipping_total() + (float) $this->get_order()->get_shipping_tax();

		foreach ( $this->get_simple_shipments() as $simple_shipment ) {
			if ( $shipment->get_id() === $simple_shipment->get_id() ) {
				continue;
			}

			$additional_total -= (float) $simple_shipment->get_additional_total();
		}

		$additional_total = wc_format_decimal( $additional_total, '' );

		if ( (float) $additional_total < 0.0 ) {
			$additional_total = 0.0;
		}

		return $additional_total;
	}

	public function validate_shipment_item_quantities( $shipment_id = false ) {
		$shipment    = $shipment_id ? $this->get_shipment( $shipment_id ) : false;
		$shipments   = ( $shipment_id && $shipment ) ? array( $shipment ) : $this->get_simple_shipments();
		$order_items = $this->get_shippable_items();

		foreach ( $shipments as $shipment ) {
			if ( ! is_a( $shipment, 'Vendidero\Shiptastic\Shipment' ) ) {
				continue;
			}

			// Do only check draft shipments
			if ( $shipment->is_editable() ) {
				foreach ( $shipment->get_items() as $item ) {
					// Order item does not exist
					if ( ! isset( $order_items[ $item->get_order_item_id() ] ) ) {
						/**
						 * Filter to decide whether to keep non-existing OrderItems within
						 * the Shipment while validating or not.
						 *
						 * @param boolean                                      $keep Whether to keep non-existing OrderItems or not.
						 * @param ShipmentItem $item The shipment item object.
						 * @param Shipment $shipment The shipment object.
						 *
						 * @package Vendidero/Shiptastic
						 */
						if ( ! apply_filters( 'woocommerce_shiptastic_shipment_order_keep_non_order_item', false, $item, $shipment ) ) {
							$shipment->remove_item( $item->get_id() );
						}

						continue;
					}

					$order_item = $order_items[ $item->get_order_item_id() ];
					$quantity   = $this->get_item_quantity_left_for_shipping(
						$order_item,
						array(
							'shipment_id'              => $shipment->get_id(),
							'exclude_current_shipment' => true,
							'inner_box'                => $item->get_inner_box(),
						)
					);

					if ( $quantity <= 0 ) {
						$shipment->remove_item( $item->get_id() );
					} else {
						$new_quantity = absint( $item->get_quantity() );

						if ( $item->get_quantity() > $quantity ) {
							$new_quantity = $quantity;
						}

						$item->sync( array( 'quantity' => $new_quantity ) );
					}
				}

				if ( empty( $shipment->get_items() ) ) {
					$this->remove_shipment( $shipment->get_id() );
				}
			}
		}
	}

	/**
	 * @param array $args
	 *
	 * @return Shipment[]|SimpleShipment[]|ReturnShipment[] Shipments
	 */
	public function get_shipments( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'shipped_only' => false,
				'type'         => '',
			)
		);

		if ( is_null( $this->shipments ) ) {
			$primed_shipment_ids = \Vendidero\Shiptastic\Orders\Factory::get_primed_shipment_ids( $this->get_order()->get_id() );

			if ( ! is_null( $primed_shipment_ids ) ) {
				$this->shipments = array_values( array_filter( array_map( 'wc_stc_get_shipment', $primed_shipment_ids ) ) );

				foreach ( $this->shipments as $shipment ) {
					$shipment->set_order_instance( $this->get_order() );
				}
			} else {
				$this->shipments = wc_stc_get_shipments(
					array(
						'order_id' => $this->get_order()->get_id(),
						'limit'    => -1,
						// Shipments created within the same second (e.g. splitting a shipment): in order of creation.
						'orderby'  => array(
							'date_created' => 'ASC',
							'ID'           => 'ASC',
						),
						'type'     => array( 'simple', 'return', 'inbound' ),
					)
				);
			}

			/**
			 * As by default WordPress cache engine only stores object clones
			 * we need to update the cache after, e.g. loading shipments to make sure
			 * those shipments are not reloaded on the next cache hit.
			 */
			if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipment-orders' ) ) {
				$cache->set( $this, $this->get_order()->get_id() );
			}
		}

		$shipments = (array) $this->shipments;

		if ( ! empty( $args['type'] ) || $args['shipped_only'] ) {
			foreach ( $shipments as $k => $shipment ) {
				if ( $args['type'] !== $shipment->get_type() ) {
					unset( $shipments[ $k ] );
				}
				if ( $args['shipped_only'] && ! $shipment->is_shipped() ) {
					unset( $shipments[ $k ] );
				}
			}

			$shipments = array_values( $shipments );
		}

		return $shipments;
	}

	public function get_shipment_count( $type = 'simple' ) {
		return count( $this->get_shipments( array( 'type' => $type ) ) );
	}

	public function get_shipment_position_number( $shipment ) {
		$number   = 1;
		$shipment = is_numeric( $shipment ) ? $this->get_shipment( $shipment ) : $shipment;

		if ( $shipment ) {
			$shipments = $this->get_shipments( array( 'type' => $shipment->get_type() ) );

			foreach ( $shipments as $k => $loop_shipment ) {
				if ( $shipment->get_id() === $loop_shipment->get_id() ) {
					break;
				}
				++$number;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_shipment_position_number', $number, $shipment, $this );
	}

	/**
	 * @return SimpleShipment[]
	 */
	public function get_simple_shipments( $shipped_only = false ) {
		return $this->get_shipments(
			array(
				'type'         => 'simple',
				'shipped_only' => $shipped_only,
			)
		);
	}

	/**
	 * @return ReturnShipment[]
	 */
	public function get_return_shipments( $shipped_only = false ) {
		return $this->get_shipments(
			array(
				'type'         => 'return',
				'shipped_only' => $shipped_only,
			)
		);
	}

	/**
	 * Whether items not sent in by the customer are shipped along with the items sent back (e.g. a screen protector
	 * ordered along with a repair), i.e. held back until the items the customer sends in were received.
	 *
	 * @return bool
	 */
	public function ships_items_with_inbound() {
		$together = 'immediately' !== Package::get_setting( 'inbound_ship_other_items', 'together' ) && ! $this->ships_items_now();

		/**
		 * Filter whether items not sent in by the customer are held back until the items the customer sends in
		 * (and which are sent back afterwards, e.g. repairs) were received to ship them together.
		 *
		 * @param bool  $together Whether to ship the items together.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (bool) apply_filters( 'woocommerce_shiptastic_shipment_order_ship_items_with_inbound', $together, $this );
	}

	/**
	 * Whether the shop manager chose to ship the other items of the order right away ("Ship now") instead of along
	 * with the items sent back.
	 *
	 * @return bool
	 */
	public function ships_items_now() {
		return 'yes' === $this->get_order()->get_meta( '_stc_inbound_ship_now' );
	}

	/**
	 * @param bool $ship_now
	 */
	public function set_ships_items_now( $ship_now ) {
		if ( $ship_now ) {
			$this->get_order()->update_meta_data( '_stc_inbound_ship_now', 'yes' );
		} else {
			$this->get_order()->delete_meta_data( '_stc_inbound_ship_now' );
		}
	}

	/**
	 * Whether the shop still waits for items the customer sends in which are sent back afterwards (e.g. repairs).
	 *
	 * @return bool
	 */
	public function is_awaiting_items_to_send_back() {
		$has_items = false;

		foreach ( $this->get_inbound_items() as $order_item_id => $item_data ) {
			if ( 'send_back' === $this->get_order_item_inbound_mode( $item_data['instance'] ) ) {
				$has_items = true;

				if ( $this->get_item_quantity_received( $order_item_id ) < $item_data['quantity'] ) {
					return true;
				}
			}
		}

		// Items received, e.g. still being repaired: sent back once the order reaches a status (see Inbound settings).
		return $has_items && ! $this->is_send_back_released();
	}

	/**
	 * Whether items received may be sent back: always, unless items are sent back once the order reaches a status
	 * (e.g. a custom status for repaired orders, see Inbound::get_send_back_mode()).
	 *
	 * @return bool
	 */
	public function is_send_back_released() {
		$released = true;

		if ( 'status' === Inbound::get_send_back_mode() ) {
			$statuses = Inbound::get_send_back_statuses();
			$released = empty( $statuses ) || $this->get_order()->has_status( $statuses );
		}

		/**
		 * Filter whether the items received from the customer (e.g. a repaired device) may be sent back.
		 *
		 * @param bool  $released Whether the items may be sent back.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (bool) apply_filters( 'woocommerce_shiptastic_shipment_order_send_back_released', $released, $this );
	}

	/**
	 * Returns the maximum quantity of an order item which may be shipped currently due to items the customer sends in:
	 * items sent back (e.g. repairs) once received, other items (optionally) once all items to send back were received.
	 *
	 * @param WC_Order_Item $order_item
	 *
	 * @return int|null Null in case the item is not held back.
	 */
	public function get_inbound_hold( $order_item ) {
		$hold = null;
		$mode = $this->get_order_item_inbound_mode( $order_item );

		if ( 'send_back' === $mode ) {
			$hold = $this->is_send_back_released() ? $this->get_item_quantity_received( $order_item ) : 0;
		} elseif ( '' === $mode && $this->ships_items_with_inbound() && $this->is_awaiting_items_to_send_back() ) {
			$hold = 0;
		}

		/**
		 * Filter the maximum quantity of an order item which may be shipped currently due to items the customer sends in.
		 *
		 * @param int|null      $hold The quantity, null in case the item is not held back.
		 * @param WC_Order_Item $order_item The order item.
		 * @param Order         $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_inbound_hold', $hold, $order_item, $this );
	}

	/**
	 * @return InboundShipment[]
	 */
	public function get_inbound_shipments( $shipped_only = false ) {
		return $this->get_shipments(
			array(
				'type'         => 'inbound',
				'shipped_only' => $shipped_only,
			)
		);
	}

	/**
	 * Returns how the customer sends the order item in: '' (not at all), `send_back` (e.g. repairs: shipped back
	 * afterwards) or `keep` (e.g. buy-back, trade-in). Uses the mode stored while placing the order, the product's
	 * mode otherwise (e.g. items added manually).
	 *
	 * @param WC_Order_Item|int $order_item
	 *
	 * @return string
	 */
	public function get_order_item_inbound_mode( $order_item ) {
		$mode = '';

		if ( is_numeric( $order_item ) ) {
			$order_item = $this->get_order()->get_item( $order_item, false );
		}

		if ( is_a( $order_item, 'WC_Order_Item_Product' ) ) {
			$mode = (string) $order_item->get_meta( '_stc_inbound_mode', true );

			if ( '' === $mode && ( $product = $this->get_order_item_product( $order_item ) ) ) {
				$mode = $product->get_inbound_mode();
			}

			if ( 'none' === $mode || ! array_key_exists( $mode, wc_stc_get_inbound_modes() ) ) {
				$mode = '';
			}
		}

		/**
		 * Filter to adjust how the customer sends a certain order item in.
		 *
		 * @param string        $mode '', `send_back` or `keep`.
		 * @param WC_Order_Item $order_item The order item.
		 * @param Order         $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_inbound_mode', $mode, $order_item, $this );
	}

	public function order_item_needs_inbound( $order_item ) {
		return '' !== $this->get_order_item_inbound_mode( $order_item );
	}

	/**
	 * Returns the order items the customer sends in along with their quantity (excluding refunded quantities).
	 *
	 * @return array[] order item id => array( 'instance' => WC_Order_Item, 'quantity' => int )
	 */
	public function get_inbound_items() {
		$items = array();

		foreach ( $this->get_order()->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $this->order_item_needs_inbound( $item ) ) {
				continue;
			}

			$quantity = absint( $item->get_quantity() ) - absint( $this->get_order()->get_qty_refunded_for_item( $item_id ) );

			if ( $quantity > 0 ) {
				$items[ $item_id ] = array(
					'instance' => $item,
					'quantity' => $quantity,
				);
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_inbound_items', $items, $this );
	}

	public function has_inbound_items() {
		return ! empty( $this->get_inbound_items() );
	}

	public function get_inbound_item_count() {
		$count = 0;

		foreach ( $this->get_inbound_items() as $item_data ) {
			$count += $item_data['quantity'];
		}

		return $count;
	}

	/**
	 * Returns the quantity of an order item received by the shop (inbound shipments checked).
	 *
	 * @param WC_Order_Item|int $order_item
	 *
	 * @return int
	 */
	public function get_item_quantity_received( $order_item ) {
		$order_item_id = is_a( $order_item, 'WC_Order_Item' ) ? $order_item->get_id() : absint( $order_item );
		$quantity      = 0;

		foreach ( $this->get_inbound_shipments() as $shipment ) {
			if ( $this->is_incoming_shipment_finished( $shipment ) && ! $this->is_incoming_shipment_void( $shipment ) ) {
				$quantity += $shipment->get_order_item_quantity( $order_item_id );
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_quantity_received', $quantity, $order_item_id, $this );
	}

	/**
	 * Returns the quantity of an order item which still needs to be sent in by the customer.
	 *
	 * @param WC_Order_Item|int $order_item
	 * @param array $args
	 *
	 * @return int
	 */
	public function get_item_quantity_left_for_inbound( $order_item, $args = array() ) {
		$args          = wp_parse_args(
			$args,
			array(
				'shipped_only'             => false,
				'received_only'            => false,
				'shipment_id'              => 0,
				'exclude_current_shipment' => false,
			)
		);
		$order_item_id = is_a( $order_item, 'WC_Order_Item' ) ? $order_item->get_id() : absint( $order_item );
		$items         = $this->get_inbound_items();
		$quantity_left = array_key_exists( $order_item_id, $items ) ? $items[ $order_item_id ]['quantity'] : 0;

		foreach ( $this->get_inbound_shipments() as $shipment ) {
			if ( $this->is_incoming_shipment_void( $shipment ) ) {
				continue;
			} elseif ( $args['received_only'] && ! $this->is_incoming_shipment_finished( $shipment ) ) {
				continue;
			} elseif ( $args['shipped_only'] && ! $shipment->is_shipped() && ! $this->is_incoming_shipment_finished( $shipment ) ) {
				continue;
			}

			if ( $args['exclude_current_shipment'] && $args['shipment_id'] > 0 && ( $shipment->get_id() === (int) $args['shipment_id'] ) ) {
				continue;
			}

			$quantity_left -= $shipment->get_order_item_quantity( $order_item_id );
		}

		$quantity_left = max( 0, $quantity_left );

		/**
		 * Filter to adjust the quantity of an order item which still needs to be sent in by the customer.
		 *
		 * @param integer $quantity_left The quantity left.
		 * @param integer $order_item_id The order item id.
		 * @param Order   $order The shipment order object.
		 * @param array   $args Additional arguments.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_quantity_left_for_inbound', $quantity_left, $order_item_id, $this, $args );
	}

	/**
	 * @param array $args
	 *
	 * @return array order item id => array( 'name' => string, 'max_quantity' => int )
	 */
	public function get_available_items_for_inbound( $args = array() ) {
		$args     = wp_parse_args(
			$args,
			array(
				'disable_duplicates'       => false,
				'shipment_id'              => 0,
				'exclude_current_shipment' => false,
			)
		);
		$items    = array();
		$shipment = $args['shipment_id'] ? $this->get_shipment( $args['shipment_id'] ) : false;

		foreach ( $this->get_inbound_items() as $order_item_id => $item_data ) {
			if ( $shipment && $args['disable_duplicates'] && $shipment->get_item_by_order_item_id( $order_item_id ) ) {
				continue;
			}

			$quantity_left = $this->get_item_quantity_left_for_inbound( $order_item_id, $args );

			if ( $quantity_left > 0 ) {
				$items[ $order_item_id ] = array(
					'name'         => $item_data['instance']->get_name(),
					'max_quantity' => $quantity_left,
				);
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_available_items_for_inbound', $items, $args, $this );
	}

	/**
	 * Whether the customer still needs to send items in.
	 *
	 * @param array $args shipped_only: only count shipped inbound shipments, received_only: only count received ones.
	 *
	 * @return bool
	 */
	public function needs_inbound( $args = array() ) {
		$needs_inbound = false;

		foreach ( array_keys( $this->get_inbound_items() ) as $order_item_id ) {
			if ( $this->get_item_quantity_left_for_inbound( $order_item_id, $args ) > 0 ) {
				$needs_inbound = true;
				break;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_needs_inbound', $needs_inbound, $this->get_order(), $this, $args );
	}

	/**
	 * Creates an inbound shipment for the items the customer sends in.
	 *
	 * @param array $items order item id => quantity, all items left if empty.
	 * @param array $props
	 *
	 * @return InboundShipment|\WP_Error
	 */
	public function create_inbound_shipment( $items = array(), $props = array() ) {
		$shipment = wc_stc_create_inbound_shipment(
			$this,
			array(
				'items' => $items,
				'props' => $props,
			)
		);

		if ( ! is_wp_error( $shipment ) ) {
			$this->add_shipment( $shipment );
		}

		return $shipment;
	}

	/**
	 * Limits the item quantities of an (editable) inbound shipment to the quantities left,
	 * removes items no longer sent in and the shipment once empty.
	 *
	 * @param InboundShipment $shipment
	 */
	protected function validate_inbound_item_quantities( $shipment ) {
		foreach ( $shipment->get_items() as $item ) {
			$quantity = $this->get_item_quantity_left_for_inbound(
				$item->get_order_item_id(),
				array(
					'shipment_id'              => $shipment->get_id(),
					'exclude_current_shipment' => true,
				)
			);

			if ( $quantity <= 0 ) {
				$shipment->remove_item( $item->get_id() );
			} elseif ( $item->get_quantity() > $quantity ) {
				$item->sync( array( 'quantity' => $quantity ) );
			}
		}

		if ( empty( $shipment->get_items() ) ) {
			$this->remove_shipment( $shipment->get_id() );
		}
	}

	public function add_shipment( &$shipment ) {
		$this->package_data = null;
		$shipments          = $this->get_shipments();

		$this->shipments[] = $shipment;
	}

	public function remove_shipment( $shipment_id ) {
		$this->package_data = null;
		$shipments          = $this->get_shipments();

		foreach ( $this->shipments as $key => $shipment ) {
			if ( $shipment->get_id() === (int) $shipment_id ) {
				$this->shipments_to_delete[] = $shipment;

				unset( $this->shipments[ $key ] );
				break;
			}
		}
	}

	/**
	 * @param $shipment_id
	 *
	 * @return bool|SimpleShipment|ReturnShipment
	 */
	public function get_shipment( $shipment_id ) {
		$shipments = $this->get_shipments();

		foreach ( $shipments as $shipment ) {

			if ( $shipment->get_id() === (int) $shipment_id ) {
				return $shipment;
			}
		}

		return false;
	}

	/**
	 * @param WC_Order_Item $order_item
	 */
	public function get_item_quantity_left_for_shipping( $order_item, $args = array() ) {
		$quantity_left = 0;
		$args          = wp_parse_args(
			$args,
			array(
				'sent_only'                => false,
				'shipment_id'              => 0,
				'exclude_current_shipment' => false,
				'shipping_method_id'       => 'all',
				'inner_box'                => null,
				// Ignore units held back until the items the customer sends in are received (see get_inbound_hold()).
				'ignore_inbound'           => false,
			)
		);

		if ( is_numeric( $order_item ) ) {
			$order_item = $this->get_order()->get_item( $order_item, false );
		}

		if ( $order_item ) {
			$shippable_quantity = $this->get_shippable_item_quantity( $order_item, $args['shipping_method_id'] );
			$inner_boxes        = Packing\InnerBoxes::get_order_item_boxes( $order_item );
			$box_keys           = empty( $inner_boxes ) ? array( null ) : array_keys( $inner_boxes );
			$requested_box      = is_null( $args['inner_box'] ) ? null : (string) $args['inner_box'];

			/**
			 * Inner boxes: Calculate the quantity left per inner box. Complete units ('' passed as inner box)
			 * are available only in case all inner boxes are available.
			 */
			if ( ! empty( $inner_boxes ) && ! empty( $requested_box ) ) {
				$box_keys = array_key_exists( $requested_box, $inner_boxes ) ? array( $requested_box ) : array();
			}

			$quantities_left = array();

			/**
			 * Items the customer sends in (e.g. for repair) can only be shipped back once received, other items
			 * may be held back to be shipped along with them. The quantity still to be sent (sent_only) is not capped.
			 */
			$hold = ( $args['sent_only'] || $args['ignore_inbound'] ) ? null : $this->get_inbound_hold( $order_item );

			foreach ( $box_keys as $box_key ) {
				$box_quantity_left = $shippable_quantity;

				if ( ! is_null( $hold ) ) {
					// Units within shipments already are kept (e.g. shipments created manually before).
					$assigned = 0;

					foreach ( $this->get_simple_shipments() as $simple_shipment ) {
						$assigned += $simple_shipment->get_order_item_quantity( $order_item->get_id(), $box_key );
					}

					$box_quantity_left = min( $box_quantity_left, max( $hold, $assigned ) );
				}

				foreach ( $this->get_shipments() as $shipment ) {
					if ( 'inbound' === $shipment->get_type() ) {
						continue;
					}

					if ( $args['sent_only'] && ! $shipment->is_shipped() ) {
						continue;
					}

					if ( $args['exclude_current_shipment'] && $args['shipment_id'] > 0 && ( $shipment->get_id() === $args['shipment_id'] ) ) {
						continue;
					}

					$quantity = $shipment->get_order_item_quantity( $order_item->get_id(), $box_key );

					if ( $quantity <= 0 ) {
						continue;
					}

					if ( 'return' === $shipment->get_type() ) {
						if ( ! $args['sent_only'] && $shipment->is_shipped() ) {
							$box_quantity_left += $quantity;
						}
					} else {
						$box_quantity_left -= $quantity;
					}
				}

				$quantities_left[] = $box_quantity_left;
			}

			if ( ! empty( $quantities_left ) ) {
				$quantity_left = ( ! empty( $inner_boxes ) && '' === $requested_box ) ? min( $quantities_left ) : max( $quantities_left );
			}
		}

		if ( $quantity_left < 0 ) {
			$quantity_left = 0;
		}

		/**
		 * Filter to adjust the quantity left for shipment of a specific order item.
		 *
		 * @param integer                                      $quantity_left The quantity left for shipment.
		 * @param WC_Order_Item                                $order_item The order item object.
		 * @param Order $this The shipment order object.
		 * @param array $args The arguments passed to the method
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_quantity_left_for_shipping', $quantity_left, $order_item, $this, $args );
	}

	public function get_item_quantity_sent_by_order_item_id( $order_item_id, $shipping_method_id = 'all' ) {
		$shipments = $this->get_simple_shipments();
		$quantity  = 0;

		if ( is_numeric( $shipping_method_id ) ) {
			if ( $formatted_id = $this->get_shipping_method_id( $shipping_method_id ) ) {
				$shipping_method_id = $formatted_id;
			}
		}

		$inner_boxes = Packing\InnerBoxes::get_order_item_boxes( $order_item_id );
		$box_keys    = empty( $inner_boxes ) ? array( null ) : array_keys( $inner_boxes );
		$quantities  = array_fill_keys( array_map( 'strval', $box_keys ), 0 );

		foreach ( $shipments as $shipment ) {
			if ( ! $shipment->is_shipped() ) {
				continue;
			}

			if ( 'all' !== $shipping_method_id && $shipment->get_shipping_method() !== $shipping_method_id ) {
				continue;
			}

			foreach ( $box_keys as $box_key ) {
				$quantities[ (string) $box_key ] += $shipment->get_order_item_quantity( $order_item_id, $box_key );
			}
		}

		// Units count as sent in case all of their inner boxes have been sent.
		$quantity = empty( $quantities ) ? 0 : min( $quantities );

		return $quantity;
	}

	public function order_item_is_non_returnable( $order_item_id ) {
		$is_non_returnable = false;
		$order_item        = is_a( $order_item_id, 'WC_Order_Item' ) ? $order_item_id : $this->get_order()->get_item( $order_item_id, false );

		if ( $order_item ) {
			if ( is_callable( array( $order_item, 'get_product' ) ) ) {
				if ( $product = $this->get_order_item_product( $order_item ) ) {
					$is_non_returnable = $product->is_non_returnable();
				}
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_is_non_returnable', $is_non_returnable, $order_item_id, $this );
	}

	/**
	 * @param ShipmentItem $item
	 */
	public function get_item_quantity_left_for_returning( $order_item_id, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'delivered_only'           => false,
				'shipped_only'             => false,
				'shipment_id'              => 0,
				'exclude_current_shipment' => false,
				'shipping_method_id'       => 'all',
				'items_requested'          => array(),
			)
		);

		$quantity_left = $this->get_item_quantity_sent_by_order_item_id( $order_item_id, $args['shipping_method_id'] );

		if ( $this->order_item_is_non_returnable( $order_item_id ) ) {
			$quantity_left = 0;
		}

		foreach ( $this->get_return_shipments() as $shipment ) {
			if ( $this->is_incoming_shipment_void( $shipment ) ) {
				continue;
			} elseif ( $args['delivered_only'] && ! $this->is_incoming_shipment_finished( $shipment ) ) {
				continue;
			} elseif ( $args['shipped_only'] && ! $shipment->is_shipped() && ! $this->is_incoming_shipment_finished( $shipment ) ) {
				continue;
			}

			if ( $args['exclude_current_shipment'] && $args['shipment_id'] > 0 && ( $shipment->get_id() === $args['shipment_id'] ) ) {
				continue;
			}

			$quantity_left -= $shipment->get_order_item_quantity( $order_item_id );
		}

		if ( ! empty( $args['items_requested'] ) ) {
			if ( array_key_exists( $order_item_id, $args['items_requested'] ) ) {
				$item_data = $args['items_requested'][ $order_item_id ];

				if ( is_numeric( $item_data ) ) {
					$item_data = array(
						'quantity' => absint( $item_data ),
					);
				} else {
					$item_data = wp_parse_args(
						$item_data,
						array(
							'quantity' => 1,
						)
					);
				}

				$quantity_left = min( $quantity_left, $item_data['quantity'] );
			} else {
				$quantity_left = 0;
			}
		}

		if ( $quantity_left < 0 ) {
			$quantity_left = 0;
		}

		/**
		 * Filter to adjust the quantity left for returning of a specific order item.
		 *
		 * @param integer       $quantity_left The quantity left for shipment.
		 * @param integer       $order_item_id The order item id.
		 * @param Order         $this The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_quantity_left_for_returning', $quantity_left, $order_item_id, $this );
	}

	/**
	 * @param false $legacy_group_by_product_group
	 *
	 * @return ItemList|OrderItem[]
	 */
	public function get_items_to_pack_left_for_shipping( $legacy_group_by_product_group = null ) {
		return $this->get_package_data( $this->get_available_items_for_packing( '' ) )['items'];
	}

	public function get_selectable_items_for_shipment( $args = array() ) {
		return apply_filters( 'woocommerce_shiptastic_shipment_order_selectable_items_for_shipment', $this->get_available_items_for_shipment( $args ), $args, $this );
	}

	protected function shipping_method_is_separate_package( $shipping_method_id ) {
		$items = $this->get_shipping_method_items( $shipping_method_id );

		return apply_filters( 'woocommerce_shiptastic_order_shipping_method_is_separate_package', ! empty( $items ), $this, $shipping_method_id );
	}

	protected function has_multiple_packages() {
		$methods      = $this->get_order()->get_shipping_methods();
		$has_packages = false;

		if ( count( $methods ) > 1 ) {
			foreach ( $this->get_order()->get_shipping_methods() as $method ) {
				if ( $this->shipping_method_is_separate_package( $method->get_id() ) ) {
					$has_packages = true;
					break;
				}
			}
		}

		return apply_filters( 'woocommerce_shiptastic_order_has_multiple_packages', $has_packages, $this );
	}

	protected function get_shipping_method_items( $shipping_method_id ) {
		$map = array();

		if ( $method = $this->get_shipping_method_by_id( $shipping_method_id ) ) {
			$map = array_filter( (array) $method->get_meta( '_packaged_items' ) );
		}

		return apply_filters( 'woocommerce_shiptastic_order_shipping_method_items', $map, $shipping_method_id, $this );
	}

	/**
	 * @param $shipping_method_id
	 * @param \WC_Order_Item $order_item
	 *
	 * @return integer
	 */
	protected function get_shipping_method_item_quantity( $shipping_method_id, $order_item ) {
		$method_items = $this->get_shipping_method_items( $shipping_method_id );

		if ( ! empty( $method_items ) ) {
			if ( is_callable( array( $order_item, 'get_product_id' ) ) ) {
				$product_id = $order_item->get_product_id();

				if ( is_callable( array( $order_item, 'get_variation_id' ) ) ) {
					$product_id = $order_item->get_variation_id() ? $order_item->get_variation_id() : $product_id;
				}

				if ( array_key_exists( $product_id, $method_items ) ) {
					return absint( $method_items[ $product_id ]['quantity'] );
				}
			}
		}

		return 0;
	}

	/**
	 * @param array $args
	 *
	 * @return array
	 */
	public function get_available_items_for_shipment( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'disable_duplicates'       => false,
				'shipment_id'              => 0,
				'sent_only'                => false,
				'exclude_current_shipment' => false,
				'shipping_method_id'       => 'all',
			)
		);

		$items    = array();
		$shipment = $args['shipment_id'] ? $this->get_shipment( $args['shipment_id'] ) : false;

		foreach ( $this->get_shippable_items( $args['shipping_method_id'] ) as $item ) {
			$quantity_left = $this->get_item_quantity_left_for_shipping( $item, $args );
			$inner_boxes   = Packing\InnerBoxes::get_order_item_boxes( $item );
			$box_quantity  = array();

			foreach ( array_keys( $inner_boxes ) as $box_key ) {
				$box_quantity[ $box_key ] = $this->get_item_quantity_left_for_shipping( $item, array_merge( $args, array( 'inner_box' => $box_key ) ) );
			}

			if ( $shipment && $args['disable_duplicates'] ) {
				if ( empty( $inner_boxes ) ) {
					if ( $shipment->get_item_by_order_item_id( $item->get_id() ) ) {
						continue;
					}
				} elseif ( $shipment->get_item_by_order_item_id( $item->get_id(), '' ) ) {
					continue;
				} else {
					// Inner boxes already contained within the shipment are not available (again).
					foreach ( array_keys( $box_quantity ) as $box_key ) {
						if ( $shipment->get_item_by_order_item_id( $item->get_id(), $box_key ) ) {
							$box_quantity[ $box_key ] = 0;
						}
					}

					$quantity_left = empty( $box_quantity ) ? 0 : min( $quantity_left, max( $box_quantity ) );
				}
			}

			if ( $quantity_left > 0 ) {
				$sku = '';

				if ( is_callable( array( $item, 'get_product' ) ) ) {
					if ( $product = $this->get_order_item_product( $item ) ) {
						$sku = $product->get_sku();
					}
				}

				$items[ $item->get_id() ] = array(
					'name'         => $item->get_name() . ( ! empty( $sku ) ? ' (' . esc_html( $sku ) . ')' : '' ),
					'max_quantity' => $quantity_left,
					'instance'     => $item,
				);

				if ( ! empty( $box_quantity ) ) {
					$items[ $item->get_id() ]['inner_boxes'] = $box_quantity;
				}
			}
		}

		return $items;
	}

	/**
	 * Returns the first found matching shipment item for a certain order item id.
	 *
	 * @param $order_item_id
	 *
	 * @return bool|ShipmentItem
	 */
	public function get_simple_shipment_item( $order_item_id ) {
		foreach ( $this->get_simple_shipments() as $shipment ) {

			if ( $item = $shipment->get_item_by_order_item_id( $order_item_id ) ) {
				return $item;
			}
		}

		return false;
	}

	public function get_non_returnable_items() {
		$items = array();

		foreach ( $this->get_returnable_items() as $item ) {
			if ( $this->order_item_is_non_returnable( $item->get_order_item_id() ) ) {
				$sku = $item->get_sku();

				$items[ $item->get_order_item_id() ] = array(
					'name'         => $item->get_name() . ( ! empty( $sku ) ? ' (' . esc_html( $sku ) . ')' : '' ),
					'max_quantity' => 0,
				);
			}
		}

		return $items;
	}

	public function get_selectable_items_for_return( $args = array() ) {
		return apply_filters( 'woocommerce_shiptastic_shipment_order_selectable_items_for_return', $this->get_available_items_for_return( $args ), $args, $this );
	}

	/**
	 * @return array
	 */
	public function get_available_items_for_return( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'disable_duplicates'       => false,
				'shipment_id'              => 0,
				'delivered_only'           => false,
				'exclude_current_shipment' => false,
				'exclude_children'         => true,
				'shipping_method_id'       => 'all',
				'items_requested'          => array(),
			)
		);

		$items    = array();
		$shipment = $args['shipment_id'] ? $this->get_shipment( $args['shipment_id'] ) : false;

		foreach ( $this->get_returnable_items( $args['exclude_children'], $args['shipping_method_id'] ) as $item ) {
			$quantity_left = $this->get_item_quantity_left_for_returning( $item->get_order_item_id(), $args );

			if ( $shipment ) {
				if ( $args['disable_duplicates'] && $shipment->get_item_by_order_item_id( $item->get_order_item_id() ) ) {
					continue;
				}
			}

			if ( $quantity_left > 0 ) {
				$sku = $item->get_sku();

				$items[ $item->get_order_item_id() ] = array(
					'name'         => $item->get_name() . ( ! empty( $sku ) ? ' (' . esc_html( $sku ) . ')' : '' ),
					'max_quantity' => $quantity_left,
				);
			}
		}

		return $items;
	}

	public function item_needs_shipping( $order_item, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'sent_only' => false,
			)
		);

		$needs_shipping = false;

		if ( $this->get_item_quantity_left_for_shipping( $order_item, $args ) > 0 ) {
			$needs_shipping = true;
		}

		/**
		 * Filter to decide whether an order item needs shipping or not.
		 *
		 * @param boolean                               $needs_shipping Whether the item needs shipping or not.
		 * @param WC_Order_Item                        $item The order item object.
		 * @param array                                 $args Additional arguments to be considered.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_needs_shipping', $needs_shipping, $order_item, $args, $this );
	}

	/**
	 * Checks whether an item needs return or not by checking the quantity left for return.
	 *
	 * @param ShipmentItem $item
	 * @param array $args
	 *
	 * @return mixed|void
	 */
	public function item_needs_return( $item, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'delivered_only' => false,
				'shipped_only'   => false,
			)
		);

		$needs_return = false;

		if ( $this->get_item_quantity_left_for_returning( $item->get_order_item_id(), $args ) > 0 ) {
			$needs_return = true;
		}

		/**
		 * Filter to decide whether a shipment item needs return or not.
		 *
		 * @param boolean      $needs_return Whether the item needs return or not.
		 * @param ShipmentItem $item The order item object.
		 * @param array        $args Additional arguments to be considered.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_item_needs_return', $needs_return, $item, $args, $this );
	}

	/**
	 * Returns the return request key added to allow a guest customer to add
	 * a new return request to a certain order.
	 *
	 * @return mixed
	 */
	public function get_order_return_request_key() {
		return $this->get_order()->get_meta( '_return_request_key' );
	}

	/**
	 * Removes the return request key from the order. Saves the order.
	 */
	public function delete_order_return_request_key() {
		$this->get_order()->delete_meta_data( '_return_request_key' );
		$this->get_order()->save();
	}

	/**
	 * Returns items that are ready for shipping (defaults to non-virtual line items).
	 *
	 * @return WC_Order_Item[] Shippable items.
	 */
	public function get_shippable_items( $shipping_method_id = 'all' ) {
		$items = array();

		foreach ( $this->get_order_item_packages( $shipping_method_id ) as $item_key => $item ) {
			$items[ $item_key ] = $item['instance'];
		}

		$items = array_filter( $items );

		/**
		 * Filter to adjust shippable order items for a specific order.
		 * By default excludes virtual items.
		 *
		 * @param WC_Order_Item[]                       $items Array containing shippable order items.
		 * @param WC_Order                              $order The order object.
		 * @param Order $order The shipment order object.
		 * @param mixed $shipping_method_id
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_order_after_get_items', $this->get_order() );

		return apply_filters( 'woocommerce_shiptastic_shipment_order_shippable_items', $items, $this->get_order(), $this, $shipping_method_id );
	}

	/**
	 * Returns items that are ready for return. By default only shipped (or delivered) items are returnable.
	 *
	 * @return ShipmentItem[] Shippable items.
	 */
	public function get_returnable_items( $exclude_children = true, $shipping_method_id = 'all' ) {
		$items = array();

		if ( is_numeric( $shipping_method_id ) ) {
			if ( $formatted_id = $this->get_shipping_method_id( $shipping_method_id ) ) {
				$shipping_method_id = $formatted_id;
			}
		}

		foreach ( $this->get_simple_shipments() as $shipment ) {
			if ( ! $shipment->is_shipped() ) {
				continue;
			}

			foreach ( $shipment->get_items() as $item ) {
				if ( $this->order_item_is_non_returnable( $item->get_order_item_id() ) || ( $exclude_children && $item->get_item_parent_id() > 0 ) ) {
					continue;
				}

				if ( 'all' !== $shipping_method_id && $shipment->get_shipping_method() !== $shipping_method_id ) {
					continue;
				}

				if ( ! isset( $items[ $item->get_order_item_id() ] ) ) {
					$new_item                            = clone $item;
					$items[ $item->get_order_item_id() ] = $new_item;
				} else {
					$new_quantity = absint( $items[ $item->get_order_item_id() ]->get_quantity() ) + absint( $item->get_quantity() );
					$items[ $item->get_order_item_id() ]->set_quantity( $new_quantity );
				}
			}
		}

		/**
		 * Filter to adjust returnable items for a specific order.
		 *
		 * @param ShipmentItem[] $items Array containing shippable order items.
		 * @param WC_Order       $order The order object.
		 * @param Order          $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_returnable_items', $items, $this->get_order(), $this );
	}

	public function get_refunds_map() {
		$refunds = $this->get_order()->get_refunds();
		$items   = array();

		foreach ( $refunds as $refund ) {
			$items[ $refund->get_id() ] = array(
				'total'     => (float) $refund->get_total() * -1,
				'items'     => array(),
				'return_id' => absint( $refund->get_meta( '_shiptastic_return_id', true ) ),
			);

			$refund_items = $refund->get_items( 'line_item' );
			$refund_items = array_filter( $refund_items );

			foreach ( $refund_items as $refund_item ) {
				$parent_id = $refund_item->get_meta( '_refunded_item_id', true );

				if ( ! empty( $parent_id ) ) {
					// Refund items have negative quantities.
					$items[ $refund->get_id() ]['items'][ $parent_id ] = absint( $refund_item->get_quantity() );
				}
			}
		}

		return $items;
	}

	/**
	 * Returns a map of available order items with its corresponding quantities.
	 * By default, returns all items - can be filtered by a certain shipping method
	 * in case multiple packages exist.
	 *
	 * @param $shipping_method_id
	 *
	 * @return mixed
	 */
	protected function get_order_item_packages( $shipping_method_id = 'all' ) {
		if ( is_null( $this->order_item_packages ) || ! isset( $this->order_item_packages[''] ) ) {
			if ( ! is_array( $this->order_item_packages ) ) {
				$this->order_item_packages = array();
			}

			$method_ids = array();

			if ( $this->has_multiple_packages() ) {
				foreach ( $this->get_order()->get_shipping_methods() as $method ) {
					if ( $this->shipping_method_is_separate_package( $method ) ) {
						$method_ids[] = $method->get_id();
					}
				}
			}

			$all_items = array();

			foreach ( $this->get_order()->get_items( 'line_item' ) as $key => $item ) {
				$total_quantity = absint( $item->get_quantity() );

				$inbound_mode = $this->get_order_item_inbound_mode( $item );

				/**
				 * Items the shop keeps (e.g. buy-back) are never shipped to the customer, items sent back afterwards
				 * (e.g. repairs) are shipped even if the product (e.g. a repair service) is virtual.
				 */
				if ( 'keep' === $inbound_mode ) {
					$total_quantity = 0;
				} elseif ( 'send_back' !== $inbound_mode && ( $product = $this->get_order_item_product( $item ) ) && $product->is_virtual() ) {
					$total_quantity = 0;
				}

				$refunded_qty = absint( $this->get_order()->get_qty_refunded_for_item( $item->get_id() ) );

				if ( $refunded_qty < 0 ) {
					$refunded_qty *= -1;
				}

				$total_quantity -= $refunded_qty;

				/**
				 * Filter that allows adjusting the quantity left for shipping of a specific order item.
				 *
				 * @param integer                               $quantity_left The quantity left for shipping.
				 * @param WC_Order_Item                        $item The order item object.
				 * @param Order $order The shipment order object.
				 * @param mixed $shipping_method_id
				 *
				 * @package Vendidero/Shiptastic
				 */
				$total_quantity = apply_filters( 'woocommerce_shiptastic_shipment_order_item_shippable_quantity', $total_quantity, $item, $this, 'all' );

				if ( $total_quantity > 0 ) {
					$all_items[ $key ] = array(
						'quantity' => absint( $total_quantity ),
						'instance' => $item,
					);
				}
			}

			foreach ( $method_ids as $method_id ) {
				foreach ( $all_items as $item_key => $item_data ) {
					$method_quantity = $this->get_shipping_method_item_quantity( $method_id, $item_data['instance'] );
					$method_quantity = min( $item_data['quantity'], $method_quantity );

					if ( $method_quantity > 0 ) {
						$all_items[ $item_key ]['quantity'] -= $method_quantity;

						if ( ! $this->has_local_pickup( $method_id ) || $this->create_shipments_for_local_pickup() ) {
							if ( ! isset( $this->order_item_packages[ $method_id ] ) ) {
								$this->order_item_packages[ $method_id ] = array();
							}

							$this->order_item_packages[ $method_id ][ $item_key ] = array(
								'instance' => $item_data['instance'],
								'quantity' => $method_quantity,
							);
						}
					}

					if ( $all_items[ $item_key ]['quantity'] <= 0 ) {
						unset( $all_items[ $item_key ] );
					}
				}
			}

			$this->order_item_packages[''] = $all_items;
		}

		$order_items = array();

		if ( 'all' === $shipping_method_id ) {
			foreach ( $this->order_item_packages as $method_id => $items ) {
				foreach ( $items as $item_key => $item_data ) {
					if ( ! array_key_exists( $item_key, $order_items ) ) {
						$order_items[ $item_key ] = array(
							'instance' => $item_data['instance'],
							'quantity' => 0,
						);
					}

					$order_items[ $item_key ]['quantity'] += $item_data['quantity'];
				}
			}

			$order_items = array_filter( $order_items );
		} elseif ( array_key_exists( $shipping_method_id, $this->order_item_packages ) ) {
			$order_items = $this->order_item_packages[ $shipping_method_id ];
			$order_items = array_filter( $order_items );
		} elseif ( 'raw' === $shipping_method_id ) {
			$order_items = $this->order_item_packages;
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_item_packages', $order_items, $shipping_method_id, $this );
	}

	public function get_shippable_item_quantity( $order_item, $shipping_method_id = 'all' ) {
		$quantity_left = 0;
		$all_items     = $this->get_order_item_packages( $shipping_method_id );

		if ( $order_item->get_id() > 0 ) {
			$quantity_left = array_key_exists( $order_item->get_id(), $all_items ) ? $all_items[ $order_item->get_id() ]['quantity'] : 0;
		} else {
			foreach ( $this->get_order_item_packages() as $item_key => $item_data ) {
				if ( $item_data['instance'] === $order_item ) {
					$quantity_left = $item_data['quantity'];
					break;
				}
			}
		}

		return $quantity_left;
	}

	/**
	 * Returns the total number of shippable items.
	 *
	 * @return mixed|void
	 */
	public function get_shippable_item_count() {
		$count = 0;

		foreach ( $this->get_shippable_items() as $item ) {
			$count += $this->get_shippable_item_quantity( $item );
		}

		/**
		 * Filters the total number of shippable items available in an order.
		 *
		 * @param integer                               $count The total number of items.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_shippable_item_count', $count, $this );
	}

	/**
	 * Returns the total number of unique shippable items.
	 *
	 * @return mixed|void
	 */
	public function get_shippable_unique_item_count() {
		/**
		 * Filters the total number of unique shippable items available in an order.
		 *
		 * @param integer $count The total number of items.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_shippable_unique_item_count', count( $this->get_shippable_items() ), $this );
	}

	/**
	 * Returns the number of total returnable items.
	 *
	 * @return mixed|void
	 */
	public function get_returnable_item_count() {
		$count = 0;

		foreach ( $this->get_returnable_items( false ) as $item ) {
			$count += absint( $item->get_quantity() );
		}

		/**
		 * Filters the total number of returnable items available in an order.
		 *
		 * @param integer $count The total number of items.
		 * @param Order   $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_returnable_item_count', $count, $this );
	}

	/**
	 * Returns the total number of unique returnable items.
	 *
	 * @return mixed|void
	 */
	public function get_returnable_unique_item_count() {
		/**
		 * Filters the total number of unique returnable items available in an order.
		 *
		 * @param integer $count The total number of items.
		 * @param Order $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_returnable_unique_item_count', count( $this->get_returnable_items( false ) ), $this );
	}

	public function get_pickup_delivery_args() {
		$args = array(
			'max_weight'      => 0.0,
			'max_dimensions'  => array(
				'length' => 0.0,
				'width'  => 0.0,
				'height' => 0.0,
			),
			'payment_gateway' => $this->get_order()->get_payment_method(),
			'shipping_method' => $this->get_shipping_method(),
		);
		foreach ( $this->get_shippable_items() as $item ) {
			if ( ! is_callable( array( $item, 'get_product' ) ) ) {
				continue;
			}

			if ( $product = $this->get_order_item_product( $item ) ) {
				$inner_boxes = Packing\InnerBoxes::get_order_item_boxes( $item );
				$parts       = array();

				/**
				 * Products shipped within inner boxes: Each box is a separate package - use the largest/heaviest box
				 * instead of the product itself.
				 */
				if ( ! empty( $inner_boxes ) ) {
					foreach ( $inner_boxes as $box ) {
						$parts[] = array( $box['width'], $box['length'], $box['height'], $box['weight'] );
					}
				} else {
					$parts[] = array(
						empty( $product->get_shipping_width() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_width() ),
						empty( $product->get_shipping_length() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_length() ),
						empty( $product->get_shipping_height() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_height() ),
						empty( $product->get_shipping_weight() ) ? 0 : (float) wc_format_decimal( $product->get_shipping_weight() ),
					);
				}

				foreach ( $parts as $part ) {
					$dimensions = array(
						'width'  => (float) wc_get_dimension( (float) $part[0], wc_stc_get_packaging_dimension_unit() ),
						'length' => (float) wc_get_dimension( (float) $part[1], wc_stc_get_packaging_dimension_unit() ),
						'height' => (float) wc_get_dimension( (float) $part[2], wc_stc_get_packaging_dimension_unit() ),
					);

					foreach ( $dimensions as $dimension => $value ) {
						if ( $value > $args['max_dimensions'][ $dimension ] ) {
							$args['max_dimensions'][ $dimension ] = $value;
						}
					}

					$weight = (float) wc_get_weight( (float) $part[3], wc_stc_get_packaging_weight_unit() );

					if ( $weight > $args['max_weight'] ) {
						$args['max_weight'] = $weight;
					}
				}
			}
		}

		return $args;
	}

	public function supports_pickup_location() {
		$supports_pickup_location = false;

		if ( ! $this->has_multiple_packages() ) {
			if ( $provider = $this->get_shipping_provider() ) {
				if ( is_a( $provider, 'Vendidero\Shiptastic\Interfaces\ShippingProviderAuto' ) ) {
					$supports_pickup_location = $provider->supports_pickup_location_delivery( $this->get_order()->get_address( 'shipping' ), $this->get_pickup_delivery_args() );
				}
			}
		}

		if ( $this->has_pickup_location() ) {
			$supports_pickup_location = true;
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_supports_pickup_location', $supports_pickup_location, $this->get_order(), $this );
	}

	/**
	 * @return ProviderMethod|false
	 */
	public function get_shipping_method( $method_id = '' ) {
		$shipping_method = false;
		$method          = false;

		foreach ( $this->get_order()->get_shipping_methods() as $order_shipping_method ) {
			if ( empty( $method_id ) ) {
				$shipping_method = $order_shipping_method;
				break;
			} elseif ( is_numeric( $method_id ) && $method_id === $order_shipping_method->get_id() ) {
				$shipping_method = $order_shipping_method;
				break;
			} elseif ( $method_id === $this->get_shipping_method_id( $order_shipping_method ) ) {
				$shipping_method = $order_shipping_method;
				break;
			}
		}

		if ( $shipping_method && is_a( $shipping_method, 'WC_Order_Item_Shipping' ) ) {
			$shipping_method_id = $shipping_method->get_method_id() . ':' . $shipping_method->get_instance_id();
			$method             = MethodHelper::get_provider_method( $shipping_method_id );
		}

		return $method;
	}

	public function get_shipping_method_id( $method_id = '' ) {
		$id = '';

		if ( $method = $this->get_shipping_method_by_id( $method_id ) ) {
			$id = $method->get_method_id() . ':' . $method->get_instance_id();
		}

		return $id;
	}

	/**
	 * Finds the corresponding shipping method based on id.
	 * The id can be empty (use first shipping method), an order item id or the method_id + instance_id.
	 *
	 * @param string $method_id
	 *
	 * @return false|\WC_Order_Item_Shipping
	 */
	public function get_shipping_method_by_id( $method_id = '' ) {
		$item = false;

		if ( is_a( $method_id, 'WC_Order_Item_Shipping' ) ) {
			$item = $method_id;
		} elseif ( empty( $method_id ) ) {
			foreach ( $this->get_order()->get_shipping_methods() as $method ) {
				$item = $method;
				break;
			}
		} elseif ( is_numeric( $method_id ) ) {
			$item = $this->get_order()->get_item( $method_id, false );
		} else {
			foreach ( $this->get_order()->get_shipping_methods() as $method ) {
				$the_method_id = $method->get_method_id() . ':' . $method->get_instance_id();

				if ( $the_method_id === $method_id ) {
					$item = $method;
					break;
				}
			}
		}

		return is_a( $item, 'WC_Order_Item_Shipping' ) ? $item : false;
	}

	/**
	 * @return bool|Interfaces\ShippingProvider
	 */
	public function get_shipping_provider( $method_id = '' ) {
		return wc_stc_get_order_shipping_provider( $this->order, $method_id );
	}

	public function has_pickup_location() {
		$pickup_location_code = $this->get_pickup_location_code();

		return apply_filters( 'woocommerce_shiptastic_shipment_order_has_pickup_location', ! empty( $pickup_location_code ), $this->get_order(), $this );
	}

	public function get_pickup_location_customer_number() {
		$customer_number = '';

		if ( $this->has_pickup_location() ) {
			$customer_number = $this->get_order()->get_meta( '_pickup_location_customer_number', true );
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_pickup_location_customer_number', $customer_number, $this->get_order(), $this );
	}

	public function get_pickup_location_code() {
		$pickup_location_code = $this->get_order()->get_meta( '_pickup_location_code', true );

		return apply_filters( 'woocommerce_shiptastic_shipment_order_pickup_location_code', $pickup_location_code, $this->get_order(), $this );
	}

	public function get_pickup_location_address() {
		$pickup_location_address = array_filter( (array) $this->get_order()->get_meta( '_pickup_location_address', true ) );

		return apply_filters( 'woocommerce_shiptastic_shipment_order_pickup_location_address', $pickup_location_address, $this->get_order(), $this );
	}

	protected function has_local_pickup( $method_id = '' ) {
		$has_pickup     = false;
		$pickup_methods = MethodHelper::get_local_pickup_methods();

		if ( empty( $method_id ) ) {
			$shipping_methods = $this->get_order()->get_shipping_methods();

			/**
			 * In case multiple shipping packages/methods exist for the order
			 * do only treat this order as local pickup if all packages are picked up locally.
			 */
			if ( ! empty( $shipping_methods ) ) {
				$has_pickup = true;

				foreach ( $shipping_methods as $shipping_method ) {
					if ( ! in_array( $shipping_method->get_method_id(), $pickup_methods, true ) ) {
						$has_pickup = false;
						break;
					}
				}
			}
		} elseif ( $shipping_method = $this->get_shipping_method_by_id( $method_id ) ) {
			$has_pickup = in_array( $shipping_method->get_method_id(), $pickup_methods, true );
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_has_local_pickup', $has_pickup, $method_id, $this );
	}

	/**
	 * @param string shipping method id
	 *
	 * @return ProviderMethod|false
	 */
	public function get_builtin_shipping_method( $method_id = '' ) {
		$method = false;

		if ( Package::is_packing_supported() ) {
			if ( $the_method = $this->get_shipping_method( $method_id ) ) {
				if ( $the_method->is_builtin_method() ) {
					return $the_method;
				}
			}
		}

		return $method;
	}

	public function has_auto_packing( $method_id = '' ) {
		$has_auto_packing = false;

		if ( Package::is_packing_supported() ) {
			$has_auto_packing = Helper::enable_auto_packing();

			if ( ! $has_auto_packing ) {
				if ( $this->get_builtin_shipping_method( $method_id ) ) {
					$has_auto_packing = true;
				}
			}

			$total_item_count = $this->get_order()->get_item_count();

			if ( $total_item_count > Helper::get_max_qty_to_pack() ) {
				$has_auto_packing = false;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_shipment_order_has_auto_packing', $has_auto_packing, $this->get_order(), $this );
	}

	protected function create_shipments_for_local_pickup() {
		return apply_filters( 'woocommerce_shiptastic_shipment_order_create_shipments_for_local_pickup', false, $this );
	}

	/**
	 * Checks whether the order needs shipping or not by checking quantity
	 * for every line item.
	 *
	 * @param bool $sent_only Whether to only include shipments treated as sent or not.
	 *
	 * @return bool Whether the order needs shipping or not.
	 */
	public function needs_shipping( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'sent_only' => false,
			)
		);

		$order_items    = $this->get_shippable_items();
		$needs_shipping = false;
		$has_pickup     = $this->has_local_pickup();

		if ( ! $has_pickup || $this->create_shipments_for_local_pickup() ) {
			foreach ( $order_items as $order_item ) {
				if ( $this->item_needs_shipping( $order_item, $args ) ) {
					$needs_shipping = true;
					break;
				}
			}
		}

		/**
		 * Filter to decide whether an order needs shipping or not.
		 *
		 * @param boolean  $needs_shipping Whether the order needs shipping or not.
		 * @param WC_Order $order The order object.
		 * @param Order    $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_needs_shipping', $needs_shipping, $this->get_order(), $this );
	}

	/**
	 * Checks whether the order needs return or not by checking quantity
	 * for every line item.
	 *
	 * @return bool Whether the order needs shipping or not.
	 */
	public function needs_return( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'delivered_only' => false,
				'shipped_only'   => false,
			)
		);

		$items        = $this->get_returnable_items();
		$needs_return = false;

		foreach ( $items as $item ) {
			if ( $this->item_needs_return( $item, $args ) ) {
				$needs_return = true;
				break;
			}
		}

		/**
		 * Filter to decide whether an order needs return or not.
		 *
		 * @param boolean  $needs_return Whether the order needs return or not.
		 * @param WC_Order $order The order object.
		 * @param Order    $order The shipment order object.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_shipment_order_needs_return', $needs_return, $this->get_order(), $this );
	}

	public function save() {
		if ( ! empty( $this->shipments_to_delete ) ) {
			foreach ( $this->shipments_to_delete as $shipment ) {
				$shipment->delete( true );
			}
		}

		foreach ( $this->shipments as $shipment ) {
			$shipment->save();
		}

		$this->package_data        = null;
		$this->shipments           = null;
		$this->shipments_to_delete = null;
		$this->order_item_packages = null;

		if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipment-orders' ) ) {
			$cache->remove( $this->get_order()->get_id() );
		}

		$this->order = wc_get_order( $this->get_order()->get_id() );
	}

	/**
	 * Call child methods if the method does not exist.
	 *
	 * @param $method
	 * @param $args
	 *
	 * @return bool|mixed
	 */
	public function __call( $method, $args ) {
		if ( method_exists( $this->order, $method ) ) {
			return call_user_func_array( array( $this->order, $method ), $args );
		}

		return false;
	}
}
