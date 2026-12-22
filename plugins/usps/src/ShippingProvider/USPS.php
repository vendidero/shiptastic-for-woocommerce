<?php

namespace Vendidero\Shiptastic\USPS\ShippingProvider;

use Vendidero\Shiptastic\USPS\Package;
use Vendidero\Shiptastic\USPS\ShippingProvider\Services\Insurance;
use Vendidero\Shiptastic\ShippingProvider\Auto;

defined( 'ABSPATH' ) || exit;

class USPS extends Auto {

	/**
	 * Return labels for inbound shipments (items customers send in, e.g. for repair): the label code decides upon
	 * return labels based on the label type.
	 *
	 * @return bool
	 */
	protected function supports_inbound_return_labels() {
		return true;
	}

	public function get_title( $context = 'view' ) {
		return _x( 'USPS', 'usps', 'shiptastic-integration-for-usps' );
	}

	public function get_name( $context = 'view' ) {
		return 'usps';
	}

	public function get_description( $context = 'view' ) {
		return _x( 'Create USPS domestic, international and return labels and keep track of your shipments.', 'usps', 'shiptastic-integration-for-usps' );
	}

	/**
	 * Shiptastic core does not ship a USPS icon - use the icon bundled with this plugin instead.
	 *
	 * @return string
	 */
	public function get_icon() {
		$icon = parent::get_icon();

		if ( empty( $icon ) && file_exists( Package::get_path() . '/assets/icons/usps.svg' ) ) {
			$icon = Package::get_assets_url() . '/icons/usps.svg';
		}

		return $icon;
	}

	public function get_logo_path() {
		$path = parent::get_logo_path();

		if ( empty( $path ) && file_exists( Package::get_path() . '/assets/icons/usps.svg' ) ) {
			$path = Package::get_path() . '/assets/icons/usps.svg';
		}

		return $path;
	}

	public function get_default_tracking_url_placeholder() {
		return 'https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking_id}';
	}

	public function is_sandbox() {
		return Package::is_sandbox_mode();
	}

	public function get_default_label_default_print_format() {
		return '4x6';
	}

	public function get_label_classname( $type ) {
		if ( 'return' === $type ) {
			return '\Vendidero\Shiptastic\USPS\Label\Retoure';
		}

		return '\Vendidero\Shiptastic\USPS\Label\Simple';
	}

	public function supports_labels( $label_type, $shipment = false ) {
		return in_array( $label_type, array( 'simple', 'return' ), true );
	}

	public function supports_customer_return_requests() {
		return true;
	}

	public function get_supported_label_reference_types( $shipment_type = 'simple' ) {
		return array(
			'Reference1' => array(
				'label'      => _x( 'Reference', 'usps', 'shiptastic-integration-for-usps' ),
				'default'    => _x( 'Shipment {shipment_number}', 'usps', 'shiptastic-integration-for-usps' ),
				'max_length' => 50,
			),
		);
	}

	protected function get_available_base_countries() {
		return Package::get_supported_countries();
	}

	protected function register_print_formats() {
		$formats = array(
			'4x6'        => array(
				'label'       => _x( '4" × 6" label (PDF)', 'usps', 'shiptastic-integration-for-usps' ),
				'file_format' => 'pdf',
			),
			'4x6_zpl203' => array(
				'label'       => _x( '4" × 6" thermal label (ZPL, 203 dpi)', 'usps', 'shiptastic-integration-for-usps' ),
				'file_format' => 'zpl',
			),
			'4x6_zpl300' => array(
				'label'       => _x( '4" × 6" thermal label (ZPL, 300 dpi)', 'usps', 'shiptastic-integration-for-usps' ),
				'file_format' => 'zpl',
			),
		);

		foreach ( $formats as $id => $format ) {
			// Raw printer formats (ZPL) are stored as such as of Shiptastic 6.0 - older versions store PDF files only.
			if ( 'pdf' !== $format['file_format'] && ! method_exists( '\Vendidero\Shiptastic\Labels\Label', 'is_raw_file' ) ) {
				continue;
			}

			$this->register_print_format( $id, array_merge( $format, array( 'media' => '4x6' ) ) );
		}
	}

