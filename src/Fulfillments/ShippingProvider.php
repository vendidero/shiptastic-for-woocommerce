<?php

namespace Vendidero\Shiptastic\Fulfillments;

use Vendidero\Shiptastic\SimpleShipment;

defined( 'ABSPATH' ) || exit;

/**
 * A Shiptastic shipping provider within WooCommerce fulfillments. Replaces the WooCommerce provider of the same carrier
 * (e.g. dhl, ups), which is kept to recognize tracking numbers (Shiptastic providers do not parse tracking numbers).
 */
class ShippingProvider extends \Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider {

	/**
	 * @var \Vendidero\Shiptastic\Interfaces\ShippingProvider
	 */
	protected $provider = null;

	/**
	 * The WooCommerce provider replaced (class name or instance), if any.
	 *
	 * @var string|\Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider|null
	 */
	protected $fallback = null;

	/**
	 * @param \Vendidero\Shiptastic\Interfaces\ShippingProvider $provider
	 * @param mixed $fallback The WooCommerce provider of the same key (class name or instance).
	 */
	public function __construct( $provider, $fallback = null ) {
		$this->provider = $provider;
		$this->fallback = $fallback;
	}

	/**
	 * @param \Vendidero\Shiptastic\Interfaces\ShippingProvider|string $provider
	 *
	 * @return string The key within WooCommerce fulfillments (hyphens, e.g. deutsche-post), see Fulfillment::get_shipment_provider().
	 */
	public static function get_fulfillment_key( $provider ) {
		return str_replace( '_', '-', is_string( $provider ) ? $provider : $provider->get_name() );
	}

	public function get_key(): string {
		return self::get_fulfillment_key( $this->provider );
	}

	public function get_name(): string {
		return $this->provider->get_title();
	}

	public function get_icon(): string {
		$icon = $this->provider->get_icon();

		if ( empty( $icon ) && ( $fallback = $this->get_fallback() ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$icon = $fallback->get_icon();
		}

		return (string) $icon;
	}

	public function get_tracking_url( string $tracking_number ): string {
		$shipment = new SimpleShipment();
		$shipment->set_tracking_id( $tracking_number );

		$url = $this->provider->get_tracking_url( $shipment );

		if ( empty( $url ) && ( $fallback = $this->get_fallback() ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$url = $fallback->get_tracking_url( $tracking_number );
		}

		return (string) $url;
	}

	public function get_shipping_to_countries(): array {
		return $this->provider->get_shipping_to_countries();
	}

	public function get_shipping_from_countries(): array {
		return $this->provider->get_shipping_from_countries();
	}

	/**
	 * Tracking numbers are recognized by the WooCommerce provider of the same carrier (e.g. 1Z... for UPS), the
	 * tracking URL follows the Shiptastic provider.
	 *
	 * @param string $tracking_number
	 * @param string $shipping_from
	 * @param string $shipping_to
	 *
	 * @return array|null
	 */
	public function try_parse_tracking_number( string $tracking_number, string $shipping_from, string $shipping_to ): ?array {
		$fallback = $this->get_fallback();

		if ( ! $fallback ) {
			return null;
		}

		$result = $fallback->try_parse_tracking_number( $tracking_number, $shipping_from, $shipping_to );

		if ( is_array( $result ) && ( $url = $this->provider->get_tracking_url( $this->get_tracking_shipment( $tracking_number ) ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$result['url'] = $url;
		}

		return $result;
	}

	/**
	 * @param string $tracking_number
	 *
	 * @return SimpleShipment
	 */
	protected function get_tracking_shipment( $tracking_number ) {
		$shipment = new SimpleShipment();
		$shipment->set_tracking_id( $tracking_number );

		return $shipment;
	}

	/**
	 * @return \Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider|null
	 */
	protected function get_fallback() {
		if ( is_string( $this->fallback ) ) {
			try {
				$this->fallback = class_exists( $this->fallback ) && is_subclass_of( $this->fallback, '\Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider' ) ? wc_get_container()->get( $this->fallback ) : null;
			} catch ( \Throwable $e ) {
				$this->fallback = null;
			}
		}

		return is_a( $this->fallback, '\Automattic\WooCommerce\Admin\Features\Fulfillments\Providers\AbstractShippingProvider' ) ? $this->fallback : null;
	}
}
