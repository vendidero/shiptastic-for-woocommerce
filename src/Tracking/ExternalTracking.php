<?php

namespace Vendidero\Shiptastic\Tracking;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShippingProvider\Helper as ProviderHelper;

defined( 'ABSPATH' ) || exit;

/**
 * Tracking numbers reported by third parties (label tools like ShipStation or WooCommerce Shipping, other tracking
 * plugins like Advanced Shipment Tracking, CSV imports): the tracking number is attached to an open shipment of the
 * order - or a new shipment is created for the items left to ship - which is marked shipped.
 */
class ExternalTracking {

	/**
	 * @var int Nesting level of silent runs (no customer notifications, no payment provider sync).
	 */
	protected static $silent = 0;

	/**
	 * Runs the callback without notifying customers (e.g. importing historical tracking data).
	 *
	 * @param callable $callback
	 *
	 * @return mixed The callback's result.
	 */
	public static function run_silently( $callback ) {
		if ( 0 === self::$silent ) {
			add_filter( 'woocommerce_email_enabled_customer_shipment', '__return_false', 9999 );
			add_filter( 'woocommerce_email_enabled_customer_partial_shipment', '__return_false', 9999 );
			add_filter( 'woocommerce_paypal_payments_sync_shiptastic_tracking', '__return_false', 9999 );
			add_filter( 'woocommerce_defer_transactional_emails', '__return_false', 9999 );
		}

		++self::$silent;

		try {
			$result = call_user_func( $callback );
		} finally {
			--self::$silent;

			if ( 0 === self::$silent ) {
				remove_filter( 'woocommerce_email_enabled_customer_shipment', '__return_false', 9999 );
				remove_filter( 'woocommerce_email_enabled_customer_partial_shipment', '__return_false', 9999 );
				remove_filter( 'woocommerce_paypal_payments_sync_shiptastic_tracking', '__return_false', 9999 );
				remove_filter( 'woocommerce_defer_transactional_emails', '__return_false', 9999 );
			}
		}

		return $result;
	}

	public static function is_silent() {
		return self::$silent > 0;
	}

