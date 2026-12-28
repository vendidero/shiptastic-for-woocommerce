<?php

namespace Vendidero\Shiptastic\Labels\MultiCarrier;

use Vendidero\Shiptastic\Labels\Label;

defined( 'ABSPATH' ) || exit;

/**
 * Label of a multi-carrier shipping platform.
 */
class Simple extends Label {

	use LabelTrait;

	public function get_type() {
		return 'simple';
	}
}
