<?php

namespace Vendidero\Shiptastic\Admin\Tabs;

use Vendidero\Shiptastic\Admin\Settings;
use Vendidero\Shiptastic\Admin\Tutorial;
use Vendidero\Shiptastic\Package;

class General extends Tab {

	public function get_description() {
		return _x( 'Configure when and how to create shipments and manage your addresses.', 'shipments', 'shiptastic-for-woocommerce' );
	}

	public function get_label() {
		return _x( 'General', 'shipments', 'shiptastic-for-woocommerce' );
	}

	public function get_name() {
		return 'general';
	}

	public function get_sections() {
		$sections = array(
			''                     => _x( 'General', 'shipments', 'shiptastic-for-woocommerce' ),
			'automation'           => _x( 'Automation', 'shipments', 'shiptastic-for-woocommerce' ),
			'return'               => _x( 'Returns', 'shipments', 'shiptastic-for-woocommerce' ),
			'inbound'              => _x( 'Sent in by customers', 'shipments', 'shiptastic-for-woocommerce' ),
			'business_information' => _x( 'Business Information', 'shipments', 'shiptastic-for-woocommerce' ),
		);

		return $sections;
	}

	public function get_section_description( $section ) {
		return '';
	}

	public function get_pointers() {
		$current_section = $this->get_current_section();
		$pointers        = array();

		if ( '' === $current_section ) {
			$next_url = Tutorial::get_tutorial_url( 'general', 'automation' );

			$pointers = array(
				'pointers' => array(
					'default' => array(
						'target'       => '#woocommerce_shiptastic_notify_enable-toggle',
						'next'         => '',
						'next_url'     => $next_url,
						'next_trigger' => array(),
						'options'      => array(
							'content'  => '<h3>' . esc_html_x( 'E-Mail Notification', 'shipments', 'shiptastic-for-woocommerce' ) . '</h3><p>' . esc_html_x( 'By enabling this option customers receive an email notification as soon as a shipment is marked as shipped.', 'shipments', 'shiptastic-for-woocommerce' ) . '</p>',
							'position' => array(
								'edge'  => 'left',
								'align' => 'left',
							),
						),
					),
				),
			);
		} elseif ( 'automation' === $current_section ) {
			$next_url = Tutorial::get_tutorial_url( 'general', 'return' );

			$pointers = array(
				'pointers' => array(
					'auto' => array(
						'target'       => '#woocommerce_shiptastic_auto_enable-toggle',
						'next'         => '',
						'next_url'     => $next_url,
						'next_trigger' => array(),
						'options'      => array(
							'content'  => '<h3>' . esc_html_x( 'Automation', 'shipments', 'shiptastic-for-woocommerce' ) . '</h3><p>' . esc_html_x( 'Decide whether you want to automatically create shipments to orders reaching a specific status. You can always adjust your shipments by manually editing the shipment within the edit order screen.', 'shipments', 'shiptastic-for-woocommerce' ) . '</p>',
							'position' => array(
								'edge'  => 'left',
								'align' => 'left',
							),
						),
					),
				),
			);
		} elseif ( 'return' === $current_section ) {
			$next_url = Tutorial::get_tutorial_url( 'general', 'business_information' );

			$pointers = array(
				'pointers' => array(
					'returns' => array(
						'target'       => '#shipments_return_options-description',
						'next'         => '',
						'next_url'     => $next_url,
						'next_trigger' => array(),
						'options'      => array(
							'content'  => '<h3>' . esc_html_x( 'Returns', 'shipments', 'shiptastic-for-woocommerce' ) . '</h3><p>' . wp_kses_post( _x( 'Minimize manual work while handling customer returns. Learn more about returns within our <a target="_blank" href="https://vendidero.com/doc/shiptastic/manage-returns">docs</a>.', 'shipments', 'shiptastic-for-woocommerce' ) ) . '</p>',
							'position' => array(
								'edge'  => 'top',
								'align' => 'top',
							),
						),
					),
				),
			);
		} elseif ( 'business_information' === $current_section ) {
			$next_url = Tutorial::get_tutorial_url( 'shipping_provider' );

			$pointers = array(
				'pointers' => array(
					'returns' => array(
						'target'       => '#woocommerce_shiptastic_shipper_address_first_name',
						'next'         => '',
						'next_url'     => $next_url,
						'next_trigger' => array(),
						'options'      => array(
							'content'  => '<h3>' . esc_html_x( 'Shipper Address', 'shipments', 'shiptastic-for-woocommerce' ) . '</h3><p>' . _x( 'Make sure to keep your business information up-to-date as the data will be used within labels and returns.', 'shipments', 'shiptastic-for-woocommerce' ) . '</p>',
							'position' => array(
								'edge'  => 'top',
								'align' => 'top',
							),
						),
					),
				),
			);
		}

		return $pointers;
	}

