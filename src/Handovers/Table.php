<?php

namespace Vendidero\Shiptastic\Handovers;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Handovers list (Shipments > Handovers), laid out like the shipments table.
 */
class Table extends \WP_List_Table {

	/**
	 * Modal templates (book pickup, close) of the rows, printed after the table.
	 *
	 * @var string[]
	 */
	protected $templates = array();

	const PER_PAGE_OPTION = 'woocommerce_page_wc_stc_handovers_per_page';

	public function __construct( $args = array() ) {
		parent::__construct(
			array(
				'singular' => 'handover',
				'plural'   => 'handovers',
				'ajax'     => false,
				'screen'   => isset( $args['screen'] ) ? $args['screen'] : null,
			)
		);
	}

	protected function get_table_classes() {
		return array( 'widefat', 'fixed', 'striped', 'posts', 'handovers' );
	}

	public function get_columns() {
		return apply_filters(
			'woocommerce_shiptastic_handovers_table_columns',
			array(
				'title'     => _x( 'Title', 'shipments', 'shiptastic-for-woocommerce' ),
				'status'    => _x( 'Status', 'shipments', 'shiptastic-for-woocommerce' ),
				'shipments' => _x( 'Shipments', 'shipments', 'shiptastic-for-woocommerce' ),
				'pickup'    => _x( 'Pickup', 'shipments', 'shiptastic-for-woocommerce' ),
				'manifest'  => _x( 'Manifest', 'shipments', 'shiptastic-for-woocommerce' ),
				'actions'   => _x( 'Actions', 'shipments', 'shiptastic-for-woocommerce' ),
			)
		);
	}

