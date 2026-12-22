<?php

namespace Vendidero\Shiptastic\UPS\Api;

use Vendidero\Shiptastic\API\Auth\OAuthGateway;
use Vendidero\Shiptastic\API\Response;
use Vendidero\Shiptastic\API\REST;
use Vendidero\Shiptastic\ImageToPDF;
use Vendidero\Shiptastic\PDFMerger;
use Vendidero\Shiptastic\ShipmentError;
use Vendidero\Shiptastic\Tracking\Helper;
use Vendidero\Shiptastic\Tracking\ShipmentStatus;
use Vendidero\Shiptastic\UPS\Label\Retoure;
use Vendidero\Shiptastic\UPS\Label\Simple;
use Vendidero\Shiptastic\UPS\Package;
use Vendidero\Shiptastic\Shipment;

defined( 'ABSPATH' ) || exit;

class Api extends REST {

	/**
	 * @param Simple|Retoure $label
	 *
	 * @return ShipmentError|true
	 */
	public function cancel_label( $label ) {
		if ( $label->get_number() ) {
			$response = $this->delete( 'shipments/' . $this->get_api_version() . '/void/' . $label->get_number() );

			if ( $response->is_error() ) {
				return $response->get_error();
			} elseif ( isset( $response->get_body()['VoidShipmentResponse']['Response']['ResponseStatus']['Code'] ) && 1 === absint( $response->get_body()['VoidShipmentResponse']['Response']['ResponseStatus']['Code'] ) ) {
				return true;
			}
		}

		return new ShipmentError( 'ups_error', _x( 'There was an error while cancelling the label', 'ups', 'shiptastic-integration-for-ups' ) );
	}