	public static function get_address_label_by_prop( $prop, $type = 'shipper' ) {
		$label  = '';
		$fields = wc_stc_get_shipment_setting_default_address_fields( $type );

		if ( array_key_exists( $prop, $fields ) ) {
			$label = $fields[ $prop ];
		}

		return $label;
	}

	protected static function get_address_field_type_by_prop( $prop ) {
		$type = 'text';

		if ( 'country' === $prop ) {
			$type = 'shipments_country_select';
		}

		return $type;
	}

	protected static function get_address_desc_by_prop( $prop ) {
		$desc = false;

		if ( 'customs_reference_number' === $prop ) {
			$base_country = \Vendidero\Shiptastic\Package::get_base_country();

			if ( 'US' === $base_country ) {
				$desc = _x( 'Your customs reference number, e.g. your EIN (Employer Identification Number) as exporter.', 'shipments', 'shiptastic-for-woocommerce' );
			} elseif ( 'GB' === $base_country ) {
				$desc = _x( 'Your customs reference number, e.g. your EORI number (starting with GB, or XI for Northern Ireland).', 'shipments', 'shiptastic-for-woocommerce' );
			} elseif ( 'CA' === $base_country ) {
				$desc = _x( 'Your customs reference number, e.g. your CRA business number (BN) as exporter.', 'shipments', 'shiptastic-for-woocommerce' );
			} else {
				$desc = _x( 'Your customs reference number, e.g. EORI number', 'shipments', 'shiptastic-for-woocommerce' );
			}
		} elseif ( 'customs_uk_vat_id' === $prop ) {
			$desc = _x( 'Your UK VAT ID, e.g. for UK exports <= 135 GBP.', 'shipments', 'shiptastic-for-woocommerce' );
		}

		return $desc;
	}

	protected static function get_address_fields_to_skip() {
		$skip = array( 'state', 'street', 'street_number', 'full_name' );

		// The EU VAT ID is relevant for shops based within the EU, Monaco or the UK (incl. Northern Ireland) only.
		if ( function_exists( 'WC' ) && WC()->countries ) {
			$base_country = \Vendidero\Shiptastic\Package::get_base_country();

			if ( ! in_array( $base_country, array_merge( WC()->countries->get_european_union_countries(), array( 'GB', 'MC' ) ), true ) ) {
				$skip[] = 'vat_id';
			}
		}

		return $skip;
	}

