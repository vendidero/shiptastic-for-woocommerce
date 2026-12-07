<?php
/**
 * Settings of the app which are not specific to a workflow (AppSettings, settings.js): opened via the gear of the
 * overview header (managers), a dialog on larger screens, a sheet on phones. Fields are grouped by section (toggles
 * and choices).
 */
defined( 'ABSPATH' ) || exit;

$settings_fields = \Vendidero\Shiptastic\BulkFulfillments\AppSettings::get_fields();
?>
<div class="stc-sheet stc-settings-sheet" role="dialog" data-wp-class--is-dirty="state.settingsSheet.dirty" aria-modal="true" aria-labelledby="stc-settings-title" data-wp-bind--hidden="!state.settingsSheet.open">
	<div class="stc-sheet-backdrop" data-wp-on--click="actions.settings.close"></div>
	<div class="stc-sheet-panel">
		<header class="stc-sheet-header">
			<h2 id="stc-settings-title" class="stc-sheet-title"><?php echo esc_html_x( 'Settings', 'shipments', 'shiptastic-for-woocommerce' ); ?></h2>
			<button type="button" class="stc-icon-button stc-sheet-close" data-stc-sheet-close data-wp-on--click="actions.settings.close" aria-label="<?php echo esc_attr_x( 'Close', 'shipments', 'shiptastic-for-woocommerce' ); ?>">&times;</button>
		</header>

		<div class="stc-sheet-body">
			<p class="stc-hint stc-settings-intro"><?php echo esc_html_x( 'These settings apply to all users of the app and all workflows.', 'shipments', 'shiptastic-for-woocommerce' ); ?></p>
			<div class="stc-step-error" role="alert" data-wp-bind--hidden="!state.settingsSheet.error">
				<p data-wp-text="state.settingsSheet.error"></p>
			</div>

			<?php foreach ( \Vendidero\Shiptastic\BulkFulfillments\AppSettings::get_sections() as $section_id => $section ) : ?>
				<?php
				$section_fields = array_filter(
					$settings_fields,
					function ( $field ) use ( $section_id ) {
						return $field['section'] === $section_id;
					}
				);

				if ( empty( $section_fields ) ) {
					continue;
				}
				?>
				<section class="stc-settings-section">
					<h3 class="stc-section-title"><?php echo esc_html( $section['title'] ); ?></h3>
					<ul class="stc-settings-list">
						<?php foreach ( $section_fields as $field_id => $field ) : ?>
							<?php
							$field_dom_id  = 'stc-setting-' . sanitize_html_class( $field_id );
							$field_context = array(
								'setting' => $field_id,
								'depends' => $field['depends'],
							);
							?>
							<li class="stc-settings-row is-<?php echo esc_attr( $field['type'] ); ?>" data-wp-context='<?php echo wp_json_encode( $field_context ); ?>' data-wp-bind--hidden="state.settingsForm.isHidden">
								<?php if ( 'toggle' === $field['type'] ) : ?>
									<label class="stc-settings-label" for="<?php echo esc_attr( $field_dom_id ); ?>">
										<span class="stc-settings-title"><?php echo esc_html( $field['title'] ); ?></span>
										<?php if ( ! empty( $field['description'] ) ) : ?>
											<span class="stc-hint"><?php echo esc_html( $field['description'] ); ?></span>
										<?php endif; ?>
									</label>
									<input type="checkbox" role="switch" class="stc-switch" id="<?php echo esc_attr( $field_dom_id ); ?>" data-wp-bind--checked="state.settingsForm.isChecked" data-wp-on--change="actions.settings.setToggle" />
								<?php else : ?>
									<span class="stc-settings-label" id="<?php echo esc_attr( $field_dom_id ); ?>">
										<span class="stc-settings-title"><?php echo esc_html( $field['title'] ); ?></span>
										<?php if ( ! empty( $field['description'] ) ) : ?>
											<span class="stc-hint"><?php echo esc_html( $field['description'] ); ?></span>
										<?php endif; ?>
									</span>
									<div class="stc-segmented" role="radiogroup" aria-labelledby="<?php echo esc_attr( $field_dom_id ); ?>">
										<?php foreach ( $field['options'] as $option_value => $option_label ) : ?>
											<label data-wp-context='<?php echo wp_json_encode( array( 'choice' => (string) $option_value ) ); ?>'>
												<input type="radio" name="<?php echo esc_attr( $field_dom_id ); ?>" value="<?php echo esc_attr( $option_value ); ?>" data-wp-bind--checked="state.settingsForm.isSelected" data-wp-on--change="actions.settings.setChoice" />
												<span><?php echo esc_html( $option_label ); ?></span>
											</label>
										<?php endforeach; ?>
									</div>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
					<?php if ( ! empty( $section['description'] ) ) : ?>
						<p class="stc-hint stc-settings-footnote"><?php echo esc_html( $section['description'] ); ?></p>
					<?php endif; ?>
				</section>
			<?php endforeach; ?>

			<?php
			/**
			 * Action to output additional content within the settings of the fulfillment app.
			 *
			 * @package Vendidero/Shiptastic
			 */
			do_action( 'woocommerce_shiptastic_fulfillment_app_settings_after' );
			?>
		</div>

		<footer class="stc-sheet-footer">
			<button type="button" class="stc-button stc-sheet-cancel" data-wp-on--click="actions.settings.close"><?php echo esc_html_x( 'Cancel', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
			<button type="button" class="stc-button is-primary is-large" data-wp-on--click="actions.settings.save" data-wp-bind--disabled="!state.settingsForm.canSave"><?php echo esc_html_x( 'Save settings', 'shipments', 'shiptastic-for-woocommerce' ); ?></button>
		</footer>
	</div>
</div>
