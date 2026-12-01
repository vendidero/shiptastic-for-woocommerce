<?php

namespace Vendidero\Shiptastic\USPS\Api;

use Vendidero\Shiptastic\AddressValidation\Result as AddressValidationResult;
use Vendidero\Shiptastic\API\Response;
use Vendidero\Shiptastic\API\REST;
use Vendidero\Shiptastic\USPS\Label\Simple;
use Vendidero\Shiptastic\USPS\Package;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShipmentError;
use Vendidero\Shiptastic\Tracking\ShipmentStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Client for the USPS APIs v3 (developer.usps.com).
 *
 * Authentication is a two-token flow:
 * 1. an OAuth 2.0 client-credentials access token (see {@see OAuth}), sent as a Bearer token on every request, and
 * 2. a short-lived Payment Authorization token obtained from the Payments API using the merchant's CRID / MID / EPS
 *    account, sent in the X-Payment-Authorization-Token header on label operations.
 *
 * @see https://developers.usps.com/labelsv3 (Domestic Labels)
 * @see https://developers.usps.com/internationallabelsv3 (International Labels)
 * @see https://developers.usps.com/paymentsv3 (Payments)
 * @see https://developers.usps.com/trackingv3r2 (Tracking 3.2)
 */
class Api extends REST {

	/**
	 * Transient holding the cached Payment Authorization token.
	 */
	const PAYMENT_TOKEN_TRANSIENT = 'woocommerce_stc_usps_payment_token';

	public function get_title() {
		return _x( 'USPS API', 'usps', 'shiptastic-integration-for-usps' );
	}

	public function get_name() {
		return 'usps';
	}

	public function get_url() {
		return $this->is_sandbox() ? 'https://apis-tem.usps.com' : 'https://apis.usps.com';
	}

	protected function get_auth_instance() {
		return new OAuth( $this );
	}

	/* ---------------------------------------------------------------------
	 * Payment authorization
	 * ------------------------------------------------------------------- */

	/**
	 * Returns a (cached) Payment Authorization token, fetching a fresh one when needed. The token pays for the labels
	 * and must accompany every label operation in the X-Payment-Authorization-Token header.
	 *
	 * @param bool $force Force a fresh token, ignoring the cache.
	 *
	 * @return string|ShipmentError
	 */
	public function get_payment_token( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::PAYMENT_TOKEN_TRANSIENT . ( $this->is_sandbox() ? '_sandbox' : '' ) );