	/**
	 * Attaches a tracking number to the order's shipments.
	 *
	 * @param \WC_Order|int $order
	 * @param string $tracking_id
	 * @param array $args {
	 *     @type string $provider     Shipping provider name, slug (e.g. usps) or title.
	 *     @type string $title        Shipping provider title in case the provider is unknown.
	 *     @type string $tracking_url Tracking link (optional).
	 *     @type int    $date_shipped Timestamp (optional).
	 *     @type array  $items        Order item id => quantity shipped (optional, all items left otherwise).
	 *     @type bool   $mark_shipped Whether to mark the shipment shipped.
	 *     @type bool   $create       Whether to create a shipment in case no open shipment exists.
	 *     @type bool   $include_shipped Whether shipped shipments without tracking may receive the tracking number (imports).
	 *     @type string $source       E.g. shipstation, used within filters.
	 * }
	 *
	 * @return Shipment|\WP_Error The shipment the tracking number belongs to.
	 */
	public static function add( $order, $tracking_id, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'provider'        => '',
				'title'           => '',
				'tracking_url'    => '',
				'date_shipped'    => null,
				'items'           => array(),
				'mark_shipped'    => true,
				'create'          => true,
				'include_shipped' => false,
				'source'          => '',
			)
		);

		$tracking_id    = trim( wc_clean( (string) $tracking_id ) );
		$shipment_order = wc_stc_get_shipment_order( $order );

		if ( ! $shipment_order ) {
			return new \WP_Error( 'unknown_order', _x( 'The order does not exist.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( '' === $tracking_id ) {
			return new \WP_Error( 'missing_tracking_id', _x( 'Please enter the tracking number.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		$items = array();

		foreach ( (array) $args['items'] as $order_item_id => $quantity ) {
			if ( absint( $order_item_id ) > 0 && absint( $quantity ) > 0 ) {
				$items[ absint( $order_item_id ) ] = absint( $quantity );
			}
		}

		// The tracking number is known already (e.g. a label created within Shiptastic, a repeated notification).
		foreach ( $shipment_order->get_simple_shipments() as $shipment ) {
			if ( 0 === strcasecmp( $shipment->get_tracking_id(), $tracking_id ) ) {
				return $shipment;
			}
		}

		if ( ! empty( $items ) ) {
			// Exactly the items shipped: an open shipment containing exactly these items or a new shipment.
			$shipment = self::find_exact_shipment( $shipment_order, $items );

			if ( ! $shipment ) {
				$freed = self::free_items( $shipment_order, $items );

				if ( is_wp_error( $freed ) ) {
					return $freed;
				}
			}
		} else {
			$shipment = self::find_shipment( $shipment_order, $items, $args['include_shipped'] );
		}

		if ( ! $shipment && apply_filters( 'woocommerce_shiptastic_external_tracking_create_shipment', $args['create'], $shipment_order, $tracking_id, $args ) ) {
			if ( $shipment_order->needs_shipping() ) {
				$shipment = wc_stc_create_shipment( $shipment_order, array( 'items' => $items ) );

				if ( is_wp_error( $shipment ) ) {
					return $shipment;
				}

				if ( count( $shipment->get_items() ) <= 0 ) {
					$shipment->delete( true );
					$shipment = false;
				} else {
					$shipment_order->add_shipment( $shipment );
				}
			}
		}

		if ( ! $shipment ) {
			return new \WP_Error( 'no_open_shipment', _x( 'The order has no items left to ship.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		return self::apply( $shipment, $tracking_id, $args );
	}

	/**
	 * Sets the tracking number (incl. provider, tracking link, date shipped) of a shipment and marks it shipped.
	 *
	 * @param Shipment $shipment
	 * @param string $tracking_id
	 * @param array $args See add().
	 *
	 * @return Shipment
	 */
	public static function apply( $shipment, $tracking_id, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'provider'     => '',
				'title'        => '',
				'tracking_url' => '',
				'date_shipped' => null,
				'mark_shipped' => true,
				'source'       => '',
			)
		);

		$tracking_id = trim( wc_clean( (string) $tracking_id ) );
		$provider    = self::resolve_provider( $args['provider'], $args['title'] );
		$provider    = apply_filters( 'woocommerce_shiptastic_external_tracking_shipping_provider', $provider, $tracking_id, $args, $shipment );

		$shipment->set_tracking_id( $tracking_id );

		if ( ! empty( $provider['name'] ) ) {
			$shipment->set_shipping_provider( $provider['name'] );
		} elseif ( ! empty( $provider['title'] ) ) {
			$shipment->set_shipping_provider( '' );
			$shipment->set_shipping_provider_title( $provider['title'] );
		}

		$tracking_url = ! empty( $args['tracking_url'] ) ? $args['tracking_url'] : ( empty( $provider['name'] ) ? $provider['tracking_url'] : '' );

		if ( ! empty( $tracking_url ) ) {
			$shipment->set_tracking_url( esc_url_raw( str_replace( '{tracking_id}', rawurlencode( $tracking_id ), $tracking_url ) ) );
		}

		if ( ! empty( $args['date_shipped'] ) && is_numeric( $args['date_shipped'] ) ) {
			$shipment->set_date_sent( absint( $args['date_shipped'] ) );
		}

		if ( $args['mark_shipped'] && ! $shipment->is_shipped() ) {
			$shipment->update_status( 'shipped' );
		} else {
			$shipment->save();
		}

		Package::log( sprintf( 'Added tracking number %1$s (%2$s) to shipment %3$s', $tracking_id, $args['source'], $shipment->get_id() ), 'info', 'tracking-info' );

		do_action( 'woocommerce_shiptastic_external_tracking_added', $shipment, $tracking_id, $args );

		return $shipment;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array order item id => quantity (top-level items)
	 */
	protected static function get_item_quantities( $shipment ) {
		$quantities = array();

		foreach ( $shipment->get_items() as $item ) {
			if ( $item->get_item_parent_id() > 0 ) {
				continue;
			}

			$quantities[ $item->get_order_item_id() ] = ( isset( $quantities[ $item->get_order_item_id() ] ) ? $quantities[ $item->get_order_item_id() ] : 0 ) + absint( $item->get_quantity() );
		}

		return $quantities;
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $shipment_order
	 * @param array $items order item id => quantity
	 *
	 * @return Shipment|false An open shipment (no tracking number) containing exactly the items.
	 */
	protected static function find_exact_shipment( $shipment_order, $items ) {
		ksort( $items );

		foreach ( array_reverse( $shipment_order->get_simple_shipments() ) as $shipment ) {
			if ( $shipment->is_shipped() || '' !== $shipment->get_tracking_id() ) {
				continue;
			}

			$quantities = self::get_item_quantities( $shipment );
			ksort( $quantities );

			if ( $quantities === $items ) {
				return $shipment;
			}
		}

		return false;
	}

	/**
	 * Makes the units shipped available for a new shipment: units not part of a shipment are used first, missing units
	 * are taken from open shipments (not shipped, no tracking number) - open shipments left empty are deleted.
	 *
	 * @param \Vendidero\Shiptastic\Order $shipment_order
	 * @param array $items order item id => quantity
	 *
	 * @return true|\WP_Error In case more units are listed than left to ship (nothing is changed).
	 */
	protected static function free_items( $shipment_order, $items ) {
		$open    = array_values(
			array_filter(
				array_reverse( $shipment_order->get_simple_shipments() ),
				function ( $shipment ) {
					return ! $shipment->is_shipped() && '' === $shipment->get_tracking_id();
				}
			)
		);
		$deficit = array();

		// Check first: enough units left to ship (unassigned or within open shipments)?
		foreach ( $items as $order_item_id => $quantity ) {
			$order_item = $shipment_order->get_order()->get_item( $order_item_id );

			if ( ! $order_item ) {
				return new \WP_Error( 'unknown_item', _x( 'The item does not belong to the order.', 'shipments', 'shiptastic-for-woocommerce' ) );
			}

			$missing   = $quantity - $shipment_order->get_item_quantity_left_for_shipping( $order_item );
			$available = 0;

			foreach ( $open as $shipment ) {
				foreach ( $shipment->get_items() as $item ) {
					if ( $item->get_item_parent_id() <= 0 && (int) $item->get_order_item_id() === (int) $order_item_id && '' === (string) $item->get_inner_box() ) {
						$available += absint( $item->get_quantity() );
					}
				}
			}

			if ( $missing > $available ) {
				/* translators: 1: units 2: item name */
				return new \WP_Error( 'quantity_exceeded', sprintf( _x( 'The order has no %1$d units of %2$s left to ship.', 'shipments', 'shiptastic-for-woocommerce' ), $quantity, $order_item->get_name() ) );
			}

			if ( $missing > 0 ) {
				$deficit[ $order_item_id ] = $missing;
			}
		}

		$changed = array();

		foreach ( $deficit as $order_item_id => $missing ) {
			foreach ( $open as $shipment ) {
				foreach ( $shipment->get_items() as $item ) {
					if ( $missing <= 0 ) {
						break 2;
					}

					if ( $item->get_item_parent_id() > 0 || (int) $item->get_order_item_id() !== (int) $order_item_id || '' !== (string) $item->get_inner_box() ) {
						continue;
					}

					$take = min( $missing, absint( $item->get_quantity() ) );

					if ( $take >= absint( $item->get_quantity() ) ) {
						$shipment->remove_item( $item->get_id() );
					} else {
						$item->sync( array( 'quantity' => absint( $item->get_quantity() ) - $take ) );
					}

					$missing                       -= $take;
					$changed[ $shipment->get_id() ] = $shipment;
				}
			}
		}

		if ( ! empty( $changed ) ) {
			foreach ( $changed as $shipment ) {
				if ( count( $shipment->get_items() ) <= 0 ) {
					$shipment_order->remove_shipment( $shipment->get_id() );
				}
			}

			// Deletes the open shipments left empty, saves the others.
			$shipment_order->save();
		}

		return true;
	}

	/**
	 * An open shipment (not shipped, no tracking number) - the one containing the items shipped, if passed.
	 *
	 * @param \Vendidero\Shiptastic\Order $shipment_order
	 * @param array $items
	 * @param bool $include_shipped
	 *
	 * @return Shipment|false
	 */
	protected static function find_shipment( $shipment_order, $items = array(), $include_shipped = false ) {
		$candidates = array();

		foreach ( array_reverse( $shipment_order->get_simple_shipments() ) as $shipment ) {
			if ( '' !== $shipment->get_tracking_id() || ( $shipment->is_shipped() && ! $include_shipped ) ) {
				continue;
			}

			// Prefer open shipments over shipped ones (without tracking).
			$candidates[ $shipment->is_shipped() ? 1 : 0 ][] = $shipment;
		}

		ksort( $candidates );

		foreach ( $candidates as $shipments ) {
			foreach ( $shipments as $shipment ) {
				if ( empty( $items ) ) {
					return $shipment;
				}

				$contained = array();

				foreach ( $shipment->get_items() as $item ) {
					$contained[] = $item->get_order_item_id();
				}

				if ( ! array_diff( array_keys( $items ), $contained ) ) {
					return $shipment;
				}
			}
		}

		// Items shipped are not part of an open shipment: a new one is created instead (as long as items are left).
		return false;
	}

	/**
	 * @param string $provider Provider name, slug (e.g. usps, royal-mail) or title.
	 * @param string $title
	 *
	 * @return array name (activated Shiptastic provider), title, tracking_url (placeholder of a known carrier).
	 */
	public static function resolve_provider( $provider, $title = '' ) {
		$provider = trim( (string) $provider );
		$title    = trim( (string) $title );
		$result   = array(
			'name'         => '',
			'title'        => '' !== $title ? $title : $provider,
			'tracking_url' => '',
		);
		$aliases  = apply_filters(
			'woocommerce_shiptastic_external_tracking_provider_aliases',
			array(
				'upsdap'            => 'ups',
				'ups-ground-saver'  => 'ups',
				'stamps_com'        => 'usps',
				'stamps-com'        => 'usps',
				'dhl-express'       => 'dhl_express',
				'dhlexpress'        => 'dhl_express',
				'deutsche-post-dhl' => 'dhl',
				'dhl-paket'         => 'dhl',
				'royal-mail'        => 'royal_mail',
				'royalmail'         => 'royal_mail',
				'canada-post'       => 'canada_post',
				'australia-post'    => 'australia_post',
				'fedex-ground'      => 'fedex',
			)
		);

		foreach ( array_unique( array_filter( array( $provider, $title ) ) ) as $candidate ) {
			$slug  = sanitize_title( $candidate );
			$names = array_unique( array( isset( $aliases[ $slug ] ) ? $aliases[ $slug ] : $slug, $slug, str_replace( '-', '_', $slug ) ) );

			foreach ( $names as $name ) {
				$instance = wc_stc_get_shipping_provider( $name );

				if ( $instance && $instance->is_activated() ) {
					$result['name'] = $instance->get_name();

					return $result;
				}
			}

			$instance = ProviderHelper::instance()->get_shipping_provider_by_title( $candidate );

			if ( $instance && $instance->is_activated() ) {
				$result['name'] = $instance->get_name();

				return $result;
			}

			// A known carrier which is not set up within Shiptastic: keep the title, use its tracking link.
			foreach ( $names as $name ) {
				if ( ! empty( $result['tracking_url'] ) ) {
					break;
				}

				if ( $known = ProviderHelper::instance()->get_known_shipping_provider( $name ) ) {
					$url = $known->get_tracking_url_placeholder();

					if ( empty( $url ) && is_callable( array( $known, 'get_default_tracking_url_placeholder' ) ) ) {
						$url = $known->get_default_tracking_url_placeholder();
					}

					$result['tracking_url'] = (string) $url;

					if ( $slug === $result['title'] || $provider === $result['title'] ) {
						$result['title'] = wp_strip_all_tags( $known->get_title() );
					}
				}
			}
		}

		return $result;
	}
}
