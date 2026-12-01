<?php

namespace Vendidero\Shiptastic\Dispatches;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Admin list of dispatches (WooCommerce > Dispatches).
 */
class Table extends \WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'dispatch',
				'plural'   => 'dispatches',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'dispatch'  => _x( 'Dispatch', 'shipments', 'shiptastic-for-woocommerce' ),
			'provider'  => _x( 'Shipping provider', 'shipments', 'shiptastic-for-woocommerce' ),
			'status'    => _x( 'Status', 'shipments', 'shiptastic-for-woocommerce' ),
			'shipments' => _x( 'Shipments', 'shipments', 'shiptastic-for-woocommerce' ),
			'pickup'    => _x( 'Pickup', 'shipments', 'shiptastic-for-woocommerce' ),
			'manifest'  => _x( 'Manifest', 'shipments', 'shiptastic-for-woocommerce' ),
			'actions'   => _x( 'Actions', 'shipments', 'shiptastic-for-woocommerce' ),
		);
	}

	public function prepare_items() {
		$per_page = 20;
		$paged    = $this->get_pagenum();
		$provider = isset( $_GET['shipping_provider'] ) ? wc_clean( wp_unslash( $_GET['shipping_provider'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args     = array(
			'shipping_provider' => $provider,
			'limit'             => $per_page,
			'offset'            => ( $paged - 1 ) * $per_page,
		);

		$this->items = Helper::get_dispatches( $args );
		$total       = Helper::count_dispatches( array( 'shipping_provider' => $provider ) );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => ceil( $total / $per_page ),
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), array() );
	}

	public function no_items() {
		echo esc_html_x( 'No dispatches found. Dispatches are created when closing the day, adding shipments to a dispatch (bulk action) or scheduling a pickup while creating labels.', 'shipments', 'shiptastic-for-woocommerce' );
	}

	/**
	 * @param Dispatch $item
	 * @param string $column_name
	 */
	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'dispatch':
				$date = $item->get_date_dispatch();

				return '<strong>#' . esc_html( $item->get_id() ) . '</strong>' . ( $date ? '<br/>' . esc_html( wc_format_datetime( $date ) ) : '' );
			case 'provider':
				$provider = $item->get_shipping_provider_instance();

				return esc_html( $provider ? $provider->get_title() : $item->get_shipping_provider() );
			case 'status':
				return '<mark class="shipment-status status-' . esc_attr( $item->get_status() ) . '"><span>' . esc_html( $item->get_status_title() ) . '</span></mark>';
			case 'shipments':
				return $this->get_shipments_html( $item );
			case 'pickup':
				return $this->get_pickup_html( $item );
			case 'manifest':
				if ( $url = $item->get_manifest_download_url() ) {
					return '<a class="button" href="' . esc_url( $url ) . '" target="_blank">' . esc_html_x( 'Download', 'shipments', 'shiptastic-for-woocommerce' ) . '</a>' . ( $item->get_manifest_number() ? '<br/><code>' . esc_html( $item->get_manifest_number() ) . '</code>' : '' );
				} elseif ( $item->get_manifest_number() ) {
					return '<code>' . esc_html( $item->get_manifest_number() ) . '</code>';
				}

				return '&ndash;';
			case 'actions':
				return $this->get_actions_html( $item );
		}

		return '';
	}

	/**
	 * @param Dispatch $dispatch
	 *
	 * @return string
	 */
	protected function get_shipments_html( $dispatch ) {
		$shipments = $dispatch->get_shipments();

		if ( empty( $shipments ) ) {
			return '0';
		}

		$links = array();

		foreach ( $shipments as $shipment ) {
			$link = '<a href="' . esc_url( $shipment->get_edit_shipment_url() ) . '">' . esc_html( $shipment->get_shipment_number() ) . '</a>';

			if ( $dispatch->has_status( 'open' ) ) {
				$link .= ' <a class="wc-stc-dispatch-remove-shipment" href="' . esc_url(
					Helper::get_action_url(
						'remove_shipment',
						array(
							'dispatch_id' => $dispatch->get_id(),
							'shipment_id' => $shipment->get_id(),
						)
					)
				) . '" title="' . esc_attr_x( 'Remove from dispatch', 'shipments', 'shiptastic-for-woocommerce' ) . '">&times;</a>';
			}

			$links[] = $link;
		}

		return '<strong>' . esc_html( count( $shipments ) ) . '</strong>: ' . implode( ', ', $links );
	}

	/**
	 * @param Dispatch $dispatch
	 *
	 * @return string
	 */
	protected function get_pickup_html( $dispatch ) {
		if ( ! $dispatch->get_pickup_status() ) {
			return '&ndash;';
		}

		$html = $dispatch->has_pickup() ? esc_html_x( 'Scheduled', 'shipments-pickup-status', 'shiptastic-for-woocommerce' ) : esc_html_x( 'Cancelled', 'shipments-pickup-status', 'shiptastic-for-woocommerce' );

		if ( $dispatch->get_pickup_date() ) {
			$html .= '<br/>' . esc_html( wc_format_datetime( $dispatch->get_pickup_date() ) );
		}

		if ( $dispatch->get_pickup_confirmation() ) {
			$html .= '<br/><code>' . esc_html( $dispatch->get_pickup_confirmation() ) . '</code>';
		}

		return $html;
	}

	/**
	 * @param Dispatch $dispatch
	 *
	 * @return string
	 */
	protected function get_actions_html( $dispatch ) {
		$provider = $dispatch->get_shipping_provider_instance();
		$actions  = array();

		if ( ! $provider ) {
			return '';
		}

		if ( $dispatch->has_status( 'open' ) && ! empty( $dispatch->get_shipment_ids() ) ) {
			$actions[] = '<a class="button button-primary" href="' . esc_url( Helper::get_action_url( 'close', array( 'dispatch_id' => $dispatch->get_id() ) ) ) . '">' . esc_html( $provider->supports_manifests() ? _x( 'Close & create manifest', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'Close', 'shipments', 'shiptastic-for-woocommerce' ) ) . '</a>';
		}

		if ( $provider->supports_pickups() && ! $dispatch->has_status( 'cancelled' ) ) {
			if ( $dispatch->has_pickup() ) {
				$actions[] = '<a class="button" href="' . esc_url( Helper::get_action_url( 'cancel_pickup', array( 'dispatch_id' => $dispatch->get_id() ) ) ) . '">' . esc_html_x( 'Cancel pickup', 'shipments', 'shiptastic-for-woocommerce' ) . '</a>';
			} elseif ( ! empty( $dispatch->get_shipment_ids() ) && ( ! $dispatch->get_pickup_date() || $dispatch->get_pickup_date()->getTimestamp() >= strtotime( 'today' ) ) ) {
				$actions[] = '<a class="button" href="' . esc_url( Helper::get_action_url( 'schedule_pickup', array( 'dispatch_id' => $dispatch->get_id() ) ) ) . '">' . esc_html_x( 'Schedule pickup', 'shipments', 'shiptastic-for-woocommerce' ) . '</a>';
			}
		}

		return implode( ' ', $actions );
	}
}
