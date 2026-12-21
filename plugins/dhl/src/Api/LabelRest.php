<?php

namespace Vendidero\Shiptastic\DHL\Api;

use Vendidero\Shiptastic\DHL\Package;
use Vendidero\Shiptastic\DHL\Label;
use Vendidero\Shiptastic\Admin\Settings;
use Vendidero\Shiptastic\Interfaces\Attachment;
use Vendidero\Shiptastic\Labels\Factory;
use Vendidero\Shiptastic\PDFMerger;
use Vendidero\Shiptastic\PDFSplitter;
use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShipmentError;

defined( 'ABSPATH' ) || exit;

class LabelRest extends PaketRest {

	public function get_title() {
		return _x( 'DHL Paket Label REST', 'dhl', 'shiptastic-integration-for-dhl' );
	}

	public function get_name() {
		return 'dhl_paket_label_rest';
	}

	public function get_url() {
		if ( $this->is_sandbox() ) {
			return 'https://api-sandbox.dhl.com/parcel/de/shipping/v2/';
		} else {
			return 'https://api-eu.dhl.com/parcel/de/shipping/v2/';
		}
	}

	/**
	 * @param \Vendidero\Shiptastic\DHL\Label\DHL $label
	 *
	 * @throws \Exception
	 */
	public function get_label( $label ) {
		return $this->create_label( $label );
	}

	/**
	 * @param Attachment $attachment
	 *
	 * @return string
	 * @throws \Exception
	 */
	public function upload_customs_document( $attachment ) {
		$stream = $attachment->get_stream();

		if ( empty( $stream ) ) {
			throw new \Exception( esc_html_x( 'The customs document could not be read.', 'dhl', 'shiptastic-integration-for-dhl' ) );
		}

		$eol      = "\r\n";
		$boundary = '----ShiptasticBoundary' . md5( uniqid( '', true ) );
		$filename = wc_shiptastic_substring( basename( $attachment->get_path() ), -60 );
		$fields   = array(
			'documents[0].documentType'         => 'Invoice',
			'documents[0].userDefinedReference' => wc_shiptastic_substring( $attachment->get_title(), 0, 60 ),
		);

		/**
		 * The API binds form fields to a list of documents (Spring-style dot notation),
		 * the document itself needs to be transmitted as binary file part.
		 */
		$payload = '';

		foreach ( $fields as $name => $value ) {
			$payload .= '--' . $boundary . $eol;
			$payload .= 'Content-Disposition: form-data; name="' . $name . '"' . $eol . $eol;
			$payload .= $value . $eol;
		}

		$payload .= '--' . $boundary . $eol;
		$payload .= 'Content-Disposition: form-data; name="documents[0].data"; filename="' . $filename . '"' . $eol;
		$payload .= 'Content-Type: application/pdf' . $eol . $eol;
		$payload .= $stream . $eol;
		$payload .= '--' . $boundary . '--' . $eol;

		/**
		 * Pass the pre-built payload as string to prevent the REST base class from encoding the body.
		 */
		$response = $this->post( 'customs-documents', $payload, array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ) );

