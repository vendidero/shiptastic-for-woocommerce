<?php

namespace Vendidero\Shiptastic\Labels\MultiCarrier;

defined( 'ABSPATH' ) || exit;

/**
 * Return label of a multi-carrier shipping platform.
 */
class ReturnLabel extends \Vendidero\Shiptastic\Labels\ReturnLabel {

	use LabelTrait;
}
