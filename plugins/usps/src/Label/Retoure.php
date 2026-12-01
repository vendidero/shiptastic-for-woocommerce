<?php

namespace Vendidero\Shiptastic\USPS\Label;

use Vendidero\Shiptastic\Interfaces\ShipmentReturnLabel;

defined( 'ABSPATH' ) || exit;

class Retoure extends Simple implements ShipmentReturnLabel {

	protected function get_hook_prefix() {
		return 'woocommerce_shiptastic_usps_return_label_get_';
	}

	public function get_type() {
		return 'return';
	}
}