	protected function limit_length( $str, $max_length = -1 ) {
		return wc_shiptastic_substring( $str, 0, $max_length );
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return string
	 */
	protected function get_dimension_unit( $shipment ) {
		$shipper_country = $shipment->get_sender_country();
		$unit            = 'CM';

		if ( in_array( $shipper_country, array( 'US' ), true ) ) {
			$unit = 'IN';
		}

		return apply_filters( 'shiptastic_ups_shipment_dimension_unit', $unit, $shipment );
	}

	/**
	 * Round dimensions up.
	 *
	 * @param string $dimension
	 * @param Shipment $shipment
	 *
	 * @return string
	 */
	protected function get_dimension( $dimension, $shipment ) {
		$label_unit = $shipment->get_dimension_unit();
		$ups_unit   = strtolower( $this->get_dimension_unit( $shipment ) );

		if ( $label_unit !== $ups_unit ) {
			$dimension = wc_get_dimension( $dimension, $ups_unit, $label_unit );
		}

		return apply_filters( 'shiptastic_ups_shipment_dimension', ceil( $dimension ), $shipment );
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return string
	 */
	/**
	 * @param \Vendidero\Shiptastic\UPS\Label\Simple|\Vendidero\Shiptastic\UPS\Label\Retoure $label
	 *
	 * @return array
	 */
	protected function get_label_specification( $label ) {
		if ( 'zpl' === $label->get_print_format() ) {
			return array(
				'LabelImageFormat' => array(
					'Code' => 'ZPL',
				),
				'LabelStockSize'   => array(
					'Height' => '6',
					'Width'  => '4',
				),
			);
		}

		return array(
			'LabelImageFormat' => array(
				'Code' => 'GIF',
			),
		);
	}

	protected function get_weight_unit( $shipment ) {
		$shipper_country = $shipment->get_sender_country();
		$unit            = 'KGS';

		if ( in_array( $shipper_country, array( 'US' ), true ) ) {
			$unit = 'LBS';
		}

		return apply_filters( 'shiptastic_ups_shipment_weight_unit', $unit, $shipment );
	}

	/**
	 * Round weight up to .5.
	 *
	 * @param string $weight
	 * @param Shipment $shipment
	 *
	 * @return string
	 */
	protected function get_weight( $weight, $shipment ) {
		$label_unit = 'kg';
		$ups_unit   = strtolower( $this->get_weight_unit( $shipment ) );

		if ( $label_unit !== $ups_unit ) {
			$weight = wc_get_weight( $weight, $ups_unit, $label_unit );
		}

		return apply_filters( 'shiptastic_ups_shipment_dimension', ceil( (float) $weight * 2 ) / 2, $shipment );
	}

	protected function format_phone_number( $phone_number ) {
		$number_plain = preg_replace( '/[^0-9]/', '', $phone_number );

		return $number_plain;
	}

	protected function get_api_version() {
		return 'v2403';
	}

	public function test_connection() {
		$has_connection = false;

		if ( $this->get_auth_api()->is_connected() ) {
			$response = $this->get( 'track/v1/details/12324' );

			if ( $response->is_error() && 401 !== $response->get_code() ) {
				$has_connection = true;
			}
		}

		return $has_connection;
	}

	public function find_access_points( $address, $limit = 10 ) {
		$address = wp_parse_args(
			$address,
			array(
				'address_1' => '',
				'city'      => '',
				'postcode'  => '',
				'country'   => '',
				'state'     => '',
			)
		);

		$locale      = \Vendidero\Shiptastic\Package::get_locale_info( $address['country'] );
		$measurement = 'en_US' === $locale['default_locale'] ? 'MI' : 'KM';

		$request = array(
			'LocatorRequest' => array(
				'Request'           => array(
					'RequestAction' => 'Locator',
				),
				'OriginAddress'     => array(
					'AddressKeyFormat' => array(
						'AddressLine'        => $address['address_1'],
						'PoliticalDivision2' => $address['city'],
						'PostcodePrimaryLow' => $address['postcode'],
						'CountryCode'        => $address['country'],
					),
					'MaximumListSize'  => $limit,
				),
				'Translate'         => array(
					'Locale' => $locale['default_locale'],
				),
				'UnitOfMeasurement' => array(
					'Code' => $measurement,
				),
			),
		);

		$response = $this->post( 'locations/' . $this->get_api_version() . '/search/availabilities/64', $request );

		/**
		 * Return null on errors (e.g. not connected) to prevent caching the (empty) result.
		 */
		$locations = null;

		if ( ! $response->is_error() ) {
			$body      = $response->get_body();
			$locations = wc_clean( isset( $body['LocatorResponse']['SearchResults']['DropLocation'] ) ? (array) $body['LocatorResponse']['SearchResults']['DropLocation'] : array() );
		}

		return $locations;
	}

	public function find_access_point_by_id( $id, $address ) {
		$address = wp_parse_args(
			$address,
			array(
				'city'     => Package::is_sandbox_mode() ? 'Atlanta' : '',
				'postcode' => '',
				'country'  => '',
			)
		);
		$locale  = \Vendidero\Shiptastic\Package::get_locale_info();

		$request = array(
			'LocatorRequest' => array(
				'Request'                => array(
					'RequestAction' => 'Locator',
				),
				'OriginAddress'          => array(
					'AddressKeyFormat' => array(
						'PoliticalDivision2' => $address['city'],
						'PostcodePrimaryLow' => $address['postcode'],
						'CountryCode'        => $address['country'],
					),
				),
				'Translate'              => array(
					'Locale' => $locale['default_locale'],
				),
				'LocationSearchCriteria' => array(
					'AccessPointSearch' => array(
						'PublicAccessPointID' => $id,
					),
				),
			),
		);

		$response = $this->post( 'locations/' . $this->get_api_version() . '/search/availabilities/64', $request );
		$location = false;

		if ( ! $response->is_error() ) {
			$body      = $response->get_body();
			$locations = wc_clean( isset( $body['LocatorResponse']['SearchResults']['DropLocation'] ) ? (array) $body['LocatorResponse']['SearchResults']['DropLocation'] : array() );

			if ( ! empty( $locations ) ) {
				$location = $locations[0];
			}
		}

		return $location;
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return ShipmentStatus|ShipmentError
	 */
	public function track( $shipment ) {
		$tracking_number = $shipment->get_tracking_id();

		if ( ! empty( $tracking_number ) ) {
			$query = array(
				'locale'           => $this->get_locale( \Vendidero\Shiptastic\Package::get_base_country() ),
				'returnSignature'  => false, // Indicator requesting that the delivery signature image
				'returnMilestones' => false,
				'returnPOD'        => false, // Proof of delivery
			);

			$response = $this->get( 'track/v1/details/' . $tracking_number, $query );

			if ( ! $response->is_error() ) {
				$body            = $response->get_body();
				$track_shipments = isset( $body['trackResponse']['shipment'] ) ? $body['trackResponse']['shipment'] : array();

				foreach ( $track_shipments as $remote_shipment ) {
					$package = isset( $remote_shipment['package'][0] ) ? $remote_shipment['package'][0] : array();
					$package = wp_parse_args(
						$package,
						array(
							'trackingNumber'      => '',
							'deliveryDate'        => array(),
							'deliveryTime'        => array(),
							'activity'            => array(),
							'currentStatus'       => array(),
							'referenceNumber'     => array(),
							'deliveryInformation' => array(),
						)
					);

					$estimated_delivery_date = null;

					$latest_activity = wp_parse_args(
						isset( $package['activity'][0] ) ? $package['activity'][0] : array(),
						array(
							'status'    => array(),
							'location'  => array(),
							'date'      => '',
							'time'      => '',
							'gmtDate'   => '',
							'gmtTime'   => '',
							'gmtOffset' => '',
						)
					);

					$delivery_information = wp_parse_args(
						$package['deliveryInformation'],
						array(
							'location'   => '',
							'receivedBy' => '',
						)
					);

					$latest_delivery_date = wp_parse_args(
						isset( $package['deliveryDate'][0] ) ? $package['deliveryDate'][0] : array(),
						array(
							'type' => '',
							'date' => '', // YYYYMMDD
						)
					);

					$delivery_time = wp_parse_args(
						(array) $package['deliveryTime'],
						array(
							'endTime'   => '', // HHMMSS
							'startTime' => '', // HHMMSS
							'type'      => '',
						)
					);

					$current_status = wp_parse_args(
						$package['currentStatus'],
						array(
							'code'                      => '',
							'description'               => '',
							'simplifiedTextDescription' => '',
						)
					);

					if ( ! empty( $current_status['code'] ) ) {
						$status_code  = absint( $current_status['code'] );
						$last_updated = null;
						$delivered_at = null;
						$is_delivered = in_array( $status_code, array( 11 ), true );

						if ( ! empty( $latest_activity['gmtDate'] ) ) {
							$gmt_activity_date = wc_clean( $latest_activity['gmtDate'] . $latest_activity['gmtTime'] );

							if ( ! empty( $gmt_activity_date ) ) {
								try {
									$last_updated = new \WC_DateTime( $gmt_activity_date );
									$last_updated->setTimezone( new \DateTimeZone( 'UTC' ) );
								} catch ( \Exception $e ) {
									$last_updated = null;
								}
							}
						}

						$current_location = array();

						if ( ! empty( $latest_activity['location'] ) && ! empty( $latest_activity['location']['address'] ) ) {
							$location = wc_clean(
								wp_parse_args(
									(array) $latest_activity['location']['address'],
									array(
										'addressLine1'  => '',
										'addressLine2'  => '',
										'city'          => '',
										'countryCode'   => '',
										'postalCode'    => '',
										'stateProvince' => '',
									)
								)
							);

							$current_location = array(
								'address_1' => $location['addressLine1'],
								'address_2' => $location['addressLine2'],
								'city'      => $location['city'],
								'postcode'  => $location['postalCode'],
								'state'     => $location['stateProvince'],
								'country'   => $location['countryCode'],
							);
						}

						/**
						 * The delivery date/time is returned as local time at the destination (without offset).
						 */
						if ( ! empty( $latest_delivery_date['date'] ) ) {
							$time = empty( $delivery_time['endTime'] ) ? wc_clean( $delivery_time['startTime'] ) : wc_clean( $delivery_time['endTime'] );
							$time = empty( $time ) ? '235959' : $time;

							$local_delivery_date = \DateTime::createFromFormat( 'YmdHis', wc_clean( $latest_delivery_date['date'] ) . $time, $this->get_destination_timezone( $shipment, $latest_activity ) );

							if ( $local_delivery_date ) {
								$estimated_delivery_date = new \WC_DateTime( '@' . $local_delivery_date->getTimestamp() );
								$estimated_delivery_date->setTimezone( new \DateTimeZone( 'UTC' ) );
							}
						}

						if ( $is_delivered && ( $last_updated || $estimated_delivery_date ) ) {
							if ( $estimated_delivery_date && 'DEL' === $delivery_time['type'] ) {
								$delivered_at = clone $estimated_delivery_date;
							} elseif ( $last_updated ) {
								$delivered_at = clone $last_updated;
							}
						}

						$status = new ShipmentStatus(
							$shipment,
							array(
								'status'                => $status_code,
								'status_description'    => wc_clean( $current_status['description'] ),
								'is_delivered'          => $is_delivered,
								'is_in_transit'         => ! in_array( $status_code, array( 0, 3 ), true ),
								'last_updated'          => $last_updated,
								'delivered_at'          => $delivered_at,
								'estimated_delivery_at' => $estimated_delivery_date,
								'delivery_located_at'   => ! empty( $delivery_information['location'] ) ? wc_clean( $delivery_information['location'] ) : '',
								'delivery_received_by'  => ! empty( $delivery_information['receivedBy'] ) ? wc_clean( $delivery_information['receivedBy'] ) : '',
								'current_location'      => $current_location,
							)
						);

						return $status;
					}
				}
			} else {
				return $response->get_error();
			}
		}

		return new ShipmentError( 'shipment_not_found', 'Could not retrieve remote shipment status.' );
	}

	/**
	 * UPS returns delivery dates as local time at the destination without an offset.
	 * Use the offset of the latest tracking activity by default, otherwise fall back
	 * to the destination country's timezone (in case it is unambiguous) or the site's timezone.
	 *
	 * @param Shipment $shipment
	 * @param array $latest_activity
	 *
	 * @return \DateTimeZone
	 */
	protected function get_destination_timezone( $shipment, $latest_activity ) {
		$timezone = null;

		if ( ! empty( $latest_activity['gmtOffset'] ) ) {
			try {
				$timezone = new \DateTimeZone( $latest_activity['gmtOffset'] );
			} catch ( \Exception $e ) {
				$timezone = null;
			}
		}

		if ( ! $timezone && $shipment->get_country() ) {
			$zones = \DateTimeZone::listIdentifiers( \DateTimeZone::PER_COUNTRY, $shipment->get_country() );

			if ( ! empty( $zones ) ) {
				/**
				 * Some countries contain multiple identifiers that share the same offsets (e.g. Europe/Berlin, Europe/Busingen).
				 * Treat the country as unambiguous in case all zones share the same offset in winter and summer.
				 */
				$year    = gmdate( 'Y' );
				$winter  = new \DateTime( "{$year}-01-15 12:00:00", new \DateTimeZone( 'UTC' ) );
				$summer  = new \DateTime( "{$year}-07-15 12:00:00", new \DateTimeZone( 'UTC' ) );
				$offsets = array();

				foreach ( $zones as $zone ) {
					$zone      = new \DateTimeZone( $zone );
					$offsets[] = $zone->getOffset( $winter ) . '|' . $zone->getOffset( $summer );
				}

				if ( 1 === count( array_unique( $offsets ) ) ) {
					$timezone = new \DateTimeZone( $zones[0] );
				}
			}
		}

		if ( ! $timezone ) {
			$timezone = wp_timezone();
		}

		return apply_filters( 'shiptastic_ups_destination_timezone', $timezone, $shipment, $latest_activity );
	}

	/**
	 * @see https://developer.ups.com/api/reference/trackalertenhanced/product-info?loc=en_US
	 *
	 * @param Shipment[] $shipments
	 *
	 * @return boolean
	 */
	public function subscribe_to_tracking( $shipments ) {
		$result = false;

		foreach ( $shipments as $shipment ) {
			if ( ! $shipment->get_tracking_secret() ) {
				$shipment->set_tracking_secret( wp_generate_password( 25, false ) );
				$shipment->save();
			}

			$request = array(
				'locale'             => 'en_US',
				'countryCode'        => \Vendidero\Shiptastic\Package::get_base_country(),
				'trackingNumberList' => array(
					$shipment->get_tracking_id(),
				),
				'destination'        => array(
					'url'            => Helper::get_tracking_callback_url( 'ups' ),
					'credentialType' => 'Bearer',
					'credential'     => base64_encode( $shipment->get_tracking_secret() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				),
			);

			$response = $this->post( 'track/v1/subscription/standard/package', $request );

			if ( ! $response->is_error() ) {
				$result = true;
			}
		}

		return $result;
	}

	protected function get_language_details( $country ) {
		$locale_info    = \Vendidero\Shiptastic\Package::get_locale_info( $country );
		$default_locale = strtolower( $locale_info['default_locale'] );
		$language_code  = 'eng';

		$locale_parts = explode( '_', $default_locale );
		$locale_map   = array(
			'en' => 'eng',
			'es' => 'spa',
			'it' => 'ita',
			'fr' => 'fra',
			'de' => 'deu',
			'pt' => 'por',
			'nl' => 'nld',
			'da' => 'dan',
			'fi' => 'fin',
			'sv' => 'swe',
			'nb' => 'nor',
			'hu' => 'hun',
			'cs' => 'ces',
			'ro' => 'ron',
			'tr' => 'tur',
			'ru' => 'rus',
			'cn' => 'zho',
		);

		if ( array_key_exists( $locale_parts[0], $locale_map ) ) {
			$language_code = $locale_map[ $locale_parts[0] ];
		}

		if ( 'eng' === $language_code ) {
			$dialect_code = 'gb';

			if ( in_array( $locale_parts[1], array( 'us', 'ca' ), true ) ) {
				$dialect_code = $locale_parts[1];
			}
		} elseif ( 'zho' === $language_code ) {
			$dialect_code = 'tw';
		} else {
			$dialect_code = '97';
		}

		return array(
			'language' => $language_code,
			'dialect'  => $dialect_code,
		);
	}

	protected function get_locale( $country ) {
		$locale_info       = \Vendidero\Shiptastic\Package::get_locale_info( $country );
		$locale            = strtolower( $locale_info['default_locale'] );
		$supported_locales = array(
			'bg_BG',
			'cs_CZ',
			'da_DK',
			'de_DE',
			'el_GR',
			'en_CA',
			'en_GB',
			'en_US',
			'es_AR',
			'es_ES',
			'es_MX',
			'es_PR',
			'et_EE',
			'fi_FI',
			'fr_CA',
			'fr_FR',
			'he_IL',
			'hu_HU',
			'it_IT',
			'ja_JP',
			'ko_KR',
			'lt_LT',
			'lv_LV',
			'nl_NL',
			'no_NO',
			'pl_PL',
			'pt_BR',
			'pt_PT',
			'ro_RO',
			'ru_RU',
			'sk_SK',
			'sv_SE',
			'th_TH',
			'tr_TR',
			'vi_VN',
			'zh_CN',
			'zh_HK',
			'zh_TW',
		);

		if ( ! in_array( $locale, $supported_locales, true ) ) {
			$parts        = explode( '_', $locale );
			$plain_locale = $parts[0] . '_' . $parts[0];

			if ( in_array( $plain_locale, $supported_locales, true ) ) {
				$locale = $plain_locale;
			} else {
				$locale = 'en_GB';
			}
		}

		return $locale;
	}

	/**
	 * @param Simple|Retoure $label
	 *
	 * @return ShipmentError|true
	 */
	public function get_label( $label ) {
		$shipment              = $label->get_shipment();
		$provider              = $shipment->get_shipping_provider_instance();
		$phone_is_required     = ! $shipment->is_shipping_domestic();
		$email_is_required     = false;
		$service_data          = array();
		$shipper_address_lines = array();
		$locale                = $this->get_locale( $shipment->get_country() );
		$language_details      = $this->get_language_details( $shipment->get_country() );

		foreach ( $label->get_services() as $service ) {
			$service_name = ucfirst( $service );

			switch ( $service ) {
				case 'Notification':
					$service_data[ $service_name ] = array();
					$notification_codes            = array( 6, 7, 8 );

					foreach ( $notification_codes as $notification_code ) {
						$service_data[ $service_name ][] = array(
							'NotificationCode' => $notification_code,
							'EMail'            => array( 'EMailAddress' => array( $label->get_service_prop( 'Notification', 'email' ) ) ),
							'Locale'           => array(
								'Language' => strtoupper( $language_details['language'] ),
								'Dialect'  => strtoupper( $language_details['dialect'] ),
							),
						);
					}
					break;
			}
		}

		if ( $shipment->get_sender_address_2() ) {
			$shipper_address_lines[] = $shipment->get_sender_address_2();
		}

		$shipper_address_lines[] = $shipment->get_sender_address_1();

		$shipper = array(
			'Name'                    => $this->limit_length( $shipment->get_sender_company() ? $shipment->get_sender_company() : $shipment->get_formatted_sender_full_name(), 35 ),
			'AttentionName'           => $this->limit_length( $shipment->get_formatted_sender_full_name(), 35 ),
			'CompanyDisplayableName'  => $this->limit_length( $shipment->get_sender_company(), 35 ),
			'TaxIdentificationNumber' => $this->limit_length( $shipment->get_sender_customs_reference_number(), 15 ),
			'EMailAddress'            => $this->limit_length( $shipment->get_sender_email(), 50 ),
			'ShipperNumber'           => Package::get_account_number(),
			'Address'                 => array(
				'AddressLine'       => $shipper_address_lines,
				'City'              => $shipment->get_sender_city(),
				'PostalCode'        => $shipment->get_sender_postcode(),
				'StateProvinceCode' => $shipment->get_sender_state(),
				'CountryCode'       => $shipment->get_sender_country(),
			),
		);

		if ( ! empty( $shipment->get_sender_phone() ) ) {
			$shipper['Phone'] = array(
				'Number' => $this->limit_length( $this->format_phone_number( $shipment->get_sender_phone() ), 15 ),
			);
		}

		$ship_from = $shipper;
		unset( $ship_from['ShipperNumber'] );

		$ship_to_address_lines = array();

		if ( $shipment->get_address_2() ) {
			$ship_to_address_lines[] = $shipment->get_address_2();
		}

		$ship_to_address_lines[] = $shipment->get_address_1();

		$ship_to = array(
			'Name'                    => $this->limit_length( $shipment->get_company() ? $shipment->get_company() : $shipment->get_formatted_full_name(), 35 ),
			'AttentionName'           => $this->limit_length( $shipment->get_formatted_full_name(), 35 ),
			'TaxIdentificationNumber' => $this->limit_length( $shipment->get_customs_reference_number(), 15 ),
			'Address'                 => array(
				'AddressLine'       => $ship_to_address_lines,
				'City'              => $shipment->get_city(),
				'PostalCode'        => $shipment->get_postcode(),
				'StateProvinceCode' => $shipment->get_state(),
				'CountryCode'       => $shipment->get_country(),
			),
		);

		if ( empty( $shipment->get_company() ) ) {
			$ship_to['ResidentialAddressIndicator'] = 'yes';
		}

		if ( $phone_is_required || ( apply_filters( 'shiptastic_ups_label_api_transmit_customer_phone', false, $label ) ) ) {
			$ship_to['Phone'] = array(
				'Number' => $this->limit_length( $this->format_phone_number( $shipment->get_phone() ? $shipment->get_phone() : apply_filters( 'shiptastic_ups_label_api_default_phone_if_missing', 0, $label ) ), 15 ),
			);
		}

		if ( $email_is_required || ( apply_filters( 'shiptastic_ups_force_email_notification', false, $shipment ) && $shipment->get_email() ) ) {
			$ship_to['EMailAddress'] = $shipment->get_email();
		}

		$customs_data = $label->get_customs_data();

		if ( $shipment->is_shipping_international() ) {
			$products = array();

			foreach ( $customs_data['items'] as $item ) {
				$products[] = array(
					'Description'       => $this->limit_length( $item['description'], 35 ),
					'Unit'              => array(
						'Number'            => $item['quantity'],
						'Value'             => wc_format_decimal( $item['single_value'], 3 ),
						'UnitOfMeasurement' => array(
							'Code' => 'PCS',
						),
					),
					'CommodityCode'     => $item['tariff_number'],
					'OriginCountryCode' => $item['origin_code'],
					'ProductWeight'     => array(
						'UnitOfMeasurement' => array(
							'Code' => 'kgs',
						),
						'Weight'            => wc_format_decimal( $item['gross_weight_in_kg'], 1 ),
					),
				);
			}

			$default_terms  = is_callable( array( $label, 'get_incoterms' ) ) ? $label->get_incoterms() : $provider->get_default_incoterms( $shipment );
			$default_reason = ! empty( $customs_data['export_reason'] ) ? strtoupper( $customs_data['export_reason'] ) : 'SALE';

			$available_reasons_for_export = array(
				'SALE'             => _x( 'Sale', 'ups-reasons-for-export', 'shiptastic-integration-for-ups' ),
				'GIFT'             => _x( 'Gift', 'ups-reasons-for-export', 'shiptastic-integration-for-ups' ),
				'SAMPLE'           => _x( 'Sample', 'ups-reasons-for-export', 'shiptastic-integration-for-ups' ),
				'RETURN'           => _x( 'Return', 'ups-reasons-for-export', 'shiptastic-integration-for-ups' ),
				'REPAIR'           => _x( 'Repair', 'ups-reasons-for-export', 'shiptastic-integration-for-ups' ),
				'INTERCOMPANYDATA' => _x( 'Inter company data', 'ups-reasons-for-export', 'shiptastic-integration-for-ups' ),
			);

			$service_data['InternationalForms'] = array(
				'FormType'            => '01',
				'InvoiceNumber'       => $shipment->get_shipment_number(),
				'InvoiceDate'         => date_i18n( 'Ymd' ),
				'PurchaseOrderNumber' => $shipment->get_order_number(),
				'TermsOfShipment'     => array_key_exists( $default_terms, $provider->get_available_incoterms() ) ? $default_terms : 'DDP',
				'ReasonForExport'     => array_key_exists( $default_reason, $available_reasons_for_export ) ? $default_reason : 'SALE',
				'CurrencyCode'        => $customs_data['currency'],
				'Product'             => $products,
				'FreightCharges'      => array(
					'MonetaryValue' => wc_format_decimal( $customs_data['additional_fee'], 2 ),
				),
				'Contacts'            => array(
					'SoldTo' => $ship_to,
				),
			);
		}

		$available_packaging_types = array(
			'02' => _x( 'Customer Supplied Package', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'03' => _x( 'Tube', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'04' => _x( 'PAK', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'21' => _x( 'UPS Express Box', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'24' => _x( 'UPS 25KG Box', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'25' => _x( 'UPS 10KG Box', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'30' => _x( 'Pallet', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'2a' => _x( 'Small Express Box', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'2b' => _x( 'Medium Express Box', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'2c' => _x( 'Large Express Box', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'56' => _x( 'Flats', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'57' => _x( 'Parcels', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'58' => _x( 'BPM', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'59' => _x( 'First Class', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'60' => _x( 'Priority', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'61' => _x( 'Machineables', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'62' => _x( 'Irregulars', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'63' => _x( 'Parcel Post', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'64' => _x( 'BPM Parcel', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'65' => _x( 'Media Mail', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'66' => _x( 'BPM Flat', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
			'67' => _x( 'Standard Flat', 'ups-packaging-type', 'shiptastic-integration-for-ups' ),
		);

		$default_packaging_type = '02';

		$api_references = array();
		$references     = array_filter(
			array(
				$provider->get_formatted_label_reference( $label, $label->get_type(), 'ref_1' ),
				$provider->get_formatted_label_reference( $label, $label->get_type(), 'ref_2' ),
			)
		);

		foreach ( $references as $ref ) {
			$api_references[] = array(
				'Value' => $ref,
			);
		}

		$request = array(
			'ShipmentRequest' => array(
				'Request'            => array(
					'RequestOption' => 'novalidate',
				),
				'Shipment'           => array(
					'Locale'                 => $locale,
					'Description'            => $this->limit_length( $customs_data['export_type_description'], 50 ),
					'Shipper'                => $shipper,
					'ShipFrom'               => $ship_from,
					'ShipTo'                 => $ship_to,
					'PaymentInformation'     => array(
						'ShipmentCharge' => array(
							'Type'        => '01',
							'BillShipper' => array(
								'AccountNumber' => Package::get_account_number(),
							),
						),
					),
					'Service'                => array(
						'Code' => str_replace( 'ups_', '', $label->get_product_id() ),
					),
					'NumOfPiecesInShipment'  => $shipment->get_item_count(),
					'ShipmentServiceOptions' => $service_data,
					'ReferenceNumber'        => $api_references,
					'ShipmentRatingOptions'  => array(
						'NegotiatedRatesIndicator' => apply_filters( 'shiptastic_ups_label_api_use_negotiated_rates', true, $label ),
					),
					'Package'                => array(
						// Detailed item description
						'Description'   => $this->limit_length( $customs_data['export_type_description'], 35 ),
						'Packaging'     => array(
							'Code' => array_key_exists( $default_packaging_type, $available_packaging_types ) ? $default_packaging_type : '02',
						),
						'Dimensions'    => array(
							'UnitOfMeasurement' => array(
								'Code' => $this->get_dimension_unit( $shipment ),
							),
							'Length'            => $this->get_dimension( $label->get_length(), $shipment ),
							'Width'             => $this->get_dimension( $label->get_width(), $shipment ),
							'Height'            => $this->get_dimension( $label->get_height(), $shipment ),
						),
						'PackageWeight' => array(
							'UnitOfMeasurement' => array(
								'Code' => $this->get_weight_unit( $shipment ),
							),
							'Weight'            => $this->get_weight( $label->get_weight(), $shipment ),
						),
					),
				),
				'LabelSpecification' => $this->get_label_specification( $label ),
			),
		);

		if ( $shipment->has_pickup_location() ) {
			if ( $location = $shipment->get_pickup_location() ) {
				$notifications = isset( $request['ShipmentRequest']['Shipment']['ShipmentServiceOptions']['Notification'] ) ? $request['ShipmentRequest']['Shipment']['ShipmentServiceOptions']['Notification'] : array();

				$notifications[] = array(
					'NotificationCode' => '012',
					'EMail'            => array(
						'EMailAddress' => $shipment->get_email(),
					),
					'Locale'           => array(
						'Language' => strtoupper( $language_details['language'] ),
						'Dialect'  => strtoupper( $language_details['dialect'] ),
					),
				);

				$notifications[] = array(
					'NotificationCode' => '013',
					'EMail'            => array(
						'EMailAddress' => $shipment->get_email(),
					),
					'Locale'           => array(
						'Language' => strtoupper( $language_details['language'] ),
						'Dialect'  => strtoupper( $language_details['dialect'] ),
					),
				);

				$request['ShipmentRequest']['Shipment']['ShipmentServiceOptions']['Notification'] = $notifications;

				$request['ShipmentRequest']['Shipment']['ShipmentIndicationType'] = array(
					'Code' => '02',
				);

				$request['ShipmentRequest']['Shipment']['AlternateDeliveryAddress'] = array(
					'Name'             => $location->get_label(),
					'AttentionName'    => $request['ShipmentRequest']['Shipment']['ShipTo']['AttentionName'],
					'UPSAccessPointID' => $location->get_code( 'edit' ),
					'Address'          => array(
						'AddressLine'       => $location->get_address_1(),
						'City'              => $location->get_city(),
						'PostalCode'        => $location->get_postcode(),
						'CountryCode'       => $location->get_country(),
						'StateProvinceCode' => in_array( $location->get_country(), array( 'US', 'CA' ), true ) ? $location->get_state() : '',
					),
				);
			}
		}

		if ( 'return' === $label->get_type() ) {
			$request['ShipmentRequest']['Shipment']['ReturnService'] = array(
				'Code' => $label->get_return_service(),
			);

			if ( 8 === absint( $label->get_return_service() ) ) {
				$request['ShipmentRequest']['Shipment']['ShipmentServiceOptions']['LabelDelivery'] = array(
					'EMail' => array(
						'EMailAddress' => $shipment->get_sender_email(),
					),
				);

				$request['ShipmentRequest']['Shipment']['LabelSpecification'] = array(
					'LabelImageFormat' => array(
						'Code' => '',
					),
				);
			}
		}

		$request  = $this->clean_request( $request );
		$response = $this->post( 'shipments/' . $this->get_api_version() . '/ship', apply_filters( 'shiptastic_ups_label_api_request', $request, $label ) );

		if ( ! $response->is_error() ) {
			$error       = new ShipmentError();
			$body        = $response->get_body();
			$parcel_data = $body['ShipmentResponse'];

			if ( 1 !== absint( $parcel_data['Response']['ResponseStatus']['Code'] ) ) {
				$error->add( 'error', _x( 'There was an unknown error calling the UPS API.', 'ups', 'shiptastic-integration-for-ups' ) );

				return $error;
			}

			if ( ! empty( $parcel_data['Response']['Alert'] ) ) {
				foreach ( (array) $parcel_data['Response']['Alert'] as $warning ) {
					$warning = wp_parse_args(
						$warning,
						array(
							'Code'        => 0,
							'Description' => '',
						)
					);

					/**
					 * Skip "not qualified to receive negotiated rates" warning
					 */
					if ( 120900 === (int) $warning['Code'] ) {
						continue;
					}

					$error->add_soft_error( $warning['Code'], $warning['Description'] );
				}
			}

			$shipment_references = $parcel_data['ShipmentResults'];
			$charges             = wc_clean( $shipment_references['ShipmentCharges']['TotalCharges']['MonetaryValue'] );
			$tracking_id         = wc_clean( $shipment_references['ShipmentIdentificationNumber'] );
			$package_results     = count( $shipment_references['PackageResults'] ) > 0 ? $shipment_references['PackageResults'][0] : array();
			$label_pdf           = '';

			$label->set_number( $tracking_id );

			$is_zpl = 'zpl' === $label->get_print_format();

			if ( $is_zpl && isset( $package_results['ShippingLabel']['GraphicImage'] ) ) {
				/**
				 * Store ZPL labels as is (raw printer commands for thermal printers).
				 */
				$zpl = base64_decode( $package_results['ShippingLabel']['GraphicImage'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

				if ( ! $label->upload_label_file( $zpl, '', 'zpl' ) ) {
					$error->add( 'upload', _x( 'Error while uploading UPS label.', 'ups', 'shiptastic-integration-for-ups' ) );
				}
			} elseif ( isset( $package_results['ShippingLabel']['GraphicImage'] ) ) {
				$gif = base64_decode( $package_results['ShippingLabel']['GraphicImage'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

				try {
					$converter = new ImageToPDF( 'landscape' );
					$converter->set_rotation( 90 );
					$converter->import_image( $gif );

					$label_pdf = $converter->Output( 'S' );

					if ( $path = $label->upload_label_file( $label_pdf ) ) {
						$label->set_path( $path );
					} else {
						$error->add( 'upload', _x( 'Error while uploading UPS label.', 'ups', 'shiptastic-integration-for-ups' ) );
					}
				} catch ( \Exception $e ) {
					$error->add( 'upload', sprintf( _x( 'Could not convert GIF to PDF file: %1$s', 'ups', 'shiptastic-integration-for-ups' ), $e->getMessage() ) );
				}
			}

			$label->save();

			if ( ! empty( $shipment_references['Form'] ) ) {
				$international_form = $shipment_references['Form'];
				$form_code          = wc_clean( $international_form['Code'] );

				if ( ! empty( $international_form['Image'] ) && ! empty( $international_form['Image']['GraphicImage'] ) ) {
					$format = $international_form['Image']['ImageFormat']['Code'];

					if ( ! $is_zpl && ! $label->get_plain_path() ) {
						$label->upload_label_file( $label_pdf, 'plain' );
					}

					/**
					 * International forms (PDF) cannot be merged into ZPL labels - keep them as separate documents.
					 */
					if ( 'PDF' === $format && $is_zpl ) {
						$label->upload_label_file( base64_decode( $international_form['Image']['GraphicImage'] ), 'form_' . $form_code, 'pdf' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					} elseif ( 'PDF' === $format ) {
						$international_file = base64_decode( $international_form['Image']['GraphicImage'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

						if ( $label->upload_label_file( $international_file, 'form_' . $form_code ) ) {
							// Merge files
							$merger = new PDFMerger();
							$merger->add( $label->get_file() );
							$merger->add( $label->get_file( 'form_' . $form_code ) );

							$filename_label = $label->get_filename();
							$file           = $merger->output( $filename_label, 'S' );

							$label->upload_label_file( $file );
						}
					}
				}

				$label->save();
			}

			if ( $error->has_errors() ) {
				return $error;
			}

			return true;
		} else {
			return $response->get_error();
		}
	}

	/* ---------------------------------------------------------------------
	 * Handovers: On-Call Pickups
	 * ------------------------------------------------------------------- */

	protected function get_pickup_api_version() {
		return 'v2409';
	}

	/**
	 * Schedule an On-Call Pickup for the shipments of a handover via the UPS Pickup API. UPS does not offer
	 * updating a pickup: the pickup request is informational, the driver collects all parcels at the pickup address.
	 *
	 * @see https://developer.ups.com/tag/Pickup
	 *
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @return array|ShipmentError prn
	 */
	public function schedule_pickup( $handover ) {
		$request = $this->get_pickup_request( $handover );

		if ( is_a( $request, '\Vendidero\Shiptastic\ShipmentError' ) ) {
			return $request;
		}

		$response = $this->post( 'pickupcreation/' . $this->get_pickup_api_version() . '/pickup', array( 'PickupCreationRequest' => apply_filters( 'shiptastic_ups_pickup_creation_request', $request, $handover, $this ) ) );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$body = (array) $response->get_body();

		if ( empty( $body['PickupCreationResponse']['PRN'] ) ) {
			return new ShipmentError( 'ups_pickup', _x( 'UPS did not return a pickup request number.', 'ups', 'shiptastic-integration-for-ups' ) );
		}

		return array(
			'prn' => wc_clean( $body['PickupCreationResponse']['PRN'] ),
		);
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @return true|ShipmentError
	 */
	public function cancel_pickup( $handover ) {
		$response = $this->delete( 'shipments/' . $this->get_pickup_api_version() . '/pickup/02', array(), array( 'Prn' => $handover->get_pickup_confirmation() ) );

		if ( $response->is_error() ) {
			return $response->get_error();
		}

		$body = (array) $response->get_body();

		if ( isset( $body['PickupCancelResponse']['Response']['ResponseStatus']['Code'] ) && 1 === absint( $body['PickupCancelResponse']['Response']['ResponseStatus']['Code'] ) ) {
			return true;
		}

		return new ShipmentError( 'ups_pickup', _x( 'There was an error while cancelling the pickup.', 'ups', 'shiptastic-integration-for-ups' ) );
	}

	/**
	 * UPS rejects the whole pickup request in case a tracking number fails the check digit validation (e.g. the
	 * placeholder numbers returned by the sandbox).
	 *
	 * @param string $tracking_number
	 *
	 * @return bool Whether the tracking number is a valid 1Z number.
	 */
	protected function is_valid_tracking_number( $tracking_number ) {
		$tracking_number = strtoupper( (string) $tracking_number );

		if ( ! preg_match( '/^1Z[0-9A-Z]{15}[0-9]$/', $tracking_number ) ) {
			return false;
		}

		$sum = 0;

		for ( $i = 2; $i < 17; $i++ ) {
			$char  = $tracking_number[ $i ];
			$value = ctype_digit( $char ) ? (int) $char : ( ord( $char ) - 63 ) % 10;
			$sum  += ( 1 === $i % 2 ) ? $value * 2 : $value;
		}

		return ( ( 10 - $sum % 10 ) % 10 ) === (int) $tracking_number[17];
	}

	/**
	 * @param \Vendidero\Shiptastic\Handovers\Handover $handover
	 *
	 * @return array|ShipmentError PickupCreationRequest
	 */
	protected function get_pickup_request( $handover ) {
		$provider = $handover->get_shipping_provider_instance();
		$sender   = wp_parse_args(
			(array) $handover->get_address(),
			array(
				'first_name' => '',
				'last_name'  => '',
				'company'    => '',
				'address_1'  => '',
				'address_2'  => '',
				'city'       => '',
				'state'      => '',
				'postcode'   => '',
				'country'    => '',
				'phone'      => '',
			)
		);

		$phone = $this->format_phone_number( $sender['phone'] );

		if ( empty( $phone ) ) {
			return new ShipmentError( 'ups_pickup_phone', _x( 'UPS requires a phone number of the sender to schedule a pickup.', 'ups', 'shiptastic-integration-for-ups' ) );
		}

		$date         = $handover->get_date_handover() ? $handover->get_date_handover() : new \WC_DateTime( 'now', wp_timezone() );
		$is_us        = 'US' === $sender['country'];
		$weight_unit  = $is_us ? 'LBS' : 'KGS';
		$max_weight   = $is_us ? 70 : 32;
		$total_weight = 0.0;
		$overweight   = false;
		$pieces       = array();
		$tracking     = array();
		$full_name    = trim( $sender['first_name'] . ' ' . $sender['last_name'] );

		foreach ( $handover->get_shipments() as $shipment ) {
			$label        = $shipment->get_label();
			$weight       = $label ? (float) $label->get_weight() : (float) wc_get_weight( (float) $shipment->get_total_weight(), 'kg', $shipment->get_weight_unit() );
			$weight       = 'LBS' === $weight_unit ? wc_get_weight( $weight, 'lbs', 'kg' ) : $weight;
			$service_code = $label ? str_pad( str_replace( 'ups_', '', $label->get_product_id() ), 3, '0', STR_PAD_LEFT ) : '011';
			$destination  = $shipment->get_country();
			$key          = $service_code . '_' . $destination;

			$total_weight += $weight;

			if ( $weight > $max_weight ) {
				$overweight = true;
			}

			if ( ! isset( $pieces[ $key ] ) ) {
				$pieces[ $key ] = array(
					'ServiceCode'            => $service_code,
					'Quantity'               => 0,
					'DestinationCountryCode' => $destination,
					'ContainerCode'          => '01',
				);
			}

			++$pieces[ $key ]['Quantity'];

			if ( $this->is_valid_tracking_number( $shipment->get_tracking_id() ) && count( $tracking ) < 30 ) {
				$tracking[] = array( 'TrackingNumber' => $shipment->get_tracking_id() );
			}
		}

		$pieces = array_values(
			array_map(
				function ( $piece ) {
					$piece['Quantity'] = (string) min( 999, $piece['Quantity'] );

					return $piece;
				},
				$pieces
			)
		);

		$pickup_point = $provider && is_callable( array( $provider, 'get_pickup_point' ) ) ? $provider->get_pickup_point( $handover->get_pickup_location() ) : '';

		$request = array(
			'Request'                   => array(
				'TransactionReference' => array(
					'CustomerContext' => 'Handover ' . $handover->get_id(),
				),
			),
			'RatePickupIndicator'       => 'N',
			'Shipper'                   => array(
				'Account' => array(
					'AccountNumber'      => Package::get_account_number(),
					'AccountCountryCode' => $sender['country'],
				),
			),
			'PickupDateInfo'            => array(
				'ReadyTime'  => str_replace( ':', '', $handover->get_pickup_ready_time() ),
				'CloseTime'  => str_replace( ':', '', $handover->get_pickup_close_time() ),
				'PickupDate' => $date->date_i18n( 'Ymd' ),
			),
			'PickupAddress'             => array(
				'CompanyName'          => $this->limit_length( $sender['company'] ? $sender['company'] : $full_name, 27 ),
				'ContactName'          => $this->limit_length( $full_name ? $full_name : $sender['company'], 22 ),
				'AddressLine'          => array( $this->limit_length( trim( $sender['address_1'] . ' ' . $sender['address_2'] ), 73 ) ),
				'City'                 => $this->limit_length( $sender['city'], 50 ),
				'PostalCode'           => $this->limit_length( $sender['postcode'], 8 ),
				'CountryCode'          => $sender['country'],
				'ResidentialIndicator' => empty( $sender['company'] ) ? 'Y' : 'N',
				'Phone'                => array(
					'Number' => $this->limit_length( $phone, 25 ),
				),
			),
			/**
			 * Pick up the parcels at the sender address of the shipments which may differ from the address stored
			 * within the UPS account profile (e.g. a warehouse).
			 */
			'AlternateAddressIndicator' => 'Y',
			'PickupPiece'               => $pieces,
			'TotalWeight'               => array(
				'Weight'            => (string) max( 0.1, ceil( $total_weight * 10 ) / 10 ),
				'UnitOfMeasurement' => $weight_unit,
			),
			'OverweightIndicator'       => $overweight ? 'Y' : 'N',
			'PaymentMethod'             => '01',
			'ShippingLabelsAvailable'   => 'Y',
			'ReferenceNumber'           => $this->limit_length( 'Handover ' . $handover->get_id(), 35 ),
		);

		/**
		 * The state is required for US, CA and VN only - WooCommerce uses custom codes for many other countries.
		 */
		if ( in_array( $sender['country'], array( 'US', 'CA', 'VN' ), true ) && ! empty( $sender['state'] ) ) {
			$request['PickupAddress']['StateProvince'] = $this->limit_length( $sender['state'], 50 );
		}

		if ( ! empty( $pickup_point ) ) {
			$request['PickupAddress']['PickupPoint'] = $this->limit_length( $pickup_point, 11 );
		}

		if ( ! empty( $tracking ) ) {
			$request['TrackingData'] = $tracking;
		}

		if ( $instructions = $handover->get_pickup_instructions() ) {
			$request['SpecialInstruction'] = $this->limit_length( $instructions, 57 );
		}

		return $request;
	}

	protected function get_timeout( $request_type = 'GET' ) {
		return 'GET' === $request_type ? 30 : 100;
	}

	protected function get_headers( $headers = array() ) {
		$headers = wp_parse_args(
			$headers,
			array(
				'Content-Type'   => $this->get_content_type(),
				'Accept'         => 'application/json',
				'User-Agent'     => 'Shiptastic/' . \Vendidero\Shiptastic\Package::get_version(),
				'transId'        => uniqid(),
				'transactionSrc' => 'Shiptastic/' . Package::get_version(),
			)
		);

		$headers = array_replace_recursive( $headers, $this->get_auth_api()->get_headers() );

		return $headers;
	}

	/**
	 * @param Response $response
	 *
	 * @return Response
	 */
	protected function parse_error( $response ) {
		$error = new ShipmentError();
		$body  = $response->get_body();
		$code  = $response->get_code();

		if ( ! empty( $body['response']['errors'] ) ) {
			foreach ( $body['response']['errors'] as $response_error ) {
				$error->add( $code, wp_kses_post( $response_error['code'] . ': ' . $response_error['message'] ) );
			}
		} elseif ( ! empty( $body['response'] ) ) {
			$error->add( $code, wp_kses_post( $body['response']['code'] . ': ' . $body['response']['message'] ) );
		}

		if ( ! wc_stc_shipment_wp_error_has_errors( $error ) ) {
			$error->add( $code, _x( 'There was an unknown error calling the UPS API.', 'ups', 'shiptastic-integration-for-ups' ) );
		}

		$response->set_error( $error );

		return $response;
	}

	public function get_url() {
		return $this->is_sandbox() ? 'https://wwwcie.ups.com/api' : 'https://onlinetools.ups.com/api';
	}

	protected function get_auth_instance() {
		if ( Package::use_custom_api() ) {
			return new Auth( $this );
		} else {
			return new OAuthGateway( $this );
		}
	}

	public function get_name() {
		return 'ups';
	}

	public function get_title() {
		return _x( 'UPS', 'shiptastic', 'shiptastic-integration-for-ups' );
	}
}
