<?php

namespace Vendidero\Shiptastic\DHL\Label;

use Vendidero\Shiptastic\DHL\Package;
use Vendidero\Shiptastic\Interfaces\ShipmentReturnLabel;

defined( 'ABSPATH' ) || exit;

/**
 * DHL ReturnLabel class.
 */
class DHLReturn extends ReturnLabel {

	/**
	 * Stores product data.
	 *
	 * @var array
	 */
	protected $extra_data = array(
		'receiver_slug'      => '',
		'sender_address'     => array(),
		'retoure_label_type' => 'label',
	);

	protected function get_hook_prefix() {
		return 'woocommerce_stc_dhl_return_label_get_';
	}

	public function get_type() {
		return 'return';
	}

	public function get_shipping_provider( $context = 'view' ) {
		return 'dhl';
	}

	public function get_receiver_id() {
		$slug = $this->get_receiver_slug();
		$id   = '';

		if ( $has_id = Package::get_return_receiver_by_slug( $slug ) ) {
			$id = $has_id['id'];
		}

		/**
		 * Returns the return receiver id for a certain DHL label.
		 *
		 * The dynamic portion of the hook name, `$this->get_hook_prefix()` constructs an individual
		 * hook name which uses `woocommerce_stc_dhl_return_label_get_` as a prefix.
		 *
		 * Example hook name: `woocommerce_shiptastic_dhl_return_label_get_receiver_id`
		 *
		 * @param string      $id The receiver id.
		 * @param ReturnLabel $label The return label
		 *
		 * @package Vendidero/Shiptastic/DHL
		 */
		return apply_filters( "{$this->get_hook_prefix()}receiver_id", $id, $this );
	}

	public function get_receiver_slug( $context = 'view' ) {
		return $this->get_prop( 'receiver_slug', $context );
	}

	public function set_receiver_slug( $receiver_slug ) {
		$this->set_prop( 'receiver_slug', $receiver_slug );
	}

	/**
	 * @param string $context
	 *
	 * @return string label (PDF), qr (QR code for mobile returns) or both
	 */
	public function get_retoure_label_type( $context = 'view' ) {
		return $this->get_prop( 'retoure_label_type', $context );
	}

	public function set_retoure_label_type( $type ) {
		$this->set_prop( 'retoure_label_type', in_array( $type, array( 'label', 'qr', 'both' ), true ) ? $type : 'label' );
	}

	/**
	 * The QR code of mobile returns in case both, label and QR code, have been created.
	 *
	 * @return array
	 */
	public function get_additional_file_types() {
		return array_unique( array_merge( parent::get_additional_file_types(), array( 'qr' ) ) );
	}

	/**
	 * @return string The QR code (image) to be shown at a DHL Packstation or post office, empty if none.
	 */
	public function get_qr_code_file() {
		if ( 'qr' === $this->get_retoure_label_type() ) {
			return (string) $this->get_file();
		}

		return (string) $this->get_file( 'qr' );
	}

	/**
	 * @return \WP_Error|true
	 */
	public function fetch() {
		$result = new \WP_Error();

		try {
			Package::get_api()->get_return_label( $this );
		} catch ( \Exception $e ) {
			$errors = explode( PHP_EOL, $e->getMessage() );

			foreach ( $errors as $error ) {
				$result->add( $e->getCode() ? $e->getCode() : 'dhl-api-error', $error );
			}
		}

		if ( wc_stc_shipment_wp_error_has_errors( $result ) ) {
			return $result;
		} else {
			return true;
		}
	}
}
