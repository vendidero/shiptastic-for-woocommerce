<?php

namespace Vendidero\Shiptastic\Admin;

use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Tracking\CsvImport;
use Vendidero\Shiptastic\Tracking\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Imports tracking numbers from CSV files of any layout (e.g. the shipment report of an external fulfillment partner or
 * dropship supplier, an export of a label tool) in steps like the WooCommerce product importer: upload, column mapping
 * (guessed from column names, remembered per file layout), done. See CsvImport for the import itself.
 *
 * Tracking numbers stored by other tracking plugins (WooCommerce Shipment Tracking, Advanced Shipment Tracking) may
 * be imported too (see Migration).
 */
class TrackingImport {

	const PAGE = 'shipment-tracking-import';

	const ACTION = 'woocommerce_stc_import_tracking';

	const MIGRATION_ACTION = 'woocommerce_stc_migrate_tracking';

	const RUN_ACTION = 'woocommerce_stc_run_tracking_import';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 26 );
		add_action( 'admin_head', array( __CLASS__, 'hide_page_from_menu' ) );
		add_filter( 'parent_file', array( __CLASS__, 'highlight_parent_menu' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'highlight_submenu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_' . self::RUN_ACTION, array( __CLASS__, 'handle_run' ) );
		add_action( 'admin_post_' . self::MIGRATION_ACTION, array( __CLASS__, 'handle_migration' ) );
		add_action( 'admin_notices', array( __CLASS__, 'migration_notice' ) );
	}

	public static function handle_migration() {
		if ( ! current_user_can( 'edit_others_shop_orders' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_POST['_wpnonce'] ) ), self::MIGRATION_ACTION ) ) {
			wp_die( '', 403 );
		}

		if ( isset( $_POST['dismiss'] ) ) {
			update_option( 'woocommerce_shiptastic_tracking_migration_notice_dismissed', 'yes', false );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : self::get_url() );
			exit;
		}

		Migration::start();

		wp_safe_redirect( self::get_url() );
		exit;
	}

	/**
	 * Shiptastic screens: tracking numbers of other tracking plugins may be imported.
	 */
	public static function migration_notice() {
		$screen = get_current_screen();

		if ( ! $screen || ! current_user_can( 'edit_others_shop_orders' ) || 'yes' === get_option( 'woocommerce_shiptastic_tracking_migration_notice_dismissed' ) ) {
			return;
		}

		$is_settings = 'woocommerce_page_wc-settings' === $screen->id && isset( $_GET['tab'] ) && 'shiptastic' === wc_clean( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $is_settings && ! in_array( $screen->id, array( 'woocommerce_page_wc-stc-shipments', 'woocommerce_page_' . self::PAGE ), true ) ) {
			return;
		}

		$state = Migration::get_state();

		if ( 'idle' !== $state['status'] || 'woocommerce_page_' . self::PAGE === $screen->id || Migration::get_pending_count() <= 0 ) {
			return;
		}
		?>
		<div class="notice notice-info">
			<?php /* translators: 1: number of orders 2: plugin name, e.g. Advanced Shipment Tracking */ ?>
			<p><?php echo esc_html( sprintf( _nx( '%1$d order contains tracking numbers added by %2$s. Import them as shipments to show tracking within Shiptastic, the customer account and returns.', '%1$d orders contain tracking numbers added by %2$s. Import them as shipments to show tracking within Shiptastic, the customer account and returns.', Migration::get_pending_count(), 'shipments', 'shiptastic-for-woocommerce' ), Migration::get_pending_count(), Migration::get_source_title() ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::MIGRATION_ACTION ); ?>" />
				<?php wp_nonce_field( self::MIGRATION_ACTION ); ?>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::get_url() ); ?>"><?php echo esc_html_x( 'Review import', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
					<button type="submit" class="button-link" name="dismiss" value="1"><?php echo esc_html_x( 'Dismiss', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				</p>
			</form>
		</div>
		<?php
	}

	protected static function render_migration() {
		$state   = Migration::get_state();
		$pending = 'running' === $state['status'] ? Migration::get_pending_count( true ) : Migration::get_pending_count();

		if ( 'idle' === $state['status'] && $pending <= 0 ) {
			return;
		}
		?>
		<form class="wc-progress-form-content woocommerce-importer wc-stc-tracking-migration" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<header>
				<?php /* translators: %s plugin name, e.g. Advanced Shipment Tracking */ ?>
				<h2><?php echo esc_html( sprintf( _x( 'Import from %s', 'shipments', 'shiptastic-for-woocommerce' ), Migration::get_source_title() ) ); ?></h2>
				<?php if ( 'running' === $state['status'] ) : ?>
					<?php /* translators: 1: orders processed 2: orders left */ ?>
					<p><?php echo esc_html( sprintf( _x( 'Importing in the background: %1$d orders processed, %2$d left. Reload this page to update the progress.', 'shipments', 'shiptastic-for-woocommerce' ), $state['orders'], $pending ) ); ?></p>
				<?php elseif ( 'done' === $state['status'] ) : ?>
					<?php /* translators: 1: number of tracking numbers 2: number of orders */ ?>
					<p><?php echo esc_html( sprintf( _x( 'Import finished: %1$d tracking numbers of %2$d orders imported.', 'shipments', 'shiptastic-for-woocommerce' ), $state['shipments'], $state['orders'] ) ); ?></p>
				<?php endif; ?>
				<?php if ( 'running' !== $state['status'] && $pending > 0 ) : ?>
					<?php /* translators: 1: number of orders 2: plugin name */ ?>
					<p><?php echo esc_html( sprintf( _nx( '%1$d order contains tracking numbers added by %2$s (or WooCommerce Shipping).', '%1$d orders contain tracking numbers added by %2$s (or WooCommerce Shipping).', $pending, 'shipments', 'shiptastic-for-woocommerce' ), $pending, Migration::get_source_title() ) ); ?></p>
					<p><?php echo esc_html_x( 'Open shipments without a tracking number receive the tracking number, orders without shipments receive a new shipment for their items. Shipments are marked shipped, customers are not notified. Orders already imported are skipped, the data of the other plugin stays untouched.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
				<?php endif; ?>
			</header>
			<?php if ( 'running' !== $state['status'] && $pending > 0 ) : ?>
				<div class="wc-actions">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::MIGRATION_ACTION ); ?>" />
					<?php wp_nonce_field( self::MIGRATION_ACTION ); ?>
					<button type="submit" class="button button-primary button-next"><?php echo esc_html_x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				</div>
			<?php endif; ?>
		</form>
		<?php
	}

	public static function get_url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	public static function add_page() {
		add_submenu_page( 'woocommerce', _x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ), _x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ), 'edit_others_shop_orders', self::PAGE, array( __CLASS__, 'render' ) );
	}

	protected static function is_import_page() {
		return isset( $_GET['page'] ) && self::PAGE === wc_clean( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The import (hidden from the menu) belongs to the shipments page.
	 */
	public static function highlight_parent_menu( $parent_file ) {
		return self::is_import_page() ? 'woocommerce' : $parent_file;
	}

	public static function highlight_submenu( $submenu_file ) {
		return self::is_import_page() ? 'wc-stc-shipments' : $submenu_file;
	}

	public static function hide_page_from_menu() {
		remove_submenu_page( 'woocommerce', self::PAGE );
	}

	protected static function get_result_key() {
		return 'wc_stc_tracking_import_' . get_current_user_id();
	}

	protected static function get_file_key() {
		return 'wc_stc_tracking_import_file_' . get_current_user_id();
	}

	/**
	 * @return string The directory uploaded files are kept in until imported (protected Shiptastic upload dir).
	 */
	protected static function get_import_dir() {
		$uploads = Package::get_upload_dir();

		return trailingslashit( $uploads['basedir'] ) . 'tracking-imports';
	}

	/**
	 * @return array|false file (path), name (original file name)
	 */
	protected static function get_uploaded_file() {
		$file = get_transient( self::get_file_key() );

		if ( ! is_array( $file ) || empty( $file['file'] ) || ! file_exists( $file['file'] ) || 0 !== strpos( wp_normalize_path( $file['file'] ), wp_normalize_path( self::get_import_dir() ) ) ) {
			return false;
		}

		return $file;
	}

	protected static function delete_uploaded_file() {
		if ( $file = self::get_uploaded_file() ) {
			wp_delete_file( $file['file'] );
		}

		delete_transient( self::get_file_key() );
	}

	protected static function get_file_content( $file ) {
		return (string) file_get_contents( $file['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * @param array $headers
	 *
	 * @return string Identifies a file layout (mappings are remembered per layout).
	 */
	protected static function get_layout_key( $headers, $columns ) {
		return md5( strtolower( implode( '|', $headers ) ) . '|' . $columns );
	}

	protected static function get_saved_mapping( $layout ) {
		$mappings = get_user_meta( get_current_user_id(), 'woocommerce_stc_tracking_import_mappings', true );

		return is_array( $mappings ) && isset( $mappings[ $layout ] ) ? (array) $mappings[ $layout ] : array();
	}

	protected static function save_mapping( $layout, $mapping ) {
		$mappings = get_user_meta( get_current_user_id(), 'woocommerce_stc_tracking_import_mappings', true );
		$mappings = is_array( $mappings ) ? $mappings : array();

		unset( $mappings[ $layout ] );
		$mappings[ $layout ] = $mapping;

		update_user_meta( get_current_user_id(), 'woocommerce_stc_tracking_import_mappings', array_slice( $mappings, -20, null, true ) );
	}

	/**
	 * @return array delimiter, has_header (null: detect) as requested within the mapping step.
	 */
	protected static function get_parse_args( $source ) {
		$delimiter  = isset( $source['delimiter'] ) ? wp_unslash( $source['delimiter'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$delimiter  = 'tab' === $delimiter ? "\t" : $delimiter;
		$has_header = isset( $source['has_header'] ) ? wc_string_to_bool( wc_clean( wp_unslash( $source['has_header'] ) ) ) : null;

		return array(
			'delimiter'  => array_key_exists( $delimiter, CsvImport::get_delimiters() ) ? $delimiter : '',
			'has_header' => $has_header,
		);
	}

	/**
	 * @return array Import options chosen within the upload step (kept with the uploaded file).
	 */
	protected static function get_options( $file = false ) {
		$file = $file ? $file : self::get_uploaded_file();

		return wp_parse_args(
			$file && isset( $file['options'] ) ? (array) $file['options'] : array(),
			array(
				'notify'          => true,
				'update_existing' => false,
				'delimiter'       => '',
				'encoding'        => '',
				'map_preferences' => true,
			)
		);
	}

	/**
	 * @return array step => name (like the WooCommerce product importer)
	 */
	protected static function get_steps() {
		return array(
			'upload'  => _x( 'Upload CSV file', 'shipments', 'shiptastic-for-woocommerce' ),
			'mapping' => _x( 'Column mapping', 'shipments', 'shiptastic-for-woocommerce' ),
			'done'    => _x( 'Done!', 'shipments', 'shiptastic-for-woocommerce' ),
		);
	}

	public static function render() {
		$step   = isset( $_GET['step'] ) ? wc_clean( wp_unslash( $_GET['step'] ) ) : 'upload'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$file   = self::get_uploaded_file();
		$result = get_transient( self::get_result_key() );

		if ( 'mapping' === $step && ! $file ) {
			$step = 'upload';
		} elseif ( 'done' === $step && ! $result ) {
			$step = 'upload';
		}

		if ( $result ) {
			delete_transient( self::get_result_key() );
		}

		$steps   = self::get_steps();
		$current = array_search( $step, array_keys( $steps ), true );
		?>
		<div class="wrap woocommerce wc-stc-tracking-import">
			<h1 class="screen-reader-text"><?php echo esc_html_x( 'Import tracking numbers', 'shipments', 'shiptastic-for-woocommerce' ); ?></h1>
			<div class="woocommerce-progress-form-wrapper">
				<ol class="wc-progress-steps wc-stc-progress-steps">
					<?php foreach ( array_keys( $steps ) as $index => $key ) : ?>
						<li class="<?php echo esc_attr( $key === $step ? 'active' : ( $index < $current ? 'done' : '' ) ); ?>"><?php echo esc_html( $steps[ $key ] ); ?></li>
					<?php endforeach; ?>
				</ol>
				<?php
				if ( 'mapping' === $step ) {
					self::render_mapping( $file, $result );
				} elseif ( 'done' === $step ) {
					self::render_done( $result );
				} else {
					self::render_upload( $result );
					self::render_migration();
				}
				?>
			</div>
		</div>
		<style>
			.wc-stc-tracking-import .wc-progress-form-content + .wc-progress-form-content { margin-top: 24px; }
			.woocommerce-progress-form-wrapper .wc-stc-progress-steps { display: flex; width: 100%; box-sizing: border-box; }
			.woocommerce-progress-form-wrapper .wc-stc-progress-steps li { flex: 1 1 0; width: auto; }
			.wc-stc-tracking-import .wc-importer-mapping-table-name .description code { white-space: normal; word-break: break-all; }
			.woocommerce-progress-form-wrapper .woocommerce-importer .wc-stc-tracking-import-options select { width: auto; min-width: 180px; margin: 0 8px 0 0; vertical-align: middle; display: inline-block; }
			.woocommerce-progress-form-wrapper .woocommerce-importer .wc-actions .wc-stc-tracking-import-cancel { float: left; }
			.wc-stc-tracking-import .wc-stc-tracking-import-options .button-small { vertical-align: middle; }
			.woocommerce-progress-form-wrapper .woocommerce-importer .wc-stc-tracking-import-hint { font-size: 13px; line-height: 1.5; margin: 0; }
			.woocommerce-progress-form-wrapper .woocommerce-importer details.wc-importer-error-log { display: block !important; padding: 0 24px 24px; }
			.woocommerce-progress-form-wrapper .woocommerce-importer details.wc-importer-error-log summary { cursor: pointer; margin-bottom: 12px; color: #2271b1; }
			.wc-stc-tracking-import .notice.inline { margin: 0 0 12px; }
		</style>
		<?php
	}

	/**
	 * @param array|false $result Errors of a previous attempt (e.g. no file uploaded).
	 */
	protected static function render_errors( $result ) {
		if ( empty( $result['errors'] ) ) {
			return;
		}
		?>
		<div class="notice notice-error inline">
			<?php foreach ( $result['errors'] as $error ) : ?>
				<p><?php echo esc_html( $error ); ?></p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	protected static function render_upload( $result ) {
		$encodings = CsvImport::get_encodings();
		?>
		<form class="wc-progress-form-content woocommerce-importer" enctype="multipart/form-data" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<header>
				<h2><?php echo esc_html_x( 'Import tracking numbers from a CSV file', 'shipments', 'shiptastic-for-woocommerce' ); ?></h2>
				<p><?php echo esc_html_x( 'This tool allows you to mark shipments shipped with their tracking number, e.g. from the shipment report of your fulfillment partner or an export of your label tool. Orders without an open shipment receive a new shipment for the items left to ship.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			</header>
			<section>
				<?php self::render_errors( $result ); ?>
				<table class="form-table woocommerce-importer-options">
					<tbody>
						<tr>
							<th scope="row"><label for="wc-stc-tracking-file"><?php echo esc_html_x( 'Choose a CSV file from your computer:', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<input type="file" id="wc-stc-tracking-file" name="tracking_file" accept=".csv,.txt,.tsv,text/csv,text/plain" size="25" />
								<br>
								<?php /* translators: %s max file size */ ?>
								<small><?php echo esc_html( sprintf( _x( 'Maximum size: %s', 'shipments', 'shiptastic-for-woocommerce' ), size_format( wp_max_upload_size() ) ) ); ?></small>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wc-stc-tracking-notify"><?php echo esc_html_x( 'Notify customers', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<input type="hidden" name="notify" value="0" />
								<input type="checkbox" id="wc-stc-tracking-notify" name="notify" value="1" checked />
								<label for="wc-stc-tracking-notify"><?php echo esc_html_x( 'Send the shipping notification incl. tracking info to customers for shipments marked shipped.', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wc-stc-tracking-update-existing"><?php echo esc_html_x( 'Update shipped shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<input type="hidden" name="update_existing" value="0" />
								<input type="checkbox" id="wc-stc-tracking-update-existing" name="update_existing" value="1" />
								<label for="wc-stc-tracking-update-existing"><?php echo esc_html_x( 'Replace the tracking number of shipments shipped already (e.g. corrected by your carrier) without notifying customers again. Otherwise these lines are listed in the import log.', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
							</td>
						</tr>
						<?php if ( current_user_can( 'manage_woocommerce' ) ) : ?>
							<tr class="woocommerce-importer-advanced hidden">
								<th><label for="wc-stc-tracking-file-url"><?php echo esc_html_x( 'Alternatively, enter the path to a CSV file on your server:', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
								<td>
									<label for="wc-stc-tracking-file-url" class="woocommerce-importer-file-url-field-wrapper">
										<code><?php echo esc_html( ABSPATH ) . ' '; ?></code><input type="text" id="wc-stc-tracking-file-url" name="file_url" />
									</label>
								</td>
							</tr>
						<?php endif; ?>
						<tr class="woocommerce-importer-advanced hidden">
							<th><label for="wc-stc-tracking-delimiter"><?php echo esc_html_x( 'CSV Delimiter', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<select id="wc-stc-tracking-delimiter" name="delimiter">
									<option value=""><?php echo esc_html_x( 'Autodetect', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
									<?php foreach ( CsvImport::get_delimiters() as $delimiter => $label ) : ?>
										<option value="<?php echo esc_attr( "\t" === $delimiter ? 'tab' : $delimiter ); ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr class="woocommerce-importer-advanced hidden">
							<th><label for="wc-stc-tracking-map-preferences"><?php echo esc_html_x( 'Use previous column mapping preferences?', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<input type="hidden" name="map_preferences" value="0" />
								<input type="checkbox" id="wc-stc-tracking-map-preferences" name="map_preferences" value="1" checked />
							</td>
						</tr>
						<tr class="woocommerce-importer-advanced hidden">
							<th><label for="wc-stc-tracking-encoding"><?php echo esc_html_x( 'Character encoding of the file', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<?php if ( ! empty( $encodings ) ) : ?>
									<select id="wc-stc-tracking-encoding" name="encoding">
										<option value="" selected><?php echo esc_html_x( 'Autodetect', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
										<?php foreach ( $encodings as $encoding ) : ?>
											<option><?php echo esc_html( $encoding ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php else : ?>
									<div class="notice notice-warning inline"><p><?php echo esc_html_x( 'Your server does not support the mbstring PHP extension, so the file will be treated as UTF-8. Characters in other encodings may be removed.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p></div>
								<?php endif; ?>
							</td>
						</tr>
					</tbody>
				</table>
			</section>
			<script type="text/javascript">
				jQuery( function( $ ) {
					var $form   = $( '.wc-stc-tracking-import .woocommerce-importer' ).first(),
						$file   = $form.find( '#wc-stc-tracking-file' ),
						$url    = $form.find( '#wc-stc-tracking-file-url' ),
						$submit = $form.find( '.button-next' );

					$form.find( '.woocommerce-importer-toggle-advanced-options' ).on( 'click', function() {
						var $rows = $form.find( '.woocommerce-importer-advanced' );

						$rows.toggleClass( 'hidden' );
						$( this ).text( $rows.hasClass( 'hidden' ) ? $( this ).data( 'showtext' ) : $( this ).data( 'hidetext' ) );

						return false;
					} );

					function updateSubmit() {
						$submit.prop( 'disabled', ! ( $file.val() || '' ).trim() && ! ( $url.val() || '' ).trim() );
					}

					$file.on( 'change', updateSubmit );
					$url.on( 'input', updateSubmit );
					updateSubmit();
				} );
			</script>
			<div class="wc-actions">
				<a href="#" class="woocommerce-importer-toggle-advanced-options" data-hidetext="<?php echo esc_attr_x( 'Hide advanced options', 'shipments', 'shiptastic-for-woocommerce' ); ?>" data-showtext="<?php echo esc_attr_x( 'Show advanced options', 'shipments', 'shiptastic-for-woocommerce' ); ?>"><?php echo esc_html_x( 'Show advanced options', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<button type="submit" class="button button-primary button-next" disabled><?php echo esc_html_x( 'Continue', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
		</form>
		<?php
	}

	protected static function render_done( $result ) {
		$result = wp_parse_args(
			$result,
			array(
				'shipped' => 0,
				'updated' => 0,
				'skipped' => 0,
				'errors'  => array(),
				'file'    => '',
			)
		);
		$parts  = array();

		if ( $result['shipped'] > 0 ) {
			/* translators: %s number of shipments */
			$parts[] = sprintf( _nx( '%s shipment marked shipped', '%s shipments marked shipped', $result['shipped'], 'shipments', 'shiptastic-for-woocommerce' ), '<strong>' . number_format_i18n( $result['shipped'] ) . '</strong>' );
		}

		if ( $result['updated'] > 0 ) {
			/* translators: %s number of shipments */
			$parts[] = sprintf( _nx( '%s shipment updated', '%s shipments updated', $result['updated'], 'shipments', 'shiptastic-for-woocommerce' ), '<strong>' . number_format_i18n( $result['updated'] ) . '</strong>' );
		}

		if ( $result['skipped'] > 0 ) {
			/* translators: %s number of tracking numbers */
			$parts[] = sprintf( _nx( '%s tracking number was skipped (imported already)', '%s tracking numbers were skipped (imported already)', $result['skipped'], 'shipments', 'shiptastic-for-woocommerce' ), '<strong>' . number_format_i18n( $result['skipped'] ) . '</strong>' );
		}

		if ( ! empty( $result['errors'] ) ) {
			/* translators: %s number of lines */
			$parts[] = sprintf( _nx( 'Failed to import %s line', 'Failed to import %s lines', count( $result['errors'] ), 'shipments', 'shiptastic-for-woocommerce' ), '<strong>' . number_format_i18n( count( $result['errors'] ) ) . '</strong>' );
		}

		if ( ! empty( $result['file'] ) ) {
			/* translators: %s file name */
			$parts[] = sprintf( _x( 'File uploaded: %s', 'shipments', 'shiptastic-for-woocommerce' ), '<strong>' . esc_html( $result['file'] ) . '</strong>' );
		}
		?>
		<div class="wc-progress-form-content woocommerce-importer">
			<section class="woocommerce-importer-done">
				<?php echo wp_kses_post( _x( 'Import complete!', 'shipments', 'shiptastic-for-woocommerce' ) . ' ' . implode( '. ', $parts ) ); ?>
			</section>
			<?php if ( ! empty( $result['errors'] ) ) : ?>
				<details class="wc-importer-error-log" <?php echo 0 === $result['shipped'] ? 'open' : ''; ?>>
					<summary><?php echo esc_html_x( 'View import log', 'shipments', 'shiptastic-for-woocommerce' ); ?></summary>
					<table class="widefat wc-importer-error-log-table">
						<thead>
							<tr>
								<th><?php echo esc_html_x( 'Line', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
								<th><?php echo esc_html_x( 'Reason for failure', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $result['errors'] as $error ) : ?>
								<?php
								$line = '';

								if ( preg_match( '/^[^\d:]*(\d+):\s*(.*)$/u', $error, $matches ) ) {
									$line  = $matches[1];
									$error = $matches[2];
								}
								?>
								<tr>
									<th><code><?php echo esc_html( $line ); ?></code></th>
									<td><?php echo esc_html( $error ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>
			<div class="wc-actions">
				<a class="button wc-stc-tracking-import-cancel" href="<?php echo esc_url( self::get_url() ); ?>"><?php echo esc_html_x( 'Import another file', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-stc-shipments' ) ); ?>"><?php echo esc_html_x( 'View shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?></a>
			</div>
		</div>
		<?php
	}

	protected static function render_mapping( $file, $result ) {
		$options = self::get_options( $file );
		$args    = self::get_parse_args( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args    = array_merge( $args, array( 'delimiter' => '' !== $args['delimiter'] ? $args['delimiter'] : $options['delimiter'] ) );
		$parsed  = CsvImport::parse(
			self::get_file_content( $file ),
			array_merge(
				$args,
				array(
					'limit'    => 3,
					'encoding' => $options['encoding'],
				)
			)
		);
		$layout  = self::get_layout_key( $parsed['headers'], $parsed['columns'] );
		$saved   = $options['map_preferences'] ? self::get_saved_mapping( $layout ) : array();
		$mapping = ! empty( $saved ) && count( $saved ) === $parsed['columns'] ? $saved : CsvImport::guess_mapping( $parsed );
		$fields  = CsvImport::get_fields();
		?>
		<form id="wc-stc-tracking-import-preview" method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>" />
			<input type="hidden" name="step" value="mapping" />
		</form>
		<form class="wc-progress-form-content woocommerce-importer" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<header>
				<h2><?php echo esc_html_x( 'Map CSV fields to shipments', 'shipments', 'shiptastic-for-woocommerce' ); ?></h2>
				<?php /* translators: %s file name */ ?>
				<p><?php echo wp_kses_post( sprintf( _x( 'Select fields from %s to map against shipment fields, or to ignore during import. The order (or shipment) number and the tracking number are required.', 'shipments', 'shiptastic-for-woocommerce' ), '<strong>' . esc_html( $file['name'] ) . '</strong>' ) ); ?></p>
			</header>
			<section>
				<?php self::render_errors( $result ); ?>
				<table class="form-table woocommerce-importer-options wc-stc-tracking-import-options">
					<tbody>
						<tr>
							<th scope="row"><label for="wc-stc-tracking-delimiter"><?php echo esc_html_x( 'CSV Delimiter', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<select id="wc-stc-tracking-delimiter" name="delimiter" form="wc-stc-tracking-import-preview" onchange="this.form.submit()">
									<?php foreach ( CsvImport::get_delimiters() as $delimiter => $label ) : ?>
										<option value="<?php echo esc_attr( "\t" === $delimiter ? 'tab' : $delimiter ); ?>" <?php selected( $delimiter, $parsed['delimiter'] ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
								<button type="submit" class="button button-small" form="wc-stc-tracking-import-preview"><?php echo esc_html_x( 'Update preview', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wc-stc-tracking-has-header"><?php echo esc_html_x( 'Column names', 'shipments', 'shiptastic-for-woocommerce' ); ?></label></th>
							<td>
								<input type="hidden" name="has_header" value="no" form="wc-stc-tracking-import-preview" />
								<input type="checkbox" id="wc-stc-tracking-has-header" name="has_header" value="yes" form="wc-stc-tracking-import-preview" onchange="this.form.submit()" <?php checked( $parsed['has_header'] ); ?> />
								<label for="wc-stc-tracking-has-header"><?php echo esc_html_x( 'The first row contains column names', 'shipments', 'shiptastic-for-woocommerce' ); ?></label>
							</td>
						</tr>
					</tbody>
				</table>
			</section>
			<section class="wc-importer-mapping-table-wrapper">
				<table class="widefat wc-importer-mapping-table">
					<thead>
						<tr>
							<th><?php echo esc_html_x( 'Column name', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
							<th><?php echo esc_html_x( 'Map to field', 'shipments', 'shiptastic-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php for ( $index = 0; $index < $parsed['columns']; $index++ ) : ?>
							<?php
							$samples = array_values(
								array_filter(
									array_map(
										function ( $row ) use ( $index ) {
											return isset( $row[ $index ] ) ? $row[ $index ] : '';
										},
										$parsed['rows']
									),
									'strlen'
								)
							);
							$name    = $parsed['has_header'] && isset( $parsed['headers'][ $index ] ) && '' !== $parsed['headers'][ $index ] ? $parsed['headers'][ $index ] : '';
							?>
							<tr>
								<td class="wc-importer-mapping-table-name">
									<?php /* translators: %d column number */ ?>
									<?php echo esc_html( '' !== $name ? $name : sprintf( _x( 'Column %d', 'shipments', 'shiptastic-for-woocommerce' ), $index + 1 ) ); ?>
									<?php if ( ! empty( $samples ) ) : ?>
										<span class="description"><?php echo esc_html_x( 'Sample:', 'shipments', 'shiptastic-for-woocommerce' ); ?> <code><?php echo esc_html( wp_html_excerpt( $samples[0], 60, '…' ) ); ?></code></span>
									<?php endif; ?>
								</td>
								<td class="wc-importer-mapping-table-field">
									<select name="mapping[<?php echo esc_attr( $index ); ?>]">
										<option value=""><?php echo esc_html_x( 'Do not import', 'shipments', 'shiptastic-for-woocommerce' ); ?></option>
										<option value="" disabled>--------------</option>
										<?php foreach ( $fields as $field => $label ) : ?>
											<option value="<?php echo esc_attr( $field ); ?>" <?php selected( isset( $mapping[ $index ] ) ? $mapping[ $index ] : '', $field ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endfor; ?>
					</tbody>
				</table>
			</section>
			<section>
				<p class="description wc-stc-tracking-import-hint"><?php echo esc_html_x( 'Shipping providers are matched by name or title (e.g. "UPS", "usps", "Royal Mail"), unknown providers are stored by title. Dates are read in common formats (e.g. 2026-12-01, 01.12.2026, 12/01/2026).', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			</section>
			<div class="wc-actions">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::RUN_ACTION ); ?>" />
				<input type="hidden" name="delimiter" value="<?php echo esc_attr( "\t" === $parsed['delimiter'] ? 'tab' : $parsed['delimiter'] ); ?>" />
				<input type="hidden" name="has_header" value="<?php echo esc_attr( $parsed['has_header'] ? 'yes' : 'no' ); ?>" />
				<?php wp_nonce_field( self::RUN_ACTION ); ?>
				<button type="submit" class="button wc-stc-tracking-import-cancel" name="cancel" value="1" formnovalidate><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
				<button type="submit" class="button button-primary button-next"><?php echo esc_html_x( 'Run the importer', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * Step 1: keeps the uploaded file (protected upload dir) and continues with the column mapping.
	 */
	public static function handle() {
		if ( ! current_user_can( 'edit_others_shop_orders' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_POST['_wpnonce'] ) ), self::ACTION ) ) {
			wp_die( '', 403 );
		}

		$tmp_name   = isset( $_FILES['tracking_file']['tmp_name'] ) ? wc_clean( wp_unslash( $_FILES['tracking_file']['tmp_name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$name       = isset( $_FILES['tracking_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['tracking_file']['name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file_url   = isset( $_POST['file_url'] ) && current_user_can( 'manage_woocommerce' ) ? trim( wc_clean( wp_unslash( $_POST['file_url'] ) ) ) : '';
		$encoding   = isset( $_POST['encoding'] ) ? wc_clean( wp_unslash( $_POST['encoding'] ) ) : '';
		$delimiters = self::get_parse_args( $_POST );
		$options    = array(
			'notify'          => ! isset( $_POST['notify'] ) || wc_string_to_bool( wc_clean( wp_unslash( $_POST['notify'] ) ) ),
			'update_existing' => isset( $_POST['update_existing'] ) && wc_string_to_bool( wc_clean( wp_unslash( $_POST['update_existing'] ) ) ),
			'map_preferences' => ! isset( $_POST['map_preferences'] ) || wc_string_to_bool( wc_clean( wp_unslash( $_POST['map_preferences'] ) ) ),
			'delimiter'       => $delimiters['delimiter'],
			'encoding'        => in_array( $encoding, CsvImport::get_encodings(), true ) ? $encoding : '',
		);
		$dir        = self::get_import_dir();
		$source     = '';

		self::delete_uploaded_file();

		if ( $tmp_name && is_uploaded_file( $tmp_name ) ) {
			$source = $tmp_name;
		} elseif ( '' !== $file_url ) {
			// A file on the server (within the WordPress directory), like the WooCommerce product importer.
			$path = realpath( ABSPATH . ltrim( $file_url, '/\\' ) );
			$root = realpath( ABSPATH );

			if ( $path && $root && 0 === strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $root ) ) ) && is_file( $path ) && is_readable( $path ) ) {
				$source = $path;
				$name   = sanitize_file_name( wp_basename( $path ) );
			}
		}

		if ( ! $source || ! in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), array( 'csv', 'txt', 'tsv' ), true ) || ! wp_mkdir_p( $dir ) ) {
			set_transient( self::get_result_key(), array( 'errors' => array( _x( 'Please choose a CSV file (.csv, .txt or .tsv).', 'shipments', 'shiptastic-for-woocommerce' ) ) ), HOUR_IN_SECONDS );
			wp_safe_redirect( self::get_url() );
			exit;
		}

		// Files left behind (imports not finished).
		foreach ( (array) glob( trailingslashit( $dir ) . '*.csv' ) as $stale ) {
			if ( $stale && filemtime( $stale ) < time() - DAY_IN_SECONDS ) {
				wp_delete_file( $stale );
			}
		}

		$file = trailingslashit( $dir ) . wp_generate_password( 24, false ) . '.csv';

		$saved = $source === $tmp_name ? move_uploaded_file( $tmp_name, $file ) : copy( $source, $file ); // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found,WordPress.WP.AlternativeFunctions

		if ( ! $saved ) {
			set_transient( self::get_result_key(), array( 'errors' => array( _x( 'The file could not be saved.', 'shipments', 'shiptastic-for-woocommerce' ) ) ), HOUR_IN_SECONDS );
			wp_safe_redirect( self::get_url() );
			exit;
		}

		set_transient(
			self::get_file_key(),
			array(
				'file'    => $file,
				'name'    => $name,
				'options' => $options,
			),
			DAY_IN_SECONDS
		);

		wp_safe_redirect( add_query_arg( 'step', 'mapping', self::get_url() ) );
		exit;
	}

	/**
	 * Step 2: imports the file with the columns assigned.
	 */
	public static function handle_run() {
		if ( ! current_user_can( 'edit_others_shop_orders' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_POST['_wpnonce'] ) ), self::RUN_ACTION ) ) {
			wp_die( '', 403 );
		}

		$file = self::get_uploaded_file();

		if ( isset( $_POST['cancel'] ) || ! $file ) {
			self::delete_uploaded_file();
			wp_safe_redirect( self::get_url() );
			exit;
		}

		$args    = self::get_parse_args( $_POST );
		$fields  = CsvImport::get_fields();
		$mapping = array();

		foreach ( isset( $_POST['mapping'] ) ? (array) wc_clean( wp_unslash( $_POST['mapping'] ) ) : array() as $index => $field ) {
			$mapping[ absint( $index ) ] = array_key_exists( $field, $fields ) ? $field : '';
		}

		$options = self::get_options( $file );
		$content = self::get_file_content( $file );
		$args    = array_merge( $args, array( 'encoding' => $options['encoding'] ) );
		$parsed  = CsvImport::parse( $content, array_merge( $args, array( 'limit' => 1 ) ) );
		$result  = CsvImport::import(
			$content,
			array_merge(
				$args,
				array(
					'mapping'         => $mapping,
					'notify'          => $options['notify'],
					'update_existing' => $options['update_existing'],
				)
			)
		);

		// The mapping is missing required columns: back to the mapping.
		if ( ! empty( $result['mapping_error'] ) ) {
			set_transient( self::get_result_key(), $result, HOUR_IN_SECONDS );
			wp_safe_redirect( add_query_arg( 'step', 'mapping', self::get_url() ) );
			exit;
		}

		self::save_mapping( self::get_layout_key( $parsed['headers'], $parsed['columns'] ), $mapping );
		self::delete_uploaded_file();

		$result['file'] = $file['name'];

		set_transient( self::get_result_key(), $result, HOUR_IN_SECONDS );

		wp_safe_redirect( add_query_arg( 'step', 'done', self::get_url() ) );
		exit;
	}

	/**
	 * @param string $content CSV content.
	 * @param array $args See CsvImport::import().
	 *
	 * @return array shipped (count), skipped, errors (messages per line)
	 */
	public static function import( $content, $args = array() ) {
		return CsvImport::import( $content, $args );
	}
}
