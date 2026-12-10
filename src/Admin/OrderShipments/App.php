<?php

namespace Vendidero\Shiptastic\Admin\OrderShipments;

use Vendidero\Shiptastic\Admin\Admin;
use Vendidero\Shiptastic\BulkFulfillments\ShipmentLayout;
use Vendidero\Shiptastic\Package;

defined( 'ABSPATH' ) || exit;

/**
 * The shipments of an order within the edit order screen (meta box), built with the Interactivity API: rendered on
 * the server (directives processed by wp_interactivity_process_directives()), the state is hydrated by the
 * shiptastic/order-shipments script module.
 */
class App {

	const NAMESPACE = 'shiptastic/order-shipments';

	const AJAX_ACTION = 'woocommerce_stc_order_shipments';

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'register_assets' ), 20 );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_request' ) );
	}

	/**
	 * Requests of the app: dispatches the order shipments REST endpoints (Rest\OrderShipmentsController) within an
	 * admin (Ajax) request. Extensions register their hooks of the order screen (e.g. actions of the former meta box)
	 * within the admin only (is_admin()) - like the former meta box (admin-ajax.php), the state is rendered with them.
	 *
	 * Query args: order_id, method (GET, POST, PUT, DELETE), path (relative to the order, e.g. shipments/12/items).
	 * Body: JSON or multipart (uploads), the REST nonce (wp_rest) is expected within the X-WP-Nonce header.
	 */
	public static function ajax_request() {
		$nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			wp_send_json(
				array(
					'code'    => 'invalid_nonce',
					'message' => _x( 'Your session has expired. Please reload the page.', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				403
			);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified above (wp_rest).
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$method   = isset( $_GET['method'] ) ? strtoupper( sanitize_key( wp_unslash( $_GET['method'] ) ) ) : 'GET';
		$path     = isset( $_GET['path'] ) ? trim( preg_replace( '#[^a-z0-9_/-]#', '', strtolower( wp_unslash( $_GET['path'] ) ) ), '/' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'DELETE' ), true ) || ! $order_id || '' === $path ) {
			wp_send_json(
				array(
					'code'    => 'invalid_request',
					'message' => _x( 'There was an error processing the shipment', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				400
			);
		}

		$request = new \WP_REST_Request( $method, '/wc/v3/shiptastic/orders/' . $order_id . '/' . $path );

		if ( ! empty( $_FILES ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above (wp_rest).
			$request->set_body_params( wp_unslash( $_POST ) );
			$request->set_file_params( $_FILES ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) file_get_contents( 'php://input' ) );
		}

		$response = rest_do_request( $request );
		$data     = rest_get_server()->response_to_data( $response, false );

		wp_send_json( $data, $response->get_status() );
	}

	/**
	 * @return bool Whether the current screen is an order edit screen (HPOS or posts).
	 */
	public static function is_order_edit_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen ) {
			return false;
		}

		if ( Admin::get_order_screen_id() === $screen->id && 'post' !== $screen->base ) {
			// HPOS: the orders list shares the screen id with the edit screen.
			$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			return in_array( $action, array( 'edit', 'new' ), true );
		}

		return 'post' === $screen->base && in_array( $screen->post_type, wc_get_order_types( 'order-meta-boxes' ), true );
	}

	/**
	 * The directory the script modules are served from (relative to the plugin): the minified copies within
	 * build/order-shipments/ (see webpack.config.js), the sources in case SCRIPT_DEBUG is enabled or the assets
	 * have not been built. Shared modules of the fulfillment app are imported relatively (../fulfillment/).
	 *
	 * @return string
	 */
	public static function get_module_dir() {
		$use_sources = ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) || ! file_exists( Package::get_path( 'build/order-shipments/app.js' ) );

		return $use_sources ? 'assets/js/order-shipments/' : 'build/order-shipments/';
	}

	protected static function get_module_version( $file ) {
		$path = Package::get_path( self::get_module_dir() . $file );

		return Package::get_version() . ( file_exists( $path ) ? '-' . filemtime( $path ) : '' );
	}

	public static function register_assets() {
		if ( ! self::is_order_edit_screen() ) {
			return;
		}

		// Swipe and drag & drop are shared with the fulfillment app.
		wp_register_script_module( 'shiptastic/gestures', \Vendidero\Shiptastic\BulkFulfillments\App::get_module_url( 'gestures.js' ), array(), \Vendidero\Shiptastic\BulkFulfillments\App::get_module_version( 'gestures.js' ) );
		wp_register_script_module( self::NAMESPACE, Package::get_url( self::get_module_dir() . 'app.js' ), array( '@wordpress/interactivity', 'shiptastic/gestures' ), self::get_module_version( 'app.js' ) );

		$styles_path = Package::get_path( 'build/static/order-shipments-styles.css' );
		wp_register_style( 'wc-shiptastic-order-shipments', Package::get_assets_url( 'static/order-shipments-styles.css' ), array(), Package::get_version() . ( file_exists( $styles_path ) ? '-' . filemtime( $styles_path ) : '' ) );

		wp_enqueue_script_module( self::NAMESPACE );
		wp_enqueue_style( 'wc-shiptastic-order-shipments' );

		// The label modal (and modals of attachments), see Admin::admin_scripts().
		wp_enqueue_script( 'wc-shiptastic-admin-shipment-modal' );
		wp_enqueue_script( 'wc-shiptastic-admin-shipment-label' );
		wp_enqueue_script( 'wc-shiptastic-admin-shipment-attachments' );

		wp_localize_script(
			'wc-shiptastic-admin-shipment-modal',
			'wc_shiptastic_admin_order_shipments_params',
			array(
				'ajax_url'                           => admin_url( 'admin-ajax.php' ),
				'create_shipment_label_load_nonce'   => wp_create_nonce( 'create-shipment-label-load' ),
				'create_shipment_label_submit_nonce' => wp_create_nonce( 'create-shipment-label-submit' ),
			)
		);
	}

	/**
	 * @param \WC_Order $order
	 */
	public static function render( $order ) {
		$order_shipment = wc_stc_get_shipment_order( $order );

		if ( ! $order_shipment ) {
			return;
		}

		$state  = self::get_state( $order_shipment );
		$active = isset( $_GET['shipment_id'] ) ? absint( $_GET['shipment_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$count  = count( $state['shipments'] ) + count( $state['returns'] );

		// Expand the shipment linked to (e.g. from the shipments list) or the only shipment.
		foreach ( array( 'shipments', 'returns' ) as $list ) {
			foreach ( $state[ $list ] as $index => $shipment ) {
				$state[ $list ][ $index ]['isExpanded'] = $active ? $active === $shipment['id'] : 1 === $count;
			}
		}

		wp_interactivity_config( self::NAMESPACE, self::get_config( $order_shipment ) );
		wp_interactivity_state( self::NAMESPACE, $state );

		ob_start();
		include Package::get_path() . '/includes/admin/views/order-shipments/app.php';
		$html = ob_get_clean();

		echo wp_interactivity_process_directives( $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return array
	 */
	protected static function get_config( $order_shipment ) {
		return array(
			// Requests are dispatched within the admin, see ajax_request().
			'ajaxUrl'          => esc_url_raw(
				add_query_arg(
					array(
						'action'   => self::AJAX_ACTION,
						'order_id' => $order_shipment->get_id(),
					),
					admin_url( 'admin-ajax.php' )
				)
			),
			'nonce'            => wp_create_nonce( 'wp_rest' ),
			'editableStatuses' => array_values( wc_stc_get_shipment_editable_statuses() ),
			// Decimals typed and shown (weights), see wc_format_localized_decimal().
			'decimalSeparator' => wc_get_price_decimal_separator(),
			'i18n'             => array(
				'error'                 => _x( 'There was an error processing the shipment', 'shipments', 'shiptastic-for-woocommerce' ),
				'unsavedLeave'          => _x( 'The shipments contain unsaved changes.', 'shipments', 'shiptastic-for-woocommerce' ),
				'chooseItem'            => _x( 'Please choose an item.', 'shipments', 'shiptastic-for-woocommerce' ),
				'chooseReturns'         => _x( 'Please choose at least one item to return.', 'shipments', 'shiptastic-for-woocommerce' ),
				/* translators: 1: units within shipments 2: units to be shipped */
				'progress'              => _x( '%1$d of %2$d items', 'shipments', 'shiptastic-for-woocommerce' ),
				/* translators: %s: shipping provider title */
				'newShipment'           => _x( 'New shipment', 'shipments', 'shiptastic-for-woocommerce' ),
				/* translators: %d: number of the new shipment */
				'newShipmentNumber'     => _x( 'New shipment %d', 'shipments', 'shiptastic-for-woocommerce' ),
				'createShipment'        => _x( 'Create shipment', 'shipments', 'shiptastic-for-woocommerce' ),
				/* translators: %d: number of shipments */
				'createShipmentsNumber' => _x( 'Create %d shipments', 'shipments', 'shiptastic-for-woocommerce' ),
				'labelTitle'            => _x( '%s Label', 'shipments', 'shiptastic-for-woocommerce' ),
				'createLabel'           => _x( 'Create label', 'shipments', 'shiptastic-for-woocommerce' ),
				'saveAndCreateLabel'    => _x( 'Saves your changes and creates the label', 'shipments', 'shiptastic-for-woocommerce' ),
				'labelNotAvailable'     => _x( 'No label can be created for this shipment with the shipping provider chosen.', 'shipments', 'shiptastic-for-woocommerce' ),
				/* translators: %d: number of items */
				'itemCountSingular'     => _nx( '%d item', '%d items', 1, 'shipments', 'shiptastic-for-woocommerce' ),
				/* translators: %d: number of items */
				'itemCountPlural'       => _nx( '%d item', '%d items', 2, 'shipments', 'shiptastic-for-woocommerce' ),
			),
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return array
	 */
	public static function get_state( $order_shipment ) {
		$shipments = array();
		$returns   = array();
		$inbound   = array();

		foreach ( $order_shipment->get_shipments() as $shipment ) {
			if ( 'return' === $shipment->get_type() ) {
				$returns[] = self::get_shipment_data( $order_shipment, $shipment );
			} elseif ( 'inbound' === $shipment->get_type() ) {
				$inbound[] = self::get_shipment_data( $order_shipment, $shipment );
			} else {
				$shipments[] = self::get_shipment_data( $order_shipment, $shipment );
			}
		}

		$items      = self::get_items_data( $order_shipment );
		$items_left = array_values(
			array_filter(
				$items,
				function ( $item ) {
					return $item['left'] > 0;
				}
			)
		);

		$returnable = array();

		if ( $order_shipment->needs_return() ) {
			foreach ( $order_shipment->get_selectable_items_for_return() as $order_item_id => $item_data ) {
				$returnable[] = array(
					'id'       => (string) $order_item_id,
					'name'     => self::to_text( $item_data['name'] ),
					'max'      => (int) $item_data['max_quantity'],
					'quantity' => (string) $item_data['max_quantity'],
				);
			}
		}

		$inbound_items = array();
		$needs_inbound = $order_shipment->needs_inbound();

		if ( $needs_inbound ) {
			foreach ( $order_shipment->get_available_items_for_inbound() as $order_item_id => $item_data ) {
				$inbound_items[] = array(
					'id'       => (string) $order_item_id,
					'name'     => self::to_text( $item_data['name'] ),
					'max'      => (int) $item_data['max_quantity'],
					'quantity' => (string) $item_data['max_quantity'],
				);
			}
		}

		$has_inbound_items = $order_shipment->has_inbound_items();
		$items_awaiting    = array();

		$can_ship_now = false;

		foreach ( $items as $item ) {
			if ( $item['awaiting'] > 0 ) {
				$items_awaiting[] = $item;
				$can_ship_now     = $can_ship_now || $item['isHeldOther'];
			}
		}
		$inbound_status = $order_shipment->get_current_inbound_status();

		return array(
			'version'          => Editor::get_version( $order_shipment ),
			// Items the customer sends in (e.g. for repair, buy-back), see InboundShipment.
			'hasInboundItems'  => $has_inbound_items,
			'needsInbound'     => $needs_inbound,
			'inboundItems'     => $inbound_items,
			'isAddingInbound'  => false,
			'inboundReceived'  => false,
			'inbound'          => $inbound,
			'hasInbound'       => ! empty( $inbound ),
			// Items shipped once the items the customer sends in were received (e.g. the repaired device).
			'itemsAwaiting'    => $items_awaiting,
			'hasItemsAwaiting' => ! empty( $items_awaiting ),
			'canShipNow'       => $can_ship_now,
			'awaitingTitle'    => self::get_awaiting_title( $order_shipment ),
			'inboundStatus'    => array(
				'status' => $inbound_status,
				'title'  => wc_stc_get_shipment_order_inbound_status_name( $inbound_status ),
			),
			'isBusy'           => false,
			'isDirty'          => false,
			'notices'          => array(),
			'needsShipping'    => $order_shipment->needs_shipping(),
			'needsReturn'      => $order_shipment->needs_return(),
			'returnableItems'  => $returnable,
			'isAddingReturn'   => false,
			'orderId'          => $order_shipment->get_id(),
			'shippingStatus'   => array(
				'status' => $order_shipment->get_shipping_status(),
				'title'  => wc_stc_get_shipment_order_shipping_status_name( $order_shipment->get_shipping_status() ),
			),
			'items'            => $items,
			'itemsLeft'        => $items_left,
			'progress'         => self::get_progress( $items ),
			'shipments'        => $shipments,
			'returns'          => $returns,
			'hasShipments'     => ! empty( $shipments ),
			'hasReturns'       => ! empty( $returns ),
			'showEmpty'        => empty( $shipments ) && empty( $items_left ),
			'hasItems'         => ! empty( $items ),
			'hasItemsLeft'     => ! empty( $items_left ),
			'slots'            => array(
				'actions' => self::render_hook( 'woocommerce_shiptastic_meta_box_actions', $order_shipment ),
			),
			'order'            => self::get_order_data( $order_shipment ),
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return string Why items are held back: waiting for the items sent in or for the send back status (e.g. repaired).
	 */
	protected static function get_awaiting_title( $order_shipment ) {
		$statuses = \Vendidero\Shiptastic\Inbound::get_send_back_statuses();

		if ( ! $order_shipment->is_send_back_released() && ! empty( $statuses ) && 'received' === $order_shipment->get_current_inbound_status() ) {
			/* translators: %s: order statuses, e.g. Repaired */
			return sprintf( _x( 'Shipped once the order is %s', 'shipments', 'shiptastic-for-woocommerce' ), implode( ', ', array_map( 'wc_get_order_status_name', $statuses ) ) );
		}

		return _x( 'Shipped once the items sent in are received', 'shipments', 'shiptastic-for-woocommerce' );
	}

	/**
	 * @param array $items
	 *
	 * @return array Units shipped (in shipments) of all shippable units.
	 */
	protected static function get_progress( $items ) {
		$total    = 0;
		$assigned = 0;

		foreach ( $items as $item ) {
			$total    += $item['quantity'];
			$assigned += $item['assigned'];
		}

		return array(
			'total'    => $total,
			'assigned' => $assigned,
			'percent'  => $total > 0 ? (int) floor( min( $assigned, $total ) / $total * 100 ) : 0,
			'style'    => 'width: ' . ( $total > 0 ? (int) floor( min( $assigned, $total ) / $total * 100 ) : 0 ) . '%',
			/* translators: 1: units within shipments 2: units to be shipped */
			'text'     => sprintf( _x( '%1$d of %2$d items', 'shipments', 'shiptastic-for-woocommerce' ), $assigned, $total ),
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return array Shippable order items: quantity (to ship), assigned (within shipments), left (not within shipments).
	 */
	protected static function get_items_data( $order_shipment ) {
		$items = array();

		foreach ( $order_shipment->get_shippable_items() as $order_item ) {
			$quantity = $order_shipment->get_shippable_item_quantity( $order_item );
			$left     = $order_shipment->get_item_quantity_left_for_shipping( $order_item );
			$data     = ShipmentLayout::get_item_data( $order_shipment, $order_item );
			// Units held back until the items the customer sends in are received (e.g. repairs) are not assigned.
			$left_all = $order_shipment->get_item_quantity_left_for_shipping( $order_item, array( 'ignore_inbound' => true ) );
			$assigned = max( 0, $quantity - $left_all );

			$items[] = array(
				'id'          => (string) $data['id'],
				'name'        => $data['name'],
				'sku'         => $data['sku'],
				'meta'        => $data['meta'],
				'image'       => (string) $data['image'],
				'quantity'    => (int) $quantity,
				'assigned'    => (int) $assigned,
				'left'        => (int) $left,
				'awaiting'    => (int) max( 0, $left_all - $left ),
				// Held back to be shipped along with the items sent back (may be shipped right away, see ship_now()).
				'isHeldOther' => '' === $order_shipment->get_order_item_inbound_mode( $order_item ) && $left_all > $left,
			);
		}

		return $items;
	}

	/**
	 * @param \Vendidero\Shiptastic\Order    $order_shipment
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array
	 */
	public static function get_shipment_data( $order_shipment, $shipment ) {
		// Make sure we are working based on the current instance.
		$shipment->set_order_shipment( $order_shipment );

		$is_return   = 'return' === $shipment->get_type();
		$is_incoming = $shipment->is_incoming();
		$is_editable = $shipment->is_editable();
		$label       = $shipment->get_label();
		$warehouse   = $shipment->get_location() ? wc_stc_get_warehouse( $shipment->get_location() ) : null;
		$weight      = $shipment->get_total_weight();
		$providers   = self::get_provider_options( $shipment );
		$packaging   = self::get_packaging_options( $shipment );
		$is_manual   = true;

		foreach ( $providers as $provider ) {
			if ( $provider['selected'] ) {
				$is_manual = $provider['isManual'];
			}
		}

		$statuses = array();

		foreach ( wc_stc_get_shipment_selectable_statuses( $shipment ) as $status => $title ) {
			$statuses[] = array(
				'value'    => (string) $status,
				'title'    => self::to_text( $title ),
				'selected' => $shipment->has_status( $status ),
			);
		}

		$methods = array();

		if ( count( $shipment->get_available_shipping_methods() ) > 1 ) {
			foreach ( $shipment->get_available_shipping_methods() as $method => $title ) {
				$methods[] = array(
					'value'    => (string) $method,
					'title'    => self::to_text( $title ),
					'selected' => (string) $method === (string) $shipment->get_shipping_method(),
				);
			}
		}

		$items = array();

		foreach ( $shipment->get_items() as $item ) {
			$items[] = self::get_item_data( $order_shipment, $shipment, $item );
		}

		$is_locked = ! $is_editable;

		$slots     = self::get_shipment_slots( $shipment );
		$documents = self::get_documents_data( $shipment, $label );

		// Documents of extensions (e.g. legacy document boxes) are shown within the documents section too.
		if ( '' !== $slots['beforeLabel'] || '' !== $slots['afterRightColumn'] ) {
			$documents['hasDocuments'] = true;
		}

		return array(
			'id'                   => $shipment->get_id(),
			'key'                  => 'shipment-' . $shipment->get_id(),
			'type'                 => $shipment->get_type(),
			'isReturn'             => $is_return,
			/* translators: 1: shipment type title (e.g. Shipment) 2: shipment number */
			'title'                => sprintf( _x( '%1$s #%2$s', 'shipment admin title', 'shiptastic-for-woocommerce' ), wc_stc_get_shipment_label_title( $shipment->get_type() ), $shipment->get_shipment_number() ),
			'status'               => $shipment->get_status(),
			'statusTitle'          => wc_stc_get_shipment_status_name( $shipment->get_status(), $shipment->get_type() ),
			'isInbound'            => 'inbound' === $shipment->get_type(),
			// Inbound shipments: return label or regular label (customer as sender), in case the provider supports both.
			'inboundLabelType'     => 'inbound' === $shipment->get_type() ? $shipment->get_inbound_label_type() : '',
			'inboundLabelTypes'    => self::get_inbound_label_type_options( $shipment ),
			'hasInboundLabelTypes' => count( self::get_inbound_label_type_options( $shipment ) ) > 1 && ! $label,
			'isSelfArranged'       => $is_incoming && $shipment->is_self_arranged(),
			'isEditable'           => $is_editable,
			// Fields of shipments not being editable may only be changed by choosing an editable status.
			'isLocked'             => $is_locked,
			'isExpanded'           => false,
			'isAdding'             => false,
			'isConfirmingDelete'   => false,
			'canDelete'            => $is_editable,
			// Drop target (drag & drop) for items: editable shipments (no returns).
			'dropKey'              => ! $is_incoming && $is_editable ? (string) $shipment->get_id() : false,
			'statuses'             => $statuses,
			'shippingMethod'       => (string) $shipment->get_shipping_method(),
			'shippingMethods'      => $methods,
			'hasShippingMethods'   => ! empty( $methods ),
			'provider'             => $shipment->get_shipping_provider(),
			'providerTitle'        => $shipment->get_shipping_provider() ? self::to_text( $shipment->get_shipping_provider_title() ) : '',
			'providers'            => $providers,
			'trackingId'           => (string) $shipment->get_tracking_id(),
			'trackingUrl'          => (string) $shipment->get_tracking_url(),
			// Tracking numbers of labels are managed by the label (except for manual integrations).
			'showTracking'         => ! $label || $is_manual,
			'packagingId'          => $shipment->get_packaging_id() ? (string) $shipment->get_packaging_id() : '',
			'packagingOptions'     => $packaging,
			'packaging'            => $shipment->get_packaging_id() ? self::to_text( $shipment->get_packaging_title() ) : '',
			'weightUnit'           => $shipment->get_weight_unit(),
			'dimensionUnit'        => $shipment->get_dimension_unit(),
			'weightLabel'          => sprintf( _x( 'Content (%s)', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_weight_unit() ),
			'dimensionsLabel'      => sprintf( _x( 'Dimensions (%s)', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_dimension_unit() ),
			'weightValue'          => self::format_decimal( $shipment->get_weight( 'edit' ) ),
			'lengthValue'          => self::format_decimal( $shipment->get_length( 'edit' ) ),
			'widthValue'           => self::format_decimal( $shipment->get_width( 'edit' ) ),
			'heightValue'          => self::format_decimal( $shipment->get_height( 'edit' ) ),
			'contentWeight'        => self::format_decimal( $shipment->get_content_weight() ),
			'contentLength'        => self::format_decimal( $shipment->get_content_length() ),
			'contentWidth'         => self::format_decimal( $shipment->get_content_width() ),
			'contentHeight'        => self::format_decimal( $shipment->get_content_height() ),
			'dimensionsLocked'     => $is_locked || $shipment->has_packaging(),
			'weight'               => $weight > 0 ? self::to_text( wc_stc_format_shipment_weight( $weight, $shipment->get_weight_unit() ) ) : '',
			// Total weight calculated within the app while changing the weight or packaging (see App::totalWeight()).
			'totalWeight'          => array(
				'content'     => (float) $shipment->get_content_weight(),
				'packaging'   => (float) $shipment->get_packaging_weight(),
				'packagingId' => $shipment->get_packaging_id() ? (string) $shipment->get_packaging_id() : '',
			),
			'dimensions'           => $shipment->has_dimensions() ? self::to_text( $shipment->get_formatted_dimensions() ) : '',
			'warehouse'            => $warehouse && ! $warehouse->is_default() ? $warehouse->get_title() : '',
			'itemCount'            => (int) $shipment->get_item_count(),
			/* translators: %d: number of items */
			'itemCountText'        => sprintf( _nx( '%d item', '%d items', $shipment->get_item_count(), 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_item_count() ),
			'items'                => $items,
			'addableItems'         => $is_editable ? self::get_addable_items( $order_shipment, $shipment ) : array(),
			'addItemId'            => '',
			'addItemQuantity'      => '1',
			'hasLabel'             => (bool) $label,
			'labelUrl'             => $label ? $label->get_download_url() : '',
			'editUrl'              => $shipment->get_edit_shipment_url(),
			'slots'                => $slots,
			'receiving'            => self::get_receiving_data( $shipment ),
		) + $documents;
	}

	/**
	 * Check results of incoming shipments (units per item, note, reason for putting it on hold) and the decision form
	 * of shipments on hold (units rejected, still expected or not returned per item, the rest is accepted).
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array
	 */
	/**
	 * @param array $check Check data (Receiving::get_check_data()).
	 *
	 * @return string State of the automatic refund (in progress, failed).
	 */
	protected static function get_receiving_refund_text( $check ) {
		if ( $check['auto_refund'] ) {
			return _x( 'The refund is processed automatically in the background.', 'shipments', 'shiptastic-for-woocommerce' );
		} elseif ( $check['refund_error'] ) {
			/* translators: %s error message */
			return sprintf( _x( 'The automatic refund failed: %s', 'shipments', 'shiptastic-for-woocommerce' ), $check['refund_error'] );
		}

		return '';
	}

	/**
	 * Issues of a check (damaged/missing units, unexpected items) with their details and the decision per issue.
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param array                         $check
	 *
	 * @return array
	 */
	protected static function with_field_labels( $issue, $name ) {
		/* translators: %s unit, e.g. Unit 1 of Running Shoe */
		$issue['ariaDecision'] = sprintf( _x( 'Decision for %s', 'shipments-receiving', 'shiptastic-for-woocommerce' ), $name );
		/* translators: %s unit, e.g. Unit 1 of Running Shoe */
		$issue['ariaDeduction'] = sprintf( _x( 'Deduction for %s', 'shipments-receiving', 'shiptastic-for-woocommerce' ), $name );

		return $issue;
	}

	protected static function get_receiving_issues( $shipment, $check ) {
		$issues = array();

		foreach ( $check['issues'] as $issue ) {
			$decision = $issue['decision'];

			// Missing units stay expected by default, damaged units and unexpected items need an explicit decision.
			if ( '' === $decision && 'missing' === $issue['type'] ) {
				$decision = \Vendidero\Shiptastic\Receiving::get_default_decision( $issue['type'] );
			}

			$choices = array();

			foreach ( $issue['options'] as $value => $title ) {
				$choices[] = array(
					'value' => $value,
					'title' => self::to_text( $title ),
				);
			}

			$titles = array(
				'damaged'    => _x( 'Damaged', 'shipments-receiving-issue', 'shiptastic-for-woocommerce' ),
				'missing'    => _x( 'Missing', 'shipments-receiving-issue', 'shiptastic-for-woocommerce' ),
				'unexpected' => _x( 'Unexpected', 'shipments-receiving-issue', 'shiptastic-for-woocommerce' ),
			);

			$other_order = ! empty( $issue['other_order'] ) ? wc_get_order( $issue['other_order'] ) : false;

			$issues[] = array(
				'label'          => '',
				// Labels of the fields naming the unit (screen readers), e.g. "Decision for Unit 1 of Running Shoe".
				'ariaDecision'   => '',
				'ariaDeduction'  => '',
				'isIncomplete'   => false,
				'unitTotal'      => isset( $issue['unit_total_formatted'] ) ? $issue['unit_total_formatted'] : '',
				'unitTotalValue' => isset( $issue['unit_total'] ) ? (float) $issue['unit_total'] : 0,
				'key'            => $issue['key'],
				'type'           => $issue['type'],
				'typeTitle'      => isset( $titles[ $issue['type'] ] ) ? $titles[ $issue['type'] ] : $issue['type'],
				'name'           => $issue['quantity'] > 1 ? sprintf( '%1$d × %2$s', $issue['quantity'], self::to_text( $issue['name'] ) ) : self::to_text( $issue['name'] ),
				'note'           => self::to_text( $issue['note'] ),
				'photos'         => $issue['photos'],
				'hasPhotos'      => ! empty( $issue['photos'] ),
				'choices'        => $choices,
				'decision'       => $decision,
				'decisionText'   => isset( $issue['options'][ $issue['decision'] ] ) ? self::to_text( $issue['options'][ $issue['decision'] ] ) : '',
				'deduction'      => ! empty( $issue['deduction'] ) ? wc_format_localized_price( $issue['deduction'] ) : '',
				'hasDeduction'   => 'return' === $shipment->get_type() && in_array( $decision, array( 'accept', 'accept_restock' ), true ),
				'itemId'         => absint( $issue['item_id'] ),
				// Unexpected items belonging to another order: its number.
				'otherOrder'     => $other_order ? $other_order->get_order_number() : '',
				'hasOtherOrder'  => 'other_order' === $decision,
			);
		}

		return $issues;
	}

	protected static function get_receiving_data( $shipment ) {
		$empty = array(
			'hasCheck'            => false,
			'canMarkNotReturned'  => false,
			'unexpectedIssues'    => array(),
			'hasUnexpectedIssues' => false,
			'canDecide'           => false,
			'isInbound'           => false,
			'photos'              => array(),
			'hasPhotos'           => false,
			'refundText'          => '',
			'isOnHold'            => false,
			'isDeciding'          => false,
			// Shown after saving an incomplete decision (validation on submit).
			'showDecisionError'   => false,
			'items'               => array(),
			'note'                => '',
			'summary'             => '',
			'holdTitle'           => '',
			'resolveNote'         => '',
		);

		if ( ! $shipment->is_incoming() ) {
			return $empty;
		}

		// Still expected (e.g. missing units of a checked return): may be marked as not returned.
		$empty['canMarkNotReturned'] = \Vendidero\Shiptastic\Receiving::current_user_can_decide() && in_array( $shipment->get_status(), \Vendidero\Shiptastic\Receiving::get_expected_statuses(), true );

		$check         = \Vendidero\Shiptastic\Receiving::get_check_data( $shipment );
		$parcel_photos = array_values(
			array_filter(
				$check['photos'],
				function ( $photo ) {
					return empty( $photo['issue'] );
				}
			)
		);

		if ( empty( $check['items'] ) ) {
			return $empty;
		}

		$items = array();

		foreach ( $shipment->get_items() as $item ) {
			$result = isset( $check['items'][ $item->get_id() ] ) ? $check['items'][ $item->get_id() ] : array(
				'ok'        => 0,
				'damaged'   => 0,
				'missing'   => 0,
				'restocked' => 0,
			);
			$parts  = array(
				/* translators: %d number of units */
				sprintf( _nx( '%d OK', '%d OK', $result['ok'], 'shipments-receiving', 'shiptastic-for-woocommerce' ), $result['ok'] ),
			);

			if ( $result['damaged'] > 0 ) {
				/* translators: %d number of units */
				$parts[] = sprintf( _nx( '%d damaged', '%d damaged', $result['damaged'], 'shipments-receiving', 'shiptastic-for-woocommerce' ), $result['damaged'] );
			}

			if ( $result['missing'] > 0 ) {
				/* translators: %d number of units */
				$parts[] = sprintf( _nx( '%d missing', '%d missing', $result['missing'], 'shipments-receiving', 'shiptastic-for-woocommerce' ), $result['missing'] );
			}

			if ( $result['restocked'] > 0 ) {
				/* translators: %d number of units */
				$parts[] = sprintf( _nx( '%d restocked', '%d restocked', $result['restocked'], 'shipments-receiving', 'shiptastic-for-woocommerce' ), $result['restocked'] );
			}

			$items[] = array(
				'id'          => $item->get_id(),
				'name'        => self::to_text( $item->get_name() ),
				'quantity'    => $item->get_quantity(),
				'resultText'  => implode( ' · ', $parts ),
				'hasIssue'    => $result['damaged'] > 0 || $result['missing'] > 0,
				// Decision (on hold): units rejected, still expected or not returned, the rest is accepted. Missing units stay expected by default, nothing is rejected without choosing it.
				'reject'      => '0',
				'expected'    => (string) min( $result['missing'], $item->get_quantity() ),
				'notReturned' => '0',
				'damaged'     => (int) $result['damaged'],
				// Issues (units) of this item, decided on beneath it.
				'issues'      => array(),
			);
		}

		$issues            = self::get_receiving_issues( $shipment, $check );
		$unexpected_issues = array();

		foreach ( $issues as $issue ) {
			$found = false;

			foreach ( $items as $index => $item ) {
				if ( $issue['itemId'] === $item['id'] ) {
					/* translators: %d number of the unit */
					$issue['label'] = sprintf( _x( 'Unit %d', 'shipments-receiving', 'shiptastic-for-woocommerce' ), count( $items[ $index ]['issues'] ) + 1 );
					/* translators: 1: unit, e.g. Unit 1 2: item name */
					$issue                       = self::with_field_labels( $issue, sprintf( _x( '%1$s of %2$s', 'shipments-receiving', 'shiptastic-for-woocommerce' ), $issue['label'], $item['name'] ) );
					$items[ $index ]['issues'][] = $issue;
					$found                       = true;
				}
			}

			// Issues of items moved to another part (e.g. rejected units) belong to that part, not to the unexpected items.
			if ( ! $found && ! $issue['itemId'] ) {
				$unexpected_issues[] = self::with_field_labels( $issue, $issue['name'] );
			}
		}

		$summary = array();

		if ( $check['date_checked'] ) {
			/* translators: 1: date 2: user name */
			$summary[] = $check['checked_by'] ? sprintf( _x( 'Checked on %1$s by %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $check['date_checked'], $check['checked_by'] ) : $check['date_checked'];
		}

		$resolution = (string) $shipment->get_meta( '_resolution', true );

		if ( 'rejected' === $resolution ) {
			$summary[] = _x( 'Decision: items rejected', 'shipments', 'shiptastic-for-woocommerce' );
		} elseif ( 'not_returned' === $resolution ) {
			$summary[] = _x( 'Decision: items not returned', 'shipments', 'shiptastic-for-woocommerce' );
		} elseif ( $shipment->get_meta( '_resolved_by', true ) ) {
			$summary[] = _x( 'Decision: accepted', 'shipments', 'shiptastic-for-woocommerce' );
		}

		if ( $resolve_note = (string) $shipment->get_meta( '_resolve_note', true ) ) {
			/* translators: %s internal note */
			$summary[] = sprintf( _x( 'Decision note: %s', 'shipments', 'shiptastic-for-woocommerce' ), $resolve_note );
		}

		if ( $check['received_with'] ) {
			/* translators: %s accessories, e.g. charger */
			$summary[] = sprintf( _x( 'Received with: %s', 'shipments', 'shiptastic-for-woocommerce' ), $check['received_with'] );
		}

		return array(
			'hasCheck'            => true,
			'canMarkNotReturned'  => $empty['canMarkNotReturned'],
			'unexpectedIssues'    => $unexpected_issues,
			'currencySymbol'      => \Vendidero\Shiptastic\Receiving::get_currency_symbol( $shipment ),
			'priceFormat'         => \Vendidero\Shiptastic\Receiving::get_price_format( $shipment ),
			'hasUnexpectedIssues' => ! empty( $unexpected_issues ),
			'canDecide'           => \Vendidero\Shiptastic\Receiving::current_user_can_decide(),
			'isInbound'           => 'inbound' === $shipment->get_type(),
			// Photos of the whole parcel (photos of issues are shown with the issue).
			'photos'              => $parcel_photos,
			'hasPhotos'           => ! empty( $parcel_photos ),
			'refundText'          => self::get_receiving_refund_text( $check ),
			'isOnHold'            => $shipment->is_on_hold(),
			'isDeciding'          => false,
			// Shown after saving an incomplete decision (validation on submit).
			'showDecisionError'   => false,
			'items'               => $items,
			'note'                => $check['note'],
			'summary'             => implode( ' · ', $summary ),
			/* translators: %s reason, e.g. Damaged items */
			'holdTitle'           => $check['hold_title'] ? sprintf( _x( 'On hold: %s', 'shipments', 'shiptastic-for-woocommerce' ), $check['hold_title'] ) : '',
			'resolveNote'         => '',
		);
	}

	/**
	 * The order screen outside the app reflects changes of the order made while changing shipments (e.g. the order is
	 * completed once shipped): the order status (select of the order data meta box, saved with the order) and the
	 * badges of the order header (order and shipping status, rendered by WooCommerce).
	 *
	 * @param \Vendidero\Shiptastic\Order $order_shipment
	 *
	 * @return array
	 */
	protected static function get_order_data( $order_shipment ) {
		// A fresh instance: status changes of the current request.
		$order = wc_get_order( $order_shipment->get_id() );

		if ( ! $order ) {
			return array(
				'status'     => '',
				'headerHtml' => '',
			);
		}

		return array(
			'status'     => 'wc-' . $order->get_status(),
			'headerHtml' => self::render_hook( 'woocommerce_admin_order_data_header_right', $order ),
		);
	}

	/**
	 * Fires a (template) action of the former meta box and returns its output. The output is rendered into a slot
	 * of the app (see callbacks.renderSlot), e.g. actions of extensions like cloud printing.
	 *
	 * @param string $hook
	 * @param mixed  ...$args
	 *
	 * @return string
	 */
	protected static function render_hook( $hook, ...$args ) {
		ob_start();
		do_action( $hook, ...$args );

		return trim( (string) ob_get_clean() );
	}

	/**
	 * The template actions of a shipment within the former meta box (same arguments).
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array Slot => HTML
	 */
	protected static function get_shipment_slots( $shipment ) {
		return array(
			'beforeColumns'    => self::render_hook( 'woocommerce_shiptastic_shipment_admin_before_columns', $shipment ),
			'afterLeftColumn'  => self::render_hook( 'woocommerce_shiptastic_meta_box_shipment_after_left_column', $shipment ),
			'beforeLabel'      => self::render_hook( 'woocommerce_shiptastic_meta_box_shipment_before_label', $shipment ),
			'afterRightColumn' => self::render_hook( 'woocommerce_shiptastic_meta_box_shipment_after_right_column', $shipment ),
			'itemActions'      => self::render_hook( 'woocommerce_shiptastic_meta_box_shipment_item_actions', $shipment ),
			'afterFields'      => self::render_hook( 'woocommerce_shiptastic_meta_box_shipment_after_fields', $shipment ),
			'actions'          => self::render_hook( 'woocommerce_shiptastic_meta_box_shipment_actions', $shipment ),
		);
	}

	/**
	 * Label and attachments (e.g. packing slips) of a shipment.
	 *
	 * Labels are created within the label modal of the provider (admin-shipment-modal.js, the form fields and
	 * scripts of providers depend on it), as are attachments supporting create_modal. The modal templates
	 * (rendered by extensions too, see woocommerce_shiptastic_shipment_after_attachment_actions) are part of the
	 * state and added to the page when opening a modal.
	 *
	 * @param \Vendidero\Shiptastic\Shipment                $shipment
	 * @param \Vendidero\Shiptastic\Interfaces\ShipmentLabel|false $label
	 *
	 * @return array
	 */
	protected static function get_documents_data( $shipment, $label ) {
		$templates  = '';
		$label_data = array(
			'isSupported'        => false,
			'title'              => '',
			'exists'             => (bool) $label,
			// No URL (false): the title is no link.
			'downloadUrl'        => false,
			'canCreate'          => false,
			'modal'              => array(),
			'isConfirmingDelete' => false,
			'slots'              => array( 'actions' => '' ),
			// The provider saved: changing it within the app shows the label of the provider chosen (unsaved).
			'provider'           => (string) $shipment->get_shipping_provider(),
			'isPending'          => false,
		);
		$supports_label = $shipment->supports_label() && ( $label || $shipment->needs_label() );

		if ( $supports_label ) {
			/* translators: %s: shipping provider title */
			$label_data['title']       = sprintf( _x( '%s Label', 'shipments', 'shiptastic-for-woocommerce' ), self::to_text( wc_stc_get_shipping_provider_title( $shipment->get_shipping_provider() ) ) );
			$label_data['isSupported'] = true;

			if ( $label ) {
				$label_data['downloadUrl']      = $label->get_file() ? $label->get_download_url() : false;
				$label_data['slots']['actions'] = self::render_hook( 'woocommerce_shiptastic_shipment_label_admin_after_download', $label, $shipment );
			} else {
				$label_data['canCreate'] = true;
				$label_data['modal']     = array(
					'data-id'           => 'wc-stc-modal-create-shipment-label',
					'data-reference'    => $shipment->get_id(),
					'data-load-async'   => '1',
					'data-nonce-params' => 'wc_shiptastic_admin_order_shipments_params',
				);

				ob_start();
				include Package::get_path() . '/includes/admin/views/label/html-shipment-label-backbone.php';
				$templates .= ob_get_clean();
			}
		}

		$attachments = array();

		foreach ( $shipment->get_supported_attachment_types() as $attachment_type => $type_data ) {
			$type_data  = wc_stc_get_shipment_attachment_type_data( $attachment_type, $shipment->get_type() );
			$attachment = $shipment->get_attachment( $attachment_type );
			$actions    = wc_stc_get_shipment_attachment_actions( $shipment, $attachment_type );
			$create_key = array_key_exists( 'refresh', $actions ) ? 'refresh' : ( array_key_exists( 'create', $actions ) ? 'create' : '' );
			$create     = $create_key ? $actions[ $create_key ] : array();
			$has_modal  = $create && ( ! empty( $create['has_modal'] ) || ( isset( $create['classes'] ) && false !== strpos( $create['classes'], 'has-shipment-modal' ) ) );
			$extra      = array();

			// Actions of extensions (e.g. print), rendered like within the former meta box.
			foreach ( $actions as $key => $action ) {
				if ( ! in_array( $key, array( 'download', 'refresh', 'create', 'upload', 'delete' ), true ) ) {
					$extra[ $key ] = $action;
				}
			}

			/*
			 * Fired for each attachment type like within the former meta box. Modal templates (e.g. of extensions
			 * creating attachments within a modal) are added to the page, other output is shown along with the actions.
			 */
			ob_start();
			do_action( 'woocommerce_shiptastic_shipment_after_attachment_actions', $actions, $attachment_type, $shipment, $attachment );
			$after_actions = (string) ob_get_clean();

			if ( preg_match_all( '#<script type="text/template".*?</script>#s', $after_actions, $matches ) ) {
				$templates    .= implode( '', $matches[0] );
				$after_actions = str_replace( $matches[0], '', $after_actions );
			}

			// The file input of core (former meta box): the app uploads files itself.
			$after_actions = preg_replace( '#<input[^>]*wc-stc-shipment-upload-attachment[^>]*>#', '', $after_actions );

			$attachments[] = array(
				'type'               => $attachment_type,
				'title'              => self::to_text( $attachment ? $attachment->get_title() : wc_stc_get_shipment_attachment_type_name( $type_data ) ),
				'exists'             => (bool) $attachment,
				'downloadUrl'        => isset( $actions['download'] ) ? $actions['download']['url'] : false,
				'canUpload'          => isset( $actions['upload'] ),
				'accept'             => implode( ',', (array) $type_data['mime_types'] ),
				'canCreate'          => ! empty( $create ),
				'createName'         => $create ? self::to_text( $create['name'] ) : '',
				'createModal'        => $has_modal && ! empty( $create['custom_attributes'] ) ? array_map( 'strval', $create['custom_attributes'] ) : array(),
				'canDelete'          => isset( $actions['delete'] ),
				'slots'              => array(
					'actions' => trim( wc_stc_render_shipment_action_buttons( $extra ) . $after_actions ),
				),
				'hint'               => isset( $actions['upload'] ) ? _x( 'Not available yet, drop a file here to upload it', 'shipments', 'shiptastic-for-woocommerce' ) : _x( 'Not available yet', 'shipments', 'shiptastic-for-woocommerce' ),
				'isConfirmingDelete' => false,
				'isDragging'         => false,
			);
		}

		return array(
			// The tracking link is shown along with the label (if supported).
			'showTrackingDetail' => $shipment->get_tracking_url() && ! $label_data['isSupported'],
			'label'              => $label_data,
			'attachments'        => $attachments,
			'hasDocuments'       => $label_data['isSupported'] || ! empty( $attachments ),
			'modalTemplates'     => $templates,
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Order        $order_shipment
	 * @param \Vendidero\Shiptastic\Shipment     $shipment
	 * @param \Vendidero\Shiptastic\ShipmentItem $item
	 *
	 * @return array
	 */
	protected static function get_item_data( $order_shipment, $shipment, $item ) {
		$is_return = 'return' === $shipment->get_type();
		$product   = $item->get_product();
		$max       = $item->get_quantity();
		$reasons   = array();

		if ( $shipment->is_editable() && ! $item->is_readonly() ) {
			if ( 'inbound' === $shipment->get_type() ) {
				$max = $order_shipment->get_item_quantity_left_for_inbound(
					$item->get_order_item_id(),
					array(
						'exclude_current_shipment' => true,
						'shipment_id'              => $shipment->get_id(),
					)
				);
			} elseif ( $is_return ) {
				$max = $order_shipment->get_item_quantity_left_for_returning(
					$item->get_order_item_id(),
					array(
						'exclude_current_shipment' => true,
						'shipment_id'              => $shipment->get_id(),
					)
				);
			} elseif ( $order_item = $order_shipment->get_order()->get_item( $item->get_order_item_id() ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				$max = $order_shipment->get_item_quantity_left_for_shipping(
					$order_item,
					array(
						'exclude_current_shipment' => true,
						'shipment_id'              => $shipment->get_id(),
						'inner_box'                => $item->get_inner_box(),
					)
				);
			}
		}

		if ( $is_return ) {
			$reasons[] = array(
				'value'    => '',
				'title'    => _x( 'None', 'shipments return reason', 'shiptastic-for-woocommerce' ),
				'selected' => '' === $item->get_return_reason_code(),
			);

			foreach ( wc_stc_get_return_shipment_reasons( $item->get_order_item() ) as $reason ) {
				$reasons[] = array(
					'value'    => (string) $reason->get_code(),
					'title'    => self::to_text( $reason->get_reason() ),
					'selected' => (string) $reason->get_code() === (string) $item->get_return_reason_code(),
				);
			}
		}

		// Template actions per item column of the former meta box, custom columns are shown along with the actions.
		$slots = array(
			'name'          => '',
			'return_reason' => '',
			'quantity'      => '',
			'action'        => '',
		);

		foreach ( array_keys( Admin::get_admin_shipment_item_columns( $shipment ) ) as $column_name ) {
			$slot           = array_key_exists( $column_name, $slots ) ? $column_name : 'action';
			$slots[ $slot ] = trim( $slots[ $slot ] . self::render_hook( "woocommerce_shiptastic_meta_box_shipment_item_after_{$column_name}", $item->get_id(), $item, $shipment, $column_name ) );
		}

		return array(
			'id'               => (string) $item->get_id(),
			'name'             => self::to_text( $item->get_name() ),
			'sku'              => (string) $item->get_sku(),
			'image'            => $product ? (string) wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) : '',
			'quantity'         => (string) $item->get_quantity(),
			'max'              => (int) max( $max, $item->get_quantity() ),
			'isChild'          => $item->get_item_parent_id() > 0,
			'isReadonly'       => ! $shipment->is_editable() || $item->is_readonly() || $item->get_item_parent_id() > 0,
			// Units may be moved to the pool or another shipment (drag & drop, swipe).
			'isMovable'        => ! $shipment->is_incoming() && $shipment->is_editable() && ! $item->is_readonly() && $item->get_item_parent_id() <= 0,
			'orderItemId'      => (int) $item->get_order_item_id(),
			'innerBox'         => (string) $item->get_inner_box(),
			'canIncrement'     => $max > $item->get_quantity(),
			'returnReasonCode' => $is_return ? (string) $item->get_return_reason_code() : '',
			'returnReasons'    => $reasons,
			'slots'            => $slots,
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Order    $order_shipment
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array Items which may be added to the shipment: id (order item id), name, max.
	 */
	protected static function get_addable_items( $order_shipment, $shipment ) {
		$args = array(
			'shipment_id'        => $shipment->get_id(),
			'disable_duplicates' => true,
		);

		$is_return = $shipment->is_incoming();

		if ( 'inbound' === $shipment->get_type() ) {
			$selectable = $order_shipment->get_available_items_for_inbound( $args );
		} elseif ( $is_return ) {
			$selectable = $order_shipment->get_selectable_items_for_return( $args );
		} else {
			$selectable = $order_shipment->get_selectable_items_for_shipment( $args );
		}

		$items = array();

		foreach ( $selectable as $order_item_id => $item_data ) {
			$name        = self::to_text( $item_data['name'] );
			$backordered = $is_return ? 0 : min( $order_shipment->get_item_backordered_quantity( $order_item_id ), $item_data['max_quantity'] );

			if ( $backordered > 0 ) {
				/* translators: 1: item name 2: backordered quantity */
				$name = sprintf( _x( '%1$s (%2$d on backorder)', 'shipments', 'shiptastic-for-woocommerce' ), $name, $backordered );
			}

			$items[] = array(
				'id'       => (string) $order_item_id,
				'name'     => $name,
				'max'      => (int) $item_data['max_quantity'],
				'selected' => false,
			);
		}

		return $items;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array Label types of inbound shipments supported by the provider: value, title, selected.
	 */
	protected static function get_inbound_label_type_options( $shipment ) {
		$options = array();

		if ( 'inbound' !== $shipment->get_type() ) {
			return $options;
		}

		$types = wc_stc_get_inbound_label_types();

		foreach ( $shipment->get_supported_inbound_label_types() as $type ) {
			$options[] = array(
				'value'    => $type,
				'title'    => self::to_text( $types[ $type ] ),
				'selected' => $type === $shipment->get_inbound_label_type(),
			);
		}

		return $options;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array Shipping providers (incl. none): value, title, isManual, selected.
	 */
	protected static function get_provider_options( $shipment ) {
		$options = array();
		$select  = wc_stc_get_shipping_provider_select();
		$current = $shipment->get_shipping_provider();

		foreach ( $select as $name => $title ) {
			$instance = wc_stc_get_shipping_provider( $name );

			/**
			 * Providers not available for selection (e.g. a carrier of an imported tracking number): shown as
			 * the title of the empty option.
			 */
			if ( '' === $name && ( '' === $current || ! array_key_exists( $current, $select ) ) && $shipment->get_shipping_provider_title() ) {
				$title = $shipment->get_shipping_provider_title();
			}

			$options[] = array(
				'value'    => (string) $name,
				'title'    => self::to_text( $title ),
				'isManual' => ! $instance || $instance->is_manual_integration(),
				// The label shown (not saved yet) while changing the provider within the app.
				// Inbound shipments: providers supporting labels for inbound shipments (opt-in, see Auto::supports_inbound_return_labels()).
				'labels'   => $instance && ( 'inbound' === $shipment->get_type() ? is_callable( array( $instance, 'supports_inbound_labels' ) ) && $instance->supports_inbound_labels() : $instance->supports_labels( wc_stc_get_label_type_by_shipment( $shipment ), $shipment ) ),
				'selected' => (string) $name === (string) $current || ( '' === $name && ! array_key_exists( $current, $select ) ),
			);
		}

		return $options;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array Packaging (incl. none): value, title (marked in case it does not fit), dimensions in the shipment's unit, selected.
	 */
	protected static function get_packaging_options( $shipment ) {
		$available = array_map(
			function ( $packaging ) {
				return (int) $packaging->get_id();
			},
			$shipment->get_available_packaging()
		);

		$list       = $shipment->get_selectable_packaging();
		$default_id = (int) \Vendidero\Shiptastic\Package::get_setting( 'default_packaging' );
		$ids        = array_map(
			function ( $packaging ) {
				return (int) $packaging->get_id();
			},
			$list
		);

		if ( $default_id && ! in_array( $default_id, $ids, true ) && ( $default = wc_stc_get_packaging( $default_id ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$list[] = $default;
		}

		$options = array(
			array(
				'value'    => '',
				'title'    => _x( 'None', 'shipments-packaging', 'shiptastic-for-woocommerce' ),
				'length'   => '',
				'width'    => '',
				'height'   => '',
				'weight'   => 0,
				'selected' => ! $shipment->get_packaging_id(),
			),
		);

		foreach ( $list as $packaging ) {
			$title = self::to_text( $packaging->get_title() );

			if ( ! in_array( (int) $packaging->get_id(), $available, true ) ) {
				$title .= ' (' . _x( 'Does not fit', 'shipments', 'shiptastic-for-woocommerce' ) . ')';
			}

			$options[] = array(
				'value'    => (string) $packaging->get_id(),
				'title'    => $title,
				'length'   => self::format_decimal( wc_get_dimension( $packaging->get_length(), $shipment->get_dimension_unit(), wc_stc_get_packaging_dimension_unit() ) ),
				'width'    => self::format_decimal( wc_get_dimension( $packaging->get_width(), $shipment->get_dimension_unit(), wc_stc_get_packaging_dimension_unit() ) ),
				'height'   => self::format_decimal( wc_get_dimension( $packaging->get_height(), $shipment->get_dimension_unit(), wc_stc_get_packaging_dimension_unit() ) ),
				// Total weight (calculated within the app while changing the packaging), unit of the shipment.
				'weight'   => empty( $packaging->get_weight() ) ? 0 : (float) wc_get_weight( $packaging->get_weight(), $shipment->get_weight_unit(), wc_stc_get_packaging_weight_unit() ),
				'selected' => (int) $packaging->get_id() === (int) $shipment->get_packaging_id(),
			);
		}

		return $options;
	}

	/**
	 * @param mixed $value
	 *
	 * @return string Localized decimal ('' for empty values).
	 */
	protected static function format_decimal( $value ) {
		return '' === (string) $value ? '' : (string) wc_format_localized_decimal( wc_format_decimal( $value ) );
	}

	/**
	 * @param string $html Formatted (HTML) string, e.g. dimensions containing &times;.
	 *
	 * @return string Plain text, rendered via data-wp-text (escaped).
	 */
	protected static function to_text( $html ) {
		return html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}
}
