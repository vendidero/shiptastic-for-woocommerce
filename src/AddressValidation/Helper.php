<?php

namespace Vendidero\Shiptastic\AddressValidation;

use Vendidero\Shiptastic\Shipment;
use Vendidero\Shiptastic\ShippingProvider\Auto;

defined( 'ABSPATH' ) || exit;

/**
 * Address checks (validation) for shipments, e.g. before creating a label.
 *
 * Address validators are shipping providers implementing Auto::supports_address_validation() and
 * Auto::fetch_address_validation() (e.g. USPS for US addresses). The validator of the shipment's own shipping provider is
 * preferred, other (activated) providers may check the address too in case they allow it (setting).
 *
 * Results are cached per address and stored with the shipment (see get_shipment_result()) to allow reusing them,
 * e.g. within lists or the fulfillment process. Failed checks (unverified, e.g. connection errors) are neither cached nor
 * stored, the address is checked again next time.
 */
class Helper {

	const SHIPMENT_META_KEY = '_address_validation';

	public static function init() {
		add_action( 'woocommerce_shiptastic_shipment_label_admin_field_address_validation', array( __CLASS__, 'render_label_field' ), 10, 2 );
	}

	/**
	 * Normalizes an address to the fields relevant for address checks.
	 *
	 * @param array $address
	 *
	 * @return array
	 */
	public static function get_address_data( $address ) {
		$address = wp_parse_args(
			(array) $address,
			array(
				'company'   => '',
				'address_1' => '',
				'address_2' => '',
				'city'      => '',
				'state'     => '',
				'postcode'  => '',
				'country'   => '',
			)
		);

		$data = array();

		foreach ( array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$data[ $field ] = trim( wc_clean( (string) $address[ $field ] ) );
		}

		$data['country'] = strtoupper( $data['country'] );

		return $data;
	}

	/**
	 * @param array $address
	 *
	 * @return string Hash of the address fields relevant for address checks (case and whitespace insensitive).
	 */
	public static function get_address_hash( $address ) {
		$data = self::get_address_data( $address );
		$data = array_map(
			function ( $value ) {
				return preg_replace( '/\s+/', ' ', strtoupper( $value ) );
			},
			$data
		);

		return md5( wp_json_encode( $data ) );
	}

	/**
	 * @param array $address
	 * @param Auto|string|null $preferred The preferred validator, e.g. the shipment's shipping provider.
	 *
	 * @return Auto|null
	 */
	public static function get_validator( $address, $preferred = null ) {
		$address   = self::get_address_data( $address );
		$validator = null;

		if ( is_string( $preferred ) ) {
			$preferred = wc_stc_get_shipping_provider( $preferred );
		}

		if ( $preferred && self::is_available_validator( $preferred, $address ) ) {
			$validator = $preferred;
		} else {
			foreach ( wc_stc_get_shipping_providers() as $provider ) {
				if ( $preferred && $provider->get_name() === $preferred->get_name() ) {
					continue;
				}

				if ( self::is_available_validator( $provider, $address ) && $provider->enable_address_validation_for_other_providers() ) {
					$validator = $provider;
					break;
				}
			}
		}

		/**
		 * Filter the address validator used to check a certain address.
		 *
		 * @param Auto|null        $validator
		 * @param array            $address
		 * @param Auto|string|null $preferred
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_address_validator', $validator, $address, $preferred );
	}

	/**
	 * @param mixed $provider
	 * @param array $address
	 *
	 * @return bool
	 */
	protected static function is_available_validator( $provider, $address ) {
		return is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\Auto' ) && $provider->is_activated() && $provider->supports_address_validation( $address ) && $provider->enable_address_validation();
	}

	/**
	 * Check an address.
	 *
	 * @param array $address
	 * @param array $args validator (Auto|string, preferred validator), use_cache (bool)
	 *
	 * @return Result|null Null in case no validator is available for the address.
	 */
	public static function validate_address( $address, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'validator' => null,
				'use_cache' => true,
			)
		);

		$address   = self::get_address_data( $address );
		$validator = self::get_validator( $address, $args['validator'] );

		if ( ! $validator || empty( $address['country'] ) || empty( $address['address_1'] ) ) {
			return null;
		}