	/**
	 * Returns the USPS Labels API imageInfo parameters (imageType / labelType) for a given print format id. Labels
	 * including a customs form only support 4x6 labels (PDF, TIFF, ZPL). The receipt is never requested (ZPL
	 * does not support receipts on the same page).
	 *
	 * @param string $print_format
	 *
	 * @return array
	 */
	public function get_printer_params( $print_format = '' ) {
		$formats = array(
			'4x6'        => array(
				'imageType' => 'PDF',
				'labelType' => '4X6LABEL',
			),
			'4x6_zpl203' => array(
				'imageType' => 'ZPL203DPI',
				'labelType' => '4X6LABEL',
			),
			'4x6_zpl300' => array(
				'imageType' => 'ZPL300DPI',
				'labelType' => '4X6LABEL',
			),
		);

		// Raw printer formats (ZPL) need Shiptastic 6.0+, see register_print_formats().
		if ( 'PDF' !== ( isset( $formats[ $print_format ] ) ? $formats[ $print_format ]['imageType'] : 'PDF' ) && ! method_exists( '\Vendidero\Shiptastic\Labels\Label', 'is_raw_file' ) ) {
			$print_format = '4x6';
		}

		return isset( $formats[ $print_format ] ) ? $formats[ $print_format ] : $formats['4x6'];
	}

	protected function register_products() {
		// Domestic (US → US) mail classes.
		$domestic_products = array(
			'USPS_GROUND_ADVANTAGE'       => _x( 'USPS Ground Advantage', 'usps', 'shiptastic-integration-for-usps' ),
			'PRIORITY_MAIL'               => _x( 'Priority Mail', 'usps', 'shiptastic-integration-for-usps' ),
			'PRIORITY_MAIL_EXPRESS'       => _x( 'Priority Mail Express', 'usps', 'shiptastic-integration-for-usps' ),
			'FIRST-CLASS_PACKAGE_SERVICE' => _x( 'First-Class Package Service', 'usps', 'shiptastic-integration-for-usps' ),
			'PARCEL_SELECT'               => _x( 'Parcel Select', 'usps', 'shiptastic-integration-for-usps' ),
			'MEDIA_MAIL'                  => _x( 'Media Mail', 'usps', 'shiptastic-integration-for-usps' ),
			'LIBRARY_MAIL'                => _x( 'Library Mail', 'usps', 'shiptastic-integration-for-usps' ),
		);

		foreach ( $domestic_products as $product_id => $label ) {
			$this->register_product(
				$product_id,
				array(
					'label'          => $label,
					'zones'          => array( 'dom' ),
					'shipment_types' => array( 'simple' ),
				)
			);
		}

		// International (US → abroad) mail classes.
		$international_products = array(
			'PRIORITY_MAIL_EXPRESS_INTERNATIONAL'       => _x( 'Priority Mail Express International', 'usps', 'shiptastic-integration-for-usps' ),
			'PRIORITY_MAIL_INTERNATIONAL'               => _x( 'Priority Mail International', 'usps', 'shiptastic-integration-for-usps' ),
			'FIRST-CLASS_PACKAGE_INTERNATIONAL_SERVICE' => _x( 'First-Class Package International Service', 'usps', 'shiptastic-integration-for-usps' ),
		);

		foreach ( $international_products as $product_id => $label ) {
			$this->register_product(
				$product_id,
				array(
					'label'          => $label,
					'zones'          => array( 'eu', 'int' ),
					'shipment_types' => array( 'simple' ),
				)
			);
		}

		// Return services (merchant receives the parcel back). Require Scan-Based Return enrollment with USPS.
		$return_products = array(
			'USPS_GROUND_ADVANTAGE_RETURN_SERVICE' => _x( 'USPS Ground Advantage Return', 'usps', 'shiptastic-integration-for-usps' ),
			'PRIORITY_MAIL_RETURN_SERVICE'         => _x( 'Priority Mail Return Service', 'usps', 'shiptastic-integration-for-usps' ),
		);

		foreach ( $return_products as $product_id => $label ) {
			$this->register_product(
				$product_id,
				array(
					'label'          => $label,
					'zones'          => array( 'dom' ),
					'shipment_types' => array( 'return' ),
				)
			);
		}
	}

