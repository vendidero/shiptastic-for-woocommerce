<?php

namespace Vendidero\Shiptastic\Warehouse;

defined( 'ABSPATH' ) || exit;

/**
 * The page an external fulfillment partner or dropship supplier reports a handed off shipment shipped with (tracking
 * number, shipping provider), reached via the link of the hand-off e-mail (`?stc-shipment-report={id}&token={secret}`).
 * No login needed: the per-shipment secret authorizes (and protects the form), the page shows the shipment's items
 * and shipping address only.
 */
class ShipmentReport {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 1 );
	}

	/**
	 * @return \Vendidero\Shiptastic\Shipment|null The shipment of a valid report link.
	 */
	protected static function get_requested_shipment() {
		// phpcs:disable WordPress.Security.NonceVerification
		$shipment_id = isset( $_GET['stc-shipment-report'] ) ? absint( wp_unslash( $_GET['stc-shipment-report'] ) ) : 0;
		$token       = isset( $_REQUEST['token'] ) ? wc_clean( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable

		$shipment = $shipment_id ? wc_stc_get_shipment( $shipment_id ) : false;
		$expected = $shipment ? (string) $shipment->get_meta( '_handoff_token' ) : '';

		if ( ! $shipment || '' === $expected || '' === $token || ! hash_equals( $expected, $token ) || ! Handoff::get_external_warehouse( $shipment ) ) {
			return null;
		}

		return $shipment;
	}

	public static function maybe_render() {
		if ( ! isset( $_GET['stc-shipment-report'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );

		$shipment = self::get_requested_shipment();
		$result   = null;

		if ( ! $shipment ) {
			status_header( 404 );
		} elseif ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			// The per-shipment secret (posted along) protects the form.
			// phpcs:disable WordPress.Security.NonceVerification.Missing
			$tracking_id = isset( $_POST['tracking_id'] ) ? wc_clean( wp_unslash( $_POST['tracking_id'] ) ) : '';
			$provider    = isset( $_POST['shipping_provider'] ) ? wc_clean( wp_unslash( $_POST['shipping_provider'] ) ) : '';
			// phpcs:enable
			$warehouse = Handoff::get_external_warehouse( $shipment );
			/* translators: %s warehouse title */
			$result   = Handoff::report_shipped( $shipment, $tracking_id, $provider, sprintf( _x( 'report link of %s', 'shipments', 'shiptastic-for-woocommerce' ), $warehouse->get_title() ) );
			$shipment = wc_stc_get_shipment( $shipment->get_id() );
		}

		self::render( $shipment, $result );
		exit;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment|null $shipment
	 * @param true|\WP_Error|null $result
	 */
	protected static function render( $shipment, $result ) {
		$order     = $shipment ? $shipment->get_order() : null;
		$warehouse = $shipment ? Handoff::get_external_warehouse( $shipment ) : null;
		$title     = $order ? sprintf( /* translators: %s order number */ _x( 'Order #%s', 'shipments', 'shiptastic-for-woocommerce' ), $order->get_order_number() ) : _x( 'Shipment report', 'shipments', 'shiptastic-for-woocommerce' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>" />
			<meta name="viewport" content="width=device-width, initial-scale=1" />
			<meta name="robots" content="noindex, nofollow" />
			<title><?php echo esc_html( $title . ' – ' . get_bloginfo( 'name' ) ); ?></title>
			<style>
				body { margin: 0; padding: 24px 16px; background: #f6f7f7; color: #1e1e1e; font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
				main { max-width: 560px; margin: 0 auto; background: #fff; border: 1px solid #dcdcde; border-radius: 8px; padding: 24px; }
				h1 { font-size: 20px; margin: 0 0 4px; }
				.muted { color: #646970; margin: 0 0 16px; }
				table { width: 100%; border-collapse: collapse; margin: 0 0 16px; }
				td { padding: 6px 0; border-bottom: 1px solid #f0f0f1; vertical-align: top; }
				td.qty { text-align: right; white-space: nowrap; font-weight: 600; }
				address { font-style: normal; margin: 0 0 20px; padding: 12px; background: #f6f7f7; border-radius: 6px; }
				label { display: block; font-weight: 600; margin: 0 0 4px; }
				input, select { box-sizing: border-box; width: 100%; padding: 10px; border: 1px solid #8c8f94; border-radius: 4px; font-size: 16px; margin: 0 0 12px; }
				button { padding: 10px 16px; border: 0; border-radius: 4px; background: #2271b1; color: #fff; font-size: 16px; cursor: pointer; }
				.notice { padding: 12px; border-radius: 6px; margin: 0 0 16px; }
				.notice.success { background: #edfaef; color: #00450c; }
				.notice.error { background: #fcf0f1; color: #8a2424; }
			</style>
		</head>
		<body>
		<main>
			<?php if ( ! $shipment || ! $order ) : ?>
				<h1><?php echo esc_html_x( 'Link invalid', 'shipments', 'shiptastic-for-woocommerce' ); ?></h1>
				<p class="muted"><?php echo esc_html_x( 'This link is not valid (anymore). Please contact the shop.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<?php else : ?>
				<h1><?php echo esc_html( $title ); ?></h1>
				<?php /* translators: 1: shipment number 2: warehouse title */ ?>
				<p class="muted"><?php echo esc_html( sprintf( _x( 'Shipment %1$s · %2$s', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_shipment_number(), $warehouse ? $warehouse->get_title() : '' ) ); ?></p>

				<?php if ( is_wp_error( $result ) ) : ?>
					<p class="notice error"><?php echo esc_html( $result->get_error_message() ); ?></p>
				<?php elseif ( true === $result ) : ?>
					<p class="notice success"><?php echo esc_html_x( 'Thank you! The shipment has been reported shipped.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<?php endif; ?>

				<table>
					<?php foreach ( $shipment->get_items() as $item ) : ?>
						<?php
						if ( $item->get_item_parent_id() > 0 ) {
							continue;
						}
						?>
						<tr>
							<td><?php echo esc_html( $item->get_name() ); ?><?php echo $item->get_sku() ? '<br /><small class="muted">' . esc_html( $item->get_sku() ) . '</small>' : ''; ?></td>
							<td class="qty"><?php echo esc_html( $item->get_quantity() ); ?> &times;</td>
						</tr>
					<?php endforeach; ?>
				</table>

				<address><?php echo wp_kses_post( $shipment->get_formatted_address() ); ?></address>

				<?php if ( $shipment->is_shipped() ) : ?>
					<?php /* translators: %s tracking number */ ?>
					<p><?php echo esc_html( sprintf( _x( 'Shipped, tracking number: %s', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_tracking_id() ? $shipment->get_tracking_id() : '–' ) ); ?></p>
				<?php else : ?>
					<form method="post">
						<input type="hidden" name="token" value="<?php echo esc_attr( (string) $shipment->get_meta( '_handoff_token' ) ); ?>" />
						<label for="stc-tracking-id"><?php echo esc_html_x( 'Tracking number', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
						<input id="stc-tracking-id" type="text" name="tracking_id" required autocomplete="off" />
						<label for="stc-shipping-provider"><?php echo esc_html_x( 'Shipping provider', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
						<select id="stc-shipping-provider" name="shipping_provider">
							<?php foreach ( wc_stc_get_shipping_provider_select() as $provider_name => $provider_title ) : ?>
								<option value="<?php echo esc_attr( $provider_name ); ?>" <?php selected( $provider_name, $shipment->get_shipping_provider() ); ?>><?php echo esc_html( wp_strip_all_tags( $provider_title ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit"><?php echo esc_html_x( 'Report shipped', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</main>
		</body>
		</html>
		<?php
	}
}
