<?php

namespace Vendidero\Shiptastic\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Row actions of the shipment related tables (shipments, returns, handovers): the actions chosen by the user are shown
 * as buttons, the others within a "More actions" menu (keyboard accessible, see admin-action-menu.js). Users choose
 * the actions shown as buttons within the screen options ("Actions shown as buttons", stored per user and table).
 * Actions of extensions are part of the menu unless registered as configurable action (filter
 * woocommerce_shiptastic_{table}_table_configurable_actions) or passed with priority primary.
 */
class TableActions {

	public static function init() {
		add_filter( 'screen_settings', array( __CLASS__, 'screen_settings' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ), 30 );

		foreach ( self::get_tables() as $table => $data ) {
			// Saved along with the items per page (the screen options form submits a single option only).
			add_filter( "set_screen_option_{$data['per_page_option']}", array( __CLASS__, 'save_pinned_actions' ), 5, 3 );
		}
	}

	/**
	 * @return array[] table => screen (id), per_page_option
	 */
	public static function get_tables() {
		$tables = array(
			'shipments'         => array(
				'screen'          => 'woocommerce_page_wc-stc-shipments',
				'per_page_option' => 'woocommerce_page_wc_stc_shipments_per_page',
			),
			'return_shipments'  => array(
				'screen'          => 'woocommerce_page_wc-stc-return-shipments',
				'per_page_option' => 'woocommerce_page_wc_stc_return_shipments_per_page',
			),
			'inbound_shipments' => array(
				'screen'          => 'woocommerce_page_' . \Vendidero\Shiptastic\Inbound::ADMIN_PAGE,
				'per_page_option' => 'woocommerce_page_wc_stc_inbound_shipments_per_page',
			),
			'handovers'         => array(
				'screen'          => 'woocommerce_page_' . \Vendidero\Shiptastic\Handovers\Admin::PAGE,
				'per_page_option' => \Vendidero\Shiptastic\Handovers\Table::PER_PAGE_OPTION,
			),
		);

		/**
		 * Filter the tables using the "More actions" menu for their row actions.
		 *
		 * @param array[] $tables table => screen, per_page_option
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (array) apply_filters( 'woocommerce_shiptastic_action_menu_tables', $tables );
	}

	/**
	 * @param string $screen_id
	 *
	 * @return string The table of the screen, empty if none.
	 */
	protected static function get_table_by_screen( $screen_id ) {
		foreach ( self::get_tables() as $table => $data ) {
			if ( $data['screen'] === $screen_id ) {
				return $table;
			}
		}

		return '';
	}

	/**
	 * Actions which users may choose to show as buttons (instead of within the "More actions" menu).
	 *
	 * @param string $table E.g. shipments, return_shipments or handovers.
	 *
	 * @return string[] Action type (see get_action_type()) => label.
	 */
	public static function get_configurable_actions( $table ) {
		$actions = array();

		if ( in_array( $table, array( 'shipments', 'return_shipments', 'inbound_shipments' ), true ) ) {
			$shipment_type = 'shipments' === $table ? 'simple' : str_replace( '_shipments', '', $table );

			$actions['processing'] = _x( 'Processing', 'shipments', 'shiptastic-for-woocommerce' );

			if ( 'inbound' === $shipment_type ) {
				$actions['received'] = _x( 'Received', 'shipments', 'shiptastic-for-woocommerce' );
			} elseif ( 'return' === $shipment_type ) {
				$actions['received']           = _x( 'Delivered', 'shipments', 'shiptastic-for-woocommerce' );
				$actions['confirm']            = _x( 'Confirm return request', 'shipments', 'shiptastic-for-woocommerce' );
				$actions['email_notification'] = _x( 'Send notification to customer', 'shipments', 'shiptastic-for-woocommerce' );
			} else {
				$actions['shipped'] = _x( 'Shipped', 'shipments', 'shiptastic-for-woocommerce' );
			}

			$actions['label'] = _x( 'Label', 'shipments', 'shiptastic-for-woocommerce' );

			foreach ( wc_stc_get_shipment_attachment_types( $shipment_type ) as $attachment_type => $type_data ) {
				$actions[ $attachment_type ] = wc_stc_get_shipment_attachment_type_name( $type_data, $shipment_type );
			}
		} elseif ( 'handovers' === $table ) {
			$actions['pickup']            = _x( 'Pickup', 'shipments', 'shiptastic-for-woocommerce' );
			$actions['close']             = _x( 'Close handover', 'shipments', 'shiptastic-for-woocommerce' );
			$actions['download_manifest'] = _x( 'Download manifest', 'shipments', 'shiptastic-for-woocommerce' );
		}

		/**
		 * Filter the actions of a table which users may show as buttons (screen options).
		 *
		 * The dynamic portion of the hook is the table, e.g. shipments, return_shipments or handovers.
		 *
		 * @param string[] $actions Action type => label.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (array) apply_filters( "woocommerce_shiptastic_{$table}_table_configurable_actions", $actions );
	}

	/**
	 * @param string $table
	 *
	 * @return string[] Frequently used actions, shown as buttons by default.
	 */
	protected static function get_default_pinned_actions( $table ) {
		$defaults = array(
			'shipments'         => array( 'processing', 'shipped', 'label' ),
			'return_shipments'  => array( 'received', 'confirm', 'label' ),
			'inbound_shipments' => array( 'received', 'label' ),
			'handovers'         => array( 'pickup', 'close', 'download_manifest' ),
		);

		return isset( $defaults[ $table ] ) ? $defaults[ $table ] : array();
	}

	/**
	 * @param string $table
	 *
	 * @return string[] The action types shown as buttons, chosen by the user within the screen options.
	 */
	public static function get_pinned_actions( $table ) {
		$pinned = get_user_meta( get_current_user_id(), "wc_stc_{$table}_table_pinned_actions", true );

		if ( ! is_array( $pinned ) ) {
			$pinned = self::get_default_pinned_actions( $table );
		}

		/**
		 * Filter the actions of a table shown as buttons.
		 *
		 * @param string[] $pinned Action types.
		 * @param string   $table
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (array) apply_filters( 'woocommerce_shiptastic_table_pinned_actions', $pinned, $table );
	}

	/**
	 * The type of an action (as configured within the screen options), e.g. label for generating and downloading the
	 * label, the attachment type for its actions (download_packing_slip) or pickup for booking and cancelling pickups.
	 *
	 * @param string $key
	 * @param array  $action
	 * @param string $table
	 *
	 * @return string
	 */
	public static function get_action_type( $key, $action, $table ) {
		$type = (string) $key;

		if ( in_array( $type, array( 'generate_label', 'download_label' ), true ) ) {
			$type = 'label';
		} elseif ( in_array( $type, array( 'book_pickup', 'cancel_pickup' ), true ) ) {
			$type = 'pickup';
		} else {
			$shipment_type = 'return_shipments' === $table ? 'return' : 'simple';

			foreach ( array_keys( wc_stc_get_shipment_attachment_types( $shipment_type ) ) as $attachment_type ) {
				if ( substr( $type, -strlen( "_{$attachment_type}" ) ) === "_{$attachment_type}" ) {
					$type = $attachment_type;
					break;
				}
			}
		}

		/**
		 * Filter the type of a table action (see the configurable actions).
		 *
		 * @param string $type
		 * @param string $key
		 * @param array  $action
		 * @param string $table
		 *
		 * @package Vendidero/Shiptastic
		 */
		return (string) apply_filters( 'woocommerce_shiptastic_table_action_type', $type, $key, $action, $table );
	}

	/**
	 * @param string $key
	 * @param array  $action
	 * @param string $table
	 *
	 * @return bool Whether the action is shown as a button (otherwise within the "More actions" menu).
	 */
	public static function is_pinned( $key, $action, $table ) {
		$type = self::get_action_type( $key, $action, $table );

		if ( array_key_exists( $type, self::get_configurable_actions( $table ) ) ) {
			$is_pinned = in_array( $type, self::get_pinned_actions( $table ), true );
		} else {
			// Actions of extensions: within the menu unless marked as primary.
			$is_pinned = empty( $action['group'] ) && isset( $action['priority'] ) && 'primary' === $action['priority'];
		}

		return (bool) apply_filters( 'woocommerce_shiptastic_table_action_is_pinned', $is_pinned, $key, $action, $table );
	}

	/**
	 * @param array  $actions See wc_stc_render_shipment_action_buttons()
	 * @param string $table
	 *
	 * @return string The actions chosen as buttons followed by the "More actions" menu (other actions).
	 */
	public static function render( $actions, $table ) {
		$primary   = array();
		$secondary = array();

		foreach ( $actions as $key => $action ) {
			if ( self::is_pinned( $key, $action, $table ) ) {
				$primary[ $key ] = $action;
			} else {
				$secondary[ $key ] = $action;
			}
		}

		$html = '<div class="wc-stc-action-buttons">' . wc_stc_render_shipment_action_buttons( $primary );

		if ( ! empty( $secondary ) ) {
			$label = _x( 'More actions', 'shipments', 'shiptastic-for-woocommerce' );
			$html .= '<div class="wc-stc-action-menu">';
			$html .= '<button type="button" class="button wc-stc-action-menu-toggle" aria-haspopup="true" aria-expanded="false" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></button>';
			$html .= '<div class="wc-stc-action-menu-items" role="menu" aria-label="' . esc_attr( $label ) . '">' . wc_stc_render_shipment_action_buttons( $secondary, array( 'in_menu' => true ) ) . '</div>';
			$html .= '</div>';
		}

		return $html . '</div>';
	}

	/**
	 * Adds the actions shown as buttons to the screen options of the tables.
	 *
	 * @param string     $settings
	 * @param \WP_Screen $screen
	 *
	 * @return string
	 */
	public static function screen_settings( $settings, $screen ) {
		$table = $screen ? self::get_table_by_screen( $screen->id ) : '';

		if ( ! $table ) {
			return $settings;
		}

		$actions = self::get_configurable_actions( $table );
		$pinned  = self::get_pinned_actions( $table );

		if ( empty( $actions ) ) {
			return $settings;
		}

		ob_start();
		?>
		<fieldset class="metabox-prefs wc-stc-table-pinned-actions">
			<legend><?php echo esc_html_x( 'Actions shown as buttons', 'shipments', 'shiptastic-for-woocommerce' ); ?></legend>
			<input type="hidden" name="wc_stc_table_pinned_actions_submitted" value="<?php echo esc_attr( $table ); ?>" />
			<?php foreach ( $actions as $type => $label ) : ?>
				<label for="wc-stc-table-pinned-action-<?php echo esc_attr( $type ); ?>">
					<input type="checkbox" name="wc_stc_table_pinned_actions[]" id="wc-stc-table-pinned-action-<?php echo esc_attr( $type ); ?>" value="<?php echo esc_attr( $type ); ?>" <?php checked( in_array( $type, $pinned, true ) ); ?> />
					<?php echo esc_html( $label ); ?>
				</label>
			<?php endforeach; ?>
			<p class="description"><?php echo esc_html_x( 'Other actions are available within the "More actions" menu.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
		</fieldset>
		<?php
		return $settings . ob_get_clean();
	}

	/**
	 * Saves the actions shown as buttons along with the items per page (the form submits a single option and
	 * redirects right after saving it). The value of the option itself is left to the table's own handler.
	 *
	 * @param mixed  $new_value
	 * @param string $option
	 * @param mixed  $value
	 *
	 * @return mixed
	 */
	public static function save_pinned_actions( $new_value, $option, $value ) {
		$table  = isset( $_POST['wc_stc_table_pinned_actions_submitted'] ) ? sanitize_key( wp_unslash( $_POST['wc_stc_table_pinned_actions_submitted'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by set_screen_options()
		$tables = self::get_tables();

		if ( $table && isset( $tables[ $table ] ) && $tables[ $table ]['per_page_option'] === $option ) {
			$pinned = isset( $_POST['wc_stc_table_pinned_actions'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['wc_stc_table_pinned_actions'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$pinned = array_values( array_intersect( $pinned, array_keys( self::get_configurable_actions( $table ) ) ) );

			update_user_meta( get_current_user_id(), "wc_stc_{$table}_table_pinned_actions", $pinned );
		}

		return $new_value;
	}

	public static function enqueue_scripts() {
		$screen = get_current_screen();

		if ( ! $screen || ! self::get_table_by_screen( $screen->id ) ) {
			return;
		}

		wp_enqueue_script( 'wc-shiptastic-admin-action-menu', \Vendidero\Shiptastic\Package::get_assets_url( 'static/admin-action-menu.js' ), array(), \Vendidero\Shiptastic\Package::get_version(), true );
	}
}
