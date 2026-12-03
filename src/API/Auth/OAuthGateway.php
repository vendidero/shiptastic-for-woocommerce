<?php

namespace Vendidero\Shiptastic\API\Auth;

use Vendidero\Shiptastic\ShipmentError;

class OAuthGateway extends OAuth {

	public function get_type() {
		return 'oauth_gateway';
	}

	public function get_url() {
		return 'https://oauth.vendidero.com';
	}

	public function is_connected() {
		return $this->get_refresh_token();
	}

	public function authorize( $redirect_uri ) {
		$auth_type = $this->get_api()->get_setting_name();

		$redirect_uri = add_query_arg(
			array(
				'action'           => 'woocommerce_stc_oauth',
				'type'             => $auth_type,
				'_wpnonce'         => wp_create_nonce( "stc_oauth_{$auth_type}" ),
				'_wp_http_referer' => rawurlencode( $redirect_uri ),
			),
			admin_url( 'admin-post.php' )
		);

		$authorize_url = add_query_arg(
			rawurlencode_deep(
				array(
					'redirect_url' => $redirect_uri,
					'type'         => $auth_type,
					'nonce'        => wp_create_nonce( "stc_oauth_init_{$auth_type}" ),
				)
			),
			$this->get_request_url( 'init' )
		);

		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) {
				$hosts[] = 'oauth.vendidero.com';
				return $hosts;
			}
		);

		wp_safe_redirect( $authorize_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit();
	}

	public function get_token( $auth_code ) {
		$response = $this->get_api()->post(
			$this->get_request_url( 'token' ),
			array(
				'code' => $auth_code,
				'type' => $this->get_api()->get_setting_name(),
			),
			array(
				'Content-Type' => 'application/x-www-form-urlencoded',
			)
		);

		if ( ! $response->is_error() ) {
			$body = $response->get_body();

			if ( isset( $body['access_token'] ) ) {
				$this->update_access_and_refresh_token( $body );
				self::delete_connection_error( $this->get_api()->get_setting_name() );
			} else {
				$response->set_error( new ShipmentError( 'auth', 'Error while generating access token.' ) );
			}
		}

		return $response;
	}

	protected function refresh() {
		$response = $this->get_api()->post(
			$this->get_request_url( 'refresh' ),
			array(
				'refresh_token' => $this->get_refresh_token(),
				'type'          => $this->get_api()->get_setting_name(),
			),
			array(
				'Content-Type' => 'application/x-www-form-urlencoded',
			)
		);

		if ( ! $response->is_error() ) {
			$body = $response->get_body();

			if ( isset( $body['access_token'] ) ) {
				$this->update_access_and_refresh_token( $body );
			} else {
				$response->set_error( new ShipmentError( 'auth', 'Error while refreshing token.' ) );
			}
		} elseif ( in_array( $response->get_code(), array( 400, 401 ), true ) ) {
			/**
			 * The refresh token was rejected (e.g. revoked or expired at the provider): keeping it would leave the
			 * connection in a broken state (connected, but every request fails). Remove it to allow reconnecting.
			 * Temporary errors (e.g. network errors, 5xx) keep the refresh token.
			 */
			$error    = $response->get_error();
			$messages = is_callable( array( $error, 'get_error_messages' ) ) ? array_filter( array_map( 'wp_strip_all_tags', $error->get_error_messages() ) ) : array();
			$message  = sprintf( 'HTTP %1$s: %2$s', $response->get_code(), $messages ? implode( ', ', $messages ) : 'Unknown error' );

			$this->revoke();
			self::add_connection_error( $this->get_api()->get_setting_name(), $message );

			if ( $logger = wc_get_logger() ) {
				$logger->error( sprintf( 'OAuth refresh token (%s) rejected, connection removed: %s', $this->get_api()->get_setting_name(), $message ), array( 'source' => 'wc-shiptastic-oauth' ) );
			}
		}

		return $response;
	}

	/**
	 * @return array Connections removed because the refresh token was rejected: API setting name => error message.
	 */
	public static function get_connection_errors() {
		return array_filter( (array) get_option( 'woocommerce_stc_oauth_connection_errors', array() ) );
	}

	protected static function add_connection_error( $api_name, $message ) {
		$errors              = self::get_connection_errors();
		$errors[ $api_name ] = $message;

		update_option( 'woocommerce_stc_oauth_connection_errors', $errors, false );
	}

	public static function delete_connection_error( $api_name ) {
		$errors = self::get_connection_errors();

		if ( isset( $errors[ $api_name ] ) ) {
			unset( $errors[ $api_name ] );

			update_option( 'woocommerce_stc_oauth_connection_errors', $errors, false );
		}
	}

	public function auth() {
		return $this->refresh();
	}
}
