<?php
/**
 * Labels of multi-carrier shipping platforms: the carrier transporting the parcel and the id of the label (shipment,
 * parcel) at the platform. Labels are created and cancelled via the shipping provider (see MultiCarrier).
 *
 * @package Vendidero/Shiptastic
 */
namespace Vendidero\Shiptastic\Labels\MultiCarrier;

use Vendidero\Shiptastic\ShipmentError;
use Vendidero\Shiptastic\ShippingProvider\MultiCarrier;

defined( 'ABSPATH' ) || exit;

trait LabelTrait {

	/**
	 * @return string The carrier (code) transporting the parcel, e.g. dhl.
	 */
	public function get_carrier() {
		return (string) $this->get_meta( '_carrier', true );
	}

	public function set_carrier( $carrier ) {
		$this->update_meta_data( '_carrier', wc_clean( $carrier ) );
	}

	public function get_carrier_title() {
		return (string) $this->get_meta( '_carrier_title', true );
	}

	public function set_carrier_title( $title ) {
		$this->update_meta_data( '_carrier_title', wc_clean( $title ) );
	}

	/**
	 * @return string The id of the label (e.g. shipment or parcel) at the shipping platform.
	 */
	public function get_remote_id() {
		return (string) $this->get_meta( '_remote_id', true );
	}

	public function set_remote_id( $remote_id ) {
		$this->update_meta_data( '_remote_id', wc_clean( $remote_id ) );
	}

	/**
	 * @return false|MultiCarrier
	 */
	protected function get_multi_carrier_provider() {
		$provider = $this->get_shipping_provider_instance();

		return is_a( $provider, '\Vendidero\Shiptastic\ShippingProvider\MultiCarrier' ) ? $provider : false;
	}

	/**
	 * @return true|\WP_Error|ShipmentError
	 */
	public function fetch() {
		if ( ! $provider = $this->get_multi_carrier_provider() ) {
			return new ShipmentError( 'label-fetch-error', _x( 'The shipping service provider of this label is not available.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		if ( $product = $provider->get_product( $this->get_product_id() ) ) {
			$this->set_carrier( $product->get_carrier() );
			$this->set_carrier_title( $product->get_carrier_title() );
		}

		return $provider->fetch_label( $this );
	}

	public function delete( $force_delete = false ) {
		if ( $this->get_id() > 0 && $this->get_remote_id() && ( $provider = $this->get_multi_carrier_provider() ) ) {
			$provider->cancel_label( $this );
		}

		return parent::delete( $force_delete );
	}
}
