<?php

namespace Vendidero\Shiptastic\DHL;

defined( 'ABSPATH' ) || exit;

/**
 * Switch from GoGreen (discontinued by DHL) to GoGreen Plus: configuration sets which had GoGreen enabled for domestic
 * shipments (see Install::migrate_gogreen()) get GoGreen Plus only in case DHL accepts it for the shop's billing number
 * (validation request, nothing is booked). GoGreen Plus is available after DHL activated it for a billing number only,
 * requests booking it otherwise fail. In case DHL cannot be asked (e.g. no connection), the check is retried a few times
 * before falling back to leaving GoGreen Plus disabled. Admins are informed about the outcome once.
 */
class GoGreenPlus {

	const OPTION = 'woocommerce_shiptastic_dhl_gogreen_migration';

	const HOOK = 'woocommerce_shiptastic_dhl_gogreen_plus_check';

	const NOTICE = 'dhl_gogreen';

	const MAX_ATTEMPTS = 5;

	// Dismissing the notice in case Shiptastic does not offer DismissibleNotices (older versions).
	const DISMISS_ACTION = 'woocommerce_stc_dhl_dismiss_gogreen_notice';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'check' ) );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
			add_action( 'woocommerce_shiptastic_dismiss_notice_' . self::NOTICE, array( __CLASS__, 'dismiss' ) );
			add_action( 'wp_ajax_' . self::DISMISS_ACTION, array( __CLASS__, 'ajax_dismiss' ) );
		}
	}

	/**
	 * Products GoGreen Plus is booked for as a service (shipments, see Package::get_gogreen_plus_products()).
	 *
	 * @return string[]
	 */
	public static function get_products() {
		return array_values( array_diff( Package::get_gogreen_plus_products(), array( 'return' ) ) );
	}

	/**
	 * @param array[] $candidates     Configuration sets which had GoGreen enabled: where (provider, option, packaging),
	 *                                ref (option name, packaging id), set_id, product.
	 * @param array   $participations Separate GoGreen participation numbers (product => number), checked whether they
	 *                                still work and book GoGreen Plus (by default).
	 */
	public static function schedule( $candidates, $participations = array() ) {
		if ( empty( $candidates ) && empty( $participations ) ) {
			return;
		}

		update_option(
			self::OPTION,
			array(
				'status'                => 'pending',
				'candidates'            => array_values( $candidates ),
				'results'               => array(),
				'participations'        => $participations,
				'participation_results' => array(),
				'attempts'              => 0,
				'enabled'               => array(),
				'disabled'              => array(),
				'dismissed'             => false,
			),
			false
		);

		self::enqueue( MINUTE_IN_SECONDS );
	}

	protected static function enqueue( $delay ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array(), 'woocommerce-shiptastic' );
		} else {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	/**
	 * @return array
	 */
	public static function get_data() {
		$data = get_option( self::OPTION, array() );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Asks DHL per product whether GoGreen Plus is accepted and enables it where accepted (background).
	 */
	public static function check() {
		$data = self::get_data();

		if ( empty( $data ) || 'pending' !== $data['status'] ) {
			return;
		}

		$retry = false;
		$data  = wp_parse_args(
			$data,
			array(
				'participations'        => array(),
				'participation_results' => array(),
			)
		);

		/*
		 * Former GoGreen participation numbers first: in case one books GoGreen Plus it becomes the GoGreen Plus
		 * participation number of the product, which is used when checking the configuration sets afterwards.
		 */
		foreach ( (array) $data['participations'] as $product => $number ) {
			if ( isset( $data['participation_results'][ $product ] ) ) {
				continue;
			}

			$result = self::check_participation( $product, $number );

			if ( is_wp_error( $result ) ) {
				$retry = true;
				continue;
			}

			$data['participation_results'][ $product ] = array(
				'result' => $result,
				'number' => $number,
				'used'   => in_array( $result, array( 'gogreen_plus_default', 'gogreen_plus' ), true ) && self::use_as_gogreen_plus_participation( $product, $number ),
			);
		}

		if ( $retry && $data['attempts'] < self::MAX_ATTEMPTS ) {
			++$data['attempts'];
			update_option( self::OPTION, $data, false );
			self::enqueue( HOUR_IN_SECONDS * $data['attempts'] );

			return;
		}

		$retry = false;

		foreach ( array_unique( wp_list_pluck( $data['candidates'], 'product' ) ) as $product ) {
			if ( isset( $data['results'][ $product ] ) ) {
				continue;
			}

			$result = self::validate( $product );

			if ( is_wp_error( $result ) ) {
				$retry = true;
			} else {
				$data['results'][ $product ] = $result ? 'yes' : 'no';
			}
		}

		if ( $retry && $data['attempts'] < self::MAX_ATTEMPTS ) {
			++$data['attempts'];
			update_option( self::OPTION, $data, false );
			self::enqueue( HOUR_IN_SECONDS * $data['attempts'] );

			return;
		}

		// Not accepted, not asked (e.g. no connection after all attempts): GoGreen Plus stays disabled.
		foreach ( $data['candidates'] as $candidate ) {
			$accepted = isset( $data['results'][ $candidate['product'] ] ) && 'yes' === $data['results'][ $candidate['product'] ];

			if ( $accepted && self::enable( $candidate ) ) {
				$data['enabled'][] = $candidate;
			} else {
				$data['disabled'][] = $candidate;
			}
		}

		$data['status'] = 'done';
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Validation request (nothing is booked) of a shipment with GoGreen Plus for the shop's billing number.
	 *
	 * @param string $product
	 *
	 * @return bool|\WP_Error Whether DHL accepts GoGreen Plus, an error in case DHL could not be asked.
	 */
	public static function validate( $product ) {
		if ( ! in_array( $product, self::get_products(), true ) ) {
			return false;
		}

		/**
		 * Short-circuit asking DHL whether GoGreen Plus is accepted for a product (bool or \WP_Error to retry).
		 *
		 * @param null|bool|\WP_Error $result
		 * @param string              $product
		 *
		 * @package Vendidero/Shiptastic/DHL
		 */
		$pre = apply_filters( 'woocommerce_shiptastic_dhl_pre_validate_gogreen_plus', null, $product );

		if ( ! is_null( $pre ) ) {
			return $pre;
		}

		$provider = Package::get_dhl_shipping_provider();

		if ( ! $provider || ! $provider->is_activated() ) {
			return false;
		}

		try {
			$billing_number = wc_stc_dhl_get_billing_number(
				$product,
				array(
					'api_type' => 'dhl.com',
					'services' => array( 'GoGreenPlus' ),
				)
			);
		} catch ( \Exception $e ) {
			// E.g. a participation number is missing.
			return false;
		}

		$messages = self::request( $product, $billing_number, true );

		return is_wp_error( $messages ) ? $messages : empty( $messages['errors'] );
	}

	/**
	 * Checks a former GoGreen participation number: whether it still works and books GoGreen Plus (by default).
	 *
	 * @param string $product
	 * @param string $number
	 *
	 * @return string|\WP_Error gogreen_plus_default (books GoGreen Plus for all shipments), gogreen_plus (GoGreen Plus
	 *                          may be booked), no_gogreen_plus (works, without GoGreen Plus), invalid (no longer works).
	 */
	public static function check_participation( $product, $number ) {
		/**
		 * Short-circuit checking a former GoGreen participation number (see check_participation()).
		 *
		 * @param null|string|\WP_Error $result
		 * @param string                $product
		 * @param string                $number
		 *
		 * @package Vendidero/Shiptastic/DHL
		 */
		$pre = apply_filters( 'woocommerce_shiptastic_dhl_pre_check_gogreen_participation', null, $product, $number );

		if ( ! is_null( $pre ) ) {
			return $pre;
		}

		$provider = Package::get_dhl_shipping_provider();

		if ( ! $provider || ! $provider->is_activated() ) {
			return 'invalid';
		}

		$billing_number = self::get_billing_number( $product, $number );

		if ( ! $billing_number ) {
			return 'invalid';
		}

		$plain = self::request( $product, $billing_number, null );

		if ( is_wp_error( $plain ) ) {
			return $plain;
		}

		if ( ! empty( $plain['errors'] ) ) {
			return 'invalid';
		}

		// E.g. "Für diese Abrechnungsnummer wird automatisch GoGreen Plus hinzugebucht."
		$by_default = false;

		foreach ( $plain['warnings'] as $warning ) {
			if ( false !== stripos( $warning, 'GoGreen Plus' ) ) {
				$by_default = true;
			}
		}

		$with_gogreen_plus = self::request( $product, $billing_number, true );

		if ( is_wp_error( $with_gogreen_plus ) ) {
			return $with_gogreen_plus;
		}

		if ( ! empty( $with_gogreen_plus['errors'] ) ) {
			return 'no_gogreen_plus';
		}

		return $by_default ? 'gogreen_plus_default' : 'gogreen_plus';
	}

	/**
	 * @param string $product
	 * @param string $participation Two characters, may contain the account number (14 characters).
	 *
	 * @return string The billing number (14 characters), empty in case it cannot be built.
	 */
	protected static function get_billing_number( $product, $participation ) {
		$provider     = Package::get_dhl_shipping_provider();
		$account_base = Package::get_account_number( $provider ? $provider->is_sandbox() : false );

		if ( strlen( $participation ) >= 12 ) {
			$account_base  = substr( $participation, 0, 10 );
			$participation = substr( $participation, -2 );
		}

		preg_match( '!\d+!', $product, $matches );

		$billing_number = $account_base . ( isset( $matches[0] ) ? $matches[0] : '' ) . $participation;

		return 14 === strlen( $billing_number ) ? $billing_number : '';
	}

	/**
	 * The GoGreen Plus participation number of a product (see Package::get_participation_number()), in case none is set.
	 *
	 * @param string $product
	 * @param string $number
	 *
	 * @return bool
	 */
	protected static function use_as_gogreen_plus_participation( $product, $number ) {
		$provider = Package::get_dhl_shipping_provider();

		if ( ! $provider || '' !== (string) $provider->get_setting( 'participation_gogreenplus_' . $product, '' ) ) {
			return false;
		}

		$provider->update_setting( 'participation_gogreenplus_' . $product, $number );
		$provider->save();

		return true;
	}

	/**
	 * Validation request (nothing is booked).
	 *
	 * @param string    $product
	 * @param string    $billing_number
	 * @param bool|null $gogreen_plus Service value, null to leave it out.
	 *
	 * @return array|\WP_Error errors and warnings, an error in case DHL could not be asked.
	 */
	protected static function request( $product, $billing_number, $gogreen_plus ) {
		try {
			$api = Package::get_api()->get_label_api();
		} catch ( \Exception $e ) {
			$api = null;
		}

		if ( ! $api ) {
			return new \WP_Error( 'dhl_gogreen_plus', 'The DHL API is not available.' );
		}

		$shipment = array(
			'product'       => $product,
			'billingNumber' => $billing_number,
			'refNo'         => 'GoGreen Plus check',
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
					'value' => 1,
				),
			),
		);

		if ( ! is_null( $gogreen_plus ) ) {
			$shipment['services'] = array( 'goGreenPlus' => (bool) $gogreen_plus );
		}

		$response = $api->post(
			'orders?validate=true',
			array(
				'profile'   => 'STANDARD_GRUPPENPROFIL',
				'shipments' => array( $shipment ),
			)
		);

		return self::parse_messages( $response->get_code(), $response->get_body() );
	}

	/**
	 * @param int   $code
	 * @param array $body
	 *
	 * @return array|\WP_Error errors and warnings (messages), an error in case DHL could not be asked.
	 */
	public static function parse_messages( $code, $body ) {
		$code     = absint( $code );
		$messages = array(
			'errors'   => array(),
			'warnings' => array(),
		);

		if ( 200 !== $code && 400 !== $code ) {
			// No connection, invalid credentials, server errors: asked again later.
			return new \WP_Error( 'dhl_gogreen_plus', sprintf( 'DHL could not be asked (%d).', $code ) );
		}

		foreach ( (array) ( is_array( $body ) && isset( $body['items'] ) ? $body['items'] : array() ) as $item ) {
			foreach ( (array) ( isset( $item['validationMessages'] ) ? $item['validationMessages'] : array() ) as $message ) {
				$state = isset( $message['validationState'] ) ? strtolower( $message['validationState'] ) : '';
				$text  = isset( $message['validationMessage'] ) ? (string) $message['validationMessage'] : '';

				if ( 'error' === $state ) {
					$messages['errors'][] = $text;
				} elseif ( 'warning' === $state ) {
					$messages['warnings'][] = $text;
				}
			}
		}

		// A rejected request without messages.
		if ( 400 === $code && empty( $messages['errors'] ) && empty( $messages['warnings'] ) ) {
			$messages['errors'][] = 'Bad request';
		}

		return $messages;
	}

	/**
	 * @param int   $code
	 * @param array $body
	 *
	 * @return bool|\WP_Error Whether GoGreen Plus is accepted (warnings only), an error in case DHL could not be asked.
	 */
	public static function parse_response( $code, $body ) {
		$messages = self::parse_messages( $code, $body );

		return is_wp_error( $messages ) ? $messages : empty( $messages['errors'] );
	}

	/**
	 * Enables GoGreen Plus within the configuration set of a candidate.
	 *
	 * @param array $candidate
	 *
	 * @return bool
	 */
	protected static function enable( $candidate ) {
		$set_id  = $candidate['set_id'];
		$service = array(
			'id'    => 'GoGreenPlus',
			'name'  => 'GoGreenPlus',
			'value' => 'yes',
		);

		if ( 'provider' === $candidate['where'] ) {
			$provider = Package::get_dhl_shipping_provider();
			$sets     = $provider ? $provider->get_configuration_sets( 'edit' ) : array();

			if ( isset( $sets[ $set_id ] ) && is_array( $sets[ $set_id ] ) ) {
				$sets[ $set_id ]['services']['GoGreenPlus'] = $service;
				$provider->set_configuration_sets( $sets );
				$provider->save();

				return true;
			}
		} elseif ( 'option' === $candidate['where'] ) {
			$value = get_option( $candidate['ref'], array() );

			if ( is_array( $value ) && isset( $value['configuration_sets'][ $set_id ] ) && is_array( $value['configuration_sets'][ $set_id ] ) ) {
				$value['configuration_sets'][ $set_id ]['services']['GoGreenPlus'] = $service;
				update_option( $candidate['ref'], $value );

				return true;
			}
		} elseif ( 'packaging' === $candidate['where'] && ( $packaging = wc_stc_get_packaging( absint( $candidate['ref'] ) ) ) ) {
			$sets = $packaging->get_configuration_sets( 'edit' );

			if ( isset( $sets[ $set_id ] ) && is_array( $sets[ $set_id ] ) ) {
				$sets[ $set_id ]['services']['GoGreenPlus'] = $service;
				$packaging->set_configuration_sets( $sets );
				$packaging->save();

				return true;
			}
		}

		return false;
	}

	/**
	 * @param array $candidate
	 *
	 * @return string E.g. DHL settings, a shipping method or packaging.
	 */
	protected static function get_location_title( $candidate ) {
		if ( 'option' === $candidate['where'] ) {
			$value = get_option( $candidate['ref'], array() );

			/* translators: %s shipping method title */
			return sprintf( _x( 'shipping method "%s"', 'dhl', 'shiptastic-integration-for-dhl' ), is_array( $value ) && ! empty( $value['title'] ) ? $value['title'] : $candidate['ref'] );
		} elseif ( 'packaging' === $candidate['where'] ) {
			$packaging = wc_stc_get_packaging( absint( $candidate['ref'] ) );

			/* translators: %s packaging title */
			return sprintf( _x( 'packaging "%s"', 'dhl', 'shiptastic-integration-for-dhl' ), $packaging ? $packaging->get_title() : $candidate['ref'] );
		}

		return _x( 'DHL settings', 'dhl', 'shiptastic-integration-for-dhl' );
	}

	/**
	 * @return bool Whether the DHL settings are shown right now (the notice links to them otherwise).
	 */
	protected static function is_dhl_settings_screen() {
		return isset( $_GET['page'], $_GET['tab'], $_GET['provider'] ) && 'wc-settings' === $_GET['page'] && 'shiptastic-shipping_provider' === $_GET['tab'] && 'dhl' === $_GET['provider']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public static function render_notice() {
		$data = self::get_data();

		if ( empty( $data ) || 'done' !== $data['status'] || ! empty( $data['dismissed'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$provider       = Package::get_dhl_shipping_provider();
		$enabled        = implode( ', ', array_unique( array_map( array( __CLASS__, 'get_location_title' ), $data['enabled'] ) ) );
		$disabled       = implode( ', ', array_unique( array_map( array( __CLASS__, 'get_location_title' ), $data['disabled'] ) ) );
		$participations = array();
		$results        = array(
			/* translators: participation number result */
			'gogreen_plus_default' => _x( 'books GoGreen Plus by default', 'dhl', 'shiptastic-integration-for-dhl' ),
			/* translators: participation number result */
			'gogreen_plus'         => _x( 'supports GoGreen Plus', 'dhl', 'shiptastic-integration-for-dhl' ),
			/* translators: participation number result */
			'no_gogreen_plus'      => _x( 'no GoGreen Plus, no longer used', 'dhl', 'shiptastic-integration-for-dhl' ),
			/* translators: participation number result */
			'invalid'              => _x( 'no longer valid, no longer used', 'dhl', 'shiptastic-integration-for-dhl' ),
		);

		foreach ( (array) ( isset( $data['participation_results'] ) ? $data['participation_results'] : array() ) as $product => $participation ) {
			if ( ! isset( $results[ $participation['result'] ] ) ) {
				continue;
			}

			$title = $provider && $provider->get_product( $product ) ? $provider->get_product( $product )->get_label() : $product;
			$text  = $results[ $participation['result'] ];

			if ( ! empty( $participation['used'] ) ) {
				$text .= ' – ' . _x( 'now your GoGreen Plus participation number', 'dhl', 'shiptastic-integration-for-dhl' );
			}

			/* translators: 1: product 2: participation number 3: result */
			$participations[] = sprintf( _x( '%1$s (%2$s): %3$s', 'dhl', 'shiptastic-integration-for-dhl' ), $title, $participation['number'], $text );
		}

		$has_dismissible_notices = class_exists( '\Vendidero\Shiptastic\Admin\DismissibleNotices' );
		$attrs                   = $has_dismissible_notices ? \Vendidero\Shiptastic\Admin\DismissibleNotices::get_attributes( self::NOTICE ) : 'data-stc-dhl-gogreen-nonce="' . esc_attr( wp_create_nonce( self::DISMISS_ACTION ) ) . '"';
		?>
		<div class="notice notice-info is-dismissible" <?php echo $attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
			<p><strong><?php echo esc_html_x( 'DHL discontinued GoGreen, it is replaced by GoGreen Plus.', 'dhl', 'shiptastic-integration-for-dhl' ); ?></strong></p>
			<ul style="list-style: disc; margin-left: 2em;">
				<?php if ( $enabled ) : ?>
					<li><?php echo esc_html_x( 'GoGreen Plus enabled:', 'dhl', 'shiptastic-integration-for-dhl' ); ?> <?php echo esc_html( $enabled ); ?></li>
				<?php endif; ?>
				<?php if ( $disabled ) : ?>
					<li><?php echo esc_html_x( 'Not enabled, DHL has not activated GoGreen Plus for your billing number:', 'dhl', 'shiptastic-integration-for-dhl' ); ?> <?php echo esc_html( $disabled ); ?></li>
				<?php endif; ?>
				<?php if ( ! empty( $participations ) ) : ?>
					<li><?php echo esc_html_x( 'Former GoGreen participation numbers:', 'dhl', 'shiptastic-integration-for-dhl' ); ?> <?php echo esc_html( implode( '; ', $participations ) ); ?></li>
				<?php endif; ?>
			</ul>
			<?php if ( $disabled ) : ?>
				<p><?php echo esc_html_x( 'In case your contract includes GoGreen Plus, enable it within your settings.', 'dhl', 'shiptastic-integration-for-dhl' ); ?></p>
			<?php endif; ?>
			<?php if ( $provider && ! self::is_dhl_settings_screen() ) : ?>
				<p class="wc-stc-notice-actions"><a class="button button-primary" href="<?php echo esc_url( $provider->get_edit_link() ); ?>"><?php echo esc_html_x( 'DHL settings', 'dhl', 'shiptastic-integration-for-dhl' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
		if ( ! $has_dismissible_notices ) {
			// WordPress' dismiss button (×): stored via ajax.
			$script = "jQuery( function( $ ) { $( document ).on( 'click', '.notice[data-stc-dhl-gogreen-nonce] .notice-dismiss', function() { $.post( window.ajaxurl, { action: '" . esc_js( self::DISMISS_ACTION ) . "', _wpnonce: $( this ).closest( '.notice' ).data( 'stc-dhl-gogreen-nonce' ) } ); } ); } );";

			// wp_print_inline_script_tag(): WordPress 5.7+.
			if ( function_exists( 'wp_print_inline_script_tag' ) ) {
				wp_print_inline_script_tag( $script );
			} else {
				echo '<script>' . $script . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
	}

	public static function ajax_dismiss() {
		if ( ! check_ajax_referer( self::DISMISS_ACTION, '_wpnonce', false ) || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( null, 403 );
		}

		self::dismiss();
		wp_send_json_success();
	}

	public static function dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$data = self::get_data();

		if ( ! empty( $data ) ) {
			$data['dismissed'] = true;
			update_option( self::OPTION, $data, false );
		}
	}
}
