<?php

namespace Vendidero\Shiptastic\Admin;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ReturnShipment;
use WP_List_Table;
use Vendidero\Shiptastic\ShipmentQuery;

defined( 'ABSPATH' ) || exit;

/**
 * Class Table
 * @package Vendidero/Shiptastic\Admin
 */
class ReturnTable extends Table {

	/**
	 * @var array|null code => reason
	 */
	protected $return_reasons = null;

	/**
	 * @return array code => reason of the configured return reasons.
	 */
	protected function get_return_reasons() {
		if ( is_null( $this->return_reasons ) ) {
			$this->return_reasons = array();

			foreach ( wc_stc_get_return_shipment_reasons() as $reason ) {
				$this->return_reasons[ $reason->get_code() ] = $reason->get_reason();
			}
		}

		return $this->return_reasons;
	}

	/**
	 * @return string The return reason (code) to filter by.
	 */
	protected function get_return_reason_filter() {
		return isset( $_GET['return_reason'] ) ? wc_clean( wp_unslash( $_GET['return_reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	protected function custom_filters() {
		$reasons = $this->get_return_reasons();
		$current = $this->get_return_reason_filter();

		if ( empty( $reasons ) ) {
			return;
		}
		?>
		<label for="filter-by-return-reason" class="screen-reader-text"><?php echo esc_html_x( 'Filter by return reason', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
		<select name="return_reason" id="filter-by-return-reason">
			<option value=""><?php echo esc_html_x( 'All return reasons', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
			<?php foreach ( $reasons as $code => $reason ) : ?>
				<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current, (string) $code ); ?>><?php echo esc_html( $reason ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	protected function get_custom_query_args( $args ) {
		$reason = $this->get_return_reason_filter();

		if ( '' !== $reason ) {
			$args['return_reason'] = $reason;
		}

		return $args;
	}

	/**
	 * @param string $code
	 *
	 * @return string The reason, the code in case the reason is no longer configured.
	 */
	protected function get_return_reason_title( $code ) {
		$reasons = $this->get_return_reasons();

		return array_key_exists( $code, $reasons ) ? $reasons[ $code ] : (string) $code;
	}

	/**
	 * The (distinct) return reasons of the returned items.
	 *
	 * @param ReturnShipment $shipment
	 */
	public function column_return_reason( $shipment ) {
		$reasons = array();

		foreach ( $shipment->get_items() as $item ) {
			$code = is_callable( array( $item, 'get_return_reason_code' ) ) ? (string) $item->get_return_reason_code() : '';

			if ( '' !== $code ) {
				$reasons[ $code ] = $this->get_return_reason_title( $code );
			}
		}

		if ( empty( $reasons ) ) {
			echo '<span class="na">&ndash;</span>';
			return;
		}

		echo wp_kses_post( implode( '<br/>', array_map( 'esc_html', $reasons ) ) );
	}

	/**
	 * @param \Vendidero\Shiptastic\ShipmentReturnItem $item
	 * @param ReturnShipment                         $shipment
	 */
	protected function render_item_details( $item, $shipment ) {
		$code = is_callable( array( $item, 'get_return_reason_code' ) ) ? (string) $item->get_return_reason_code() : '';

		if ( '' === $code ) {
			return;
		}

		$reason = $this->get_return_reason_title( $code );

		echo '<br/><small class="wc-stc-shipment-item-return-reason">' . esc_html_x( 'Return reason:', 'shipments', 'shiptastic-for-woocommerce' ) . ' ' . esc_html( $reason ) . '</small>';
	}

	protected function get_custom_columns() {
		$columns = array();

		$columns['cb']            = '<input type="checkbox" />';
		$columns['title']         = _x( 'Title', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['date']          = _x( 'Date', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['status']        = _x( 'Status', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['return_reason'] = _x( 'Return reason', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['items']         = _x( 'Items', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['sender']        = _x( 'Sender', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['weight']        = _x( 'Weight', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['dimensions']    = _x( 'Dimensions', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['order']         = _x( 'Order', 'shipments', 'shiptastic-for-woocommerce' );
		$columns['actions']       = _x( 'Actions', 'shipments', 'shiptastic-for-woocommerce' );

		return $columns;
	}

	public function get_page_option() {
		return 'woocommerce_page_wc_stc_return_shipments_per_page';
	}

	/**
	 * @param ReturnShipment $shipment
	 * @param $actions
	 *
	 * @return mixed
	 */
	protected function get_custom_actions( $shipment, $actions ) {
		if ( isset( $actions['shipped'] ) ) {
			unset( $actions['shipped'] );
		}

		// The shop checked the return (marked delivered before, if not yet delivered).
		if ( ! $shipment->is_checked() && ! $shipment->has_status( array( 'requested', 'rejected' ) ) ) {
			$actions['received'] = array(
				'url'    => wp_nonce_url( admin_url( 'admin-ajax.php?action=woocommerce_stc_update_shipment_status&status=checked&shipment_id=' . $shipment->get_id() ), 'update-shipment-status' ),
				'name'   => _x( 'Checked', 'shipments', 'shiptastic-for-woocommerce' ),
				'action' => 'checked',
			);
		}

		if ( $shipment->has_status( 'processing' ) ) {
			$actions['email_notification'] = array(
				'url'    => wp_nonce_url( admin_url( 'admin-ajax.php?action=woocommerce_stc_send_return_shipment_notification_email&shipment_id=' . $shipment->get_id() ), 'send-return-shipment-notification' ),
				'name'   => _x( 'Send notification to customer', 'shipments', 'shiptastic-for-woocommerce' ),
				'action' => 'send-return-notification email',
			);
		}

		if ( $shipment->is_customer_requested() && $shipment->has_status( 'requested' ) ) {
			$actions['confirm'] = array(
				'url'    => wp_nonce_url( admin_url( 'admin-ajax.php?action=woocommerce_stc_confirm_return_request&shipment_id=' . $shipment->get_id() ), 'confirm-return-request' ),
				'name'   => _x( 'Confirm return request', 'shipments', 'shiptastic-for-woocommerce' ),
				'action' => 'confirm',
			);
		}

		return $actions;
	}

	public function get_main_page() {
		return 'admin.php?page=wc-stc-return-shipments';
	}

	protected function get_custom_bulk_actions( $actions ) {
		$actions['confirm_requests'] = _x( 'Confirm open return requests', 'shipments', 'shiptastic-for-woocommerce' );

		return $actions;
	}

	/**
	 * Handles the post author column output.
	 *
	 *
	 * @param ReturnShipment $shipment The current shipment object.
	 */
	public function column_sender( $shipment ) {
		$address = $shipment->get_formatted_sender_address();

		if ( $address ) {
			echo '<a target="_blank" href="' . esc_url( $shipment->get_address_map_url( $shipment->get_sender_address() ) ) . '">' . esc_html( preg_replace( '#<br\s*/?>#i', ', ', $address ) ) . '</a>';
		} else {
			echo '&ndash;';
		}
	}
}
