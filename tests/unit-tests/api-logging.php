<?php

/**
 * Debug logging of failed API requests must not contain credentials.
 */
class ApiLogging extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	public function test_redact_sensitive_data() {
		$redacted = \Vendidero\Shiptastic\API\REST::redact_sensitive_data(
			array(
				'username'      => 'shop',
				'password'      => 'secret-1',
				'client_secret' => 'secret-2',
				'refresh_token' => 'secret-3',
				'shipment'      => array(
					'reference' => '4711',
					'apiKey'    => 'secret-4',
				),
			)
		);

		$this->assertEquals( 'shop', $redacted['username'] );
		$this->assertEquals( '4711', $redacted['shipment']['reference'] );
		$this->assertStringNotContainsString( 'secret-', wp_json_encode( $redacted ) );
	}
}