	protected function get_business_information_settings() {
		$shipper_fields = wc_stc_get_shipment_setting_address_fields( 'shipper' );
		$return_fields  = wc_stc_get_shipment_setting_address_fields( 'return' );

		$settings = array(
			array(
				'title' => _x( 'Shipper Address', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'shipments_shipper_address',
			),
		);

		foreach ( $shipper_fields as $field => $value ) {
			if ( in_array( $field, $this->get_address_fields_to_skip(), true ) ) {
				continue;
			}

			$settings = array_merge(
				$settings,
				array(
					array(
						'title'        => $this->get_address_label_by_prop( $field ),
						'type'         => $this->get_address_field_type_by_prop( $field ),
						'id'           => "woocommerce_shiptastic_shipper_address_{$field}",
						'default'      => 'country' === $field ? $value . ':' . $shipper_fields['state'] : $value,
						'desc_tip'     => $this->get_address_desc_by_prop( $field ),
						'skip_install' => true,
					),
				)
			);
		}

		$settings = array_merge(
			$settings,
			array(
				array(
					'type' => 'sectionend',
					'id'   => 'shipments_shipper_address',
				),
				array(
					'title' => _x( 'Return Address', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'  => 'title',
					'id'    => 'shipments_return_address',
				),
				array(
					'title'   => _x( 'Alternate return?', 'shipments', 'shiptastic-for-woocommerce' ),
					'desc'    => _x( 'Optionally configure a separate return address', 'shipments', 'shiptastic-for-woocommerce' ),
					'id'      => 'woocommerce_shiptastic_use_alternate_return',
					'default' => ! empty( get_option( 'woocommerce_shiptastic_return_address_address_1', '' ) ) ? 'yes' : 'no',
					'type'    => 'shiptastic_toggle',
				),
			)
		);

		foreach ( $return_fields as $field => $value ) {
			if ( in_array( $field, $this->get_address_fields_to_skip(), true ) ) {
				continue;
			}

			$settings = array_merge(
				$settings,
				array(
					array(
						'title'             => $this->get_address_label_by_prop( $field ),
						'type'              => $this->get_address_field_type_by_prop( $field ),
						'id'                => "woocommerce_shiptastic_return_address_{$field}",
						'default'           => 'country' === $field ? $value . ':' . $return_fields['state'] : $value,
						'desc_tip'          => $this->get_address_desc_by_prop( $field ),
						'skip_install'      => true,
						'custom_attributes' => array(
							'data-show_if_woocommerce_shiptastic_use_alternate_return' => '',
						),
					),
				)
			);
		}

		$settings = array_merge(
			$settings,
			array(
				array(
					'type' => 'sectionend',
					'id'   => 'shipments_shipper_address',
				),
				array(
					'title' => _x( 'Bank account', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'  => 'title',
					'desc'  => _x( 'Used by shipping providers that pay out collected cash-on-delivery amounts (e.g. Nachnahme).', 'shipments', 'shiptastic-for-woocommerce' ),
					'id'    => 'shipments_bank_account',
				),
				array(
					'title'        => _x( 'Account holder', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'         => 'text',
					'id'           => 'woocommerce_shiptastic_bank_account_holder',
					'default'      => '',
					'skip_install' => true,
				),
				array(
					'title'        => _x( 'IBAN', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'         => 'text',
					'id'           => 'woocommerce_shiptastic_bank_account_iban',
					'default'      => '',
					'skip_install' => true,
				),
				array(
					'title'        => _x( 'BIC', 'shipments', 'shiptastic-for-woocommerce' ),
					'type'         => 'text',
					'id'           => 'woocommerce_shiptastic_bank_account_bic',
					'default'      => '',
					'skip_install' => true,
				),
				array(
					'type' => 'sectionend',
					'id'   => 'shipments_bank_account',
				),
			)
		);

		return $settings;
	}

	protected function after_save( $settings, $current_section = '' ) {
		parent::after_save( $settings, $current_section );

		if ( 'business_information' === $current_section ) {
			$original_address_1 = get_option( 'woocommerce_shiptastic_shipper_address_address_1', '' );

			/**
			 * Make sure that first address field has a space between street name and house number in EU.
			 */
			if ( ! empty( $original_address_1 ) && Package::base_country_belongs_to_eu_customs_area() ) {
				$parts = wc_stc_split_shipment_street( $original_address_1 );

				if ( '' !== $parts['number'] && ! empty( $parts['street'] ) ) {
					$formatted_address_1 = trim( str_replace( $parts['street'], ' ' . $parts['street'] . ' ', $original_address_1 ) ); // replace the street name tailored with whitespace
					$formatted_address_1 = preg_replace( '/\s+/', ' ', $formatted_address_1 ); // Remove duplicate whitespace

					if ( $formatted_address_1 !== $original_address_1 ) {
						\WC_Admin_Settings::add_error( _x( 'Please check the first address field - it looks like there\'s a space missing between the street name and the house number.', 'shipments', 'shiptastic-for-woocommerce' ) );
					}
				}
			}

			if ( ! isset( $_POST['woocommerce_shiptastic_use_alternate_return'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$return_fields = wc_stc_get_shipment_setting_address_fields( 'return' );

				foreach ( $return_fields as $field => $value ) {
					if ( in_array( $field, $this->get_address_fields_to_skip(), true ) ) {
						continue;
					}

					delete_option( "woocommerce_shiptastic_return_address_{$field}" );
				}
			}
		}
	}

	protected function get_automation_settings() {
		$statuses = array_diff_key( wc_stc_get_shipment_statuses(), array_flip( array( 'requested', 'checked', 'on-hold' ) ) );

		$settings = array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'shipments_auto_options',
			),

			array(
				'title'   => _x( 'Enable', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Automatically create shipments for orders.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'      => 'woocommerce_shiptastic_auto_enable',
				'default' => 'yes',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'             => _x( 'Order statuses', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Create shipments as soon as the order reaches one of the following status(es).', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_auto_statuses',
				'default'           => array( 'wc-processing', 'wc-on-hold' ),
				'class'             => 'wc-enhanced-select-nostd',
				'options'           => wc_get_order_statuses(),
				'type'              => 'multiselect',
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_auto_enable' => '',
					'data-placeholder' => _x( 'On new order creation', 'shipments', 'shiptastic-for-woocommerce' ),
				),
			),

			array(
				'title'             => _x( 'Default status', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Choose a default status for the automatically created shipment.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_auto_default_status',
				'default'           => 'processing',
				'class'             => 'wc-enhanced-select',
				'options'           => $statuses,
				'type'              => 'select',
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_auto_enable' => '',
				),
			),

			array(
				'title'   => _x( 'Update status', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Mark order as completed after order is fully shipped.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'This option will automatically update the order status to completed as soon as all required shipments have been marked as shipped.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_auto_order_shipped_completed_enable',
				'default' => 'no',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'   => _x( 'Mark as shipped', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Mark shipments as shipped after order completion.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'This option will automatically update contained shipments to shipped (if possible, e.g. not yet delivered) as soon as the order was marked as completed.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_auto_order_completed_shipped_enable',
				'default' => 'no',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'type' => 'sectionend',
				'id'   => 'shipments_auto_options',
			),
		);

		return $settings;
	}

	/**
	 * Items customers send in before the order is fulfilled, e.g. for repair or buy-back (see InboundShipment).
	 *
	 * @return array
	 */
	protected function get_inbound_settings() {
		$statuses = array_diff_key( wc_stc_get_shipment_statuses(), array_flip( array( 'requested', 'rejected', 'deleted', 'shipped', 'delivered', 'checked', 'on-hold', 'ready-for-shipping' ) ) );

		return array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'shipments_inbound_options',
				'desc'  => _x( 'Products may be sent in by customers first, e.g. a device for repair which is sent back once received or an item you buy from the customer (buy-back, trade-in). Choose whether a product is sent in within the general product data.', 'shipments', 'shiptastic-for-woocommerce' ),
			),

			array(
				'title'   => _x( 'Create automatically', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Automatically create inbound shipments for items customers send in.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'Labels for inbound shipments (return labels or regular labels, depending on your shipping service provider) are created based on the inbound label settings and automation of your shipping service provider.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_inbound_auto_enable',
				'default' => 'yes',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'             => _x( 'Order statuses', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Create inbound shipments as soon as the order reaches one of the following status(es).', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_inbound_auto_statuses',
				'default'           => array( 'wc-processing' ),
				'class'             => 'wc-enhanced-select-nostd',
				'options'           => wc_get_order_statuses(),
				'type'              => 'multiselect',
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_inbound_auto_enable' => '',
				),
			),

			array(
				'title'             => _x( 'Default status', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Choose a default status for automatically created inbound shipments.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_inbound_auto_default_status',
				'default'           => 'processing',
				'class'             => 'wc-enhanced-select',
				'options'           => $statuses,
				'type'              => 'select',
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_inbound_auto_enable' => '',
				),
			),

			array(
				'title'    => _x( 'Other items', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip' => _x( 'Items ordered along with items sent in and sent back afterwards, e.g. a screen protector ordered along with a repair.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'       => 'woocommerce_shiptastic_inbound_ship_other_items',
				'default'  => 'together',
				'class'    => 'wc-enhanced-select',
				'options'  => array(
					'together'    => _x( 'Ship together with the items sent back', 'shipments', 'shiptastic-for-woocommerce' ),
					'immediately' => _x( 'Ship right away', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				'type'     => 'select',
			),

			array(
				'title'    => _x( 'Send back', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip' => _x( 'Choose when to create the shipment sending items back to the customer, e.g. a repaired device.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'       => 'woocommerce_shiptastic_inbound_send_back',
				'default'  => 'received',
				'class'    => 'wc-enhanced-select',
				'options'  => array(
					'received' => _x( 'Once the items are received', 'shipments', 'shiptastic-for-woocommerce' ),
					'status'   => _x( 'Once the order reaches a status', 'shipments', 'shiptastic-for-woocommerce' ),
					'manual'   => _x( 'Manually', 'shipments', 'shiptastic-for-woocommerce' ),
				),
				'type'     => 'select',
			),

			array(
				'title'    => _x( 'Send back on order statuses', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip' => _x( 'Create the shipment sending items back as soon as the order reaches one of the following status(es), e.g. a custom status for repaired orders. Only items received are shipped.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'       => 'woocommerce_shiptastic_inbound_send_back_statuses',
				'default'  => array(),
				'class'    => 'wc-enhanced-select-nostd',
				'options'  => wc_get_order_statuses(),
				'type'     => 'multiselect',
			),

			array(
				'title'       => _x( 'Instructions', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'        => '<div class="wc-shiptastic-additional-desc">' . _x( 'Explain to your customers how to send in their items, e.g. how to pack a device for repair. Shown within the email asking to send in the items and the customer account. Leave empty to use the return instructions of the shipping service provider.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'          => 'woocommerce_shiptastic_inbound_instructions',
				'placeholder' => '',
				'default'     => '',
				'type'        => 'textarea',
				'css'         => 'width: 100%; min-height: 60px; margin-top: 1em;',
			),

			array(
				'type' => 'sectionend',
				'id'   => 'shipments_inbound_options',
			),
		);
	}

	protected function get_return_settings() {
		$settings = array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'shipments_return_options',
				'desc'  => sprintf( _x( 'Returns can be added manually by the shop manager or by the customer. Choose what suits you best by adjusting your <a href="%s">shipping service provider settings</a>.', 'shipments', 'shiptastic-for-woocommerce' ), esc_url( Settings::get_settings_url( 'shipping_provider' ) ) ),
			),

			array(
				'type' => 'shipment_return_reasons',
			),

			array(
				'title'   => _x( 'Days to return', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => '<div class="wc-shiptastic-additional-desc">' . sprintf( _x( 'In case one of your <a href="%s">shipping service providers</a> supports returns added by customers you might want to limit the number of days a customer is allowed to add returns to an order. The days are counted starting with the date the order was shipped, completed or created (by checking for existance in this order).', 'shipments', 'shiptastic-for-woocommerce' ), esc_url( Settings::get_settings_url( 'shipping_provider' ) ) ) . '</div>',
				'css'     => 'max-width: 60px;',
				'type'    => 'number',
				'id'      => 'woocommerce_shiptastic_customer_return_open_days',
				'default' => '14',
			),

			array(
				'title'   => _x( 'Self-arranged', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Allow self-arranged returns which are free of charge.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . sprintf( _x( 'Allow customers to return items on their own and at no cost using a shipping carrier of their choice.', 'shipments', 'shiptastic-for-woocommerce' ), '<code>[shiptastic_return_request_form]</code>' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_allow_customer_self_arranged_returns',
				'default' => 'yes',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'       => _x( 'Self-arranged return instructions', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'        => '<div class="wc-shiptastic-additional-desc">' . _x( 'Provide your customer with instructions on how to handle self-arranged returns after a return request has been confirmed e.g. explain how to prepare the shipment for return.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'          => 'woocommerce_shiptastic_customer_self_arranged_return_instructions',
				'placeholder' => '',
				'default'     => '',
				'type'        => 'textarea',
				'css'         => 'width: 100%; min-height: 60px; margin-top: 1em;',
			),

			array(
				'type' => 'sectionend',
				'id'   => 'shipments_return_options',
			),

			array(
				'title' => _x( 'Receiving', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'title',
				'id'    => 'shipments_receiving_options',
				'desc'  => _x( 'Returns arriving at your warehouse are checked within the receiving tab of the fulfillment app: items OK, damaged or missing. Returns needing a decision are put on hold and decided on within the order.', 'shipments', 'shiptastic-for-woocommerce' ),
			),

			array(
				'title'   => _x( 'Restock', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Restock units checked as OK by default.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'Damaged units are never restocked. Units are restocked only once, also in case the return is refunded afterwards.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_receiving_restock',
				'default' => 'yes',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'   => _x( 'Automatic refund', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Refund checked returns automatically.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'Returns checked within the fulfillment app (incl. returns put on hold once decided on) are refunded via the payment method in the background. Payment methods not supporting automatic refunds are refunded manually as before. Return costs are deducted.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_receiving_auto_refund',
				'default' => 'no',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'             => _x( 'Up to', 'shipments-auto-refund-limit', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Refund returns automatically up to this amount only, larger returns are refunded manually. Leave empty for no limit.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_receiving_auto_refund_max',
				'default'           => '',
				'type'              => 'text',
				'css'               => 'max-width: 120px;',
				'placeholder'       => _x( 'No limit', 'shipments-auto-refund-limit', 'shiptastic-for-woocommerce' ),
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_receiving_auto_refund' => '',
				),
			),

			array(
				'title'             => _x( 'Remind after', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
				'desc'              => _x( 'days', 'shipments-receiving', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'Items missing within a checked parcel stay expected. Remind customers of them by email after this number of days. 0 disables reminders.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'                => 'woocommerce_shiptastic_receiving_reminder_days',
				'default'           => '0',
				'type'              => 'number',
				'css'               => 'max-width: 80px;',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),

			array(
				'title'             => _x( 'Mark as not returned after', 'shipments-receiving', 'shiptastic-for-woocommerce' ),
				'desc'              => _x( 'days', 'shipments-receiving', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . _x( 'Missing items still not arrived this number of days after the reminder (or after checking, without reminders) are marked as not returned: they are not refunded and returnable again. 0 keeps them expected.', 'shipments', 'shiptastic-for-woocommerce' ) . '</div>',
				'id'                => 'woocommerce_shiptastic_receiving_close_days',
				'default'           => '0',
				'type'              => 'number',
				'css'               => 'max-width: 80px;',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),

			array(
				'type' => 'sectionend',
				'id'   => 'shipments_receiving_options',
			),
		);

		return $settings;
	}

	protected function get_general_settings() {
		$settings = array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'shipments_options',
			),

			array(
				'title'   => _x( 'Notification', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Send shipping notification to customers.', 'shipments', 'shiptastic-for-woocommerce' ) . '<div class="wc-shiptastic-additional-desc">' . sprintf( _x( 'Notify customers by email as soon as a shipment is marked as shipped. %s the notification email.', 'shipments', 'shiptastic-for-woocommerce' ), '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=email&section=wc_stc_email_customer_shipment' ) ) . '" target="_blank">' . _x( 'Manage', 'shipments notification', 'shiptastic-for-woocommerce' ) . '</a>' ) . '</div>',
				'id'      => 'woocommerce_shiptastic_notify_enable',
				'default' => 'yes',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'    => _x( 'Default provider', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip' => _x( 'Select a default shipping service provider which will be selected by default in case no provider could be determined automatically.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'       => 'woocommerce_shiptastic_default_shipping_provider',
				'default'  => '',
				'type'     => 'select',
				'options'  => wc_stc_get_shipping_provider_select(),
				'class'    => 'wc-enhanced-select',
			),

			array(
				'title'   => _x( 'Customer Account', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'List shipments and return options, if available, within customer account.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'      => 'woocommerce_shiptastic_customer_account_enable',
				'default' => 'yes',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'type' => 'sectionend',
				'id'   => 'shipments_options',
			),

			array(
				'title' => _x( 'Data retention', 'shipments', 'shiptastic-for-woocommerce' ),
				'type'  => 'title',
				'desc'  => sprintf( _x( 'Choose how long to keep shipments. Shipments of orders anonymized or deleted by WooCommerce (e.g. %s) are anonymized or deleted as well.', 'shipments', 'shiptastic-for-woocommerce' ), '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=account' ) ) . '">' . _x( 'personal data retention', 'shipments', 'shiptastic-for-woocommerce' ) . '</a>' ),
				'id'    => 'shipments_retention_options',
			),

			array(
				'title'   => _x( 'Enable', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc'    => _x( 'Delete or anonymize shipments automatically after a retention period.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'      => 'woocommerce_shiptastic_shipment_retention_enable',
				'default' => 'no',
				'type'    => 'shiptastic_toggle',
			),

			array(
				'title'             => _x( 'Retain shipments', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Shipments (incl. returns) created before this period are deleted or anonymized automatically, regardless of their status. Labels are not cancelled at the shipping service provider. Leave empty to keep shipments.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_shipment_retention',
				'type'              => 'relative_date_selector',
				'placeholder'       => _x( 'N/A', 'shipments-retention', 'shiptastic-for-woocommerce' ),
				'default'           => array(
					'number' => '',
					'unit'   => 'years',
				),
				'autoload'          => false,
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_shipment_retention_enable' => '',
				),
			),

			array(
				'title'             => _x( 'After retention period', 'shipments', 'shiptastic-for-woocommerce' ),
				'desc_tip'          => _x( 'Delete shipments incl. items, labels, attachments and photos, or anonymize them: personal data (e.g. addresses except the country, tracking), labels, attachments and photos are removed while shipments and items are kept, e.g. for packaging reports.', 'shipments', 'shiptastic-for-woocommerce' ),
				'id'                => 'woocommerce_shiptastic_shipment_retention_mode',
				'type'              => 'select',
				'default'           => 'delete',
				'options'           => array(
					'delete'    => _x( 'Delete shipments', 'shipments-retention', 'shiptastic-for-woocommerce' ),
					'anonymize' => _x( 'Anonymize shipments', 'shipments-retention', 'shiptastic-for-woocommerce' ),
				),
				'class'             => 'wc-enhanced-select',
				'custom_attributes' => array(
					'data-show_if_woocommerce_shiptastic_shipment_retention_enable' => '',
				),
			),

			array(
				'type' => 'sectionend',
				'id'   => 'shipments_retention_options',
			),
		);

		return $settings;
	}

	public function get_tab_settings( $current_section = '' ) {
		$settings = array();

		if ( '' === $current_section ) {
			$settings = $this->get_general_settings();
		} elseif ( 'automation' === $current_section ) {
			$settings = $this->get_automation_settings();
		} elseif ( 'return' === $current_section ) {
			$settings = $this->get_return_settings();
		} elseif ( 'inbound' === $current_section ) {
			$settings = $this->get_inbound_settings();
		} elseif ( 'business_information' === $current_section ) {
			$settings = $this->get_business_information_settings();
		}

		return $settings;
	}
}
