<?php

/**
 * Shipping provider with a password setting.
 */
class Password_Settings_Test_Provider extends \Vendidero\Shiptastic\ShippingProvider\Simple {

	public function get_name( $context = 'view' ) {
		return 'password_settings_test';
	}

	protected function get_general_settings() {
		return array(
			array(
				'title' => '',
				'type'  => 'title',
				'id'    => 'password_settings_test_options',
			),
			array(
				'title' => 'Username',
				'type'  => 'text',
				'id'    => 'api_username',
				'value' => $this->get_setting( 'api_username', '' ),
			),
			array(
				'title' => 'Password',
				'type'  => 'password',
				'id'    => 'api_password',
				'value' => $this->get_setting( 'api_password', '' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'password_settings_test_options',
			),
		);
	}
}

/**
 * Stored passwords of shipping providers are not sent to the browser: password fields are rendered empty, an empty
 * password field keeps the stored password while saving.
 */
class ProviderPasswordSettingsTest extends \Vendidero\Shiptastic\Tests\Framework\UnitTestCase {

	protected function get_password_setting( $provider ) {
		foreach ( $provider->get_settings() as $setting ) {
			if ( isset( $setting['id'] ) && 'api_password' === $setting['id'] ) {
				return $setting;
			}
		}

		return array();
	}

	public function test_password_is_not_rendered() {
		$provider = new Password_Settings_Test_Provider();
		$provider->update_settings(
			'',
			array(
				'api_username' => 'user',
				'api_password' => 'secret-4711',
			),
			false
		);

		$setting = $this->get_password_setting( $provider );

		$this->assertSame( '', $setting['value'] );
		$this->assertNotEmpty( $setting['placeholder'] );
		$this->assertSame( 'secret-4711', $provider->get_setting( 'api_password' ) );
	}

	public function test_empty_password_keeps_stored_password() {
		$provider = new Password_Settings_Test_Provider();
		$provider->update_settings(
			'',
			array(
				'api_username' => 'user',
				'api_password' => 'secret-4711',
			),
			false
		);

		// The (masked) password field is posted empty.
		$provider->update_settings(
			'',
			array(
				'api_username' => 'user-2',
				'api_password' => '',
			),
			false
		);

		$this->assertSame( 'user-2', $provider->get_setting( 'api_username' ) );
		$this->assertSame( 'secret-4711', $provider->get_setting( 'api_password' ) );

		$provider->update_settings(
			'',
			array(
				'api_username' => 'user-2',
				'api_password' => 'new-0815',
			),
			false
		);

		$this->assertSame( 'new-0815', $provider->get_setting( 'api_password' ) );
	}

	public function test_empty_password_without_stored_password() {
		$provider = new Password_Settings_Test_Provider();
		$setting  = $this->get_password_setting( $provider );

		$this->assertSame( '', $setting['value'] );
		$this->assertArrayNotHasKey( 'placeholder', $setting );

		$provider->update_settings(
			'',
			array(
				'api_username' => 'user',
				'api_password' => '',
			),
			false
		);

		$this->assertSame( '', $provider->get_setting( 'api_password' ) );
	}
}
