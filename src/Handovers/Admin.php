<?php

namespace Vendidero\Shiptastic\Handovers;

defined( 'ABSPATH' ) || exit;

/**
 * Handovers page (Shipments > Handovers): a sub page of the shipments page, hidden from the menu.
 */
class Admin {

	const PAGE = 'wc-stc-handovers';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 26 );
		add_action( 'admin_head', array( __CLASS__, 'hide_page_from_menu' ) );
		add_filter( 'parent_file', array( __CLASS__, 'highlight_parent_menu' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight_submenu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ), 20 );
		add_action( 'load-woocommerce_page_' . self::PAGE, array( __CLASS__, 'setup_table' ) );
		add_filter( 'set_screen_option_' . Table::PER_PAGE_OPTION, array( __CLASS__, 'set_screen_option' ), 10, 3 );
	}

	/**
	 * The table is created while loading the page to register its columns (screen options) and the per page option.
	 */
	public static function setup_table() {
		global $wp_list_table;

		$wp_list_table = new Table(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_list_table->prepare_items();

		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => Table::PER_PAGE_OPTION,
			)
		);
	}

	public static function set_screen_option( $new_value, $option, $value ) {
		return Table::PER_PAGE_OPTION === $option ? absint( $value ) : $new_value;
	}

	public static function add_page() {
		if ( empty( Helper::get_providers() ) ) {
			return;
		}

		add_submenu_page( 'woocommerce', _x( 'Handovers', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Handovers', 'shipments', 'shiptastic-for-woocommerce' ), 'edit_others_shop_orders', self::PAGE, array( __CLASS__, 'render_page' ) );
	}

	protected static function is_handovers_page() {
		return isset( $_GET['page'] ) && self::PAGE === wc_clean( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public static function hide_page_from_menu() {
		remove_submenu_page( 'woocommerce', self::PAGE );
	}

	public static function highlight_parent_menu( $parent_file ) {
		return self::is_handovers_page() ? 'woocommerce' : $parent_file;
	}

	public static function highlight_submenu( $submenu_file ) {
		return self::is_handovers_page() ? 'wc-stc-shipments' : $submenu_file;
	}

	public static function enqueue_scripts() {
		if ( ! self::is_handovers_page() ) {
			return;
		}

		wp_enqueue_script( 'wc-backbone-modal' );
		wp_add_inline_script(
			'wc-backbone-modal',
			"jQuery( function( $ ) {
				$( document ).on( 'click', '.wc-stc-handover-modal', function() {
					$( this ).WCBackboneModal( { template: $( this ).data( 'template' ) } );
					return false;
				} );
			} );"
		);
	}

	public static function render_page() {
		global $wp_list_table;

		$table = $wp_list_table;

		if ( ! is_a( $table, Table::class ) ) {
			$table = new Table();
			$table->prepare_items();
		}
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html_x( 'Handovers', 'shipments', 'shiptastic-for-woocommerce' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-stc-shipments' ) ); ?>"><?php echo esc_html_x( 'Shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
			<hr class="wp-header-end" />

			<?php $table->views(); ?>

			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
				<?php if ( isset( $_GET['handover_status'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<input type="hidden" name="handover_status" value="<?php echo esc_attr( sanitize_key( wp_unslash( $_GET['handover_status'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>" />
				<?php endif; ?>
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}
}
