<?php

namespace Vendidero\Shiptastic\Warehouse;

use Vendidero\Shiptastic\BulkFulfillments\QueueSync;

defined( 'ABSPATH' ) || exit;

/**
 * External fulfillment and dropship warehouses: someone else picks, packs and ships. Once an order needs fulfillment
 * (see QueueSync::get_eligible_statuses()), the shipments of these warehouses are created and handed off: an e-mail
 * with the shipment (items, shipping address) goes to the warehouse's hand-off recipients, the shipment waits as
 * "ready for shipping" until it is marked shipped (e.g. once the 3PL/supplier reports the tracking number).
 *
 * Shipments created otherwise (e.g. within the order screen) are handed off as soon as they are processing/ready for
 * shipping. Each shipment is handed off once (`_handoff_date`), asynchronously (Action Scheduler).
 */
class Handoff {

	const HOOK = 'woocommerce_shiptastic_warehouse_handoff';

	const GROUP = 'woocommerce-shiptastic-fulfillment';

	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status_changed' ), 20, 3 );
		add_action( 'woocommerce_shiptastic_new_shipment', array( __CLASS__, 'maybe_schedule' ), 20, 2 );
		add_action( 'woocommerce_shiptastic_shipment_status_changed', array( __CLASS__, 'on_shipment_status_changed' ), 20, 4 );
		add_action( self::HOOK, array( __CLASS__, 'hand_off' ) );
	}

	/**
	 * The secret of a shipment's report link (created once, see get_report_url()).
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return string
	 */
	public static function get_report_token( $shipment ) {
		$token = (string) $shipment->get_meta( '_handoff_token' );

		if ( '' === $token ) {
			$token = wp_generate_password( 32, false, false );
			$shipment->update_meta_data( '_handoff_token', $token );
			$shipment->save_meta_data();
		}

		return $token;
	}

	/**
	 * The link the warehouse (3PL, supplier) reports the shipment shipped with (tracking number), no login needed.
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return string
	 */
	public static function get_report_url( $shipment ) {
		return add_query_arg(
			array(
				'stc-shipment-report' => $shipment->get_id(),
				'token'               => self::get_report_token( $shipment ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Marks a handed off shipment shipped with its tracking number (report link, tracking import, ...): the customer is
	 * notified as usual (shipment e-mail).
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param string $tracking_id
	 * @param string $provider Shipping provider (name), keeps the current one if empty.
	 * @param string $source E.g. "report link", "tracking import" (order note).
	 *
	 * @return true|\WP_Error
	 */
	public static function report_shipped( $shipment, $tracking_id, $provider = '', $source = '' ) {
		$tracking_id = trim( wc_clean( (string) $tracking_id ) );

		if ( ! $shipment || 'simple' !== $shipment->get_type() ) {
			return new \WP_Error( 'invalid_shipment', _x( 'The shipment does not exist.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( '' === $tracking_id ) {
			return new \WP_Error( 'missing_tracking_id', _x( 'Please enter the tracking number.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $shipment->is_shipped() ) {
			return new \WP_Error( 'already_shipped', _x( 'The shipment has been shipped already.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( '' !== $provider && wc_stc_get_shipping_provider( $provider ) ) {
			$shipment->set_shipping_provider( $provider );
		}

		$shipment->set_tracking_id( $tracking_id );
		$shipment->set_status( 'shipped' );
		$shipment->save();

		if ( $order = $shipment->get_order() ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: shipment number 2: tracking number 3: source, e.g. report link */
					_x( 'Shipment %1$s reported shipped (tracking number %2$s, %3$s).', 'shipments', 'shiptastic-for-woocommerce' ),
					$shipment->get_shipment_number(),
					$tracking_id,
					'' !== $source ? $source : _x( 'warehouse', 'shipments', 'shiptastic-for-woocommerce' )
				)
			);
		}

		return true;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment|false $shipment
	 *
	 * @return \Vendidero\Shiptastic\Warehouse|null The external fulfillment/dropship warehouse the shipment ships from.
	 */
	public static function get_external_warehouse( $shipment ) {
		if ( ! $shipment || 'simple' !== $shipment->get_type() ) {
			return null;
		}

		$warehouse = Helper::get_location( $shipment->get_location() );

		return $warehouse && ! $warehouse->is_internal() ? $warehouse : null;
	}

	/**
	 * Creates the shipments of external fulfillment/dropship packages once the order needs fulfillment.
	 *
	 * @param int $order_id
	 * @param string $from
	 * @param string $to
	 */
	public static function on_order_status_changed( $order_id, $from, $to ) {
		if ( ! in_array( $to, QueueSync::get_eligible_statuses(), true ) ) {
			return;
		}

		if ( ! $order_shipment = wc_stc_get_shipment_order( $order_id ) ) {
			return;
		}

		foreach ( $order_shipment->get_packages() as $package ) {
			$warehouse = Helper::get_location( $package['location'] );

			if ( ! $warehouse || $warehouse->is_internal() || empty( $package['item_map'] ) ) {
				continue;
			}

			// Shipments are handed off once created (see maybe_schedule()).
			$order_shipment->create_shipments( 'processing', array( 'location' => (string) $package['location'] ) );
		}
	}

	/**
	 * @param int $shipment_id
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 */
	public static function maybe_schedule( $shipment_id, $shipment = null ) {
		$shipment = $shipment ? $shipment : wc_stc_get_shipment( $shipment_id );

		if ( ! self::get_external_warehouse( $shipment ) || ! $shipment->has_status( array( 'processing', 'ready-for-shipping' ) ) || $shipment->get_meta( '_handoff_date' ) ) {
			return;
		}

		// Items are saved after the shipment itself: hand off asynchronously.
		if ( function_exists( 'WC' ) && WC()->queue() ) {
			if ( ! WC()->queue()->get_next( self::HOOK, array( 'shipment_id' => absint( $shipment_id ) ), self::GROUP ) ) {
				WC()->queue()->schedule_single( time() + 5, self::HOOK, array( 'shipment_id' => absint( $shipment_id ) ), self::GROUP );
			}
		} else {
			add_action(
				'shutdown',
				function () use ( $shipment_id ) {
					Handoff::hand_off( $shipment_id );
				}
			);
		}
	}

	public static function on_shipment_status_changed( $shipment_id, $from, $to, $shipment ) {
		if ( in_array( $to, array( 'processing', 'ready-for-shipping' ), true ) ) {
			self::maybe_schedule( $shipment_id, $shipment );
		}
	}

	/**
	 * Sends the hand-off e-mail of a shipment (once).
	 *
	 * @param int $shipment_id
	 *
	 * @return bool
	 */
	public static function hand_off( $shipment_id ) {
		$shipment  = wc_stc_get_shipment( $shipment_id );
		$warehouse = self::get_external_warehouse( $shipment );

		if ( ! $warehouse || $shipment->get_meta( '_handoff_date' ) || ! $shipment->has_status( array( 'processing', 'ready-for-shipping' ) ) ) {
			return false;
		}

		$recipients = $warehouse->get_handoff_recipients();
		$order      = $shipment->get_order();

		if ( '' === $recipients || ! $order ) {
			return false;
		}

		// The e-mail contains the report link.
		self::get_report_token( $shipment );

		$emails = function_exists( 'WC' ) ? WC()->mailer()->get_emails() : array();
		$sent   = isset( $emails['WC_STC_Email_Warehouse_Handoff'] ) ? $emails['WC_STC_Email_Warehouse_Handoff']->trigger( $shipment, $warehouse ) : false;

		if ( ! $sent ) {
			return false;
		}

		$shipment->update_meta_data( '_handoff_date', time() );
		$shipment->update_meta_data( '_handoff_recipients', $recipients );

		if ( $shipment->has_status( 'processing' ) ) {
			$shipment->set_status( 'ready-for-shipping' );
		}

		$shipment->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: shipment number 2: warehouse title 3: recipients */
				_x( 'Shipment %1$s handed off to %2$s (%3$s).', 'shipments', 'shiptastic-for-woocommerce' ),
				$shipment->get_shipment_number(),
				$warehouse->get_title(),
				$recipients
			)
		);

		/**
		 * Action that fires after a shipment was handed off to an external fulfillment/dropship warehouse.
		 *
		 * @param \Vendidero\Shiptastic\Shipment $shipment
		 * @param \Vendidero\Shiptastic\Warehouse $warehouse
		 *
		 * @package Vendidero/Shiptastic
		 */
		do_action( 'woocommerce_shiptastic_shipment_handed_off', $shipment, $warehouse );

		return true;
	}
}
