<?php

use Vendidero\Shiptastic\DHL\Api\ReturnRest;
use Vendidero\Shiptastic\DHL\Label\DHLReturn;
use Vendidero\Shiptastic\Tests\Helpers\ShipmentHelper;

/**
 * DHL Retoure: return labels as label (PDF), QR code (mobile returns) or both.
 */
class DHLRetoureQrTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( '\Vendidero\Shiptastic\DHL\Api\ReturnRest' ) ) {
			$this->markTestSkipped( 'The DHL integration is not loaded.' );
		}
	}

	protected function create_label( $type ) {
		$shipment = ShipmentHelper::create_simple_shipment();
		$shipment->update_status( 'shipped' );

		$return = wc_stc_create_return_shipment( wc_stc_get_shipment_order( $shipment->get_order() ) );
		$return->save();

		$label = new DHLReturn();
		$label->set_shipment( $return );
		$label->set_sender_address( array( 'country' => 'DE' ) );
		$label->set_retoure_label_type( $type );

		return $label;
	}

	protected function png() {
		return base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMB/6XnK2kAAAAASUVORK5CYII=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	public function test_label_types() {
		$this->assertEquals( array( 'label', 'qr', 'both' ), array_keys( \Vendidero\Shiptastic\DHL\ShippingProvider\DHL::get_retoure_label_types() ) );

		$label = new DHLReturn();
		$label->set_sender_address( array( 'country' => 'DE' ) );

		$this->assertEquals( 'label', $label->get_retoure_label_type() );
		$this->assertEquals( 'SHIPMENT_LABEL', ReturnRest::get_api_label_type( $label ) );

		$label->set_retoure_label_type( 'unknown' );
		$this->assertEquals( 'label', $label->get_retoure_label_type() );

		$label->set_retoure_label_type( 'qr' );
		$this->assertEquals( 'QR_LABEL', ReturnRest::get_api_label_type( $label ) );
		$this->assertContains( 'qr', $label->get_additional_file_types() );

		$label->set_retoure_label_type( 'both' );
		$this->assertEquals( 'BOTH', ReturnRest::get_api_label_type( $label ) );
	}

	public function test_qr_code_only() {
		$label = $this->create_label( 'qr' );

		$this->assertTrue(
			ReturnRest::store_return_label_files(
				$label,
				array(
					'shipmentNo' => '999990000001',
					'qrLabel'    => array( 'b64' => base64_encode( $this->png() ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				)
			)
		);

		$this->assertEquals( '999990000001', $label->get_number() );
		// The QR code is the label file.
		$this->assertEquals( 'png', wc_stc_get_label_file_format_by_path( $label->get_file() ) );
		$this->assertEquals( $label->get_file(), $label->get_qr_code_file() );
	}

	public function test_label_and_qr_code() {
		$label = $this->create_label( 'both' );

		$this->assertTrue(
			ReturnRest::store_return_label_files(
				$label,
				array(
					'shipmentNo' => '999990000002',
					'label'      => array( 'b64' => base64_encode( '%PDF-1.4 return label' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'qrLabel'    => array( 'b64' => base64_encode( $this->png() ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				)
			)
		);

		$this->assertEquals( 'pdf', wc_stc_get_label_file_format_by_path( $label->get_file() ) );
		$this->assertEquals( 'png', wc_stc_get_label_file_format_by_path( $label->get_qr_code_file() ) );
		$this->assertFileExists( $label->get_qr_code_file() );

		$label->save();

		// The QR code is attached to the return email (the label as loaded from the database).
		$loaded = new DHLReturn( $label->get_id() );

		$this->assertEquals( 'both', $loaded->get_retoure_label_type() );
		$this->assertEquals( array( $label->get_file(), $label->get_qr_code_file() ), \Vendidero\Shiptastic\DHL\Package::add_return_qr_code_attachment( array( $label->get_file() ), $loaded ) );

		// Other emails are not affected.
		$email           = new stdClass();
		$email->shipment = wc_stc_get_shipment( $label->get_shipment_id() );

		$this->assertEquals( array(), \Vendidero\Shiptastic\DHL\Package::attach_return_qr_code( array(), 'customer_shipment', null, $email ) );
	}

	public function test_label_only() {
		$label = $this->create_label( 'label' );

		$this->assertTrue(
			ReturnRest::store_return_label_files(
				$label,
				array(
					'shipmentNo' => '999990000003',
					'label'      => array( 'b64' => base64_encode( '%PDF-1.4 return label' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				)
			)
		);

		$this->assertEquals( '', $label->get_qr_code_file() );

		// Neither label nor QR code.
		$this->assertFalse( ReturnRest::store_return_label_files( $this->create_label( 'qr' ), array( 'shipmentNo' => '1' ) ) );
	}

	public function test_query_args() {
		$label = new DHLReturn();
		$label->set_sender_address( array( 'country' => 'DE' ) );
		$label->set_retoure_label_type( 'both' );
		$label->set_qr_validity_period( 90 );

		$this->assertEquals(
			array(
				'labelType'        => 'BOTH',
				'qrValidityPeriod' => 90,
			),
			ReturnRest::get_query_args( $label )
		);

		$label->set_retoure_label_type( 'label' );
		$this->assertEquals( array( 'labelType' => 'SHIPMENT_LABEL' ), ReturnRest::get_query_args( $label ) );

		// Mobile returns are available for returns sent from Germany only.
		$label->set_sender_address( array( 'country' => 'AT' ) );
		$label->set_retoure_label_type( 'qr' );

		$this->assertEquals( array( 'labelType' => 'SHIPMENT_LABEL' ), ReturnRest::get_query_args( $label ) );
		$this->assertEquals( 'label', $label->get_retoure_label_type() );

		$this->assertEquals( 30, \Vendidero\Shiptastic\DHL\ShippingProvider\DHL::sanitize_retoure_qr_validity_period( '' ) );
		$this->assertEquals( 7, \Vendidero\Shiptastic\DHL\ShippingProvider\DHL::sanitize_retoure_qr_validity_period( 2 ) );
		$this->assertEquals( 180, \Vendidero\Shiptastic\DHL\ShippingProvider\DHL::sanitize_retoure_qr_validity_period( 365 ) );
	}

	public function test_return_id_link_and_validity() {
		$label = $this->create_label( 'both' );
		$label->set_qr_validity_period( 14 );

		ReturnRest::store_return_label_files(
			$label,
			array(
				'shipmentNo' => '999990000004',
				'qrLink'     => 'https://www.dhl.de/de/privatkunden/dhl-app.html?qr=abc',
				'label'      => array( 'b64' => base64_encode( '%PDF-1.4 return label' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'qrLabel'    => array( 'b64' => base64_encode( $this->png() ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			)
		);

		$label->save();

		$loaded = new DHLReturn( $label->get_id() );

		$this->assertEquals( 'RET999990000004', $loaded->get_return_id() );
		$this->assertEquals( 'https://www.dhl.de/de/privatkunden/dhl-app.html?qr=abc', $loaded->get_qr_link() );
		$this->assertEquals( 14, $loaded->get_qr_validity_period() );
		$this->assertEquals( $loaded->get_date_created()->getTimestamp() + 14 * DAY_IN_SECONDS, $loaded->get_qr_valid_until()->getTimestamp() );

		// The return ID is shown within the return email.
		$shipment = wc_stc_get_shipment( $label->get_shipment_id() );

		$this->assertEquals( $label->get_id(), \Vendidero\Shiptastic\DHL\Package::get_mobile_return_label( $shipment, $loaded )->get_id() );

		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		$email  = $emails['WC_STC_Email_Customer_Return_Shipment'];

		ob_start();
		\Vendidero\Shiptastic\DHL\Package::email_mobile_return( $shipment, false, false, $email, $loaded );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'RET999990000004', $html );
		$this->assertStringContainsString( 'dhl-app.html?qr=abc', $html );

		ob_start();
		\Vendidero\Shiptastic\DHL\Package::email_mobile_return( $shipment, false, true, $email, $loaded );
		$this->assertStringContainsString( 'RET999990000004', ob_get_clean() );

		// Not within admin emails.
		ob_start();
		\Vendidero\Shiptastic\DHL\Package::email_mobile_return( $shipment, true, false, $email, $loaded );
		$this->assertEquals( '', ob_get_clean() );

		// The customer account.
		ob_start();
		\Vendidero\Shiptastic\DHL\Package::mobile_return( $shipment, $loaded );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'RET999990000004', $html );
		$this->assertStringContainsString( 'type=qr', $html );

		// Label only: no return ID.
		$label->set_retoure_label_type( 'label' );
		$label->save();

		$this->assertEquals( '', $label->get_return_id() );
		$this->assertFalse( \Vendidero\Shiptastic\DHL\Package::get_mobile_return_label( wc_stc_get_shipment( $label->get_shipment_id() ), $label ) );
	}
}
