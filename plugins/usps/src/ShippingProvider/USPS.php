<?php

namespace Vendidero\Shiptastic\USPS\ShippingProvider;

use Vendidero\Shiptastic\USPS\Package;
use Vendidero\Shiptastic\USPS\ShippingProvider\Services\Insurance;
use Vendidero\Shiptastic\ShippingProvider\Auto;

defined( 'ABSPATH' ) || exit;

class USPS extends Auto {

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
			'4x6'  => _x( '4" × 6" label (PDF)', 'usps', 'shiptastic-integration-for-usps' ),
			'tiff' => _x( '4" × 6" label (TIFF)', 'usps', 'shiptastic-integration-for-usps' ),
		);

		foreach ( $formats as $id => $label ) {
			$this->register_print_format( $id, array( 'label' => $label ) );
		}
	}

	/**
	 * Returns the USPS Labels API imageInfo parameters (imageType / labelType) for a given print format id.
	 *
	 * @param string $print_format
	 *
	 * @return array
	 */
	public function get_printer_params( $print_format = '' ) {
		$formats = array(
			'4x6'  => array(
				'imageType' => 'PDF',
				'labelType' => '4X6LABEL',
			),
			'tiff' => array(
				'imageType' => 'TIFF',
				'labelType' => '4X6LABEL',
			),
		);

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
			'FIRST-CLASS_PACKAGE_RETURN_SERVICE'   => _x( 'First-Class Package Return Service', 'usps', 'shiptastic-integration-for-usps' ),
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
			if ( 'return' === $shipment->get_type() ) {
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
				'desc_tip' => _x( 'Enable while testing. Labels created in the test environment are not valid for shipping.', 'usps', 'shiptastic-integration-for-usps' ),
				'id'       => 'sandbox_mode',
				'type'     => 'shiptastic_toggle',
				'value'    => $this->get_setting( 'sandbox_mode', 'no' ),
				'default'  => 'no',
			),
			array(
				'title'             => _x( 'Consumer key', 'usps', 'shiptastic-integration-for-usps' ),
				'type'              => 'text',
				'desc'              => '<div class="wc-shiptastic-additional-desc">' . _x( 'Your USPS app consumer key. Create an app at developer.usps.com and request access to the Payments, Domestic Labels, International Labels, Addresses and Tracking APIs.', 'usps', 'shiptastic-integration-for-usps' ) . '</div>',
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
	 * Shipment status updates are retrieved periodically via the USPS Tracking API (pull).
	 *
	 * @param string $type
	 *
	 * @return bool
	 */
	public function supports_remote_shipment_status( $type ) {
		return 'pull' === $type;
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