		$cache_key = 'woocommerce_stc_address_validation_' . md5( $validator->get_name() . self::get_address_hash( $address ) );
		$result    = $args['use_cache'] ? get_transient( $cache_key ) : false;

		if ( is_array( $result ) ) {
			return new Result( $result );
		}

		$result = $validator->validate_address( $address );

		if ( ! is_a( $result, '\Vendidero\Shiptastic\AddressValidation\Result' ) ) {
			return null;
		}

		/**
		 * Do not cache failed checks (e.g. connection errors).
		 */
		if ( $result->is_verified() ) {
			set_transient( $cache_key, $result->to_array(), apply_filters( 'woocommerce_shiptastic_address_validation_cache_duration', DAY_IN_SECONDS, $result, $address ) );
		}

		return $result;
	}

	/**
	 * Check the (shipping) address of a shipment and store the result with the shipment. The address is only checked in
	 * case it changed since the last check.
	 *
	 * @param Shipment $shipment
	 * @param bool $force Check the address even though it has been checked already.
	 *
	 * @return Result|null
	 */
	public static function validate_shipment( $shipment, $force = false ) {
		if ( ! apply_filters( 'woocommerce_shiptastic_shipment_supports_address_validation', 'simple' === $shipment->get_type(), $shipment ) ) {
			return null;
		}

		if ( ! $force && ( $result = self::get_shipment_result( $shipment ) ) ) {
			return $result;
		}

		$result = self::validate_address( $shipment->get_address(), array( 'validator' => $shipment->get_shipping_provider_instance() ) );

		/**
		 * Do not store failed checks (e.g. connection errors) - otherwise the error would be shown until the address changes.
		 */
		if ( $result && $result->is_verified() ) {
			self::set_shipment_result( $shipment, $result );
		}

		return $result;
	}

	/**
	 * @param Shipment $shipment
	 *
	 * @return Result|null The stored result in case the shipment's address did not change since the check. Failed checks
	 *                     stored by previous versions are ignored.
	 */
	public static function get_shipment_result( $shipment ) {
		$data = $shipment->get_meta( self::SHIPMENT_META_KEY );

		if ( ! is_array( $data ) || empty( $data['address_hash'] ) || self::get_address_hash( $shipment->get_address() ) !== $data['address_hash'] ) {
			return null;
		}

		$result = new Result( $data );

		return $result->is_verified() ? $result : null;
	}

	/**
	 * @param Shipment $shipment
	 * @param Result $result
	 */
	public static function set_shipment_result( $shipment, $result ) {
		$data                 = $result->to_array();
		$data['address_hash'] = self::get_address_hash( $shipment->get_address() );

		$shipment->update_meta_data( self::SHIPMENT_META_KEY, $data );

		if ( $shipment->get_id() > 0 ) {
			$shipment->save();
		}

		do_action( 'woocommerce_shiptastic_shipment_address_validated', $shipment, $result );
	}

	/**
	 * Replace the shipment address with the suggestion of the last address check. The order's address is updated too
	 * (in case the shipment address is synced from the order) to prevent the suggestion from being overridden on sync.
	 *
	 * @param Shipment $shipment
	 *
	 * @return array|\WP_Error The order address updated (type => shipping|billing, fields) or an empty array.
	 */
	public static function apply_suggestion( $shipment ) {
		$result = self::get_shipment_result( $shipment );

		if ( ! $result || ! $result->has_suggestion() ) {
			return new \WP_Error( 'no_suggestion', _x( 'There is no address suggestion available for this shipment.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ) );
		}

		if ( ! $shipment->is_editable() ) {
			return new \WP_Error( 'not_editable', _x( 'The shipment cannot be edited anymore.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ) );
		}

		$fields        = array( 'address_1', 'address_2', 'city', 'state', 'postcode' );
		$suggestion    = wp_parse_args( $result->get_suggestion(), array_fill_keys( $fields, '' ) );
		$address       = $shipment->get_address( 'edit' );
		$old_address   = $shipment->get_address();
		$updated_order = array();

		foreach ( $fields as $field ) {
			$address[ $field ] = $suggestion[ $field ];
		}

		if ( 'simple' === $shipment->get_type() && ( $order = $shipment->get_order() ) ) {
			$type = $order->has_shipping_address() ? 'shipping' : 'billing';

			/**
			 * Only update the order address in case the shipment address has been synced from it.
			 */
			if ( is_callable( array( $order, "get_{$type}_address_1" ) ) && $order->{"get_{$type}_address_1"}() === $old_address['address_1'] && $order->{"get_{$type}_postcode"}() === $old_address['postcode'] ) {
				foreach ( $fields as $field ) {
					$setter = "set_{$type}_{$field}";

					if ( is_callable( array( $order, $setter ) ) ) {
						$order->{$setter}( $address[ $field ] );
						$updated_order[ $field ] = $address[ $field ];
					}
				}

				$order->add_order_note( sprintf( _x( 'Updated the %1$s address based on the suggestion of the %2$s address check.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ), 'shipping' === $type ? _x( 'shipping', 'shipments-address-type', 'shiptastic-for-woocommerce' ) : _x( 'billing', 'shipments-address-type', 'shiptastic-for-woocommerce' ), $result->get_validator_title() ) );
				$order->save();

				$updated_order = array(
					'type'   => $type,
					'fields' => $updated_order,
				);
			}
		}

		$shipment->set_address( $address );

		/**
		 * The suggestion is the standardized address - no need to check it again.
		 */
		$valid = new Result(
			array(
				'status'    => Result::STATUS_VALID,
				'meta'      => $result->get_meta(),
				'validator' => $result->get_validator(),
			)
		);

		self::set_shipment_result( $shipment, $valid );

		do_action( 'woocommerce_shiptastic_shipment_address_suggestion_applied', $shipment, $result );

		return $updated_order;
	}

	/**
	 * Output the address check result within the label creation form.
	 *
	 * @param array $setting
	 * @param Shipment $shipment
	 */
	public static function render_label_field( $setting, $shipment ) {
		$result = self::validate_shipment( $shipment );

		if ( ! $result ) {
			return;
		}

		$notice_type = 'notice-success';

		if ( $result->needs_attention() || ! $result->is_verified() ) {
			$notice_type = 'notice-warning';
		} elseif ( $result->has_suggestion() ) {
			$notice_type = 'notice-info';
		}

		$validator = $result->get_validator_title();

		switch ( $result->get_status() ) {
			case Result::STATUS_VALID:
				$title = sprintf( _x( 'The address has been verified by %s.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ), $validator );
				break;
			case Result::STATUS_CORRECTED:
				$title = sprintf( _x( '%s suggests a corrected address.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ), $validator );
				break;
			case Result::STATUS_INCOMPLETE:
				$title = sprintf( _x( 'The address is incomplete according to %s.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ), $validator );
				break;
			case Result::STATUS_INVALID:
				$title = sprintf( _x( 'The address could not be found by %s.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ), $validator );
				break;
			default:
				$title = sprintf( _x( 'The address could not be checked by %s.', 'shipments-address-validation', 'shiptastic-for-woocommerce' ), $validator );
				break;
		}
		?>
		<div class="notice inline <?php echo esc_attr( $notice_type ); ?> wc-stc-address-validation wc-stc-address-validation-<?php echo esc_attr( $result->get_status() ); ?>" style="margin: 0 0 1em;">
			<p><strong><?php echo esc_html( $title ); ?></strong></p>
			<?php if ( $result->get_messages() ) : ?>
				<ul>
					<?php foreach ( $result->get_messages() as $message ) : ?>
						<li><?php echo wp_kses_post( $message ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $result->has_suggestion() && $shipment->is_editable() ) : ?>
				<p class="wc-stc-address-validation-suggestion">
					<?php echo esc_html_x( 'Suggested address:', 'shipments-address-validation', 'shiptastic-for-woocommerce' ); ?><br/>
					<?php echo wp_kses_post( WC()->countries->get_formatted_address( array_merge( $shipment->get_address(), $result->get_suggestion() ), ', ' ) ); ?>
				</p>
				<p>
					<button type="button" class="button button-secondary wc-stc-apply-address-suggestion" data-shipment="<?php echo esc_attr( $shipment->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'apply-address-suggestion' ) ); ?>"><?php echo esc_html_x( 'Apply suggestion', 'shipments-address-validation', 'shiptastic-for-woocommerce' ); ?></button>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
