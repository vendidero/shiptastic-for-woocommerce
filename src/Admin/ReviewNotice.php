<?php

namespace Vendidero\Shiptastic\Admin;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Tracking\ExternalTracking;

defined( 'ABSPATH' ) || exit;

/**
 * Asks for a review on WordPress.org once the shop has shipped a number of shipments with Shiptastic (dismissible,
 * may be postponed). Shown on Shiptastic screens only.
 */
class ReviewNotice {

	const ACTION = 'woocommerce_stc_review_notice';

	const COUNT_OPTION = 'woocommerce_shiptastic_shipped_count';

	const STATE_OPTION = 'woocommerce_shiptastic_review_notice';

	const REVIEW_URL = 'https://wordpress.org/support/plugin/shiptastic-for-woocommerce/reviews/#new-post';

	public static function init() {
		add_action( 'woocommerce_shiptastic_shipment_status_shipped', array( __CLASS__, 'count_shipped' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'render' ) );
			add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
			add_action( 'woocommerce_shiptastic_dismiss_notice_review', array( __CLASS__, 'dismiss' ) );
		}
	}

	/**
	 * @return int The number of shipments required before asking for a review.
	 */
	public static function get_threshold() {
		return absint( apply_filters( 'woocommerce_shiptastic_review_notice_threshold', 25 ) );
	}

	/**
	 * Shipments marked shipped (imports of historical data excluded).
	 */
	public static function count_shipped() {
		if ( ExternalTracking::is_silent() ) {
			return;
		}

		update_option( self::COUNT_OPTION, self::get_shipped_count() + 1, false );
	}

	/**
	 * @return int
	 */
	public static function get_shipped_count() {
		$count = get_option( self::COUNT_OPTION, false );

		// Existing installs: count the shipments shipped so far once.
		if ( false === $count ) {
			global $wpdb;

			$count = 0;

			if ( ! empty( $wpdb->stc_shipments ) ) {
				$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->stc_shipments} WHERE shipment_type = %s AND shipment_status IN ('shipped', 'delivered')", 'simple' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}

			update_option( self::COUNT_OPTION, $count, false );
		}

		return absint( $count );
	}

	/**
	 * @return bool
	 */
	public static function is_due() {
		if ( ! Package::is_standalone() || ! apply_filters( 'woocommerce_shiptastic_show_review_notice', true ) ) {
			return false;
		}

		$state = get_option( self::STATE_OPTION, '' );

		if ( 'dismissed' === $state || ( is_numeric( $state ) && (int) $state > time() ) ) {
			return false;
		}

		return self::get_shipped_count() >= self::get_threshold();
	}

	protected static function is_shiptastic_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen ) {
			return false;
		}

		if ( 'woocommerce_page_wc-settings' === $screen->id ) {
			return isset( $_GET['tab'] ) && 'shiptastic' === wc_clean( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		return in_array( $screen->id, Admin::get_core_screen_ids(), true ) && ! in_array( $screen->id, array( 'wc-shiptastic-setup', 'woocommerce_page_' . TrackingImport::PAGE ), true );
	}

	protected static function get_action_url( $type ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'type'   => $type,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_shiptastic_screen() || ! self::is_due() ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible wc-stc-review-notice" <?php echo DismissibleNotices::get_attributes( 'review' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<?php /* translators: %d number of shipments */ ?>
			<p><strong><?php echo esc_html( sprintf( _x( 'You have shipped more than %d shipments with Shiptastic!', 'shipments', 'shiptastic-for-woocommerce' ), self::get_threshold() ) ); ?></strong></p>
			<p><?php echo esc_html_x( 'Would you mind leaving a short review on WordPress.org? It takes a minute and helps other shop owners find Shiptastic - and helps us to keep improving it for free.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::get_action_url( 'review' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html_x( 'Leave a review', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
				<a class="button" href="<?php echo esc_url( self::get_action_url( 'later' ) ); ?>"><?php echo esc_html_x( 'Maybe later', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Dismissed via WordPress' dismiss button (see DismissibleNotices): not asked again.
	 */
	public static function dismiss() {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			update_option( self::STATE_OPTION, 'dismissed', false );
		}
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wpnonce'] ) ), self::ACTION ) ) {
			wp_die( '', 403 );
		}

		$type = isset( $_GET['type'] ) ? wc_clean( wp_unslash( $_GET['type'] ) ) : '';

		if ( 'later' === $type ) {
			update_option( self::STATE_OPTION, time() + 30 * DAY_IN_SECONDS, false );
		} else {
			update_option( self::STATE_OPTION, 'dismissed', false );
		}

		if ( 'review' === $type ) {
			wp_redirect( self::REVIEW_URL ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=wc-stc-shipments' ) );
		exit;
	}
}
