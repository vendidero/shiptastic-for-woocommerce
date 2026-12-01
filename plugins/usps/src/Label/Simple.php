<?php

namespace Vendidero\Shiptastic\USPS\Label;

use Vendidero\Shiptastic\USPS\Package;
use Vendidero\Shiptastic\Labels\Label;

defined( 'ABSPATH' ) || exit;

class Simple extends Label {

	public function get_type() {
		return 'simple';
	}

	public function get_shipping_provider( $context = 'view' ) {
		return 'usps';
	}

	protected function get_hook_prefix() {
		return 'woocommerce_shiptastic_usps_label_get_';
	}

	public function get_page_format( $context = 'view' ) {
		$page_format = $this->get_print_format( $context );

		if ( 'view' === $context && empty( $page_format ) ) {
			$page_format = $this->get_prop( 'page_format', $context );
		}

		return $page_format;
	}

	public function set_page_format( $value ) {
		$this->set_prop( 'print_format', $value );
	}

	/**
	 * @return \WP_Error|true
	 */
	public function fetch() {
		return Package::get_api()->get_label( $this );
	}

	public function delete( $force_delete = false ) {
		if ( $api = Package::get_api() ) {
			if ( is_callable( array( $api, 'cancel_label' ) ) ) {
				$api->cancel_label( $this );
			}
		}

		return parent::delete( $force_delete );
	}
}