	/**
	 * Maps Shiptastic service ids to USPS extra service codes (packageDescription.extraServices, see the extraServices
	 * enumeration of the USPS Domestic Labels API). Insurance is flagged with 'amount' (its value travels in
	 * packageOptions.packageValue) and uses a separate code for insured values above $500 ('code_above_500').
	 *
	 * @return array
	 */
	public function get_service_code_map() {
		$map = array(
			'insurance'              => array(
				'code'           => 930, // Insurance <= $500
				'code_above_500' => 931, // Insurance > $500
				'label'          => _x( 'Insurance', 'usps', 'shiptastic-integration-for-usps' ),
				'amount'         => true,
			),
			'signature_confirmation' => array(
				'code'  => 921, // Signature Confirmation
				'label' => _x( 'Signature confirmation', 'usps', 'shiptastic-integration-for-usps' ),
			),
			'adult_signature'        => array(
				'code'  => 922, // Adult Signature Required 21 or Over
				'label' => _x( 'Adult signature required', 'usps', 'shiptastic-integration-for-usps' ),
			),
			'return_receipt'         => array(
				'code'  => 955, // Return Receipt
				'label' => _x( 'Return receipt', 'usps', 'shiptastic-integration-for-usps' ),
			),
		);

		/**
		 * Filter the USPS service id → extra service code map.
		 *
		 * @param array $map      Service id => array( 'code', 'label', 'amount'? ).
		 * @param USPS  $provider The shipping provider instance.
		 */
		return apply_filters( 'woocommerce_shiptastic_usps_service_code_map', $map, $this );
	}

	protected function register_services() {
		foreach ( $this->get_service_code_map() as $id => $cfg ) {
			if ( ! empty( $cfg['amount'] ) ) {
				$this->register_service(
					new Insurance(
						$this,
						array(
							'id'    => $id,
							'label' => $cfg['label'],
						)
					)
				);
			} else {
				$this->register_service(
					$id,
					array(
						'label' => $cfg['label'],
					)
				);
			}
		}
	}

	public function get_default_label_product( $shipment ) {
		$default = parent::get_default_label_product( $shipment );

		if ( empty( $default ) ) {
			if ( 'return' === wc_stc_get_label_type_by_shipment( $shipment ) ) {
				$default = 'USPS_GROUND_ADVANTAGE_RETURN_SERVICE';
			} elseif ( ! $shipment->is_shipping_domestic() ) {
				$default = 'PRIORITY_MAIL_INTERNATIONAL';
			} else {
				$default = 'USPS_GROUND_ADVANTAGE';
			}
		}

		return $default;
	}

