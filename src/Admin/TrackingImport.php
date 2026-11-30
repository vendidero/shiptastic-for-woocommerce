<?php

namespace Vendidero\Shiptastic\Admin;

use Vendidero\Shiptastic\Warehouse\Handoff;

defined( 'ABSPATH' ) || exit;

/**
 * Imports tracking numbers from a CSV file (e.g. the shipment report of an external fulfillment partner or dropship
 * supplier): the matching shipments are marked shipped with their tracking number (customers are notified as usual).
 *
 * Columns (header row optional, `,` or `;` separated): shipment (number) or order (number), tracking number,
 * shipping provider (optional, name or title). Without a header row: shipment, tracking number, provider.
 */
class TrackingImport {

	const PAGE = 'shipment-tracking-import';

	const ACTION = 'woocommerce_stc_import_tracking';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 26 );
		add_action( 'admin_head', array( __CLASS__, 'hide_page_from_menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function get_url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	public static function add_page() {
		add_submenu_page( 'woocommerce', _x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ), 'edit_others_shop_orders', self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function hide_page_from_menu() {
		remove_submenu_page( 'woocommerce', self::PAGE );
	}

	protected static function get_result_key() {
		return 'wc_stc_tracking_import_' . get_current_user_id();
	}

	public static function render() {
		$result = get_transient( self::get_result_key() );

		if ( $result ) {
			delete_transient( self::get_result_key() );
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html_x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-stc-shipments' ) ); ?>"><?php echo esc_html_x( 'All shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
			<hr class="wp-header-end" />

			<?php if ( $result ) : ?>
				<?php if ( $result['shipped'] > 0 ) : ?>
					<?php /* translators: %d number of shipments */ ?>
					<div class="notice notice-success inline"><p><?php echo esc_html( sprintf( _nx( '%d shipment marked shipped.', '%d shipments marked shipped.', $result['shipped'], 'shipments', 'shiptastic-for-woocommerce' ), $result['shipped'] ) ); ?></p></div>
				<?php endif; ?>
				<?php if ( ! empty( $result['errors'] ) ) : ?>
					<div class="notice notice-error inline">
						<ul>
							<?php foreach ( $result['errors'] as $error ) : ?>
								<li><?php echo esc_html( $error ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>
				<?php if ( 0 === $result['shipped'] && empty( $result['errors'] ) ) : ?>
					<div class="notice notice-warning inline"><p><?php echo esc_html_x( 'The file contains no shipments.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>

			<p><?php echo esc_html_x( 'Upload a CSV file to mark shipments of your external fulfillment and dropship warehouses shipped with their tracking number, e.g. the shipment report of your fulfillment partner or supplier. Customers are notified as usual.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<p class="description"><?php echo esc_html_x( 'Columns: shipment number (or order number), tracking number, shipping provider (optional). A header row (e.g. "shipment;tracking;provider" or "order;tracking") is optional, columns may be separated by comma or semicolon.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>

			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><input type="file" name="tracking_file" accept=".csv,text/csv,text/plain" required /></p>
				<p class="submit"><button type="submit" class="button button-primary"><?php echo esc_html_x( 'Import', 'shipments', 'shiptastic-for-woocommerce' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public static function handle() {
		if ( ! current_user_can( 'edit_others_shop_orders' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) ) {
			wp_die( '', 403 );
		}

		$file    = isset( $_FILES['tracking_file']['tmp_name'] ) ? wc_clean( wp_unslash( $_FILES['tracking_file']['tmp_name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$content = $file && is_uploaded_file( $file ) ? file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		set_transient( self::get_result_key(), self::import( (string) $content ), HOUR_IN_SECONDS );

		wp_safe_redirect( self::get_url() );
		exit;
	}

	/**
	 * @param string $content CSV content.
	 *
	 * @return array shipped (count), errors (messages per line)
	 */
	public static function import( $content ) {
		$result  = array(
			'shipped' => 0,
			'errors'  => array(),
		);
		$content = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $content );
		$lines   = preg_split( '/\r\n|\r|\n/', trim( $content ) );

		if ( empty( $lines ) || '' === trim( (string) $lines[0] ) ) {
			return $result;
		}

		$delimiter = substr_count( $lines[0], ';' ) > substr_count( $lines[0], ',' ) ? ';' : ',';
		$columns   = array(
			'shipment' => 0,
			'order'    => null,
			'tracking' => 1,
			'provider' => 2,
		);
		$first     = array_map( 'trim', str_getcsv( $lines[0], $delimiter ) );

		// Header row: column names instead of numbers.
		if ( ! empty( $first ) && ! preg_match( '/\d/', $first[0] ) ) {
			$columns = array(
				'shipment' => null,
				'order'    => null,
				'tracking' => null,
				'provider' => null,
			);

			foreach ( $first as $index => $name ) {
				$name = strtolower( $name );

				if ( preg_match( '/tracking|sendungsnummer|paketnummer/', $name ) ) {
					$columns['tracking'] = $index;
				} elseif ( preg_match( '/provider|carrier|versanddienstleister|dienstleister/', $name ) ) {
					$columns['provider'] = $index;
				} elseif ( preg_match( '/shipment|sendung/', $name ) ) {
					$columns['shipment'] = $index;
				} elseif ( preg_match( '/order|bestellung/', $name ) ) {
					$columns['order'] = $index;
				}
			}

			array_shift( $lines );
		}

		$providers = array();

		foreach ( wc_stc_get_shipping_provider_select( false ) as $name => $title ) {
			$providers[ strtolower( $name ) ]                       = $name;
			$providers[ strtolower( wp_strip_all_tags( $title ) ) ] = $name;
		}

		foreach ( $lines as $index => $line ) {
			$row     = array_map( 'trim', str_getcsv( $line, $delimiter ) );
			$line_no = $index + 1;
			$get     = function ( $column ) use ( $row, $columns ) {
				return ! is_null( $columns[ $column ] ) && isset( $row[ $columns[ $column ] ] ) ? (string) $row[ $columns[ $column ] ] : '';
			};

			if ( '' === implode( '', $row ) ) {
				continue;
			}

			$shipment = self::find_shipment( $get( 'shipment' ), $get( 'order' ) );

			if ( is_wp_error( $shipment ) ) {
				/* translators: 1: line number 2: error message */
				$result['errors'][] = sprintf( _x( 'Line %1$d: %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $line_no, $shipment->get_error_message() );
				continue;
			}

			$provider = strtolower( $get( 'provider' ) );
			$reported = Handoff::report_shipped( $shipment, $get( 'tracking' ), isset( $providers[ $provider ] ) ? $providers[ $provider ] : '', _x( 'tracking import', 'shipments', 'shiptastic-for-woocommerce' ) );

			if ( is_wp_error( $reported ) ) {
				/* translators: 1: line number 2: error message */
				$result['errors'][] = sprintf( _x( 'Line %1$d: %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $line_no, $reported->get_error_message() );
				continue;
			}

			++$result['shipped'];
		}

		return $result;
	}

	/**
	 * Shipments of external fulfillment/dropship warehouses only (handed off to a fulfillment partner/supplier).
	 *
	 * @param string $shipment_number The shipment number (as shown, e.g. formatted via filter) or id.
	 * @param string $order_number
	 *
	 * @return \Vendidero\Shiptastic\Shipment|\WP_Error
	 */
	protected static function find_shipment( $shipment_number, $order_number ) {
		if ( '' !== $shipment_number ) {
			$shipment = null;
			$number   = ltrim( $shipment_number, '#' );

			// The shipment id or any number within the formatted shipment number matching it exactly.
			preg_match_all( '/\d+/', $number, $matches );

			foreach ( $matches[0] as $candidate ) {
				$found = wc_stc_get_shipment( absint( $candidate ) );

				if ( $found && 'simple' === $found->get_type() && ( (string) $found->get_id() === $number || (string) $found->get_shipment_number() === $number ) ) {
					$shipment = $found;
					break;
				}
			}

			if ( ! $shipment ) {
				/* translators: %s shipment number */
				return new \WP_Error( 'unknown_shipment', sprintf( _x( 'Shipment %s does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment_number ) );
			}

			if ( ! Handoff::get_external_warehouse( $shipment ) ) {
				/* translators: %s shipment number */
				return new \WP_Error( 'internal_shipment', sprintf( _x( 'Shipment %s does not ship from an external fulfillment or dropship warehouse.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment_number ) );
			}

			return $shipment;
		}

		$order_id = absint( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', ltrim( $order_number, '#' ) ) );
		$order    = $order_id ? wc_stc_get_shipment_order( $order_id ) : false;

		if ( ! $order ) {
			/* translators: %s order number */
			return new \WP_Error( 'unknown_order', sprintf( _x( 'Order %s does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), $order_number ) );
		}

		$open = array_values(
			array_filter(
				$order->get_simple_shipments(),
				function ( $shipment ) {
					return ! $shipment->is_shipped() && Handoff::get_external_warehouse( $shipment );
				}
			)
		);

		if ( 1 !== count( $open ) ) {
			/* translators: %s order number */
			return new \WP_Error( 'ambiguous_order', sprintf( _x( 'Order %s has no or several open shipments from external fulfillment or dropship warehouses, use the shipment number.', 'shipments', 'shiptastic-for-woocommerce' ), $order_number ) );
		}

		return $open[0];
	}
}
