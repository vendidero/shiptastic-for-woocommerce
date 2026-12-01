<?php

namespace Vendidero\Shiptastic\USPS\Api;

use Vendidero\Shiptastic\USPS\Package;
use Vendidero\Shiptastic\ShipmentError;

defined( 'ABSPATH' ) || exit;

/**
 * USPS OAuth 2.0 client-credentials flow.
 *
 * @see https://developers.usps.com/api/83 (OAuth v3)
 *
 * Unlike most OAuth providers, the USPS token endpoint expects a JSON body (not a form-encoded one):
 *
 *     POST https://apis.usps.com/oauth2/v3/token
 *     { "client_id": "...", "client_secret": "...", "grant_type": "client_credentials" }
 */
class OAuth extends \Vendidero\Shiptastic\API\Auth\OAuth {

	public function get_url() {
		return $this->get_api()->is_sandbox() ? 'https://apis-tem.usps.com/oauth2/v3' : 'https://apis.usps.com/oauth2/v3';
	}

	protected function get_client_id() {
		return Package::get_client_id();
	}

	protected function get_client_secret() {
		return Package::get_client_secret();
	}

	public function auth() {
		$response = $this->get_api()->post(
			$this->get_request_url( 'token' ),
			array(
				'client_id'     => $this->get_client_id(),
				'client_secret' => $this->get_client_secret(),
				'grant_type'    => 'client_credentials',
			),
			array(
				'Content-Type' => 'application/json',
			)
		);

		if ( ! $response->is_error() ) {
			$body = $response->get_body();

			if ( ! empty( $body['access_token'] ) ) {
				/**
				 * The USPS token endpoint returns expires_in as a string (seconds). Cast it so the expiry maths in the
				 * parent works as expected.
				 */
				$body['expires_in'] = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : HOUR_IN_SECONDS;

				$this->update_access_and_refresh_token( $body );
			} else {
				$response->set_error( new ShipmentError( 'usps_auth', _x( 'Error while authenticating with USPS.', 'usps', 'shiptastic-integration-for-usps' ) ) );
			}
		}

		return $response;
	}

	public function is_connected() {
		return ! empty( $this->get_client_id() ) && ! empty( $this->get_client_secret() );
	}
}