		if ( $response->is_error() ) {
			throw new \Exception( wp_kses_post( implode( "\n", $response->get_error()->get_error_messages() ) ), esc_html( $response->get_code() ) );
		} else {
			$body = $response->get_body();

			if ( empty( $body['batchId'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				throw new \Exception( esc_html_x( 'There was an error while uploading the document. Please try again or consider switching to sandbox mode.', 'dhl', 'shiptastic-integration-for-dhl' ) );
			}

			return wc_clean( $body['batchId'] );
		}
	}

	/**
	 * @param Shipment $shipment
	 * @param array $services
	 *
	 * @return bool
	 */
	protected function supports_paperless_customs( $shipment, $services ) {
		$supports = false;

		if ( 'yes' === $shipment->get_shipping_provider_instance()->get_setting( 'label_paperless_customs', 'yes' ) ) {
			if ( 'CH' === $shipment->get_country() ) {
				$supports = true;
			} elseif ( 'US' === $shipment->get_country() && in_array( 'PDDP', $services, true ) ) {
				$supports = true;
			}
		}

		return apply_filters( 'woocommerce_shiptastic_dhl_label_api_supports_paperless_customs', $supports, $shipment, $services );
	}

	/**
	 * @param \Vendidero\Shiptastic\DHL\Label\DHL $label
	 *
	 * @return boolean|ShipmentError
	 * @throws \Exception
	 */
	public function create_label( $label ) {
		$result       = true;
		$shipment     = $label->get_shipment();
		$dhl_provider = Package::get_dhl_shipping_provider();

		if ( ! $shipment ) {
			throw new \Exception( esc_html( sprintf( _x( 'Could not fetch shipment %d.', 'dhl', 'shiptastic-integration-for-dhl' ), $label->get_shipment_id() ) ) );
		}

		$currency            = $shipment->get_order() ? $shipment->get_order()->get_currency() : 'EUR';
		$billing_number_args = array(
			'api_type'   => 'dhl.com',
			'services'   => $label->get_services(),
			'is_sandbox' => $this->is_sandbox(),
		);

		$account_number             = wc_stc_dhl_get_billing_number( $label->get_product_id(), $billing_number_args );
		$services                   = array();
		$bank_data                  = array();
		$label_services             = $label->get_services();
		$customs_batch_id           = null;
		$supports_paperless_customs = $this->supports_paperless_customs( $shipment, $label_services );

		if ( $supports_paperless_customs ) {
			if ( $commercial_invoice = $shipment->get_attachment( 'commercial_invoice' ) ) {
				try {
					$customs_batch_id = $this->upload_customs_document( $commercial_invoice );
				} catch ( \Exception $e ) {
					Package::log( 'Error while uploading customs document: ' . $e->getMessage(), 'error' );
				}
			}
		}

		foreach ( $label_services as $service ) {
			$service_name = lcfirst( $service );

			// GoGreen: discontinued, labels created before may contain it.
			if ( in_array( $service, array( 'GoGreen', 'dhlRetoure' ), true ) ) {
				continue;
			}

			switch ( $service ) {
				case 'AdditionalInsurance':
					$services[ $service_name ] = array(
						'currency' => $currency,
						'value'    => apply_filters( 'woocommerce_shiptastic_dhl_label_api_insurance_amount', $label->get_insurance_amount(), $shipment, $label ),
					);
					break;
				case 'IdentCheck':
					$services[ $service_name ] = array(
						'firstName'   => wc_shiptastic_substring( $shipment->get_first_name(), 0, 35 ),
						'lastName'    => wc_shiptastic_substring( $shipment->get_last_name(), 0, 35 ),
						'dateOfBirth' => $label->get_ident_date_of_birth(),
						'minimumAge'  => $label->get_ident_min_age(),
					);
					break;
				case 'CashOnDelivery':
					$bank_data_map = array(
						'bank_holder' => 'accountHolder',
						'bank_name'   => 'bankName',
						'bank_iban'   => 'iban',
						'bank_bic'    => 'bic',
						'bank_ref'    => 'transferNote1',
						'bank_ref_2'  => 'transferNote2',
					);

					$ref_replacements = wc_stc_dhl_get_label_payment_ref_placeholder( $shipment );

					foreach ( $bank_data_map as $key => $value ) {
						if ( $setting_value = Package::get_setting( $key ) ) {
							$bank_data[ $value ] = $setting_value;

							if ( in_array( $key, array( 'bank_ref', 'bank_ref_2' ), true ) ) {
								$bank_data[ $value ] = str_replace( array_keys( $ref_replacements ), array_values( $ref_replacements ), $bank_data[ $value ] );
							}
						}
					}

					$services[ $service_name ] = array(
						'amount'        => array(
							'currency' => $currency,
							'value'    => $label->get_cod_total(),
						),
						'bankAccount'   => array_diff_key(
							$bank_data,
							array(
								'transferNote1' => '',
								'transferNote2' => '',
							)
						),
						'transferNote1' => $bank_data['transferNote1'],
						'transferNote2' => $bank_data['transferNote2'],
					);
					break;
				case 'PreferredDay':
					$services[ $service_name ] = $label->get_preferred_day();
					break;
				case 'VisualCheckOfAge':
					$services[ $service_name ] = $label->get_visual_min_age();
					break;
				case 'PreferredLocation':
					$services[ $service_name ] = $label->get_preferred_location();
					break;
				case 'PreferredNeighbour':
					$services[ $service_name ] = $label->get_preferred_neighbor();
					break;
				case 'ParcelOutletRouting':
					$services[ $service_name ] = wc_stc_dhl_get_parcel_outlet_routing_email_address( $shipment );
					break;
				case 'CDP':
					$services['closestDropPoint'] = true;
					break;
				case 'PDDP':
					$services['postalDeliveryDutyPaid'] = true;
					break;
				/**
				 * The API does not know an economy service: economy is chosen via premium = false
				 * (DHL falls back to premium for countries without economy delivery).
				 */
				case 'Economy':
					if ( ! isset( $services['premium'] ) ) {
						$services['premium'] = false;
					}
					break;
				case 'Endorsement':
					$services[ $service_name ] = wc_stc_dhl_get_label_endorsement_type( $label, $shipment, 'dhl.com' );
					break;
				default:
					$services[ $service_name ] = true;
			}
		}

		if ( $supports_paperless_customs && ! empty( $customs_batch_id ) && 'US' !== $shipment->get_country() ) {
			$services['paperlessCustoms'] = $customs_batch_id;
		}

		if ( $label->has_inlay_return() ) {
			$services['dhlRetoure'] = array(
				// GoGreen Plus of the return (separate participation number in case set).
				'billingNumber' => wc_stc_dhl_get_billing_number( 'return', array_merge( $billing_number_args, array( 'services' => $label->return_has_go_green_plus() ? array( 'GoGreenPlus' ) : array() ) ) ),
				'refNo'         => wc_stc_dhl_get_inlay_return_label_reference( $label, $shipment ),
				'returnAddress' => array(
					'name1'         => wc_shiptastic_substring( $label->get_return_company() ? $label->get_return_company() : $label->get_return_formatted_full_name(), 0, 50 ),
					'name2'         => wc_shiptastic_substring( $label->get_return_company() ? $label->get_return_formatted_full_name() : '', 0, 50 ),
					'addressStreet' => wc_shiptastic_substring( $label->get_return_street() . ' ' . $label->get_return_street_number(), 0, 50 ),
					'postalCode'    => $label->get_return_postcode(),
					'city'          => wc_shiptastic_substring( $label->get_return_city(), 0, 40 ),
					'state'         => wc_shiptastic_substring( wc_stc_dhl_format_label_state( $label->get_return_state(), $label->get_return_country() ), 0, 20 ),
					'contactName'   => wc_shiptastic_substring( $label->get_return_formatted_full_name(), 0, 80 ),
					'phone'         => $label->get_return_phone(),
					'email'         => $label->get_return_email(),
					'country'       => wc_stc_country_to_alpha3( $label->get_return_country() ),
				),
			);

			if ( $label->return_has_go_green_plus() ) {
				$services['dhlRetoure']['goGreenPlus'] = true;
			}
		}

		$shipment_request = array(
			'product'       => $label->get_product_id(),
			'billingNumber' => $account_number,
			'refNo'         => wc_shiptastic_substring( wc_stc_dhl_get_label_customer_reference( $label, $shipment ), 0, 35 ),
			'shipDate'      => $this->get_ship_date( $label, $shipment ),
			'shipper'       => array(),
			'consignee'     => array(),
			'details'       => array(
				'weight' => array(
					'uom'   => 'kg',
					'value' => $label->get_weight(),
				),
			),
		);

		if ( ! empty( $services ) ) {
			$shipment_request['services'] = $services;
		}

		if ( $label->has_dimensions() ) {
			$height_in_mm = wc_format_decimal( wc_get_dimension( $label->get_height(), 'mm', 'cm' ), 0 );
			$width_in_mm  = wc_format_decimal( wc_get_dimension( $label->get_width(), 'mm', 'cm' ), 0 );
			$length_in_mm = wc_format_decimal( wc_get_dimension( $label->get_length(), 'mm', 'cm' ), 0 );

			/**
			 * Somehow new DHL REST API fails in case the officially
			 * provided max length (35,3 cm) for Warenpost is used in mm precision. Round down.
			 */
			if ( in_array( $label->get_product_id(), array( 'V62WP', 'V66WPI', 'V62KP' ), true ) ) {
				$height_in_mm = round( $height_in_mm, -1, PHP_ROUND_HALF_DOWN );
				$width_in_mm  = round( $width_in_mm, -1, PHP_ROUND_HALF_DOWN );
				$length_in_mm = round( $length_in_mm, -1, PHP_ROUND_HALF_DOWN );
			}

			$shipment_request['details']['dim'] = array(
				'uom'    => 'mm',
				'height' => $height_in_mm,
				'width'  => $width_in_mm,
				'length' => $length_in_mm,
			);
		}

		/**
		 * This filter allows using a ShipperReference configured in the GKP instead of transmitting
		 * the shipper data from the DHL settings. Use this filter carefully and make sure that the
		 * reference exists.
		 *
		 * @param string $shipper_reference The shipper reference from the GKP.
		 * @param Label\DHL  $label The label instance.
		 *
		 * @since 3.0.5
		 * @package Vendidero/Shiptastic/DHL
		 */
		$shipper_reference = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_reference', $dhl_provider->has_custom_shipper_reference() ? $dhl_provider->get_label_custom_shipper_reference() : '', $label );

		if ( ! empty( $shipper_reference ) ) {
			$shipment_request['shipper']['shipperRef'] = $shipper_reference;
		} else {
			$name1   = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_name1', trim( $shipment->get_sender_company() ? $shipment->get_sender_company() : $shipment->get_formatted_sender_full_name() ), $label );
			$name2   = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_name2', trim( $shipment->get_sender_company() ? $shipment->get_formatted_sender_full_name() : '' ), $label );
			$name3   = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_name3', trim( $shipment->get_sender_address_2() ), $label );
			$street  = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_street', $shipment->get_sender_address_1(), $label );
			$zip     = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_zip', $shipment->get_sender_postcode(), $label );
			$city    = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_city', $shipment->get_sender_city(), $label );
			$email   = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_email', $shipment->get_sender_email(), $label );
			$country = apply_filters( 'woocommerce_shiptastic_dhl_label_api_shipper_country', $shipment->get_sender_country(), $label );

			$fields_necessary = array(
				'street'    => $street,
				'full_name' => $name1,
				'postcode'  => $zip,
				'city'      => $city,
			);

			$address_fields         = wc_stc_get_shipment_setting_default_address_fields();
			$missing_address_fields = array();

			foreach ( $fields_necessary as $field => $value ) {
				if ( empty( $value ) && array_key_exists( $field, $address_fields ) ) {
					$missing_address_fields[] = $address_fields[ $field ];
				}
			}

			if ( ! empty( $missing_address_fields ) ) {
				throw new \Exception( wp_kses_post( sprintf( _x( 'Your shipper address is incomplete (%1$s). Please validate your <a href="%2$s">settings</a> and try again.', 'dhl', 'shiptastic-integration-for-dhl' ), implode( ', ', $missing_address_fields ), esc_url( Settings::get_settings_url( 'general', 'business_information' ) ) ) ) );
			}

			$shipment_request['shipper'] = array(
				'name1'         => wc_shiptastic_substring( $name1, 0, 50 ),
				'name2'         => wc_shiptastic_substring( $name2, 0, 50 ),
				'name3'         => wc_shiptastic_substring( $name3, 0, 50 ),
				'addressStreet' => wc_shiptastic_substring( $street, 0, 50 ),
				'postalCode'    => $zip,
				'city'          => wc_shiptastic_substring( $city, 0, 40 ),
				'country'       => wc_stc_country_to_alpha3( $country ),
				'email'         => $email,
				'contactName'   => wc_shiptastic_substring( trim( $shipment->get_formatted_sender_full_name() ), 0, 80 ),
			);
		}

		if ( 'DE' === $shipment->get_country() && $shipment->send_to_external_pickup() ) {
			if ( $shipment->send_to_external_pickup( 'locker' ) ) {
				$shipment_request['consignee'] = array(
					'name'       => wc_shiptastic_substring( $shipment->get_formatted_full_name(), 0, 50 ),
					'lockerID'   => (int) wc_stc_parse_pickup_location_code( $shipment->get_pickup_location_code() ),
					'postNumber' => $shipment->get_pickup_location_customer_number(),
					'city'       => wc_shiptastic_substring( $shipment->get_city(), 0, 40 ),
					'postalCode' => $shipment->get_postcode(),
					'country'    => wc_stc_country_to_alpha3( $shipment->get_country() ),
				);
			} else {
				$shipment_request['consignee'] = array(
					'name'       => wc_shiptastic_substring( $shipment->get_formatted_full_name(), 0, 50 ),
					'retailID'   => (int) $shipment->get_pickup_location_code(),
					'city'       => wc_shiptastic_substring( $shipment->get_city(), 0, 40 ),
					'postalCode' => $shipment->get_postcode(),
					'country'    => wc_stc_country_to_alpha3( $shipment->get_country() ),
				);

				if ( ! empty( $shipment->get_pickup_location_customer_number() ) ) {
					$shipment_request['consignee']['postNumber'] = $shipment->get_pickup_location_customer_number();
				} else {
					$shipment_request['consignee']['email'] = $shipment->get_email();
				}
			}
		} else {
			$address_components = wc_stc_dhl_get_shipment_address_components_with_number( $shipment );

			$shipment_request['consignee'] = array(
				'name1'                         => wc_shiptastic_substring( $shipment->get_company() ? $shipment->get_company() : $shipment->get_formatted_full_name(), 0, 50 ),
				'name2'                         => wc_shiptastic_substring( $shipment->get_company() ? $shipment->get_formatted_full_name() : '', 0, 50 ),
				/**
				 * By default the name3 parameter is used to transmit the additional
				 * address field to the DHL API. You may adjust the field value by using this filter.
				 *
				 * @param string $value The field value.
				 * @param Label\DHL  $label The label instance.
				 *
				 * @since 3.0.3
				 * @package Vendidero/Shiptastic/DHL
				 */
				'name3'                         => wc_shiptastic_substring( apply_filters( 'woocommerce_shiptastic_dhl_label_api_receiver_name3', $address_components['address_2'], $label ), 0, 50 ),
				'addressStreet'                 => $address_components['address_1'],
				'additionalAddressInformation1' => wc_shiptastic_substring( apply_filters( 'woocommerce_shiptastic_dhl_label_api_receiver_address_information', '', $label ), 0, 60 ),
				'postalCode'                    => $shipment->get_postcode(),
				'city'                          => wc_shiptastic_substring( $shipment->get_city(), 0, 40 ),
				'state'                         => wc_shiptastic_substring( wc_stc_dhl_format_label_state( $shipment->get_state(), $shipment->get_country() ), 0, 20 ),
				'country'                       => wc_stc_country_to_alpha3( $shipment->get_country() ),
				/**
				 * Choose whether to transmit the full name of the shipment receiver as contactPerson
				 * while creating a label.
				 *
				 * @param string $name The name of the shipmen receiver.
				 * @param Label\DHL  $label The label instance.
				 *
				 * @since 3.0.5
				 * @package Vendidero/Shiptastic/DHL
				 */
				'contactName'                   => wc_shiptastic_substring( apply_filters( 'woocommerce_shiptastic_dhl_label_api_communication_contact_person', $shipment->get_formatted_full_name(), $label ), 0, 80 ),
				/**
				 * Choose whether to transfer the phone number to DHL on creating a label.
				 * By default the phone number is not transmitted.
				 *
				 * @param string $phone The phone number.
				 * @param Label\DHL  $label The label instance.
				 *
				 * @since 3.0.3
				 * @package Vendidero/Shiptastic/DHL
				 */
				'phone'                         => apply_filters( 'woocommerce_shiptastic_dhl_label_api_communication_phone', $shipment->is_shipping_international() ? $shipment->get_phone() : '', $label ),
				/**
				 * Choose whether to transfer the email to DHL on creating a label.
				 * By default the email is only transmitted if the customer opted in.
				 *
				 * This email address is not used to notify the customer via DHL. It is only
				 * meant for communicaton purposes.
				 *
				 * @param string $email The email.
				 * @param Label\DHL  $label The label instance.
				 *
				 * @since 3.0.3
				 * @package Vendidero/Shiptastic/DHL
				 */
				'email'                         => apply_filters( 'woocommerce_shiptastic_dhl_label_api_communication_email', $label->has_email_notification() || isset( $services['closestDropPoint'] ) ? $shipment->get_email() : '', $label ),
			);

			/**
			 * Force email notification for pickup location deliveries to third-party countries.
			 */
			if ( $shipment->send_to_external_pickup() ) {
				$shipment_request['consignee']['email'] = $shipment->get_email();
			}
		}

		if ( Package::is_crossborder_shipment( $shipment->get_country(), $shipment->get_postcode() ) ) {
			if ( count( $shipment->get_items() ) > 99 ) {
				throw new \Exception( esc_html( sprintf( _x( 'Only %1$s shipment items can be processed, your shipment has %2$s items.', 'dhl', 'shiptastic-integration-for-dhl' ), 30, count( $shipment->get_items() ) ) ) );
			}

			$customs_label_data = wc_stc_dhl_get_shipment_customs_data( $label );
			$customs_items      = array();

			foreach ( $customs_label_data['items'] as $item_id => $item_data ) {
				$customs_items[] = array(
					'itemDescription'  => wc_shiptastic_substring( $item_data['description'], 0, 50 ),
					'countryOfOrigin'  => wc_stc_country_to_alpha3( $item_data['origin_code'] ),
					'hsCode'           => $item_data['tariff_number'],
					'packagedQuantity' => $item_data['quantity'],
					'itemValue'        => array(
						'currency' => $customs_label_data['currency'],
						'value'    => $item_data['single_value'],
					),
					'itemWeight'       => array(
						'uom'   => 'kg',
						'value' => $item_data['single_weight_in_kg'],
					),
				);
			}

			/**
			 * In case the customs item total weight is greater than label weight (e.g. due to rounding issues) replace it
			 */
			if ( $customs_label_data['item_total_weight_in_kg'] > $label->get_weight() ) {
				$shipment_request['details']['weight']['value'] = $customs_label_data['item_total_weight_in_kg'] + wc_get_weight( $shipment->get_packaging_weight(), 'kg', $shipment->get_weight_unit() );
			}

			$export_type = $this->get_export_type( $customs_label_data, $label );

			$customs_data = array(
				'shippingConditions' => $label->get_duties(),
				'postalCharges'      => array(
					'value'    => $customs_label_data['additional_fee'],
					'currency' => $customs_label_data['currency'],
				),
				'exportDescription'  => wc_shiptastic_substring( $customs_label_data['export_reason_description'], 0, 80 ),
				'officeOfOrigin'     => $customs_label_data['place_of_commital'],
				'items'              => $customs_items,
				'exportType'         => strtoupper( $export_type ),
				/**
				 * Filter to allow adjusting the export invoice number.
				 *
				 * @param string $invoice_number The invoice number.
				 * @param Label\Label $label The label instance.
				 *
				 * @since 3.3.4
				 * @package Vendidero/Shiptastic/DHL
				 */
				'invoiceNo'          => wc_shiptastic_substring( apply_filters( 'woocommerce_shiptastic_dhl_label_api_export_invoice_number', $customs_label_data['invoice_number'], $label ), 0, 35 ),
			);

			if ( ! empty( $customs_label_data['export_reference_number'] ) ) {
				$customs_data['hasElectronicExportNotification'] = true;
				$customs_data['MRN']                             = wc_shiptastic_substring( preg_replace( '/[^A-Za-z0-9]/', '', $customs_label_data['export_reference_number'] ), 0, 18 );
			}

			if ( $supports_paperless_customs && ! empty( $customs_batch_id ) && 'US' === $shipment->get_country() ) {
				$customs_data['invoiceUsCustoms'] = $customs_batch_id;
			}

			$shipment_request['customs'] = apply_filters( 'woocommerce_shiptastic_dhl_label_rest_api_customs_data', $customs_data, $label );
		}

		$shipment_request = apply_filters( 'woocommerce_shiptastic_dhl_label_rest_api_create_label_request', $shipment_request, $label, $shipment, $this );
		$shipment_request = $this->walk_recursive_remove( $shipment_request );

		$request = array(
			'profile'   => $this->get_profile(),
			'shipments' => array(
				$shipment_request,
			),
		);

		$label_custom_format        = wc_stc_dhl_get_custom_label_format( $label );
		$label_custom_return_format = wc_stc_dhl_get_custom_label_format( $label, 'inlay_return' );

		$args = array(
			'combine'    => 'true',
			'mustEncode' => $label->codeable_address_only() ? 'true' : 'false',
		);

		if ( ! empty( $label_custom_format ) ) {
			$args['printFormat'] = $label_custom_format;
		}

		if ( ! empty( $label_custom_return_format ) ) {
			$args['retourePrintFormat'] = $label_custom_return_format;
		}

		$endpoint = add_query_arg( $args, 'orders' );
		$response = $this->post( $endpoint, $request );

		if ( $response->is_error() ) {
			$error_messages = $response->get_error()->get_error_messages();
			$error_messages = array_merge( $error_messages, $this->get_address_error_hints( $error_messages, $shipment_request ) );

			throw new \Exception( wp_kses_post( implode( "\n", $error_messages ) ), esc_html( $response->get_code() ) );
		} else {
			$body = $response->get_body();

			try {
				if ( isset( $body['items'] ) ) {
					$shipment_data = $body['items'][0];

					if ( ! isset( $shipment_data['shipmentNo'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						throw new \Exception( _x( 'There was an error generating the label. Please try again or consider switching to sandbox mode.', 'dhl', 'shiptastic-integration-for-dhl' ) );
					}

					$label->set_number( $shipment_data['shipmentNo'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$label->save();

					$default_file = base64_decode( $shipment_data['label']['b64'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

					if ( isset( $shipment_data['returnShipmentNo'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						$return_label = $label->get_inlay_return_label();

						if ( ! $return_label ) {
							if ( $return_label = Factory::get_label( 0, $label->get_shipping_provider(), 'inlay_return' ) ) {
								$return_label->set_parent_id( $label->get_id() );
								$return_label->set_shipment_id( $label->get_shipment_id() );
								$return_label->set_shipping_provider( $label->get_shipping_provider() );

								if ( $shipment = $label->get_shipment() ) {
									$return_label->set_sender_address( $shipment->get_address() );
								}
							}
						}

						if ( $return_label ) {
							$return_label->set_number( $shipment_data['returnShipmentNo'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

							$splitter = new PDFSplitter( $default_file, true );
							$pdfs     = $splitter->split();

							if ( $pdfs && ! empty( $pdfs ) && count( $pdfs ) > 1 ) {
								$return_file = $pdfs[1];
							}

							if ( $return_file ) {
								$return_label->upload_label_file( $return_file );
							}

							$return_label->save();
						}
					}

					$default_path = $label->upload_label_file( $default_file, 'default' );
					$label->save();

					if ( isset( $shipment_data['customsDoc'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						$customs_file = base64_decode( $shipment_data['customsDoc']['b64'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

						if ( $label->upload_label_file( $customs_file, 'export' ) ) {
							// Merge files
							$merger = new PDFMerger();
							$merger->add( $label->get_default_file() );
							$merger->add( $label->get_export_file() );

							$filename_label = $label->get_filename();
							$file           = $merger->output( $filename_label, 'S' );

							$label->upload_label_file( $file );
						}

						$label->save();
					} else {
						$label->set_path( $default_path );
					}
				}

				if ( isset( $shipment_data['validationMessages'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					$result = new ShipmentError();

					foreach ( $shipment_data['validationMessages'] as $message ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						$message = wp_parse_args(
							$message,
							array(
								'validationMessage' => '',
								'validationState'   => 'Error',
								'property'          => '',
							)
						);

						/**
						 * Ignore soft-length warnings (seems like DHL shows this warning before max chars are reached)
						 */
						if ( in_array( $message['validationMessage'], array( 'The value entered is too long and has been shortened.', 'Der eingegebene Wert ist zu lang und wurde gekürzt.' ), true ) ) {
							continue;
						}

						if ( ! empty( $message['property'] ) ) {
							$message['validationMessage'] = "{$message['property']}: {$message['validationMessage']}";
						}

						$result->add_soft_error( 'label-soft-error', $message['validationMessage'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					}
				}

				if ( in_array( 'AdditionalInsurance', $label->get_services(), true ) && $label->get_insurance_amount() <= 500 ) {
					if ( ! is_a( $result, 'Vendidero\Shiptastic\ShipmentError' ) ) {
						$result = new ShipmentError();
					}

					$result->add_soft_error( 'label-soft-error', _x( 'You\'ve explicitly booked the additional insurance service resulting in additional fees although the value of goods does not exceed EUR 500. The label has been created anyway.', 'dhl', 'shiptastic-integration-for-dhl' ) );
				}
			} catch ( \Exception $e ) {
				try {
					$this->delete_label( $label );
					$label->delete( true );
				} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				}

				throw new \Exception( esc_html_x( 'Error while creating and uploading the label', 'dhl', 'shiptastic-integration-for-dhl' ) );
			}
		}

		return $result;
	}

	/**
	 * @param Label\DHL $label
	 *
	 * @throws \Exception
	 */
	public function delete_label( $label ) {
		if ( ! empty( $label->get_number() ) ) {
			$endpoint = add_query_arg(
				array(
					'profile'  => $this->get_profile(),
					'shipment' => $label->get_number(),
				),
				'orders'
			);

			$response = $this->delete( $endpoint );

			if ( $response->is_error() ) {
				throw new \Exception( wp_kses_post( implode( "\n", $response->get_error()->get_error_messages() ) ), absint( $response->get_code() ) );
			}

			return true;
		}

		return false;
	}

	/**
	 * DHL only names the address (e.g. shipper or consignee) which failed validation, not the field.
	 * Show the address transmitted to DHL for the addresses affected to ease finding the actual issue.
	 *
	 * @param string[] $error_messages
	 * @param array $shipment_request
	 *
	 * @return string[]
	 */
	protected function get_address_error_hints( $error_messages, $shipment_request ) {
		$hints = array();

		foreach ( array( 'shipper', 'consignee' ) as $address_type ) {
			if ( empty( $shipment_request[ $address_type ]['addressStreet'] ) ) {
				continue;
			}

			$is_affected = false;

			foreach ( $error_messages as $error_message ) {
				if ( preg_match( '/^' . $address_type . '[.:\[]/', $error_message ) ) {
					$is_affected = true;
					break;
				}
			}

			if ( ! $is_affected ) {
				continue;
			}

			$address = $shipment_request[ $address_type ];
			$address = implode(
				', ',
				array_filter(
					array(
						$address['addressStreet'],
						trim( ( isset( $address['postalCode'] ) ? $address['postalCode'] : '' ) . ' ' . ( isset( $address['city'] ) ? $address['city'] : '' ) ),
						isset( $address['country'] ) ? $address['country'] : '',
					)
				)
			);

			if ( 'shipper' === $address_type ) {
				$hints[] = sprintf( _x( 'shipper: The address transmitted to DHL is: %1$s. Please check your <a href="%2$s">shipper address</a>, e.g. whether street and house number are part of the first address line.', 'dhl', 'shiptastic-integration-for-dhl' ), esc_html( $address ), esc_url( Settings::get_settings_url( 'general', 'business_information' ) ) );
			} else {
				$hints[] = sprintf( _x( 'consignee: The address transmitted to DHL is: %1$s. Please check the shipment\'s address.', 'dhl', 'shiptastic-integration-for-dhl' ), esc_html( $address ) );
			}
		}

		return $hints;
	}

	protected function get_profile() {
		return 'STANDARD_GRUPPENPROFIL';
	}

	protected function walk_recursive_remove( array $the_array ) {
		foreach ( $the_array as $k => $v ) {
			if ( is_array( $v ) ) {
				$the_array[ $k ] = $this->walk_recursive_remove( $v );
			}

			if ( '' === $v ) {
				unset( $the_array[ $k ] );
			}
		}

		return $the_array;
	}

	protected function get_export_type( $customs_data, $label ) {
		$export_type = 'commercial_goods';

		if ( isset( $customs_data['export_reason'] ) && ! empty( $customs_data['export_reason'] ) ) {
			if ( 'gift' === $customs_data['export_reason'] ) {
				$export_type = 'PRESENT';
			} elseif ( 'sample' === $customs_data['export_reason'] ) {
				$export_type = 'COMMERCIAL_SAMPLE';
			} elseif ( 'repair' === $customs_data['export_reason'] ) {
				$export_type = 'RETURN_OF_GOODS';
			} elseif ( 'sale' === $customs_data['export_reason'] ) {
				$export_type = 'COMMERCIAL_GOODS';
			} else {
				$export_type = 'OTHER';
			}
		}

		/**
		 * Filter to allow adjusting the export type of a DHL label (for customs). Could be:
		 * <ul>
		 * <li>OTHER</li>
		 * <li>PRESENT</li>
		 * <li>COMMERCIAL_SAMPLE</li>
		 * <li>DOCUMENT</li>
		 * <li>RETURN_OF_GOODS</li>
		 * <li>COMMERCIAL_GOODS</li>
		 * </ul>
		 *
		 * @param string $export_type The export type.
		 * @param Label\Label  $label The label instance.
		 *
		 * @since 3.3.0
		 * @package Vendidero/Shiptastic/DHL
		 */
		return apply_filters( 'woocommerce_shiptastic_dhl_label_api_export_type', strtoupper( $export_type ), $label );
	}

	protected function get_headers( $headers = array() ) {
		$headers = parent::get_headers( $headers );

		$headers['Accept-Language'] = $this->get_language();

		return $headers;
	}

	protected function get_language() {
		$languages = array(
			'DE' => 'de-DE',
			'EN' => 'en-US',
		);

		if ( function_exists( 'determine_locale' ) ) {
			$locale = determine_locale();
		} else {
			$locale = is_admin() ? get_user_locale() : get_locale();
		}

		$lang = strtoupper( substr( $locale, 0, 2 ) );

		if ( array_key_exists( $lang, $languages ) ) {
			return $languages[ $lang ];
		} else {
			return 'en-US';
		}
	}

	/**
	 * The date the parcel is handed over to DHL (shipDate, must not be in the past): the next handover day of the
	 * provider (handover days, close time, holidays), e.g. tomorrow for labels created after the close time.
	 *
	 * @param \Vendidero\Shiptastic\DHL\Label\DHL $label
	 * @param Shipment $shipment
	 *
	 * @return string Y-m-d
	 */
	protected function get_ship_date( $label, $shipment ) {
		$today     = Package::get_date_de_timezone( 'Y-m-d' );
		$ship_date = $today;
		$provider  = Package::get_dhl_shipping_provider();

		if ( $provider && $provider->supports_handovers() && ( $next = $provider->get_next_handover_date() ) ) {
			$ship_date = max( $today, $next->date_i18n( 'Y-m-d' ) );
		}

		/**
		 * Filter the date (Y-m-d, Europe/Berlin, today or later) the parcel is handed over to DHL.
		 *
		 * @param string $ship_date
		 * @param \Vendidero\Shiptastic\DHL\Label\DHL $label
		 * @param Shipment $shipment
		 */
		$ship_date = apply_filters( 'woocommerce_shiptastic_dhl_label_api_ship_date', $ship_date, $label, $shipment );

		return max( $today, $ship_date );
	}

	/**
	 * Marks shipments as manifested (end-of-day closing, Tagesabschluss) instead of waiting for the automatic closing
	 * configured in the DHL business customer portal. DHL accepts up to 30 shipment numbers per request.
	 *
	 * @param string[] $shipment_numbers
	 *
	 * @return array|ShipmentError array( 'manifested' => string[], 'errors' => ShipmentError (failed shipments) )
	 */
	public function create_manifest( $shipment_numbers ) {
		$shipment_numbers = array_values( array_unique( array_filter( array_map( 'strval', $shipment_numbers ) ) ) );
		$manifested       = array();
		$errors           = new ShipmentError();

		foreach ( array_chunk( $shipment_numbers, 30 ) as $chunk ) {
			$response = $this->post(
				'manifests',
				array(
					'profile'         => $this->get_profile(),
					'shipmentNumbers' => $chunk,
				)
			);

			$body = $response->get_body_raw();
			$body = is_array( $body ) ? $body : json_decode( (string) $body, true );

			// 207: status per shipment.
			if ( ! in_array( $response->get_code(), array( 200, 207 ), true ) ) {
				return $response->is_error() ? $response->get_error() : new ShipmentError( 'dhl-manifest', _x( 'The shipments could not be manifested.', 'dhl', 'shiptastic-integration-for-dhl' ) );
			}

			if ( empty( $body['items'] ) ) {
				$manifested = array_merge( $manifested, $chunk );
				continue;
			}

			foreach ( $body['items'] as $item ) {
				$number = isset( $item['shipmentNo'] ) ? (string) $item['shipmentNo'] : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$status = isset( $item['sstatus']['statusCode'] ) ? absint( $item['sstatus']['statusCode'] ) : 200;

				if ( $status >= 200 && $status < 300 ) {
					$manifested[] = $number;
				} else {
					$detail = isset( $item['sstatus']['detail'] ) ? $item['sstatus']['detail'] : _x( 'Unknown DHL API error.', 'dhl', 'shiptastic-integration-for-dhl' );

					$errors->add( 'dhl-manifest-' . $number, sprintf( _x( '%1$s: %2$s', 'dhl-manifest-error', 'shiptastic-integration-for-dhl' ), $number, $detail ) );
				}
			}
		}

		return array(
			'manifested' => array_values( array_filter( $manifested ) ),
			'errors'     => $errors,
		);
	}

	/**
	 * The manifest (end-of-day closing document) of a day as PDF, merged in case several billing numbers are involved.
	 *
	 * @param string[] $billing_numbers
	 * @param string $date Y-m-d, defaults to today.
	 *
	 * @return string|false PDF contents.
	 */
	public function get_manifest_file( $billing_numbers, $date = '' ) {
		$date  = $date ? $date : Package::get_date_de_timezone( 'Y-m-d' );
		$files = array();

		foreach ( array_unique( array_filter( $billing_numbers ) ) as $billing_number ) {
			$response = $this->get(
				'manifests',
				array(
					'billingNumber' => $billing_number,
					'date'          => $date,
				)
			);

			$body = $response->get_body_raw();
			$body = is_array( $body ) ? $body : json_decode( (string) $body, true );

			if ( $response->is_error() || empty( $body['manifest'] ) ) {
				continue;
			}

			foreach ( (array) $body['manifest'] as $document ) {
				if ( ! empty( $document['b64'] ) && ( $pdf = base64_decode( $document['b64'] ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					$files[] = $pdf;
				}
			}
		}

		if ( count( $files ) <= 1 ) {
			return empty( $files ) ? false : $files[0];
		}

		$merger = new PDFMerger();
		$tmp    = array();

		foreach ( $files as $pdf ) {
			$path = wp_tempnam( 'dhl-manifest' );

			if ( $path && false !== file_put_contents( $path, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				$tmp[] = $path;
				$merger->add( $path );
			}
		}

		try {
			$merged = $merger->output( 'manifest.pdf', 'S' );
		} catch ( \Exception $e ) {
			$merged = $files[0];
		}

		foreach ( $tmp as $path ) {
			wp_delete_file( $path );
		}

		return $merged;
	}

	public function test_connection() {
		$error = new \WP_Error();

		/**
		 * Use Kleinpaket as fallback in case DHL Paket number is missing.
		 */
		try {
			$product        = 'V01PAK';
			$billing_number = wc_stc_dhl_get_billing_number(
				$product,
				array(
					'api_type'   => 'dhl.com',
					'is_sandbox' => $this->is_sandbox(),
				)
			);
		} catch ( \Exception $e ) {
			$product        = 'V62KP';
			$billing_number = wc_stc_dhl_get_billing_number(
				$product,
				array(
					'api_type'   => 'dhl.com',
					'is_sandbox' => $this->is_sandbox(),
				)
			);
		}

		$response = $this->post(
			'orders?validate=true',
			array(
				'profile'   => $this->get_profile(),
				'shipments' => array(
					array(
						'product'       => $product,
						'billingNumber' => $billing_number,
						'refNo'         => 'Order No. 1234',
						'shipDate'      => Package::get_date_de_timezone( 'Y-m-d' ),
						'shipper'       => array(
							'name1'         => 'Test',
							'addressStreet' => 'Sträßchensweg 10',
							'postalCode'    => '53113',
							'city'          => 'Bonn',
							'country'       => 'DEU',
						),
						'consignee'     => array(
							'name1'         => 'Test',
							'addressStreet' => 'Kurt-Schumacher-Str. 20',
							'postalCode'    => '53113',
							'city'          => 'Bonn',
							'country'       => 'DEU',
						),
						'details'       => array(
							'weight' => array(
								'uom'   => 'kg',
								'value' => 5,
							),
						),
					),
				),
			)
		);

		if ( $response->is_error() ) {
			if ( 401 === $response->get_code() ) {
				$error->add( 'unauthorized', _x( 'Your DHL API credentials seem to be invalid.', 'dhl', 'shiptastic-integration-for-dhl' ) );
			} elseif ( 400 !== $response->get_code() ) {
				if ( $response->is_error() ) {
					$error = $response->get_error();
				} else {
					$error->add( 'dhl-api-error', _x( 'Unknown DHL API error.', 'dhl', 'shiptastic-integration-for-dhl' ) );
				}
			}
		}

		return wc_stc_shipment_wp_error_has_errors( $error ) ? $error : true;
	}
}
