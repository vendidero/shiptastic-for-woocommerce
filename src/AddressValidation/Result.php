<?php

namespace Vendidero\Shiptastic\AddressValidation;

defined( 'ABSPATH' ) || exit;

/**
 * The result of an address check (validation) performed by an address validator, e.g. a shipping provider
 * (see Auto::validate_address()).
 */
class Result {

	/**
	 * The address exists and is deliverable as entered.
	 */
	const STATUS_VALID = 'valid';

	/**
	 * The address exists but has been standardized/corrected (e.g. ZIP+4, abbreviations, typos) - see get_suggestion().
	 */
	const STATUS_CORRECTED = 'corrected';

	/**
	 * The address was found but information is missing or could not be confirmed, e.g. an apartment or suite number.
	 */
	const STATUS_INCOMPLETE = 'incomplete';

	/**
	 * The address could not be found or is not deliverable.
	 */
	const STATUS_INVALID = 'invalid';

	/**
	 * The address could not be checked, e.g. due to a connection error.
	 */
	const STATUS_UNVERIFIED = 'unverified';

	/**
	 * @var string
	 */
	protected $status = '';

	/**
	 * @var array The suggested (standardized) address, e.g. address_1, address_2, city, state, postcode, country.
	 */
	protected $suggestion = array();

	/**
	 * @var string[]
	 */
	protected $messages = array();

	/**
	 * @var array Additional information returned by the validator, e.g. is_business, is_vacant.
	 */
	protected $meta = array();

	/**
	 * @var string The name of the validator (e.g. shipping provider name).
	 */
	protected $validator = '';

	/**
	 * @var int Timestamp of the check.
	 */
	protected $checked_at = 0;

	/**
	 * @param array $args status, suggestion, messages, meta, validator, checked_at
	 */
	public function __construct( $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'status'     => self::STATUS_UNVERIFIED,
				'suggestion' => array(),
				'messages'   => array(),
				'meta'       => array(),
				'validator'  => '',
				'checked_at' => time(),
			)
		);

		$this->status     = in_array( $args['status'], array_keys( self::get_statuses() ), true ) ? $args['status'] : self::STATUS_UNVERIFIED;
		$this->suggestion = array_filter( array_map( 'wc_clean', (array) $args['suggestion'] ), 'strlen' );
		$this->messages   = array_values( array_filter( array_map( 'wp_kses_post', (array) $args['messages'] ) ) );
		$this->meta       = (array) $args['meta'];
		$this->validator  = sanitize_key( $args['validator'] );
		$this->checked_at = absint( $args['checked_at'] );
	}

	/**
	 * @return array status => title
	 */
	public static function get_statuses() {
		return array(
			self::STATUS_VALID      => _x( 'Valid', 'shipments-address-validation', 'shiptastic-for-woocommerce' ),
			self::STATUS_CORRECTED  => _x( 'Corrected', 'shipments-address-validation', 'shiptastic-for-woocommerce' ),
			self::STATUS_INCOMPLETE => _x( 'Incomplete', 'shipments-address-validation', 'shiptastic-for-woocommerce' ),
			self::STATUS_INVALID    => _x( 'Invalid', 'shipments-address-validation', 'shiptastic-for-woocommerce' ),
			self::STATUS_UNVERIFIED => _x( 'Not verified', 'shipments-address-validation', 'shiptastic-for-woocommerce' ),
		);
	}

	public function get_status() {
		return $this->status;
	}

	public function get_status_title() {
		$statuses = self::get_statuses();

		return $statuses[ $this->get_status() ];
	}

	/**
	 * Whether the address is deliverable (as entered or as suggested).
	 *
	 * @return bool
	 */
	public function is_valid() {
		return in_array( $this->get_status(), array( self::STATUS_VALID, self::STATUS_CORRECTED ), true );
	}

	/**
	 * Whether the address could actually be checked.
	 *
	 * @return bool
	 */
	public function is_verified() {
		return self::STATUS_UNVERIFIED !== $this->get_status();
	}

	/**
	 * Whether the address needs to be reviewed by the merchant (missing information or not found).
	 *
	 * @return bool
	 */
	public function needs_attention() {
		return in_array( $this->get_status(), array( self::STATUS_INCOMPLETE, self::STATUS_INVALID ), true );
	}

	/**
	 * @return array
	 */
	public function get_suggestion() {
		return $this->suggestion;
	}

	public function has_suggestion() {
		return ! empty( $this->suggestion );
	}

	/**
	 * @return string[]
	 */
	public function get_messages() {
		return $this->messages;
	}

	public function get_meta( $key = null, $default_value = null ) {
		if ( is_null( $key ) ) {
			return $this->meta;
		}

		return array_key_exists( $key, $this->meta ) ? $this->meta[ $key ] : $default_value;
	}

	public function get_validator() {
		return $this->validator;
	}

	/**
	 * @return string The title of the validator, e.g. the shipping provider title.
	 */
	public function get_validator_title() {
		$title = $this->get_validator();

		if ( $provider = wc_stc_get_shipping_provider( $this->get_validator() ) ) {
			$title = $provider->get_title();
		}

		return apply_filters( 'woocommerce_shiptastic_address_validator_title', $title, $this->get_validator() );
	}

	public function get_checked_at() {
		return $this->checked_at;
	}

	/**
	 * @return array
	 */
	public function to_array() {
		return array(
			'status'     => $this->get_status(),
			'suggestion' => $this->get_suggestion(),
			'messages'   => $this->get_messages(),
			'meta'       => $this->get_meta(),
			'validator'  => $this->get_validator(),
			'checked_at' => $this->get_checked_at(),
		);
	}
}