			if ( ! empty( $cached ) ) {
				return $cached;
			}
		}

		$crid = Package::get_crid();
		$mid  = Package::get_mid();

		if ( empty( $crid ) || empty( $mid ) ) {
			return new ShipmentError( 'usps_payment', _x( 'A CRID and MID are required to obtain a USPS payment authorization. Please configure them within the USPS settings.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$role = array(
			'CRID'          => $crid,
			'MID'           => $mid,
			'manifestMID'   => Package::get_manifest_mid(),
			'accountType'   => Package::get_account_type(),
			'accountNumber' => Package::get_account_number(),
		);

		$request = array(
			'roles' => array(
				array_merge( array( 'roleName' => 'PAYER' ), $role ),
				array_merge( array( 'roleName' => 'LABEL_OWNER' ), $role ),
			),
		);

		$response = $this->post( 'payments/v3/payment-authorization', apply_filters( 'woocommerce_shiptastic_usps_payment_authorization_request', $request, $this ) );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$body  = $response->get_body();
		$token = isset( $body['paymentAuthorizationToken'] ) ? $body['paymentAuthorizationToken'] : '';

		if ( empty( $token ) ) {
			return new ShipmentError( 'usps_payment', _x( 'USPS did not return a payment authorization token.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		/**
		 * The token is valid for several hours; cache it conservatively and refetch on an authentication failure.
		 */
		set_transient( self::PAYMENT_TOKEN_TRANSIENT . ( $this->is_sandbox() ? '_sandbox' : '' ), $token, HOUR_IN_SECONDS );

		return $token;
	}

	protected function invalidate_payment_token() {
		delete_transient( self::PAYMENT_TOKEN_TRANSIENT );
		delete_transient( self::PAYMENT_TOKEN_TRANSIENT . '_sandbox' );
	}

	/* ---------------------------------------------------------------------
	 * Labels
	 * ------------------------------------------------------------------- */

	/**
	 * Create the label for a Shipment label object: imports the shipment, stores the returned tracking number and the
	 * rendered label (PDF) on the label.
	 *
	 * @param Simple $label
	 *
	 * @return true|ShipmentError
	 */
	public function get_label( $label ) {
		$shipment = $label->get_shipment();

		if ( ! $shipment ) {
			return new ShipmentError( 'usps_shipment', _x( 'Invalid shipment.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$payment_token = $this->get_payment_token();

		if ( is_a( $payment_token, '\Vendidero\Shiptastic\ShipmentError' ) ) {
			return $payment_token;
		}

		$is_return     = 'return' === $label->get_type();
		/**
		 * Domestic mail includes US territories and military mail (see Shipment::is_shipping_domestic()), which may
		 * still require a customs form (see Shipment::is_shipping_international()).
		 */
		$is_intl       = ! $shipment->is_shipping_domestic();
		$request       = $is_intl ? $this->build_international_request( $label ) : $this->build_domestic_request( $label );
		$endpoint      = $is_intl ? 'international-labels/v3/international-label' : 'labels/v3/label';
		$filter_suffix = $is_intl ? 'international' : 'domestic';

		/**
		 * Allow adjusting the label request before it is sent to USPS.
		 *
		 * @param array  $request The request body.
		 * @param Simple $label   The label object.
		 */
		$request = apply_filters( "woocommerce_shiptastic_usps_{$filter_suffix}_label_request", $request, $label );

		$response = $this->post(
			$endpoint,
			$request,
			array(
				'X-Payment-Authorization-Token' => $payment_token,
				'Accept'                        => 'multipart/form-data',
			)
		);

		/**
		 * The cached payment token may have expired; refetch once and retry.
		 */
		if ( $response->is_error() && in_array( $response->get_code(), array( 401, 403 ), true ) ) {
			$payment_token = $this->get_payment_token( true );

			if ( ! is_a( $payment_token, '\Vendidero\Shiptastic\ShipmentError' ) ) {
				$response = $this->post(
					$endpoint,
					$request,
					array(
						'X-Payment-Authorization-Token' => $payment_token,
						'Accept'                        => 'multipart/form-data',
					)
				);
			}
		}

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$parsed = $this->parse_label_response( $response );

		if ( is_a( $parsed, '\Vendidero\Shiptastic\ShipmentError' ) ) {
			return $parsed;
		}

		$error    = new ShipmentError();
		$metadata = $parsed['metadata'];

		if ( ! empty( $metadata['trackingNumber'] ) ) {
			$label->set_number( wc_clean( $metadata['trackingNumber'] ) );
		}

		$label->save();

		if ( '' !== $parsed['image'] ) {
			if ( ! $label->upload_label_file( $parsed['image'] ) ) {
				$error->add_soft_error( 'upload', _x( 'Error while uploading the USPS label.', 'usps', 'shiptastic-integration-for-usps' ) );
			}
		} else {
			$error->add( 'label', _x( 'The USPS API did not return a label.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$label->save();

		return $error->has_errors() ? $error : true;
	}

	/**
	 * Build the request body for a domestic (US → US) label.
	 *
	 * @param Simple $label
	 *
	 * @return array
	 */
	protected function build_domestic_request( $label ) {
		$shipment  = $label->get_shipment();
		$is_return = 'return' === $label->get_type();
		$provider  = $shipment->get_shipping_provider_instance();

		// For returns, the merchant (sender) is the recipient and the customer is the sender.
		$to_address   = $is_return ? $this->get_sender_address( $shipment ) : $this->get_recipient_address( $shipment );
		$from_address = $is_return ? $this->get_recipient_address( $shipment ) : $this->get_sender_address( $shipment );

		$printer = ( $provider && is_callable( array( $provider, 'get_printer_params' ) ) ) ? $provider->get_printer_params( $label->get_page_format() ) : array();
		$printer = wp_parse_args(
			$printer,
			array(
				'imageType' => 'PDF',
				'labelType' => '4X6LABEL',
			)
		);

		$package = array(
			'mailClass'                    => $label->get_product_id() ? $label->get_product_id() : 'USPS_GROUND_ADVANTAGE',
			'rateIndicator'                => $this->get_rate_indicator( $label ),
			'processingCategory'           => apply_filters( 'woocommerce_shiptastic_usps_processing_category', 'MACHINABLE', $label ),
			'destinationEntryFacilityType' => 'NONE',
			'weightUOM'                    => 'lb',
			'weight'                       => Package::to_lb( $label->get_weight() ),
			'dimensionsUOM'                => 'in',
			'length'                       => Package::to_in( $label->get_length() ),
			'width'                        => Package::to_in( $label->get_width() ),
			'height'                       => Package::to_in( $label->get_height() ),
			'mailingDate'                  => $label->get_shipping_date() ? $label->get_shipping_date() : gmdate( 'Y-m-d' ),
		);

		$package = array_merge( $package, $this->get_services_payload( $label ) );

		$request = array(
			'imageInfo'          => array(
				'imageType'       => $printer['imageType'],
				'labelType'       => $printer['labelType'],
				'receiptOption'   => 'NONE',
				'suppressPostage' => false,
				'returnLabel'     => $is_return,
			),
			'toAddress'          => $to_address,
			'fromAddress'        => $from_address,
			'packageDescription' => $this->clean_request( $package ),
		);

		/**
		 * Domestic shipments to/from US territories outside the US customs territory and military mail (APO/FPO/DPO)
		 * need a customs form (PS Form 2976).
		 */
		if ( $shipment->is_shipping_international() ) {
			$request['customsForm'] = $this->build_customs_form( $shipment );
		}

		/**
		 * Delivery to a Post Office (Hold For Pickup) or a USPS Smart Locker chosen by the customer. The shipment
		 * address has been replaced by the location's address already.
		 */
		if ( ! $is_return && $shipment->has_pickup_location() && ( $location = $shipment->get_pickup_location() ) ) {
			$facility = $this->get_pickup_location_facility( $location );

			if ( ! empty( $facility['facility_id'] ) ) {
				$request['toAddress'] = array_merge(
					$request['toAddress'],
					$this->clean_request(
						array(
							'email' => $shipment->get_email(),
							'phone' => $shipment->get_phone(),
						)
					),
					array(
						'locker' === $facility['type'] ? 'parcelLockerDelivery' : 'holdForPickup' => true,
						'facilityId' => $facility['facility_id'],
					)
				);

				if ( 'locker' !== $facility['type'] ) {
					$request['fromAddress'] = array_merge(
						$this->clean_request(
							array(
								'firstName' => $shipment->get_sender_first_name(),
								'lastName'  => $shipment->get_sender_last_name(),
								'email'     => $shipment->get_sender_email(),
								'phone'     => $shipment->get_sender_phone(),
							)
						),
						$request['fromAddress']
					);
				}

				// Parcel Locker labels do not support customs forms.
				if ( 'locker' === $facility['type'] ) {
					unset( $request['customsForm'] );
				}
			}
		}

		return $request;
	}

	/**
	 * Pickup location codes consist of the location type (P = Post Office/Hold For Pickup, L = Parcel Locker) and
	 * the USPS facility ID, see USPS::get_pickup_location_from_api_response().
	 *
	 * @param \Vendidero\Shiptastic\ShippingProvider\PickupLocation $location
	 *
	 * @return array type (post_office|locker), facility_id
	 */
	public function get_pickup_location_facility( $location ) {
		$code = (string) $location->get_code( 'edit' );
		$type = 'L' === strtoupper( substr( $code, 0, 1 ) ) ? 'locker' : 'post_office';

		return array(
			'type'        => $type,
			'facility_id' => substr( $code, 1 ),
		);
	}

	/**
	 * Build the request body for an international (US → abroad) label, including the customs form.
	 *
	 * @param Simple $label
	 *
	 * @return array
	 */
	protected function build_international_request( $label ) {
		$shipment = $label->get_shipment();
		$provider = $shipment->get_shipping_provider_instance();

		$printer = ( $provider && is_callable( array( $provider, 'get_printer_params' ) ) ) ? $provider->get_printer_params( $label->get_page_format() ) : array();
		$printer = wp_parse_args(
			$printer,
			array(
				'imageType' => 'PDF',
				'labelType' => '4X6LABEL',
			)
		);

		$package = array(
			'mailClass'          => $label->get_product_id() ? $label->get_product_id() : 'PRIORITY_MAIL_INTERNATIONAL',
			'rateIndicator'      => $this->get_rate_indicator( $label ),
			'processingCategory' => apply_filters( 'woocommerce_shiptastic_usps_processing_category', 'MACHINABLE', $label ),
			'weightUOM'          => 'lb',
			'weight'             => Package::to_lb( $label->get_weight() ),
			'dimensionsUOM'      => 'in',
			'length'             => Package::to_in( $label->get_length() ),
			'width'              => Package::to_in( $label->get_width() ),
			'height'             => Package::to_in( $label->get_height() ),
			'mailingDate'        => $label->get_shipping_date() ? $label->get_shipping_date() : gmdate( 'Y-m-d' ),
		);

		$package = array_merge( $package, $this->get_services_payload( $label ) );

		// International shipments need a non-delivery instruction (what USPS does if it cannot deliver).
		$package['packageOptions'] = wp_parse_args(
			isset( $package['packageOptions'] ) ? $package['packageOptions'] : array(),
			array( 'nonDeliveryOption' => apply_filters( 'woocommerce_shiptastic_usps_non_delivery_option', 'RETURN', $label ) )
		);

		$sender_address = $this->get_sender_address( $shipment, true );

		return array(
			'imageInfo'          => array(
				'imageType'     => $printer['imageType'],
				'labelType'     => $printer['labelType'],
				'receiptOption' => 'NONE',
			),
			'toAddress'          => $this->get_recipient_address( $shipment, true ),
			'fromAddress'        => $sender_address,
			'senderAddress'      => $sender_address,
			'packageDescription' => $this->clean_request( $package ),
			'customsForm'        => $this->build_customs_form( $shipment ),
		);
	}

	/**
	 * Translate the additional services selected on a label into the USPS packageDescription fields (extraServices and
	 * packageOptions.packageValue for insured value).
	 *
	 * @param Simple $label
	 *
	 * @return array
	 */
	protected function get_services_payload( $label ) {
		$payload  = array();
		$provider = $label->get_shipment() ? $label->get_shipment()->get_shipping_provider_instance() : false;

		if ( ! $provider || ! is_callable( array( $provider, 'get_service_code_map' ) ) ) {
			return $payload;
		}

		$extra_services = array();

		foreach ( $provider->get_service_code_map() as $service_id => $cfg ) {
			if ( ! $label->has_service( $service_id ) ) {
				continue;
			}

			$code = ! empty( $cfg['code'] ) ? (int) $cfg['code'] : 0;

			// Insured value travels in packageOptions.packageValue.
			if ( ! empty( $cfg['amount'] ) ) {
				$amount = $label->get_service_prop( $service_id, 'amount' );

				if ( '' !== (string) $amount ) {
					$amount                    = (float) wc_format_decimal( $amount );
					$payload['packageOptions'] = array( 'packageValue' => $amount );

					if ( $amount > 500 && ! empty( $cfg['code_above_500'] ) ) {
						$code = (int) $cfg['code_above_500'];
					}
				}
			}

			if ( $code > 0 ) {
				$extra_services[] = $code;
			}
		}

		if ( ! empty( $extra_services ) ) {
			$payload['extraServices'] = array_values( array_unique( $extra_services ) );
		}

		return $payload;
	}

	/**
	 * @param Simple $label
	 *
	 * @return string The USPS rateIndicator (e.g. SP for single piece). Filterable per label.
	 */
	protected function get_rate_indicator( $label ) {
		return apply_filters( 'woocommerce_shiptastic_usps_rate_indicator', 'SP', $label );
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param bool                           $international Whether to use the international address shape (country code).
	 *
	 * @return array
	 */
	protected function get_recipient_address( $shipment, $international = false ) {
		$address = array(
			'firm'             => $shipment->get_company(),
			'firstName'        => $shipment->get_first_name(),
			'lastName'         => $shipment->get_last_name(),
			'streetAddress'    => $shipment->get_address_1(),
			'secondaryAddress' => $shipment->get_address_2(),
			'city'             => $shipment->get_city(),
			'phone'            => $shipment->get_phone(),
		);

		if ( $international ) {
			$address['province']             = $shipment->get_state();
			$address['postalCode']           = $shipment->get_postcode();
			$address['country']              = $this->get_country_name( $shipment->get_country() );
			$address['countryISOAlpha2Code'] = $shipment->get_country();
		} else {
			$address['state']   = $this->get_domestic_state( $shipment->get_country(), $shipment->get_state() );
			$address['ZIPCode'] = $shipment->get_postcode();
		}

		return $this->clean_request( $address );
	}

	/**
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param bool                           $international
	 *
	 * @return array
	 */
	protected function get_sender_address( $shipment, $international = false ) {
		$address = array(
			'firm'             => $shipment->get_sender_company(),
			'firstName'        => $shipment->get_sender_first_name(),
			'lastName'         => $shipment->get_sender_last_name(),
			'streetAddress'    => $shipment->get_sender_address_1(),
			'secondaryAddress' => $shipment->get_sender_address_2(),
			'city'             => $shipment->get_sender_city(),
			'phone'            => $shipment->get_sender_phone(),
		);

		if ( $international ) {
			$address['province']             = $shipment->get_sender_state();
			$address['postalCode']           = $shipment->get_sender_postcode();
			$address['country']              = $this->get_country_name( $shipment->get_sender_country() );
			$address['countryISOAlpha2Code'] = $shipment->get_sender_country();
		} else {
			$address['state']   = $this->get_domestic_state( $shipment->get_sender_country(), $shipment->get_sender_state() );
			$address['ZIPCode'] = $shipment->get_sender_postcode();
		}

		return $this->clean_request( $address );
	}

	/**
	 * WooCommerce lists US territories as countries (e.g. PR) while USPS expects them as state codes of domestic
	 * addresses.
	 *
	 * @param string $country
	 * @param string $state
	 *
	 * @return string
	 */
	protected function get_domestic_state( $country, $state ) {
		$country = strtoupper( (string) $country );

		if ( ! empty( $country ) && 'US' !== $country ) {
			return $country;
		}

		return strtoupper( (string) $state );
	}

	/**
	 * @param string $country_code ISO 3166-1 alpha-2 country code.
	 *
	 * @return string The full English country name expected by the USPS international "country" field (the ISO code
	 *                travels separately in countryISOAlpha2Code). Falls back to the code when no name is available.
	 */
	protected function get_country_name( $country_code ) {
		if ( empty( $country_code ) ) {
			return '';
		}

		$name = '';

		// league/iso3166 gives the English short name regardless of the store locale (WooCommerce's own country list is
		// translated, which USPS does not accept).
		if ( class_exists( '\League\ISO3166\ISO3166' ) ) {
			try {
				$data = ( new \League\ISO3166\ISO3166() )->alpha2( $country_code );
				$name = isset( $data['name'] ) ? $data['name'] : '';
			} catch ( \Exception $e ) {
				$name = '';
			}
		}

		if ( '' === $name ) {
			$name = $country_code;
		}

		/**
		 * Filter the country name sent in the USPS international "country" field (the ISO code travels separately in
		 * countryISOAlpha2Code).
		 *
		 * @param string $name         The resolved country name.
		 * @param string $country_code The ISO 3166-1 alpha-2 code.
		 */
		return apply_filters( 'woocommerce_shiptastic_usps_country_name', $name, $country_code );
	}

	/**
	 * Build the customs form (contents) for an international shipment from its items.
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 *
	 * @return array
	 */
	protected function build_customs_form( $shipment ) {
		$base_country = Package::get_base_country();
		$contents     = array();

		foreach ( $shipment->get_items() as $item ) {
			$qty  = max( 1, (int) $item->get_quantity() );
			$name = $item->get_customs_description() ? $item->get_customs_description() : $item->get_name();

			/**
			 * Values and weights are passed per line (itemTotalValue, itemTotalWeight). Item weights are stored per
			 * unit in the shipment's weight unit.
			 */
			$contents[] = $this->clean_request(
				array(
					'itemDescription' => mb_substr( (string) $name, 0, 30 ),
					'itemQuantity'    => $qty,
					'itemTotalValue'  => (float) wc_format_decimal( $item->get_total(), 2 ),
					'weightUOM'       => 'lb',
					'itemTotalWeight' => $item->get_weight() ? Package::to_lb( (float) $item->get_weight() * $qty, $shipment->get_weight_unit() ) : 0,
					'HSTariffNumber'  => $item->get_hs_code(),
					'countryofOrigin' => $item->get_manufacture_country() ? $item->get_manufacture_country() : $base_country,
				)
			);
		}

		return array(
			/**
			 * The customs content type. A webshop ships merchandise (sold goods).
			 *
			 * @param string                         $type     MERCHANDISE|GIFT|DOCUMENTS|SAMPLE|RETURN|OTHER.
			 * @param \Vendidero\Shiptastic\Shipment $shipment The shipment.
			 */
			'customsContentType' => apply_filters( 'woocommerce_shiptastic_usps_customs_content_type', 'MERCHANDISE', $shipment ),
			'contents'           => $contents,
		);
	}

	/* ---------------------------------------------------------------------
	 * Cancel / refund
	 * ------------------------------------------------------------------- */

	/**
	 * Cancel (refund) the shipment behind a label.
	 *
	 * @param Simple $label
	 *
	 * @return true|ShipmentError
	 */
	public function cancel_label( $label ) {
		if ( ! $label->get_number() ) {
			return true;
		}

		$shipment = $label->get_shipment();
		$is_intl  = $shipment ? ! $shipment->is_shipping_domestic() : false;
		$endpoint = ( $is_intl ? 'international-labels/v3/international-label/' : 'labels/v3/label/' ) . rawurlencode( $label->get_number() );

		$response = $this->delete( $endpoint );

		if ( $response->is_error() && 404 !== $response->get_code() ) {
			return $response->get_error();
		}

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Address validation
	 * ------------------------------------------------------------------- */

	/**
	 * Check (standardize) a domestic address via the USPS Addresses API 3.0. Requires the "addresses" scope.
	 *
	 * @see https://developers.usps.com/addressesv3
	 *
	 * @param array $address company, address_1, address_2, city, state, postcode, country
	 *
	 * @return AddressValidationResult
	 */
	public function validate_address( $address ) {
		$country  = strtoupper( (string) $address['country'] );
		$postcode = preg_replace( '/[^0-9]/', '', (string) $address['postcode'] );
		$request  = array(
			'firm'             => $address['company'],
			'streetAddress'    => $address['address_1'],
			'secondaryAddress' => $address['address_2'],
			'city'             => $address['city'],
			'state'            => $this->get_domestic_state( $country, $address['state'] ),
			'ZIPCode'          => substr( $postcode, 0, 5 ),
			'ZIPPlus4'         => strlen( $postcode ) >= 9 ? substr( $postcode, 5, 4 ) : '',
		);

		$response = $this->get( 'addresses/v3/address', $this->clean_request( apply_filters( 'woocommerce_shiptastic_usps_address_validation_request', $request, $address, $this ) ) );
		$messages = array();

		if ( $response->is_error() ) {
			if ( $error = $response->get_error() ) {
				$messages = $error->get_error_messages();
			}

			/**
			 * The address could not be matched (e.g. not found, invalid city/state, multiple matches).
			 */
			return new AddressValidationResult(
				array(
					'status'    => in_array( $response->get_code(), array( 400, 404 ), true ) ? AddressValidationResult::STATUS_INVALID : AddressValidationResult::STATUS_UNVERIFIED,
					'messages'  => $messages,
					'validator' => 'usps',
				)
			);
		}

		$body = wp_parse_args(
			(array) $response->get_body(),
			array(
				'address'        => array(),
				'additionalInfo' => array(),
				'warnings'       => array(),
			)
		);

		$standardized = wp_parse_args(
			(array) $body['address'],
			array(
				'streetAddress'    => '',
				'secondaryAddress' => '',
				'city'             => '',
				'state'            => '',
				'ZIPCode'          => '',
				'ZIPPlus4'         => '',
			)
		);

		$info = wp_parse_args(
			(array) $body['additionalInfo'],
			array(
				'DPVConfirmation'         => '',
				'DPVEnhancedConfirmation' => '',
				'DPVBusiness'             => '',
				'DPVVacant'               => '',
				'DPVCMRA'                 => '',
				'carrierRoute'            => '',
			)
		);

		$suggestion = array(
			'address_1' => wc_clean( (string) $standardized['streetAddress'] ),
			'address_2' => wc_clean( (string) $standardized['secondaryAddress'] ),
			'city'      => wc_clean( (string) $standardized['city'] ),
			// Territories are countries within WooCommerce - keep the original state in that case.
			'state'     => 'US' === $country ? wc_clean( (string) $standardized['state'] ) : $address['state'],
			'postcode'  => wc_clean( (string) $standardized['ZIPCode'] ) . ( ! empty( $standardized['ZIPPlus4'] ) ? '-' . wc_clean( (string) $standardized['ZIPPlus4'] ) : '' ),
		);

		$dpv      = strtoupper( (string) $info['DPVConfirmation'] );
		$enhanced = strtoupper( (string) $info['DPVEnhancedConfirmation'] );
		$status   = AddressValidationResult::STATUS_VALID;

		/**
		 * DPV confirmation: Y = confirmed, D = primary confirmed, secondary (apartment/suite) missing,
		 * S = primary confirmed, secondary not confirmed, N = not confirmed. The enhanced confirmation R indicates that
		 * the address is confirmed but not deliverable by USPS.
		 */
		if ( 'R' === $enhanced ) {
			$status     = AddressValidationResult::STATUS_INVALID;
			$messages[] = _x( 'The address exists but USPS does not deliver to it.', 'usps', 'shiptastic-integration-for-usps' );
		} elseif ( 'N' === $dpv ) {
			$status     = AddressValidationResult::STATUS_INVALID;
			$messages[] = _x( 'The address could not be confirmed as a deliverable address.', 'usps', 'shiptastic-integration-for-usps' );
		} elseif ( 'D' === $dpv ) {
			$status     = AddressValidationResult::STATUS_INCOMPLETE;
			$messages[] = _x( 'The building was found but the apartment, suite or unit number is missing.', 'usps', 'shiptastic-integration-for-usps' );
		} elseif ( 'S' === $dpv ) {
			$status     = AddressValidationResult::STATUS_INCOMPLETE;
			$messages[] = _x( 'The building was found but the apartment, suite or unit number could not be confirmed.', 'usps', 'shiptastic-integration-for-usps' );
		} elseif ( ! $this->addresses_match( $address, $suggestion ) ) {
			$status = AddressValidationResult::STATUS_CORRECTED;
		}

		if ( 'Y' === strtoupper( (string) $info['DPVVacant'] ) ) {
			$messages[] = _x( 'USPS reports the address as vacant.', 'usps', 'shiptastic-integration-for-usps' );
		}

		foreach ( (array) $body['warnings'] as $warning ) {
			if ( is_string( $warning ) && '' !== $warning ) {
				$messages[] = $warning;
			}
		}

		/**
		 * Offer the standardized address in case it differs (incl. ZIP+4), unless the address is not deliverable.
		 */
		$has_suggestion = ! empty( $suggestion['address_1'] ) && AddressValidationResult::STATUS_INVALID !== $status && ! $this->addresses_match( $address, $suggestion, true );

		return new AddressValidationResult(
			array(
				'status'     => $status,
				'suggestion' => $has_suggestion ? $suggestion : array(),
				'messages'   => array_unique( $messages ),
				'validator'  => 'usps',
				'meta'       => array(
					'dpv_confirmation' => $dpv,
					'is_business'      => 'Y' === strtoupper( (string) $info['DPVBusiness'] ),
					'is_vacant'        => 'Y' === strtoupper( (string) $info['DPVVacant'] ),
					'is_cmra'          => 'Y' === strtoupper( (string) $info['DPVCMRA'] ),
					'carrier_route'    => wc_clean( (string) $info['carrierRoute'] ),
				),
			)
		);
	}

	/**
	 * Compare an address with the USPS standardized address. Case, punctuation and common abbreviations
	 * (e.g. Street vs. ST) are ignored.
	 *
	 * @param array $address
	 * @param array $standardized
	 * @param bool $strict Whether to compare the ZIP+4 code too (in case the original address contains one).
	 *
	 * @return bool
	 */
	protected function addresses_match( $address, $standardized, $strict = false ) {
		foreach ( array( 'address_1', 'address_2', 'city', 'state', 'postcode' ) as $field ) {
			$original = isset( $address[ $field ] ) ? (string) $address[ $field ] : '';
			$new      = isset( $standardized[ $field ] ) ? (string) $standardized[ $field ] : '';

			if ( 'postcode' === $field ) {
				$original = preg_replace( '/[^0-9]/', '', $original );
				$new      = preg_replace( '/[^0-9]/', '', $new );

				if ( ! $strict ) {
					$original = substr( $original, 0, 5 );
					$new      = substr( $new, 0, 5 );
				}
			} else {
				$original = $this->normalize_address_line( $original );
				$new      = $this->normalize_address_line( $new );
			}

			if ( $original !== $new ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param string $line
	 *
	 * @return string Uppercase address line without punctuation, using USPS street suffix/unit abbreviations.
	 */
	protected function normalize_address_line( $line ) {
		$line = strtoupper( remove_accents( (string) $line ) );
		$line = preg_replace( '/[^A-Z0-9 ]/', ' ', $line );
		$line = trim( preg_replace( '/\s+/', ' ', $line ) );

		if ( '' === $line ) {
			return '';
		}

		$abbreviations = array(
			'STREET'    => 'ST',
			'AVENUE'    => 'AVE',
			'ROAD'      => 'RD',
			'DRIVE'     => 'DR',
			'BOULEVARD' => 'BLVD',
			'LANE'      => 'LN',
			'COURT'     => 'CT',
			'PLACE'     => 'PL',
			'TERRACE'   => 'TER',
			'PARKWAY'   => 'PKWY',
			'HIGHWAY'   => 'HWY',
			'CIRCLE'    => 'CIR',
			'SQUARE'    => 'SQ',
			'APARTMENT' => 'APT',
			'SUITE'     => 'STE',
			'BUILDING'  => 'BLDG',
			'FLOOR'     => 'FL',
			'NORTH'     => 'N',
			'SOUTH'     => 'S',
			'EAST'      => 'E',
			'WEST'      => 'W',
			'NORTHEAST' => 'NE',
			'NORTHWEST' => 'NW',
			'SOUTHEAST' => 'SE',
			'SOUTHWEST' => 'SW',
		);

		$words = explode( ' ', $line );

		foreach ( $words as $key => $word ) {
			if ( isset( $abbreviations[ $word ] ) ) {
				$words[ $key ] = $abbreviations[ $word ];
			}
		}

		return implode( ' ', $words );
	}

	/* ---------------------------------------------------------------------
	 * Pickup locations (Hold For Pickup Post Offices and Parcel Lockers)
	 * ------------------------------------------------------------------- */

	/**
	 * Find Post Offices offering Hold For Pickup near a ZIP code (or city/state) via the USPS Locations API 3.0.
	 * Requires the "locations" scope.
	 *
	 * @see https://developers.usps.com/locationsv3
	 *
	 * @param array $address postcode, city, state
	 * @param int $limit
	 *
	 * @return array|ShipmentError Raw PostOfficeLocation objects sorted by distance.
	 */
	public function find_hold_for_pickup_locations( $address, $limit = 10 ) {
		$query = array_merge(
			$this->get_location_query( $address ),
			array(
				'pickupService' => 'HOLD_FOR_PICKUP',
				'radius'        => apply_filters( 'woocommerce_shiptastic_usps_pickup_locations_radius', 20 ),
				'limit'         => max( 1, min( 100, absint( $limit ) ) ),
			)
		);

		$response = $this->get( 'locations/v3/post-office-locations', $query );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$body = $response->get_body();

		return isset( $body['locations'] ) ? (array) $body['locations'] : array();
	}

	/**
	 * Find USPS Smart (Parcel) Lockers near a ZIP code (or city/state) via the USPS Locations API 3.0.
	 *
	 * @param array $address postcode, city, state
	 * @param int $limit
	 *
	 * @return array|ShipmentError Raw parcel locker objects.
	 */
	public function find_parcel_lockers( $address, $limit = 10 ) {
		$query = array_merge(
			$this->get_location_query( $address ),
			array(
				'limit' => max( 1, min( 100, absint( $limit ) ) ),
			)
		);

		$response = $this->get( 'locations/v3/parcel-locker-locations', $query );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$body = $response->get_body();

		return is_array( $body ) ? array_values( array_filter( $body, 'is_array' ) ) : array();
	}

	/**
	 * @param array $address
	 *
	 * @return array ZIPCode (preferred) or city and state.
	 */
	protected function get_location_query( $address ) {
		$address  = wp_parse_args(
			(array) $address,
			array(
				'postcode' => '',
				'city'     => '',
				'state'    => '',
				'country'  => 'US',
			)
		);
		$postcode = substr( preg_replace( '/[^0-9]/', '', (string) $address['postcode'] ), 0, 5 );

		if ( 5 === strlen( $postcode ) ) {
			return array( 'ZIPCode' => $postcode );
		}

		return $this->clean_request(
			array(
				'city'  => $address['city'],
				'state' => $this->get_domestic_state( $address['country'], $address['state'] ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Tracking
	 * ------------------------------------------------------------------- */

	/**
	 * Max number of tracking numbers per Tracking 3.2 request.
	 */
	const TRACKING_BATCH_SIZE = 35;

	/**
	 * Retrieve the current status of (up to 35) shipments via the Tracking API 3.2 (PTR 3.2). The legacy Tracking 3.0
	 * API (GET tracking/v3/tracking/{trackingNumber}) is retired by USPS on July 31, 2027.
	 *
	 * Requires the "tracking" scope for the USPS app.
	 *
	 * @see https://developers.usps.com/trackingv3r2
	 *
	 * @param Shipment[] $shipments
	 *
	 * @return ShipmentStatus[]|ShipmentError ShipmentStatus objects keyed by tracking number. Tracking numbers unknown to USPS (yet) are omitted.
	 */
	public function track( $shipments ) {
		$shipments_by_number = array();

		foreach ( $shipments as $shipment ) {
			$tracking_number = strtoupper( preg_replace( '/\s+/', '', (string) $shipment->get_tracking_id() ) );

			if ( ! empty( $tracking_number ) ) {
				$shipments_by_number[ $tracking_number ] = $shipment;
			}
		}

		$statuses = array();

		foreach ( array_chunk( $shipments_by_number, self::TRACKING_BATCH_SIZE, true ) as $batch ) {
			$request = array();

			foreach ( $batch as $tracking_number => $shipment ) {
				$request[] = array( 'trackingNumber' => (string) $tracking_number );
			}

			$response = $this->post( 'tracking/v3r2/tracking', apply_filters( 'woocommerce_shiptastic_usps_tracking_request', $request, $batch, $this ) );

			if ( $response->is_error() ) {
				// All tracking numbers of the batch are unknown (yet).
				if ( 404 === $response->get_code() ) {
					continue;
				}

				return $response->get_error();
			}

			$body = $response->get_body();

			/**
			 * The response is a list of tracking details (200) or, in case not all tracking numbers were found, a
			 * multi-status (207) list containing the details (statusCode 200) and errors (e.g. statusCode 404).
			 */
			foreach ( (array) $body as $detail ) {
				if ( ! is_array( $detail ) || empty( $detail['trackingNumber'] ) ) {
					continue;
				}

				if ( isset( $detail['statusCode'] ) && '200' !== (string) $detail['statusCode'] ) {
					continue;
				}

				$tracking_number = strtoupper( wc_clean( $detail['trackingNumber'] ) );

				if ( ! isset( $batch[ $tracking_number ] ) ) {
					continue;
				}

				$shipment = $batch[ $tracking_number ];

				if ( $status = $this->parse_tracking_detail( $shipment, $detail ) ) {
					$statuses[ $shipment->get_tracking_id() ] = $status;
				}
			}
		}

		return $statuses;
	}

	/**
	 * @param Shipment $shipment
	 * @param array    $detail A TrackingDetail of the Tracking 3.2 response.
	 *
	 * @return ShipmentStatus|null
	 */
	protected function parse_tracking_detail( $shipment, $detail ) {
		$detail = wp_parse_args(
			$detail,
			array(
				'status'                  => '',
				'statusCategory'          => '',
				'statusSummary'           => '',
				'deliveryDateExpectation' => array(),
				'trackingEvents'          => array(),
			)
		);

		// Events are returned in reverse chronological order.
		$latest_event = wp_parse_args(
			isset( $detail['trackingEvents'][0] ) && is_array( $detail['trackingEvents'][0] ) ? $detail['trackingEvents'][0] : array(),
			array(
				'eventType'      => '',
				'eventCode'      => '',
				'eventTimestamp' => '',
				'GMTTimestamp'   => '',
				'GMTOffset'      => '',
				'eventCity'      => '',
				'eventState'     => '',
				'eventZIPCode'   => '',
				'eventCountry'   => '',
				'firm'           => '',
				'recipientName'  => '',
			)
		);

		$category   = wc_clean( $detail['statusCategory'] );
		$event_code = strtoupper( wc_clean( $latest_event['eventCode'] ) );
		$status     = '' !== $category ? $category : $event_code;

		if ( '' === $status && '' === $detail['status'] ) {
			return null;
		}

		$category_key = sanitize_title( $category );

		/**
		 * USPS status categories (see Pub 199 Appendix G) - the event code of the latest event is used as fallback,
		 * e.g. 01 = Delivered, OF = Out for delivery, MA/GX = Pre-Shipment (shipping label created).
		 */
		$is_delivered        = 'delivered' === $category_key || in_array( $event_code, array( '01' ), true );
		$is_out_for_delivery = ! $is_delivered && ( 'out-for-delivery' === $category_key || 'OF' === $event_code );
		$is_pre_shipment     = 'pre-shipment' === $category_key || ( '' === $category_key && in_array( $event_code, array( 'MA', 'GX' ), true ) );
		$is_in_transit       = ! $is_pre_shipment && ! empty( $detail['trackingEvents'] );

		$last_updated = $this->parse_tracking_datetime( $latest_event['GMTTimestamp'] );

		if ( ! $last_updated ) {
			$last_updated = $this->parse_tracking_datetime( $latest_event['eventTimestamp'] );
		}

		$current_location = array();

		if ( ! empty( $latest_event['eventCity'] ) || ! empty( $latest_event['eventZIPCode'] ) ) {
			$current_location = array(
				'city'     => wc_clean( $latest_event['eventCity'] ),
				'state'    => wc_clean( $latest_event['eventState'] ),
				'postcode' => wc_clean( $latest_event['eventZIPCode'] ),
				'country'  => ! empty( $latest_event['eventCountry'] ) ? wc_clean( $latest_event['eventCountry'] ) : 'US',
			);
		}

		$delivered_at        = $is_delivered && $last_updated ? clone $last_updated : null;
		$delivery_located_at = '';

		/**
		 * The delivery location is part of the event description, e.g. "Delivered, Front Door/Porch".
		 */
		if ( $is_delivered && false !== strpos( $latest_event['eventType'], ',' ) ) {
			$delivery_located_at = trim( substr( $latest_event['eventType'], strpos( $latest_event['eventType'], ',' ) + 1 ) );
		}

		$args = array(
			'status'                => $status,
			'status_description'    => wc_clean( ! empty( $detail['status'] ) ? $detail['status'] : $latest_event['eventType'] ),
			'is_delivered'          => $is_delivered,
			'is_in_transit'         => $is_in_transit,
			'is_out_for_delivery'   => $is_out_for_delivery,
			'last_updated'          => $last_updated,
			'delivered_at'          => $delivered_at,
			'estimated_delivery_at' => $is_delivered ? null : $this->get_estimated_delivery_date( (array) $detail['deliveryDateExpectation'], $latest_event ),
			'current_location'      => $current_location,
			'delivery_located_at'   => wc_clean( $delivery_located_at ),
			'delivery_received_by'  => wc_clean( ! empty( $latest_event['recipientName'] ) ? $latest_event['recipientName'] : ( $is_delivered ? $latest_event['firm'] : '' ) ),
		);

		/**
		 * Filter the shipment status data parsed from a USPS tracking detail.
		 *
		 * @param array    $args     The ShipmentStatus arguments.
		 * @param array    $detail   The USPS TrackingDetail.
		 * @param Shipment $shipment The shipment.
		 */
		$args = apply_filters( 'woocommerce_shiptastic_usps_shipment_status_args', $args, $detail, $shipment );

		return new ShipmentStatus( $shipment, $args );
	}

	/**
	 * @param string $timestamp ISO 8601 timestamp, e.g. 2025-02-07T12:55:12-05:00 or 2025-02-07T17:55:12Z.
	 *
	 * @return \WC_DateTime|null UTC date time.
	 */
	protected function parse_tracking_datetime( $timestamp ) {
		$timestamp = wc_clean( (string) $timestamp );

		// Dates without a time (e.g. 2025-02-07) do not contain enough information.
		if ( empty( $timestamp ) || false === strpos( $timestamp, 'T' ) ) {
			return null;
		}

		try {
			$datetime = new \WC_DateTime( $timestamp );
			$datetime->setTimezone( new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			$datetime = null;
		}

		return $datetime;
	}

	/**
	 * The expected/predicted delivery date is returned as local date (and optionally a local delivery window,
	 * e.g. 3:15pm) at the destination. The offset of the latest event is used as timezone, the site's timezone otherwise.
	 *
	 * @param array $expectation The deliveryDateExpectation object.
	 * @param array $latest_event
	 *
	 * @return \WC_DateTime|null
	 */
	protected function get_estimated_delivery_date( $expectation, $latest_event ) {
		$expectation = wp_parse_args(
			$expectation,
			array(
				'expectedDeliveryDate'           => '',
				'predictedDeliveryDate'          => '',
				'predictedDeliveryWindowEndTime' => '',
			)
		);

		$is_predicted = ! empty( $expectation['predictedDeliveryDate'] );
		$date         = wc_clean( $is_predicted ? $expectation['predictedDeliveryDate'] : $expectation['expectedDeliveryDate'] );

		if ( empty( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}/', $date ) ) {
			return null;
		}

		$date = substr( $date, 0, 10 );
		$time = '23:59:59';

		if ( $is_predicted && ! empty( $expectation['predictedDeliveryWindowEndTime'] ) ) {
			$window_end = strtotime( '1970-01-01 ' . wc_clean( $expectation['predictedDeliveryWindowEndTime'] ) . ' UTC' );

			if ( false !== $window_end ) {
				$time = gmdate( 'H:i:s', $window_end );
			}
		}

		$timezone = wp_timezone();

		if ( ! empty( $latest_event['GMTOffset'] ) && preg_match( '/^([+-])?(\d{1,2}):?(\d{2})$/', trim( $latest_event['GMTOffset'] ), $matches ) ) {
			try {
				$timezone = new \DateTimeZone( sprintf( '%s%02d:%s', '-' === $matches[1] ? '-' : '+', $matches[2], $matches[3] ) );
			} catch ( \Exception $e ) {
				$timezone = wp_timezone();
			}
		}

		$local = \DateTime::createFromFormat( 'Y-m-d H:i:s', "{$date} {$time}", $timezone );

		if ( ! $local ) {
			return null;
		}

		$estimated = new \WC_DateTime( '@' . $local->getTimestamp() );
		$estimated->setTimezone( new \DateTimeZone( 'UTC' ) );

		return $estimated;
	}

	/* ---------------------------------------------------------------------
	 * Dispatches: SCAN Forms (manifests) and Carrier Pickups
	 * ------------------------------------------------------------------- */

	/**
	 * Create a SCAN Form (PS Form 5630) linking the labels of a dispatch via the USPS SCAN Form API 3.0. USPS scans
	 * the form at acceptance which creates an acceptance event for each label. Requires the "scan-forms" scope.
	 *
	 * @see https://developers.usps.com/scanv3
	 *
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 * @param string[] $tracking_numbers
	 *
	 * @return array|ShipmentError manifest_number, file (PDF)
	 */
	public function create_scan_form( $dispatch, $tracking_numbers ) {
		$sender   = $this->get_dispatch_sender_address( $dispatch );
		$date     = $dispatch->get_date_dispatch() ? $dispatch->get_date_dispatch() : new \WC_DateTime( 'now', wp_timezone() );
		$postcode = preg_replace( '/[^0-9]/', '', (string) $sender['postcode'] );
		$request  = array(
			'imageInfo'                    => array(
				'imageType' => 'PDF',
				'labelType' => '8.5X11LABEL',
			),
			'mailingDate'                  => $date->date_i18n( 'Y-m-d' ),
			// Labels created on previous days (e.g. created in advance) are moved to the mailing date of the form.
			'overwriteMailingDate'         => true,
			'entryFacilityZIPCode'         => substr( $postcode, 0, 5 ),
			'destinationEntryFacilityType' => 'NONE',
			'shipment'                     => array(
				'trackingNumbers' => array_values( $tracking_numbers ),
			),
			'fromAddress'                  => $this->clean_request(
				array(
					'firstName'        => $sender['first_name'],
					'lastName'         => $sender['last_name'],
					'firm'             => $sender['company'],
					'streetAddress'    => $sender['address_1'],
					'secondaryAddress' => $sender['address_2'],
					'city'             => $sender['city'],
					'state'            => $this->get_domestic_state( $sender['country'], $sender['state'] ),
					'ZIPCode'          => substr( $postcode, 0, 5 ),
					'ZIPPlus4'         => strlen( $postcode ) >= 9 ? substr( $postcode, 5, 4 ) : '',
				)
			),
		);

		/**
		 * Tie the SCAN Form to the items of the pickup.
		 */
		if ( $dispatch->has_pickup() && $dispatch->get_pickup_confirmation() ) {
			$request['pickupConfirmationNumber'] = $dispatch->get_pickup_confirmation();
		}

		$response = $this->post( 'scan-forms/v3/scan-form', apply_filters( 'woocommerce_shiptastic_usps_scan_form_request', $request, $dispatch, $this ), array( 'Accept' => 'multipart/form-data' ) );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$parsed = $this->parse_label_response( $response, 'manifestNumber' );

		if ( is_a( $parsed, '\Vendidero\Shiptastic\ShipmentError' ) ) {
			return $parsed;
		}

		$file = (string) $parsed['image'];

		/**
		 * The SCAN Form image is always Base64 encoded (regardless of the Content-Transfer-Encoding header).
		 */
		if ( '' !== $file && 0 !== strpos( ltrim( $file ), '%PDF' ) ) {
			$decoded = base64_decode( preg_replace( '/\s+/', '', $file ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

			if ( false !== $decoded ) {
				$file = $decoded;
			}
		}

		return array(
			'manifest_number' => isset( $parsed['metadata']['manifestNumber'] ) ? wc_clean( $parsed['metadata']['manifestNumber'] ) : '',
			'file'            => $file,
		);
	}

	/**
	 * Schedule a Carrier Pickup via the USPS Carrier Pickup API 3.0. Pickups are available Monday to Saturday.
	 *
	 * @see https://developers.usps.com/carrierpickupv3
	 *
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 *
	 * @return array|ShipmentError confirmation_number, pickup_date, etag
	 */
	public function schedule_pickup( $dispatch ) {
		$response = $this->post( 'pickup/v3/carrier-pickup', apply_filters( 'woocommerce_shiptastic_usps_carrier_pickup_request', $this->get_pickup_request( $dispatch ), $dispatch, $this ) );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$body = (array) $response->get_body();

		if ( empty( $body['confirmationNumber'] ) ) {
			return new ShipmentError( 'usps_pickup', _x( 'USPS did not return a pickup confirmation number.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		return array(
			'confirmation_number' => wc_clean( $body['confirmationNumber'] ),
			'pickup_date'         => isset( $body['pickupDate'] ) ? wc_clean( $body['pickupDate'] ) : '',
			'etag'                => $this->get_response_header( $response, 'etag' ),
		);
	}

	/**
	 * Update a scheduled pickup (e.g. the packages after shipments have been added). Updates require the current ETag
	 * (If-Match header, valid for an hour) which is retrieved first.
	 *
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 *
	 * @return true|ShipmentError
	 */
	public function update_pickup( $dispatch ) {
		$confirmation = rawurlencode( $dispatch->get_pickup_confirmation() );
		$current      = $this->get( "pickup/v3/carrier-pickup/{$confirmation}" );

		if ( $current->is_error() ) {
			return $current->get_error();
		}

		$body = (array) $current->get_body();
		$etag = $this->get_response_header( $current, 'etag' );

		$body['carrierPickupRequest'] = $this->get_pickup_request( $dispatch, isset( $body['pickupDate'] ) ? $body['pickupDate'] : '' );

		$response = $this->put( "pickup/v3/carrier-pickup/{$confirmation}", $body, array_filter( array( 'If-Match' => $etag ) ) );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		return true;
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 *
	 * @return true|ShipmentError
	 */
	public function cancel_pickup( $dispatch ) {
		$response = $this->delete( 'pickup/v3/carrier-pickup/' . rawurlencode( $dispatch->get_pickup_confirmation() ) );

		if ( $response->is_error() && 404 !== $response->get_code() ) {
			return $response->get_error();
		}

		return true;
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 * @param string $pickup_date Y-m-d, defaults to the pickup date of the dispatch.
	 *
	 * @return array SchedulePickupRequest
	 */
	protected function get_pickup_request( $dispatch, $pickup_date = '' ) {
		$sender   = $this->get_dispatch_sender_address( $dispatch );
		$postcode = preg_replace( '/[^0-9]/', '', (string) $sender['postcode'] );
		$packages = array();
		$weight   = 0.0;

		foreach ( $dispatch->get_shipments() as $shipment ) {
			$label = $shipment->get_label();
			$type  = $this->get_pickup_package_type( $shipment, $label );

			if ( ! isset( $packages[ $type ] ) ) {
				$packages[ $type ] = array(
					'packageType'     => $type,
					'packageCount'    => 0,
					'trackingNumbers' => array(),
				);
			}

			++$packages[ $type ]['packageCount'];

			if ( $shipment->get_tracking_id() ) {
				$packages[ $type ]['trackingNumbers'][] = $shipment->get_tracking_id();
			}

			$weight += $label ? (float) $label->get_weight() : (float) wc_get_weight( (float) $shipment->get_total_weight(), 'kg', $shipment->get_weight_unit() );
		}

		$location     = $dispatch->get_pickup_location() ? $dispatch->get_pickup_location() : 'FRONT_DOOR';
		$instructions = $dispatch->get_pickup_instructions();

		// Special instructions are required for the OTHER package location.
		if ( 'OTHER' === $location && empty( $instructions ) ) {
			$instructions = _x( 'Please see the parcels at the pickup address.', 'usps', 'shiptastic-integration-for-usps' );
		}

		if ( empty( $pickup_date ) ) {
			$pickup_date = $dispatch->get_pickup_date() ? $dispatch->get_pickup_date()->date_i18n( 'Y-m-d' ) : '';
		}

		$contact = array();

		if ( ! empty( $sender['email'] ) ) {
			$contact[] = array( 'email' => $sender['email'] );
		}

		return array(
			'pickupDate'      => $pickup_date,
			'pickupAddress'   => $this->clean_request(
				array(
					'firstName' => $sender['first_name'],
					'lastName'  => $sender['last_name'] ? $sender['last_name'] : $sender['company'],
					'firm'      => $sender['company'],
					'address'   => array(
						'streetAddress'    => $sender['address_1'],
						'secondaryAddress' => $sender['address_2'],
						'city'             => $sender['city'],
						'state'            => $this->get_domestic_state( $sender['country'], $sender['state'] ),
						'ZIPCode'          => substr( $postcode, 0, 5 ),
						'ZIPPlus4'         => strlen( $postcode ) >= 9 ? substr( $postcode, 5, 4 ) : '',
					),
					'contact'   => $contact,
				)
			),
			'packages'        => array_values( array_map( array( $this, 'clean_request' ), $packages ) ),
			// The estimated total weight in pounds.
			'estimatedWeight' => max( 1, (int) ceil( Package::to_lb( $weight ) ) ),
			'pickupLocation'  => $this->clean_request(
				array(
					'packageLocation'     => $location,
					'specialInstructions' => $instructions,
				)
			),
		);
	}

	/**
	 * Map the label's mail class to the Carrier Pickup package type.
	 *
	 * @param \Vendidero\Shiptastic\Shipment $shipment
	 * @param \Vendidero\Shiptastic\Labels\Label|false $label
	 *
	 * @return string
	 */
	protected function get_pickup_package_type( $shipment, $label ) {
		$mail_class = $label ? strtoupper( (string) $label->get_product_id() ) : '';
		$type       = 'OTHER';

		if ( false !== strpos( $mail_class, 'INTERNATIONAL' ) ) {
			$type = 'INTERNATIONAL';
		} elseif ( false !== strpos( $mail_class, 'RETURN' ) ) {
			$type = 'RETURNS';
		} elseif ( 0 === strpos( $mail_class, 'PRIORITY_MAIL_EXPRESS' ) ) {
			$type = 'PRIORITY_MAIL_EXPRESS';
		} elseif ( 0 === strpos( $mail_class, 'PRIORITY_MAIL' ) ) {
			$type = 'PRIORITY_MAIL';
		} elseif ( 0 === strpos( $mail_class, 'USPS_GROUND_ADVANTAGE' ) ) {
			$type = 'USPS_GROUND_ADVANTAGE';
		} elseif ( 0 === strpos( $mail_class, 'FIRST-CLASS' ) ) {
			$type = 'FIRST-CLASS_PACKAGE_SERVICE';
		}

		return apply_filters( 'woocommerce_shiptastic_usps_pickup_package_type', $type, $shipment, $label );
	}

	/**
	 * @param \Vendidero\Shiptastic\Dispatches\Dispatch $dispatch
	 *
	 * @return array
	 */
	protected function get_dispatch_sender_address( $dispatch ) {
		return wp_parse_args(
			(array) $dispatch->get_sender_address(),
			array(
				'first_name' => '',
				'last_name'  => '',
				'company'    => '',
				'address_1'  => '',
				'address_2'  => '',
				'city'       => '',
				'state'      => '',
				'postcode'   => '',
				'country'    => 'US',
				'email'      => '',
				'phone'      => '',
			)
		);
	}

	/**
	 * @param Response $response
	 * @param string $name Case-insensitive header name.
	 *
	 * @return string
	 */
	protected function get_response_header( $response, $name ) {
		foreach ( (array) $response->get_headers() as $key => $value ) {
			if ( strtolower( $key ) === strtolower( $name ) ) {
				return is_array( $value ) ? (string) reset( $value ) : (string) $value;
			}
		}

		return '';
	}

	/**
	 * Lightweight connectivity/credentials check: authenticate and obtain a payment authorization token.
	 *
	 * @return true|ShipmentError
	 */
	public function test_connection() {
		$auth = $this->get_auth_api();

		if ( ! $auth->is_connected() ) {
			return new ShipmentError( 'usps_auth', _x( 'Please enter your USPS API consumer key and secret.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$response = $auth->auth();

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$payment_token = $this->get_payment_token( true );

		if ( is_a( $payment_token, '\Vendidero\Shiptastic\ShipmentError' ) ) {
			return $payment_token;
		}

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * Recursively remove empty (but not zero/false) values from a request array so USPS does not reject blank fields.
	 *
	 * @param array $request
	 *
	 * @return array
	 */
	protected function clean_request( $request ) {
		foreach ( $request as $key => $value ) {
			if ( is_array( $value ) ) {
				$request[ $key ] = $this->clean_request( $value );

				if ( empty( $request[ $key ] ) ) {
					unset( $request[ $key ] );
				}
			} elseif ( '' === $value || null === $value ) {
				unset( $request[ $key ] );
			}
		}

		return $request;
	}

	/**
	 * Parse a USPS label response. The label endpoints answer with multipart/form-data: a JSON "labelMetadata" part and
	 * a binary (PDF/TIFF) "labelImage" part.
	 *
	 * @param Response $response
	 *
	 * @return array|ShipmentError array( 'metadata' => array, 'image' => binary ).
	 */
	protected function parse_label_response( $response, $metadata_key = 'trackingNumber' ) {
		$content_type = $this->get_response_content_type( $response );
		$raw          = $response->get_body_raw();

		// Some error responses or single-part answers come back as plain JSON.
		if ( false === stripos( $content_type, 'multipart/' ) ) {
			$body = json_decode( $raw, true );

			if ( is_array( $body ) && isset( $body[ $metadata_key ] ) ) {
				$image = '';
				if ( ! empty( $body['labelImage'] ) ) {
					$image = base64_decode( $body['labelImage'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				}
				return array(
					'metadata' => $body,
					'image'    => $image,
				);
			}

			return new ShipmentError( 'usps_label_parse', _x( 'Unexpected USPS label response.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		if ( ! preg_match( '/boundary="?([^";]+)"?/i', $content_type, $matches ) ) {
			return new ShipmentError( 'usps_label_parse', _x( 'Could not read the USPS label response.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$boundary = $matches[1];
		$parts    = explode( '--' . $boundary, $raw );
		$result   = array(
			'metadata' => array(),
			'image'    => '',
		);

		foreach ( $parts as $part ) {
			$part = ltrim( $part, "\r\n" );

			if ( '' === $part || '--' === substr( $part, 0, 2 ) ) {
				continue;
			}

			$segments = preg_split( "/\r\n\r\n/", $part, 2 );

			if ( count( $segments ) < 2 ) {
				continue;
			}

			list( $part_headers, $part_body ) = $segments;
			$part_body                        = rtrim( $part_body, "\r\n" );

			if ( false !== stripos( $part_headers, 'application/json' ) ) {
				$result['metadata'] = json_decode( $part_body, true );
			} else {
				// The image part may be base64-encoded (Content-Transfer-Encoding: base64) or raw binary.
				if ( false !== stripos( $part_headers, 'base64' ) ) {
					$part_body = base64_decode( $part_body ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				}

				$result['image'] = $part_body;
			}
		}

		return $result;
	}

	/**
	 * @param Response $response
	 *
	 * @return string The response Content-Type header (case-insensitive lookup).
	 */
	protected function get_response_content_type( $response ) {
		foreach ( $response->get_headers() as $key => $value ) {
			if ( 'content-type' === strtolower( $key ) ) {
				return is_array( $value ) ? (string) reset( $value ) : (string) $value;
			}
		}

		return '';
	}

	/**
	 * USPS error responses are JSON with an "error" object: { "error": { "code", "message", "errors": [ { "detail" } ] } }.
	 *
	 * @param Response $response
	 *
	 * @return Response
	 */
	protected function parse_error( $response ) {
		$error = new ShipmentError();
		$body  = $response->get_body();
		$code  = $response->get_code();

		if ( isset( $body['error'] ) && is_array( $body['error'] ) ) {
			$api_error = $body['error'];
			$messages  = array();

			if ( ! empty( $api_error['message'] ) ) {
				$messages[] = $api_error['message'];
			}

			if ( ! empty( $api_error['errors'] ) && is_array( $api_error['errors'] ) ) {
				foreach ( $api_error['errors'] as $detail ) {
					if ( ! empty( $detail['detail'] ) ) {
						$messages[] = $detail['detail'];
					} elseif ( ! empty( $detail['title'] ) ) {
						$messages[] = $detail['title'];
					}
				}
			}

			foreach ( array_unique( $messages ) as $message ) {
				$error->add( isset( $api_error['code'] ) ? $api_error['code'] : $code, wp_kses_post( $message ) );
			}
		} elseif ( isset( $body['message'] ) ) {
			$error->add( $code, wp_kses_post( $body['message'] ) );
		} elseif ( isset( $body['error_description'] ) ) {
			// OAuth-style error.
			$error->add( $code, wp_kses_post( $body['error_description'] ) );
		}

		if ( ! $error->has_errors() ) {
			$error->add( $code, _x( 'There was an unknown error calling the USPS API.', 'usps', 'shiptastic-integration-for-usps' ) );
		}

		$response->set_error( $error );

		return $response;
	}
}
