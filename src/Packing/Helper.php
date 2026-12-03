<?php

namespace Vendidero\Shiptastic\Packing;

use DVDoug\BoxPacker\BoxList;
use DVDoug\BoxPacker\ItemList;
use DVDoug\BoxPacker\PackedBoxList;
use Vendidero\Shiptastic\Interfaces\PackingBox;
use Vendidero\Shiptastic\Interfaces\PackingItem;
use Vendidero\Shiptastic\Package;
use Vendidero\Shiptastic\Packaging;

defined( 'ABSPATH' ) || exit;

class Helper {

	protected static $packaging = null;

	/**
	 * @var array|ItemList
	 */
	protected static $items_too_large = array();

	/**
	 * @param false $id
	 *
	 * @return PackagingBox[]|boolean|PackagingBox
	 */
	public static function get_packaging_boxes( $id = false ) {
		if ( is_null( self::$packaging ) ) {
			self::$packaging = array();

			foreach ( wc_stc_get_packaging_list() as $packaging ) {
				self::$packaging[ $packaging->get_id() ] = new PackagingBox( $packaging );
			}
		}

		if ( false !== $id ) {
			if ( is_array( $id ) ) {
				$first_val = ! empty( $id ) ? array_values( $id )[0] : false;

				if ( is_a( $first_val, '\Vendidero\Shiptastic\Packaging' ) ) {
					$packaging_boxes = array();

					foreach ( $id as $packaging ) {
						if ( array_key_exists( $packaging->get_id(), self::$packaging ) ) {
							$packaging_boxes[ $packaging->get_id() ] = self::$packaging[ $packaging->get_id() ];
						}
					}

					return $packaging_boxes;
				} else {
					return array_intersect_key( self::$packaging, array_flip( $id ) );
				}
			} else {
				return array_key_exists( $id, self::$packaging ) ? self::$packaging[ $id ] : false;
			}
		}

		return self::$packaging;
	}

	/**
	 * @param Packaging $packaging
	 *
	 * @return PackagingBox
	 */
	public static function get_packaging_box( $packaging ) {
		$packaging_boxes = self::get_packaging_boxes();

		return array_key_exists( $packaging->get_id(), $packaging_boxes ) ? $packaging_boxes[ $packaging->get_id() ] : new PackagingBox( $packaging );
	}

	public static function enable_auto_packing() {
		return 'yes' === get_option( 'woocommerce_shiptastic_enable_auto_packing' );
	}

	public static function get_max_qty_to_pack() {
		return apply_filters( 'woocommerce_shiptastic_get_max_qty_to_pack', 5000 );
	}

	/**
	 * @param \Vendidero\Shiptastic\Packing\ItemList $items
	 * @param PackingBox[]|BoxList $boxes
	 *
	 * @return PackedBoxList
	 */
	public static function pack( $items, $boxes, $context = 'order' ) {
		self::$items_too_large = array();

		/**
		 * @var \Vendidero\Shiptastic\Packing\Packer $packer
		 */
		$packer = apply_filters( 'woocommerce_shiptastic_packer_instance', new Packer(), $items, $boxes, $context );
		$packer->set_boxes( self::add_fixed_packaging_boxes( $boxes, $items ) );
		$packer->set_items( $items );

		if ( 'yes' !== get_option( 'woocommerce_shiptastic_packing_balance_weights' ) ) {
			/**
			 * Pack the first available package as full as possible.
			 */
			$packer->set_max_boxes_to_balance_weight( 0 );
		}

		do_action( 'woocommerce_shiptastic_packer_before_pack', $packer, $context );

		$packed_boxes = $packer->pack();

		// Items that do not fit in any box
		self::$items_too_large = $packer->get_unpacked_items();

		if ( self::$items_too_large->count() > 0 ) {
			foreach ( self::$items_too_large as $item_too_large ) {
				Package::log( sprintf( _x( 'Item %1$s did not fit the available packaging.', 'shipments', 'shiptastic-for-woocommerce' ), $item_too_large->getDescription() ), 'info', 'packing' );
			}
		}

		return $packed_boxes;
	}

	/**
	 * Inner boxes with a fixed packaging are packed into that packaging - even in case it is not part of the available
	 * packaging (e.g. of a shipping method): add the fixed packaging of the items to the boxes.
	 *
	 * @param PackagingList|PackagingBox[]|array $boxes
	 * @param ItemList|Item[]                    $items
	 *
	 * @return PackagingList|PackagingBox[]|array
	 */
	protected static function add_fixed_packaging_boxes( $boxes, $items ) {
		$fixed_ids = array();

		foreach ( $items as $item ) {
			if ( is_callable( array( $item, 'get_fixed_packaging_id' ) ) && ( $packaging_id = $item->get_fixed_packaging_id() ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found
				$fixed_ids[ $packaging_id ] = $packaging_id;
			}
		}

		if ( empty( $fixed_ids ) ) {
			return $boxes;
		}

		$list = array();

		if ( is_a( $boxes, '\Vendidero\Shiptastic\Packing\PackagingList' ) ) {
			foreach ( $boxes as $box ) {
				$list[ $box->get_id() ] = $box;
			}
		} elseif ( ! empty( $boxes ) ) {
			$first_box = array_values( (array) $boxes )[0];
			$boxes     = is_a( $first_box, '\Vendidero\Shiptastic\Packing\PackagingBox' ) ? (array) $boxes : self::get_packaging_boxes( (array) $boxes );

			foreach ( $boxes as $box ) {
				$list[ $box->get_id() ] = $box;
			}
		}

		foreach ( self::get_packaging_boxes( array_values( $fixed_ids ) ) as $packaging_id => $box ) {
			if ( ! array_key_exists( $packaging_id, $list ) ) {
				// A copy (boxes are shared) only accepting the inner boxes requiring this packaging.
				$box = clone $box;
				$box->set_fixed_packaging_only( true );

				$list[ $packaging_id ] = $box;
			}
		}

		return $list;
	}

	/**
	 * @return ItemList|array
	 */
	public static function get_last_unpacked_items() {
		return self::$items_too_large;
	}

	public static function get_available_packaging( $id = false ) {
		return self::get_packaging_boxes( $id );
	}
}