	protected function get_general_settings( $for_shipping_method = false ) {
		$settings = array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'usps_api_options',
			),
			array(
				'title'    => _x( 'Sandbox', 'usps', 'shiptastic-integration-for-usps' ),
				'desc'     => _x( 'Use the USPS test environment (apis-tem.usps.com).', 'usps', 'shiptastic-integration-for-usps' ),
				'desc_tip' => _x( 'Enable while testing. The test environment uses your production credentials and payment account, labels created there are not valid for shipping. Shipment tracking is not available within the test environment.', 'usps', 'shiptastic-integration-for-usps' ),
				'id'       => 'sandbox_mode',
				'type'     => 'shiptastic_toggle',
				'value'    => $this->get_setting( 'sandbox_mode', 'no' ),
				'default'  => 'no',
			),
			array(
				'title'             => _x( 'Consumer key', 'usps', 'shiptastic-integration-for-usps' ),
				'type'              => 'text',
				'desc'              => '<div class="wc-shiptastic-additional-desc">' . _x( 'Your USPS app consumer key. Your account needs to be enrolled in USPS Ship (Outbound and Returns). Create an app at developer.usps.com and request access to the Payments, Domestic Labels, International Labels, Addresses, Locations, SCAN Form, Carrier Pickup and Tracking APIs (API Onboarding/Upgrade request).', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
				'id'                => 'api_client_id',
				'default'           => '',
				'value'             => $this->get_setting( 'api_client_id', '' ),
				'custom_attributes' => array( 'autocomplete' => 'new-password' ),
			),
			array(
				'title'             => _x( 'Consumer secret', 'usps', 'shiptastic-integration-for-usps' ),
				'type'              => 'password',
				'desc'              => '',
				'id'                => 'api_client_secret',
				'value'             => $this->get_setting( 'api_client_secret', '' ),
				'custom_attributes' => array( 'autocomplete' => 'new-password' ),
			),
			array(
				'title'   => _x( 'CRID', 'usps', 'shiptastic-integration-for-usps' ),
				'type'    => 'text',
				'desc'    => '<div class="wc-shiptastic-additional-desc">' . _x( 'Your Customer Registration ID from the Business Customer Gateway.', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
				'id'      => 'crid',
				'default' => '',
				'value'   => $this->get_setting( 'crid', '' ),
			),
			array(
				'title'   => _x( 'MID', 'usps', 'shiptastic-integration-for-usps' ),
				'type'    => 'text',
				'desc'    => '<div class="wc-shiptastic-additional-desc">' . _x( 'Your Mailer ID from the Business Customer Gateway.', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
				'id'      => 'mid',
				'default' => '',
				'value'   => $this->get_setting( 'mid', '' ),
			),
			array(
				'title'   => _x( 'Manifest MID', 'usps', 'shiptastic-integration-for-usps' ),
				'type'    => 'text',
				'desc'    => '<div class="wc-shiptastic-additional-desc">' . _x( 'Optional. The Mailer ID used to manifest the shipment in the payment authorization. Leave empty to use the MID above.', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
				'id'      => 'manifest_mid',
				'default' => '',
				'value'   => $this->get_setting( 'manifest_mid', '' ),
			),
			array(
				'title'   => _x( 'Account type', 'usps', 'shiptastic-integration-for-usps' ),
				'type'    => 'select',
				'id'      => 'account_type',
				'default' => 'EPS',
				'value'   => $this->get_setting( 'account_type', 'EPS' ),
				'options' => array(
					'EPS'    => _x( 'Enterprise Payment System (EPS)', 'usps', 'shiptastic-integration-for-usps' ),
					'PERMIT' => _x( 'Permit', 'usps', 'shiptastic-integration-for-usps' ),
				),
			),
			array(
				'title'   => _x( 'Account number', 'usps', 'shiptastic-integration-for-usps' ),
				'type'    => 'text',
				'desc'    => '<div class="wc-shiptastic-additional-desc">' . _x( 'Your EPS account number (or permit number) used to pay for the labels.', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
				'id'      => 'account_number',
				'default' => '',
				'value'   => $this->get_setting( 'account_number', '' ),
			),
			array(
				'title'             => _x( 'Permit ZIP Code', 'usps', 'shiptastic-integration-for-usps' ),
				'type'              => 'text',
				'desc'              => '<div class="wc-shiptastic-additional-desc">' . _x( 'The ZIP Code of the Post Office your permit belongs to.', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
				'id'                => 'permit_zip',
				'default'           => '',
				'value'             => $this->get_setting( 'permit_zip', '' ),
				'custom_attributes' => array( 'data-show_if_account_type' => 'PERMIT' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'usps_api_options',
			),
		);

		return array_merge( $settings, parent::get_general_settings( $for_shipping_method ) );
	}

	protected function get_secret_setting_keys() {
		return array_merge( parent::get_secret_setting_keys(), array( 'api_client_secret' ) );
	}

	/**
	 * End-of-day manifests via SCAN Forms (PS Form 5630).
	 *
	 * @return bool
	 */
	public function supports_manifests() {
		return true;
	}

	/**
	 * Carrier Pickups (free pickup of the parcels at the sender address).
	 *
	 * @return bool
	 */
	public function supports_pickups() {
		return true;
	}

	/**
	 * USPS accepts (and picks up) parcels Monday to Saturday.
	 *
	 * @return int[]
	 */
	public function get_default_handover_weekdays() {
		return array( 1, 2, 3, 4, 5, 6 );
	}

	/**
	 * Carrier Pickups are available starting the next delivery day.
	 *
	 * @return bool
	 */
	public function supports_same_day_pickup() {
		return false;
	}

	public function get_pickup_location_options() {
		return array(
			'FRONT_DOOR'    => _x( 'Front door', 'usps', 'shiptastic-integration-for-usps' ),
			'BACK_DOOR'     => _x( 'Back door', 'usps', 'shiptastic-integration-for-usps' ),
			'SIDE_DOOR'     => _x( 'Side door', 'usps', 'shiptastic-integration-for-usps' ),
			'KNOCK_ON_DOOR' => _x( 'Knock on door/ring bell', 'usps', 'shiptastic-integration-for-usps' ),
			'MAIL_ROOM'     => _x( 'Mail room', 'usps', 'shiptastic-integration-for-usps' ),
			'OFFICE'        => _x( 'Office', 'usps', 'shiptastic-integration-for-usps' ),
			'RECEPTION'     => _x( 'Reception', 'usps', 'shiptastic-integration-for-usps' ),
			'PORCH'         => _x( 'Porch', 'usps', 'shiptastic-integration-for-usps' ),
			'MAILBOX'       => _x( 'In/at mailbox', 'usps', 'shiptastic-integration-for-usps' ),
			'OTHER'         => _x( 'Other (see instructions)', 'usps', 'shiptastic-integration-for-usps' ),
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return bool Whether the shipment may be added to a SCAN Form: Smart (Parcel) Locker labels are not supported.
	 */
	protected function supports_scan_form_shipment( $shipment ) {
		if ( $shipment->has_pickup_location() && ( $location = $shipment->get_pickup_location() ) && 'locker' === $location->get_type() ) {
			return false;
		}

		return '' !== (string) $shipment->get_tracking_id();
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @return true|\Vendidero\Shiptastic\ShipmentError
	 */
	public function create_manifest( $handover ) {
		$tracking_numbers = array();

		foreach ( $handover->get_shipments() as $shipment ) {
			if ( $this->supports_scan_form_shipment( $shipment ) ) {
				$tracking_numbers[] = $shipment->get_tracking_id();
			}
		}

		if ( empty( $tracking_numbers ) ) {
			return new \Vendidero\Shiptastic\ShipmentError( 'usps_scan_form', _x( 'None of the shipments may be added to a SCAN Form.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$result = Package::get_api()->create_scan_form( $handover, $tracking_numbers );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$handover->set_manifest_number( $result['manifest_number'] );

		if ( ! empty( $result['file'] ) ) {
			$handover->upload_manifest_file( $result['file'], 'pdf' );
		}

		return true;
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @return true|\Vendidero\Shiptastic\ShipmentError
	 */
	public function schedule_pickup( $handover ) {
		$result = Package::get_api()->schedule_pickup( $handover );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$handover->set_pickup_confirmation( $result['confirmation_number'] );
		$handover->set_pickup_data( array( 'etag' => $result['etag'] ) );

		if ( ! empty( $result['pickup_date'] ) ) {
			$handover->set_date_handover( new \WC_DateTime( $result['pickup_date'] . ' 00:00:00', wp_timezone() ) );
		}

		return true;
	}

	public function update_pickup( $handover ) {
		return Package::get_api()->update_pickup( $handover );
	}

	public function cancel_pickup( $handover ) {
		return Package::get_api()->cancel_pickup( $handover );
	}

	/**
	 * Customers may choose a Post Office (Hold For Pickup) or a USPS Smart Locker (Parcel Locker) as delivery
	 * location within the checkout.
	 *
	 * @return bool
	 */
	public function supports_pickup_locations() {
		return true;
	}

	/**
	 * @param array $address
	 * @param array $query_args
	 *
	 * @return bool
	 */
	public function supports_pickup_location_delivery( $address, $query_args = array() ) {
		if ( ! $this->enable_pickup_location_delivery() ) {
			return false;
		}

		$query_args = $this->parse_pickup_location_query_args( $query_args );
		$address    = $this->parse_pickup_location_address_args( $address );
		$excluded   = \Vendidero\Shiptastic\PickupDelivery::get_excluded_gateways();

		/**
		 * Hold For Pickup supports parcels up to 70 lbs (domestic mail only).
		 */
		$max_weight = wc_get_weight( 70, wc_stc_get_packaging_weight_unit(), 'lbs' );
		$supports   = $this->is_us_address( $address ) && ! in_array( $query_args['payment_gateway'], $excluded, true ) && (float) $query_args['max_weight'] <= $max_weight;

		return apply_filters( 'woocommerce_shiptastic_usps_supports_pickup_location_delivery', $supports, $address, $query_args, $this );
	}

	/**
	 * @param array $address
	 *
	 * @return bool Whether the address is located within the US (incl. US territories and military mail).
	 */
	protected function is_us_address( $address ) {
		$country = isset( $address['country'] ) ? strtoupper( (string) $address['country'] ) : '';

		/**
		 * US territories are separate countries within WooCommerce (see Package::get_domestic_territories()).
		 */
		if ( is_callable( array( '\Vendidero\Shiptastic\Package', 'get_domestic_country' ) ) ) {
			$country = \Vendidero\Shiptastic\Package::get_domestic_country( $country );
		}

		return 'US' === $country;
	}

	/**
	 * @param array $address
	 * @param array $query_args
	 *
	 * @return \Vendidero\Shiptastic\ShippingProvider\PickupLocation[]|null
	 */
	protected function fetch_pickup_locations( $address, $query_args = array() ) {
		$address = $this->parse_pickup_location_address_args( $address );

		if ( ! $this->is_us_address( $address ) ) {
			return array();
		}

		if ( ! $api = Package::get_api() ) {
			return null;
		}

		$limit     = max( 1, absint( isset( $query_args['limit'] ) ? $query_args['limit'] : $this->get_pickup_locations_max_results() ) );
		$types     = $this->get_enabled_pickup_location_types();
		$by_type   = array();
		$locations = array();
		$failed    = 0;

		foreach ( $types as $type ) {
			$result           = 'locker' === $type ? $api->find_parcel_lockers( $address, $limit ) : $api->find_hold_for_pickup_locations( $address, $limit );
			$by_type[ $type ] = array();

			if ( is_a( $result, '\Vendidero\Shiptastic\ShipmentError' ) ) {
				++$failed;
				continue;
			}

			foreach ( $result as $location ) {
				if ( $pickup_location = $this->get_pickup_location_from_api_response( $location, $type ) ) {
					$by_type[ $type ][] = $pickup_location;
				}
			}
		}

		/**
		 * Return null in case all requests failed to prevent caching the (empty) result for a long time.
		 */
		if ( $failed > 0 && count( $types ) === $failed ) {
			return null;
		}

		/**
		 * Interleave Post Offices and lockers (both are sorted by distance) before applying the limit.
		 */
		$total = array_sum( array_map( 'count', $by_type ) );

		for ( $i = 0; $i < $total; $i++ ) {
			foreach ( array_keys( $by_type ) as $type ) {
				if ( isset( $by_type[ $type ][ $i ] ) ) {
					$locations[] = $by_type[ $type ][ $i ];
				}
			}
		}

		$locations = array_slice( $locations, 0, $limit );

		return $locations;
	}

	/**
	 * The USPS Locations API does not offer a lookup by facility ID - search the locations near the postcode stored
	 * within the location code instead.
	 *
	 * @param string $location_code
	 * @param array $address
	 *
	 * @return \Vendidero\Shiptastic\ShippingProvider\PickupLocation|false|null
	 */
	protected function fetch_single_pickup_location( $location_code, $address = array() ) {
		$address = $this->get_address_by_pickup_location_code( $location_code, $address );
		$code    = $this->parse_pickup_location_code( $location_code );

		if ( empty( $code ) || ( empty( $address['postcode'] ) && empty( $address['city'] ) ) ) {
			return false;
		}

		$locations = $this->fetch_pickup_locations( $address, array( 'limit' => 50 ) );

		if ( is_null( $locations ) ) {
			return null;
		}

		foreach ( $locations as $location ) {
			if ( strtoupper( $location->get_code( 'edit' ) ) === strtoupper( $code ) ) {
				return $location;
			}
		}

		return false;
	}

	protected function parse_pickup_location_code( $location_code ) {
		$location_code = parent::parse_pickup_location_code( $location_code );

		return preg_replace( '/[^a-zA-Z0-9]/', '', (string) $location_code );
	}

	/**
	 * @return string[] post_office (Hold For Pickup) and/or locker (USPS Smart Locker).
	 */
	public function get_enabled_pickup_location_types() {
		$types = array();

		if ( wc_string_to_bool( $this->get_setting( 'pickup_locations_post_offices', 'yes' ) ) ) {
			$types[] = 'post_office';
		}

		if ( wc_string_to_bool( $this->get_setting( 'pickup_locations_lockers', 'yes' ) ) ) {
			$types[] = 'locker';
		}

		return $types;
	}

	/**
	 * @param array $location Raw location of the USPS Locations API.
	 * @param string $type post_office or locker
	 *
	 * @return \Vendidero\Shiptastic\ShippingProvider\PickupLocation|false
	 */
	protected function get_pickup_location_from_api_response( $location, $type ) {
		if ( 'locker' === $type ) {
			$location = wp_parse_args(
				$location,
				array(
					'facilityID'              => '',
					'locationName'            => '',
					'deliveryAddress'         => array(),
					'locationAddress'         => array(),
					'latitude'                => '',
					'longitude'               => '',
					'lockerOnline'            => true,
					'lockerSizeMaximumLength' => '',
					'lockerSizeMaximumWidth'  => '',
					'lockerSizeMaximumHeight' => '',
				)
			);

			if ( empty( $location['facilityID'] ) || false === wc_string_to_bool( $location['lockerOnline'] ) ) {
				return false;
			}

			$address        = ! empty( $location['deliveryAddress'] ) ? (array) $location['deliveryAddress'] : (array) $location['locationAddress'];
			$label          = sprintf( _x( 'USPS Smart Locker %s', 'usps', 'shiptastic-integration-for-usps' ), $location['locationName'] );
			$code           = 'L' . $location['facilityID'];
			$latitude       = $location['latitude'];
			$longitude      = $location['longitude'];
			$max_dimensions = array();

			/**
			 * Locker sizes are returned in inches - convert to the packaging dimension unit used for cart data.
			 */
			foreach ( array(
				'length' => 'lockerSizeMaximumLength',
				'width'  => 'lockerSizeMaximumWidth',
				'height' => 'lockerSizeMaximumHeight',
			) as $dim => $key ) {
				if ( '' !== (string) $location[ $key ] && (float) $location[ $key ] > 0 ) {
					$max_dimensions[ $dim ] = wc_get_dimension( (float) $location[ $key ], wc_stc_get_packaging_dimension_unit(), 'in' );
				}
			}
		} else {
			$location = wp_parse_args(
				$location,
				array(
					'facilityID'       => '',
					'facilityName'     => '',
					'facilityAddress'  => array(),
					'geoCoordinates'   => array(),
					'temporaryClosure' => false,
				)
			);

			if ( empty( $location['facilityID'] ) || wc_string_to_bool( $location['temporaryClosure'] ) ) {
				return false;
			}

			$address        = (array) $location['facilityAddress'];
			$label          = sprintf( _x( 'Post Office %s', 'usps', 'shiptastic-integration-for-usps' ), $location['facilityName'] );
			$code           = 'P' . $location['facilityID'];
			$latitude       = isset( $location['geoCoordinates']['latitude'] ) ? $location['geoCoordinates']['latitude'] : '';
			$longitude      = isset( $location['geoCoordinates']['longitude'] ) ? $location['geoCoordinates']['longitude'] : '';
			$max_dimensions = array();
		}

		$address = wp_parse_args(
			$address,
			array(
				'streetAddress'    => '',
				'secondaryAddress' => '',
				'city'             => '',
				'state'            => '',
				'ZIPCode'          => '',
				'ZIPPlus4'         => '',
			)
		);

		return $this->get_pickup_location_instance(
			array(
				'code'                     => preg_replace( '/[^a-zA-Z0-9]/', '', $code ),
				'type'                     => $type,
				'label'                    => wc_clean( $label ),
				'latitude'                 => $latitude,
				'longitude'                => $longitude,
				'supports_customer_number' => false,
				'max_dimensions'           => $max_dimensions,
				'max_weight'               => wc_get_weight( 70, wc_stc_get_packaging_weight_unit(), 'lbs' ),
				'address'                  => array(
					'address_1' => wc_clean( $address['streetAddress'] ),
					'address_2' => wc_clean( (string) $address['secondaryAddress'] ),
					'postcode'  => wc_clean( $address['ZIPCode'] ) . ( ! empty( $address['ZIPPlus4'] ) ? '-' . wc_clean( $address['ZIPPlus4'] ) : '' ),
					'city'      => wc_clean( $address['city'] ),
					'state'     => wc_clean( $address['state'] ),
					'country'   => 'US',
				),
				'address_replacement_map'  => array(
					'address_1' => 'address_1',
					'address_2' => 'address_2',
					'postcode'  => 'postcode',
					'city'      => 'city',
					'state'     => 'state',
					'country'   => 'country',
				),
			)
		);
	}

	protected function get_pickup_locations_settings() {
		$settings = parent::get_pickup_locations_settings();
		$end      = array_pop( $settings );

		$settings[] = array(
			'title'             => _x( 'Post Offices', 'usps', 'shiptastic-integration-for-usps' ),
			'desc'              => _x( 'Offer Post Offices (Hold For Pickup) as pickup locations.', 'usps', 'shiptastic-integration-for-usps' ),
			'id'                => 'pickup_locations_post_offices',
			'type'              => 'shiptastic_toggle',
			'default'           => 'yes',
			'value'             => wc_bool_to_string( $this->get_setting( 'pickup_locations_post_offices', 'yes' ) ),
			'custom_attributes' => array( 'data-show_if_pickup_locations_enable' => '' ),
		);

		$settings[] = array(
			'title'             => _x( 'Smart Lockers', 'usps', 'shiptastic-integration-for-usps' ),
			'desc'              => _x( 'Offer USPS Smart Lockers (Parcel Lockers) as pickup locations.', 'usps', 'shiptastic-integration-for-usps' ),
			'id'                => 'pickup_locations_lockers',
			'type'              => 'shiptastic_toggle',
			'default'           => 'yes',
			'value'             => wc_bool_to_string( $this->get_setting( 'pickup_locations_lockers', 'yes' ) ),
			'custom_attributes' => array( 'data-show_if_pickup_locations_enable' => '' ),
		);

		$settings[] = $end;

		return $settings;
	}

	/**
	 * Addresses within the US (incl. territories and military mail) can be checked via the USPS Addresses API.
	 *
	 * @param array $address
	 *
	 * @return bool
	 */
	public function supports_address_validation( $address = array() ) {
		if ( empty( $address ) ) {
			return true;
		}

		return $this->is_us_address( $address );
	}

	/**
	 * @param array $address
	 *
	 * @return \Vendidero\Shiptastic\AddressValidation\Result|null
	 */
	protected function fetch_address_validation( $address ) {
		if ( $api = Package::get_api() ) {
			return $api->validate_address( $address );
		}

		return null;
	}

	/**
	 * Shipment status updates are retrieved periodically via the USPS Tracking API (pull). The Tracking API is not
	 * available within the test environment (TEM), labels created there are not trackable anyway.
	 *
	 * @param string $type
	 *
	 * @return bool
	 */
	public function supports_remote_shipment_status( $type ) {
		return 'pull' === $type && ! $this->is_sandbox();
	}

	public function get_number_of_shipments_per_status_check( $type ) {
		return \Vendidero\Shiptastic\USPS\Api\Api::TRACKING_BATCH_SIZE;
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment[] $shipments
	 *
	 * @return \Vendidero\Shiptastic\Tracking\ShipmentStatus[]
	 */
	public function get_remote_status_for_shipments( $shipments ) {
		$status = array();

		if ( $api = Package::get_api() ) {
			$response = $api->track( $shipments );

			if ( is_a( $response, '\Vendidero\Shiptastic\ShipmentError' ) ) {
				Package::log( sprintf( 'Error while retrieving the remote shipment status: %s', wc_print_r( $response->get_error_messages(), true ) ), 'error' );
			} else {
				$status = $response;
			}
		}

		return $status;
	}

	public function test_connection() {
		return Package::get_api()->test_connection();
	}

	public function get_help_link() {
		return _x( 'https://vendidero.com/doc/shiptastic/integrate-with-usps', 'help-url', 'shiptastic-integration-for-usps' );
	}

	public function get_signup_link() {
		return 'https://developers.usps.com/';
	}
}
