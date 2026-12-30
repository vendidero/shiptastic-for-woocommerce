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
		'qr_validity_period' => 0,
		'qr_link'            => '',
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
	 * QR codes (mobile returns) are PNG files: the QR code file or the label file in case the QR code only has been requested.
	 *
	 * @param string $file_type
	 *
	 * @return string
	 */
	protected function get_new_filename( $file_type = '' ) {
		$filename = parent::get_new_filename( $file_type );

		if ( 'qr' === $file_type || ( '' === $file_type && 'qr' === $this->get_retoure_label_type() ) ) {
			$filename = preg_replace( '/\.pdf$/', '.png', $filename );
		}

		return $filename;
	}

	/**
	 * @return bool Whether a QR code (mobile return) has been requested.
	 */
	public function has_qr_code() {
		return in_array( $this->get_retoure_label_type(), array( 'qr', 'both' ), true );
	}

	/**
	 * @param string $context
	 *
	 * @return int The number of days the QR code (mobile return) may be used, 0 if unknown.
	 */
	public function get_qr_validity_period( $context = 'view' ) {
		return $this->get_prop( 'qr_validity_period', $context );
	}

	public function set_qr_validity_period( $days ) {
		$this->set_prop( 'qr_validity_period', absint( $days ) );
	}

	/**
	 * @param string $context
	 *
	 * @return string Link to load the QR code (mobile return) into the Post & DHL app (national returns only).
	 */
	public function get_qr_link( $context = 'view' ) {
		return $this->get_prop( 'qr_link', $context );
	}

	public function set_qr_link( $link ) {
		$this->set_prop( 'qr_link', esc_url_raw( (string) $link ) );
	}

	/**
	 * The return ID (RET number) needs to be shown, as text, next to the QR code. It is used for manual input in case
	 * the QR code cannot be scanned.
	 *
	 * @return string The return ID, e.g. RET129900013151, empty if no QR code exists.
	 */
	public function get_return_id() {
		if ( ! $this->has_qr_code() || ! $this->get_number() ) {
			return '';
		}

		return 'RET' . $this->get_number();
	}

	/**
	 * @return \WC_DateTime|null The date until the QR code (mobile return) may be used.
	 */
	public function get_qr_valid_until() {
		$days = $this->get_qr_validity_period();

		if ( ! $this->has_qr_code() || ! $days || ! $this->get_date_created() ) {
			return null;
		}

		$date = clone $this->get_date_created();
		$date->modify( "+{$days} days" );

		return $date;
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