	/**
	 * The title contains the handover day: sorted by day (newest first) by default.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return apply_filters(
			'woocommerce_shiptastic_handovers_table_sortable_columns',
			array(
				'title'  => array( 'date_handover', true ),
				'status' => array( 'status', false ),
			)
		);
	}

	protected function get_current_orderby() {
		$orderby  = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date_handover'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sortable = wp_list_pluck( $this->get_sortable_columns(), 0 );

		return in_array( $orderby, $sortable, true ) ? $orderby : 'date_handover';
	}

	protected function get_current_order() {
		return isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	protected function get_default_primary_column_name() {
		return 'title';
	}

	protected function get_current_status() {
		$status = isset( $_GET['handover_status'] ) ? sanitize_key( wp_unslash( $_GET['handover_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return array_key_exists( $status, Handover::get_statuses() ) ? $status : '';
	}

	protected function get_current_provider() {
		return isset( $_GET['shipping_provider'] ) ? wc_clean( wp_unslash( $_GET['shipping_provider'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	protected function get_views() {
		$current = $this->get_current_status();
		$views   = array(
			'all' => '<a href="' . esc_url( Helper::get_admin_url() ) . '"' . ( '' === $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html_x( 'All', 'shipments', 'shiptastic-for-woocommerce' ) . ' <span class="count">(' . esc_html( number_format_i18n( Helper::count_handovers() ) ) . ')</span></a>',
		);

		foreach ( Handover::get_statuses() as $status => $title ) {
			$count = Helper::count_handovers( array( 'status' => $status ) );

			if ( ! $count ) {
				continue;
			}

			$views[ $status ] = '<a href="' . esc_url( Helper::get_admin_url( array( 'handover_status' => $status ) ) ) . '"' . ( $status === $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $title ) . ' <span class="count">(' . esc_html( number_format_i18n( $count ) ) . ')</span></a>';
		}

		return $views;
	}

	public function prepare_items() {
		$per_page = $this->get_items_per_page( self::PER_PAGE_OPTION, 20 );
		$paged    = $this->get_pagenum();
		$query    = array(
			'shipping_provider' => $this->get_current_provider(),
			'status'            => $this->get_current_status(),
		);

		$this->items = Helper::get_handovers(
			array_merge(
				$query,
				array(
					'limit'   => $per_page,
					'offset'  => ( $paged - 1 ) * $per_page,
					'orderby' => $this->get_current_orderby(),
					'order'   => $this->get_current_order(),
				)
			)
		);

		$this->set_pagination_args(
			array(
				'total_items' => Helper::count_handovers( $query ),
				'per_page'    => $per_page,
			)
		);
	}

	public function no_items() {
		echo esc_html_x( 'No handovers found. Shipments with labels are added to handovers automatically.', 'shipments', 'shiptastic-for-woocommerce' );
	}

	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$current = $this->get_current_provider();
		?>
		<div class="alignleft actions">
			<select name="shipping_provider">
				<option value=""><?php echo esc_html_x( 'All shipping providers', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
				<?php foreach ( Helper::get_providers() as $provider ) : ?>
					<option value="<?php echo esc_attr( $provider->get_name() ); ?>" <?php selected( $provider->get_name(), $current ); ?>><?php echo esc_html( $provider->get_title() ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( _x( 'Filter', 'shipments', 'shiptastic-for-woocommerce' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	/**
	 * @param Handover $handover
	 */
	public function column_title( $handover ) {
		echo '<strong>' . esc_html( Helper::get_title( $handover ) ) . '</strong>';
		echo '<p class="handover-title-meta">' . esc_html( Helper::get_method_text( $handover ) ) . '</p>';

		if ( $handover->is_open() && $handover->is_past() ) {
			echo '<p class="handover-title-meta handover-title-meta-warning">' . esc_html_x( 'Not closed yet', 'shipments', 'shiptastic-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * @param Handover $handover
	 */
	public function column_status( $handover ) {
		echo '<mark class="shipment-status ' . ( $handover->is_open() ? 'status-processing' : 'status-shipped' ) . '"><span>' . esc_html( $handover->get_status_title() ) . '</span></mark>';
	}

	/**
	 * Links to the shipments table filtered by the handover instead of listing (possibly many) shipments.
	 *
	 * @param Handover $handover
	 */
	public function column_shipments( $handover ) {
		$count = $handover->get_shipment_count();

		if ( ! $count ) {
			echo '0';

			return;
		}

		echo '<a href="' . esc_url( Helper::get_shipments_url( $handover ) ) . '">' . esc_html( sprintf( _nx( '%s shipment', '%s shipments', $count, 'shipments', 'shiptastic-for-woocommerce' ), number_format_i18n( $count ) ) ) . '</a>';
	}

	/**
	 * @param Handover $handover
	 */
	public function column_pickup( $handover ) {
		if ( ! $handover->get_pickup_status() ) {
			echo '&ndash;';

			return;
		}

		if ( $handover->has_pickup() ) {
			echo '<mark class="shipment-status status-shipped tips" data-tip="' . esc_attr( Helper::get_pickup_summary( $handover ) ) . '"><span>' . esc_html_x( 'Booked', 'shipments-pickup-status', 'shiptastic-for-woocommerce' ) . '</span></mark>';
		} else {
			echo '<mark class="shipment-status status-not-shipped"><span>' . esc_html_x( 'Cancelled', 'shipments-pickup-status', 'shiptastic-for-woocommerce' ) . '</span></mark>';
		}
	}

	/**
	 * @param Handover $handover
	 */
	public function column_manifest( $handover ) {
		echo $handover->get_manifest_number() ? esc_html( $handover->get_manifest_number() ) : '&ndash;';
	}

	/**
	 * @param Handover $handover
	 */
	public function column_actions( $handover ) {
		$provider = $handover->get_shipping_provider_instance();
		$actions  = array();

		if ( $provider && $handover->is_open() ) {
			if ( $provider->supports_pickups() && $handover->get_shipment_count() > 0 ) {
				if ( $handover->has_pickup() ) {
					$actions['cancel_pickup'] = array(
						'url'    => Helper::get_action_url( 'cancel_pickup', array( 'handover_id' => $handover->get_id() ) ),
						'name'   => _x( 'Cancel pickup', 'shipments', 'shiptastic-for-woocommerce' ),
						'action' => 'cancel-pickup delete',
					);
				} else {
					$actions['book_pickup'] = array(
						'name'              => _x( 'Book pickup', 'shipments', 'shiptastic-for-woocommerce' ),
						'action'            => 'book-pickup pickup',
						'classes'           => 'wc-stc-handover-modal',
						'custom_attributes' => array( 'data-template' => 'wc-stc-handover-pickup-' . $handover->get_id() ),
					);

					$this->templates[] = $this->get_pickup_template( $handover );
				}
			}

			if ( $provider->supports_manifests() && $handover->get_shipment_count() > 0 ) {
				$actions['close'] = array(
					'name'              => _x( 'Close handover', 'shipments', 'shiptastic-for-woocommerce' ),
					'action'            => 'close-handover confirm',
					'classes'           => 'wc-stc-handover-modal',
					'custom_attributes' => array( 'data-template' => 'wc-stc-handover-close-' . $handover->get_id() ),
				);

				$this->templates[] = $this->get_close_template( $handover );
			} else {
				$actions['close'] = array(
					'url'    => Helper::get_action_url( 'close', array( 'handover_id' => $handover->get_id() ) ),
					'name'   => _x( 'Close handover', 'shipments', 'shiptastic-for-woocommerce' ),
					'action' => 'close-handover confirm',
				);
			}
		}

		if ( $url = $handover->get_manifest_download_url() ) {
			$actions['download_manifest'] = array(
				'url'    => $url,
				'name'   => _x( 'Download manifest', 'shipments', 'shiptastic-for-woocommerce' ),
				'action' => 'download-manifest download',
				'target' => '_blank',
			);
		}

		/**
		 * Filter the actions of a handover within the handovers table, e.g. printing the handover list (Shiptastic Pro).
		 *
		 * @param array    $actions See wc_stc_render_shipment_action_buttons()
		 * @param Handover $handover
		 */
		$actions = apply_filters( 'woocommerce_shiptastic_handovers_table_actions', $actions, $handover );

		echo '<p>' . \Vendidero\Shiptastic\Admin\TableActions::render( $actions, 'handovers' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function column_default( $item, $column_name ) {
		return '';
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string
	 */
	protected function get_form_start( $action, $handover ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' .
			wp_nonce_field( 'woocommerce-stc-handover', '_wpnonce', true, false ) .
			'<input type="hidden" name="action" value="woocommerce_stc_handover" />' .
			'<input type="hidden" name="handover_action" value="' . esc_attr( $action ) . '" />' .
			'<input type="hidden" name="handover_id" value="' . esc_attr( $handover->get_id() ) . '" />';
	}

	/**
	 * @param string $id
	 * @param string $title
	 * @param string $content Form fields.
	 * @param string $form_start
	 * @param string $button
	 *
	 * @return string
	 */
	protected function get_modal_template( $id, $title, $content, $form_start, $button ) {
		ob_start();
		?>
		<script type="text/template" id="tmpl-<?php echo esc_attr( $id ); ?>">
			<div class="wc-backbone-modal wc-stc-handover-modal-content">
				<div class="wc-backbone-modal-content">
					<section class="wc-backbone-modal-main" role="main">
						<header class="wc-backbone-modal-header">
							<h1><?php echo esc_html( $title ); ?></h1>
							<button class="modal-close modal-close-link dashicons dashicons-no-alt">
								<span class="screen-reader-text"><?php echo esc_html_x( 'Close modal panel', 'shipments', 'shiptastic-for-woocommerce' ); ?></span>
							</button>
						</header>
						<?php echo $form_start; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<article><?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></article>
							<footer>
								<div class="inner">
									<button type="submit" class="button button-primary button-large"><?php echo esc_html( $button ); ?></button>
								</div>
							</footer>
						</form>
					</section>
				</div>
			</div>
			<div class="wc-backbone-modal-backdrop modal-close"></div>
		</script>
		<?php
		return ob_get_clean();
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string
	 */
	protected function get_pickup_template( $handover ) {
		$provider = $handover->get_shipping_provider_instance();
		$id       = 'wc-stc-handover-pickup-' . $handover->get_id();

		ob_start();
		?>
		<p class="form-field">
			<label for="<?php echo esc_attr( $id ); ?>-date"><?php echo esc_html_x( 'Date', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
			<select name="pickup_date" id="<?php echo esc_attr( $id ); ?>-date">
				<?php foreach ( $provider->get_handover_dates( 7, true ) as $date ) : ?>
					<option value="<?php echo esc_attr( $date->format( 'Y-m-d' ) ); ?>" <?php selected( $date->format( 'Y-m-d' ), $handover->get_handover_day() ); ?>><?php echo esc_html( wc_format_datetime( $date ) ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<p class="form-field">
			<label for="<?php echo esc_attr( $id ); ?>-ready"><?php echo esc_html_x( 'Time window', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
			<input type="time" name="pickup_ready_time" id="<?php echo esc_attr( $id ); ?>-ready" value="<?php echo esc_attr( $handover->get_pickup_ready_time() ); ?>" />
			&ndash;
			<input type="time" name="pickup_close_time" aria-label="<?php echo esc_attr_x( 'Close time', 'shipments', 'shiptastic-for-woocommerce' ); ?>" value="<?php echo esc_attr( $handover->get_pickup_close_time() ); ?>" />
		</p>
		<?php if ( $options = $provider->get_pickup_location_options() ) : ?>
			<p class="form-field">
				<label for="<?php echo esc_attr( $id ); ?>-location"><?php echo esc_html_x( 'Parcel location', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
				<select name="pickup_location" id="<?php echo esc_attr( $id ); ?>-location">
					<?php foreach ( $options as $value => $title ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $handover->get_pickup_location() ? $handover->get_pickup_location() : $provider->get_handover_pickup_location() ); ?>><?php echo esc_html( $title ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		<?php endif; ?>
		<p class="form-field">
			<label for="<?php echo esc_attr( $id ); ?>-instructions"><?php echo esc_html_x( 'Instructions', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
			<input type="text" name="pickup_instructions" id="<?php echo esc_attr( $id ); ?>-instructions" maxlength="100" value="<?php echo esc_attr( $handover->get_pickup_instructions() ); ?>" />
		</p>
		<?php
		$content = ob_get_clean();

		return $this->get_modal_template( $id, sprintf( _x( 'Book pickup for handover #%d', 'shipments', 'shiptastic-for-woocommerce' ), $handover->get_id() ), $content, $this->get_form_start( 'schedule_pickup', $handover ), _x( 'Book pickup', 'shipments', 'shiptastic-for-woocommerce' ) );
	}

	/**
	 * @param Handover $handover
	 *
	 * @return string
	 */
	protected function get_close_template( $handover ) {
		$provider = $handover->get_shipping_provider_instance();
		$id       = 'wc-stc-handover-close-' . $handover->get_id();

		ob_start();
		?>
		<p class="form-field">
			<label><input type="checkbox" name="manifest" value="yes" <?php checked( $provider->enable_handover_manifest() ); ?> /> <?php echo esc_html_x( 'Create the manifest', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
		</p>
		<?php if ( 'day' === $provider->get_manifest_scope() ) : ?>
			<p class="description"><?php echo esc_html_x( 'The manifest covers all labels of your account created on the day of the handover - other open handovers of the day are closed as well.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
		<?php endif; ?>
		<?php
		$content = ob_get_clean();

		return $this->get_modal_template( $id, sprintf( _x( 'Close handover #%d', 'shipments', 'shiptastic-for-woocommerce' ), $handover->get_id() ), $content, $this->get_form_start( 'close', $handover ), _x( 'Close handover', 'shipments', 'shiptastic-for-woocommerce' ) );
	}

	public function display() {
		parent::display();

		echo implode( '', $this->templates ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
