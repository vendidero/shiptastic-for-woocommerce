<?php

use Vendidero\Shiptastic\API\Auth\OAuthGateway;
use Vendidero\Shiptastic\SecretBox;

/**
 * Refresh tokens rejected by the OAuth gateway (e.g. revoked or expired at the provider) are removed, temporary
 * errors keep the connection.
 */
class OAuthGatewayTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected $status = 400;

	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( 'woocommerce_stc_oauth_connection_errors' );
		parent::tearDown();
	}

	protected function get_auth() {
		$api = \Vendidero\Shiptastic\API\Helper::get_api( 'ups' );

		if ( ! $api || ! is_a( $api->get_auth_api(), OAuthGateway::class ) ) {
			$this->markTestSkipped( 'UPS (OAuth gateway) is not available.' );
		}

		$name = $api->get_setting_name();

		delete_option( "woocommerce_stc_{$name}_access_token" );
		update_option(
			"woocommerce_stc_{$name}_refresh_token",
			array(
				'token'   => SecretBox::maybe_encrypt( 'refresh-4711' ),
				'expires' => time() + DAY_IN_SECONDS,
			),
			false
		);

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				if ( false === strpos( $url, 'oauth.vendidero.com' ) ) {
					return $pre;
				}

				return array(
					'headers'  => array( 'content-type' => 'application/json' ),
					'body'     => wp_json_encode( array( 'message' => $this->status . ' Bad Request' ) ),
					'response' => array(
						'code'    => $this->status,
						'message' => 'Error',
					),
					'cookies'  => array(),
				);
			},
			10,
			3
		);

		return $api->get_auth_api();
	}

	public function test_rejected_refresh_token_is_removed() {
		$this->status = 400;
		$auth         = $this->get_auth();

		$this->assertNotEmpty( $auth->is_connected() );
		$this->assertTrue( $auth->auth()->is_error() );
		$this->assertEmpty( $auth->is_connected() );
		$this->assertArrayHasKey( $auth->get_api()->get_setting_name(), OAuthGateway::get_connection_errors() );
	}

	public function test_temporary_error_keeps_refresh_token() {
		$this->status = 503;
		$auth         = $this->get_auth();

		$this->assertTrue( $auth->auth()->is_error() );
		$this->assertNotEmpty( $auth->is_connected() );
		$this->assertEquals( array(), OAuthGateway::get_connection_errors() );

		$auth->revoke();
	}
}
