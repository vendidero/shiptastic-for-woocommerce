<?php

namespace Vendidero\Shiptastic\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Admin notices dismissed via WordPress' own dismiss button (`notice is-dismissible`, the × added by core): the click
 * is stored via ajax (per notice key, nonce protected), e.g. the tracking import and review notices.
 *
 * Usage: `<div class="notice notice-info is-dismissible" <?php echo DismissibleNotices::get_attributes( 'my_notice' ); ?>>`
 * and handle the dismissal via the `woocommerce_shiptastic_dismiss_notice_my_notice` action. Actions go into
 * `<p class="wc-stc-notice-actions">` (primary button, secondary actions as plain links).
 */
class DismissibleNotices {

	const ACTION = 'woocommerce_stc_dismiss_notice';

	public static function init() {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_script' ) );
	}

	/**
	 * @param string $notice
	 *
	 * @return string Attributes for the notice container (escaped).
	 */
	public static function get_attributes( $notice ) {
		return 'data-stc-notice="' . esc_attr( $notice ) . '" data-stc-notice-nonce="' . esc_attr( wp_create_nonce( self::ACTION . '_' . $notice ) ) . '"';
	}

	public static function enqueue_script() {
		$script = "jQuery( function( $ ) {
			$( document ).on( 'click', '.notice[data-stc-notice] .notice-dismiss', function() {
				var notice = $( this ).closest( '.notice' );

				$.post( window.ajaxurl, { action: '" . esc_js( self::ACTION ) . "', notice: notice.data( 'stc-notice' ), _wpnonce: notice.data( 'stc-notice-nonce' ) } );
			} );
		} );";

		wp_add_inline_script( 'common', $script );

		// Action row (primary button + secondary link) separated from the notice text.
		wp_add_inline_style( 'common', '.notice p.wc-stc-notice-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin-top: 15px; }' );
	}

	public static function dismiss() {
		$notice = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';

		if ( ! $notice || ! check_ajax_referer( self::ACTION . '_' . $notice, '_wpnonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		/**
		 * Fires when a Shiptastic admin notice was dismissed via WordPress' dismiss button. Handlers check the
		 * capability required for the notice.
		 *
		 * The dynamic portion of the hook name, `$notice`, refers to the notice key, e.g. tracking_import.
		 */
		do_action( "woocommerce_shiptastic_dismiss_notice_{$notice}" );

		wp_send_json_success();
	}
}
