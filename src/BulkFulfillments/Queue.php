<?php

namespace Vendidero\Shiptastic\BulkFulfillments;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The fulfillment queue: one first in, first out loop all workflows work on. Items are claimed (locked) atomically
 * per user/device session, locks expire unless extended via heartbeat.
 *
 * Statuses: pending (claimable), locked, error (exception inbox), done (shipped), removed (no longer eligible).
 */
class Queue {

	/**
	 * Lock lifetime for interactive sessions (extended via heartbeat, covers short offline periods).
	 */
	const LOCK_TTL_INTERACTIVE = 1800;

	/**
	 * Lock lifetime for background/scheduled runs (released after each chunk).
	 */
	const LOCK_TTL_BACKGROUND = 600;

	const CLAIM_LIMIT_INTERACTIVE = 10;

	const CLAIM_LIMIT_BACKGROUND = 25;

	public static function get_lock_sources() {
		return array( 'interactive', 'background', 'scheduled' );
	}

	/**
	 * @param string $source interactive|background|scheduled
	 *
	 * @return int Seconds
	 */
	public static function get_lock_ttl( $source = 'interactive' ) {
		$ttl = 'interactive' === $source ? self::LOCK_TTL_INTERACTIVE : self::LOCK_TTL_BACKGROUND;

		return absint( apply_filters( 'woocommerce_shiptastic_fulfillment_lock_ttl', $ttl, $source ) );
	}

	/**
	 * @param string $source interactive|background|scheduled
	 *
	 * @return int
	 */
	public static function get_claim_limit( $source = 'interactive' ) {
		$limit = 'interactive' === $source ? self::CLAIM_LIMIT_INTERACTIVE : self::CLAIM_LIMIT_BACKGROUND;

		return max( 1, absint( apply_filters( 'woocommerce_shiptastic_fulfillment_claim_limit', $limit, $source ) ) );
	}

	protected static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * @param int $queue_id
	 *
	 * @return QueueItem|null
	 */
	public static function get( $queue_id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->stc_fulfillment_queue} WHERE queue_id = %d", absint( $queue_id ) ) );

		return $row ? new QueueItem( $row ) : null;
	}

	/**
	 * @param int[] $queue_ids
	 *
	 * @return QueueItem[] keyed by queue id (missing items are left out)
	 */
	public static function get_many( $queue_ids ) {
		global $wpdb;

		$queue_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $queue_ids ) ) ) );
		$items     = array();

		if ( empty( $queue_ids ) ) {
			return $items;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $queue_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->stc_fulfillment_queue} WHERE queue_id IN ({$placeholders})", $queue_ids ) ) as $row ) {
			$item                     = new QueueItem( $row );
			$items[ $item->get_id() ] = $item;
		}

		return $items;
	}

	/**
	 * Loads the orders of several queue items at once (e.g. a list), instead of one by one.
	 *
	 * @param QueueItem[] $items
	 *
	 * @return QueueItem[]
	 */
	public static function prime_orders( $items ) {
		$order_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						function ( $item ) {
							return $item->get_order_id();
						},
						$items
					)
				)
			)
		);

		if ( empty( $order_ids ) ) {
			return $items;
		}

		$orders = array();

		foreach ( wc_get_orders(
			array(
				// Supported by both, the posts storage and HPOS (unlike `include`, which is ignored).
				'post__in' => $order_ids,
				'limit'    => -1,
				'type'     => wc_get_order_types(),
			)
		) as $order ) {
			$orders[ $order->get_id() ] = $order;
		}

		foreach ( $items as $item ) {
			$item->set_order( isset( $orders[ $item->get_order_id() ] ) ? $orders[ $item->get_order_id() ] : false );
		}

		return $items;
	}

	/**
	 * @param int $order_id
	 *
	 * @return QueueItem[] keyed by package key
	 */
	public static function get_by_order( $order_id ) {
		global $wpdb;

		$items = array();

		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->stc_fulfillment_queue} WHERE queue_order_id = %d ORDER BY queue_id ASC", absint( $order_id ) ) ) as $row ) {
			$item                              = new QueueItem( $row );
			$items[ $item->get_package_key() ] = $item;
		}

		return $items;
	}

	/**
	 * @param array $args status (string|array), location, order_id, workflow (Workflow: items matching its filters,
	 *                    pending items only in case they have open steps for it)
	 *
	 * @return string[] SQL conditions
	 */
	protected static function get_query_conditions( $args ) {
		global $wpdb;

		$where = array( '1=1' );

		if ( ! empty( $args['status'] ) ) {
			$where[] = self::in_sql( 'queue_status', (array) $args['status'] );
		}

		if ( ! is_null( $args['location'] ) ) {
			$where[] = $wpdb->prepare( 'queue_location = %s', $args['location'] );
		}

		if ( ! empty( $args['order_id'] ) ) {
			$where[] = $wpdb->prepare( 'queue_order_id = %d', $args['order_id'] );
		}

		// Ready for shipping: processed, waiting to be shipped (see QueueSync::get_order_packages()).
		if ( ! is_null( $args['ready'] ) ) {
			$where[] = $args['ready'] ? 'queue_is_ready = 1' : 'queue_is_ready = 0';
		}

		if ( ! empty( $args['workflow'] ) && is_a( $args['workflow'], '\Vendidero\Shiptastic\BulkFulfillments\Workflow' ) ) {
			$where   = array_merge( $where, self::get_filter_conditions( $args['workflow'] ) );
			$where[] = "( queue_status <> 'pending' OR ( " . self::get_open_steps_condition( $args['workflow'] ) . ' ) )';
		}

		return $where;
	}

	protected static function parse_query_args( $args ) {
		return wp_parse_args(
			$args,
			array(
				'status'   => array(),
				'location' => null,
				'order_id' => 0,
				'workflow' => null,
				'ready'    => null,
				'limit'    => 50,
				'offset'   => 0,
			)
		);
	}

	/**
	 * @param array $args status (string|array), location, order_id, workflow, limit, offset
	 *
	 * @return QueueItem[] Ordered like claims (first in, first out).
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args  = self::parse_query_args( $args );
		$where = self::get_query_conditions( $args );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Conditions are prepared fragments.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->stc_fulfillment_queue} WHERE " . implode( ' AND ', $where ) . ' ORDER BY queue_date_queued_gmt ASC, queue_id ASC LIMIT %d, %d', absint( $args['offset'] ), absint( $args['limit'] ) ) );
		// phpcs:enable

		return array_map(
			function ( $row ) {
				return new QueueItem( $row );
			},
			$rows
		);
	}

	/**
	 * @param array $args see query()
	 *
	 * @return int
	 */
	public static function count( $args = array() ) {
		global $wpdb;

		$where = self::get_query_conditions( self::parse_query_args( $args ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Conditions are prepared fragments.
		return absint( $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->stc_fulfillment_queue} WHERE " . implode( ' AND ', $where ) ) );
	}

	/**
	 * @param Workflow|null $workflow Count items of a workflow only (see query()).
	 *
	 * @return array status => count, pending items ready for shipping are counted as `ready` (not pending)
	 */
	public static function count_by_status( $workflow = null ) {
		global $wpdb;

		$counts = array_fill_keys( array( 'pending', 'ready', 'locked', 'error', 'done', 'removed' ), 0 );
		$where  = self::get_query_conditions( self::parse_query_args( array( 'workflow' => $workflow ) ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Conditions are prepared fragments.
		foreach ( $wpdb->get_results( "SELECT IF( queue_status = 'pending' AND queue_is_ready = 1, 'ready', queue_status ) AS status, COUNT(*) AS count FROM {$wpdb->stc_fulfillment_queue} WHERE " . implode( ' AND ', $where ) . ' GROUP BY 1' ) as $row ) {
			$counts[ $row->status ] = absint( $row->count );
		}

		return $counts;
	}

	/**
	 * @param Workflow $workflow
	 *
	 * @return string SQL condition: the item still has open (not done) steps for the workflow.
	 */
	public static function get_open_steps_condition( $workflow ) {
		return self::get_done_count_condition( $workflow->get_item_actions() );
	}

	/**
	 * @param string[] $actions
	 *
	 * @return string SQL condition: not all of the (order scope) actions are done for the item.
	 */
	protected static function get_done_count_condition( $actions ) {
		global $wpdb;

		$actions = array_values( array_unique( (array) $actions ) );
		$table   = $wpdb->stc_fulfillment_queue;

		if ( empty( $actions ) ) {
			return '1=0';
		}

		/**
		 * Results of renamed actions count for their successor (like Runner::get_log()), otherwise items done with the
		 * former action would be claimed again and again (and completed right away).
		 */
		$renamed = array_intersect( self::get_renamed_actions(), $actions );
		$logged  = array_values( array_unique( array_merge( $actions, array_keys( $renamed ) ) ) );
		$action  = 'steps.step_action';

		foreach ( $renamed as $former => $successor ) {
			$action = $wpdb->prepare( "( CASE WHEN steps.step_action = %s THEN %s ELSE {$action} END )", $former, $successor ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared
			"( SELECT COUNT( DISTINCT {$action} ) FROM {$wpdb->stc_fulfillment_steps} AS steps WHERE steps.step_queue_id = {$table}.queue_id AND steps.step_shipment_id = 0 AND steps.step_status = 'done' AND steps.step_action IN (" . implode( ',', array_fill( 0, count( $logged ), '%s' ) ) . ') ) < %d',
			array_merge( $logged, array( count( $actions ) ) )
		);
	}

	/**
	 * @return array former action => successor, e.g. mark_ready became update_shipment_status.
	 */
	public static function get_renamed_actions() {
		return array(
			'mark_ready' => 'update_shipment_status',
		);
	}

	protected static function in_sql( $column, $values, $format = '%s' ) {
		global $wpdb;

		$values = array_values( (array) $values );

		if ( empty( $values ) ) {
			return '1=0';
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		return $wpdb->prepare( "{$column} IN (" . implode( ',', array_fill( 0, count( $values ), $format ) ) . ')', $values );
	}

	/**
	 * Builds the SQL conditions for a workflow's filters.
	 *
	 * @param Workflow $workflow
	 *
	 * @return string[]
	 */
	public static function get_filter_conditions( $workflow ) {
		global $wpdb;

		$filters    = Workflow::sanitize_filters( $workflow->get_filters() );
		$conditions = array();

		if ( ! empty( $filters['locations'] ) ) {
			$conditions[] = self::in_sql( 'queue_location', $filters['locations'] );
		}

		if ( ! empty( $filters['shipping_providers'] ) ) {
			$conditions[] = self::in_sql( 'queue_shipping_provider', $filters['shipping_providers'] );
		}

		if ( ! empty( $filters['countries'] ) ) {
			$conditions[] = self::in_sql( 'queue_country', $filters['countries'] );
		}

		if ( '' !== $filters['min_items'] ) {
			$conditions[] = $wpdb->prepare( 'queue_item_count >= %d', $filters['min_items'] );
		}

		if ( '' !== $filters['max_items'] ) {
			$conditions[] = $wpdb->prepare( 'queue_item_count <= %d', $filters['max_items'] );
		}

		if ( '' !== $filters['min_weight'] ) {
			$conditions[] = $wpdb->prepare( 'queue_weight >= %f', $filters['min_weight'] );
		}

		if ( '' !== $filters['max_weight'] ) {
			$conditions[] = $wpdb->prepare( 'queue_weight <= %f', $filters['max_weight'] );
		}

		if ( ! empty( $filters['tags'] ) ) {
			$conditions[] = QueueTags::get_condition( $filters['tags'] );
		}

		if ( ! empty( $filters['exclude_tags'] ) ) {
			$conditions[] = QueueTags::get_condition( $filters['exclude_tags'], true );
		}

		if ( 'exclude' === $filters['backorders'] ) {
			$conditions[] = 'queue_has_backorders = 0';
		} elseif ( 'only' === $filters['backorders'] ) {
			$conditions[] = 'queue_has_backorders = 1';
		}

		/**
		 * Filter to adjust the SQL conditions used to claim queue items for a workflow.
		 *
		 * @param string[] $conditions SQL conditions (prepared).
		 * @param Workflow $workflow The workflow.
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_fulfillment_queue_filter_conditions', $conditions, $workflow );
	}

	/**
	 * Claims (locks) the next queue items (first in, first out) matching a workflow's filters which still have open
	 * steps for the workflow. The claim is atomic: concurrent claims never return the same item.
	 *
	 * @param Workflow $workflow
	 * @param array $args limit, user_id, source (interactive|background|scheduled), ttl, exclude (queue ids, e.g. items put back during a run)
	 *
	 * @return QueueItem[] The claimed items, all sharing the same lock token.
	 */
	public static function claim( $workflow, $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'limit'   => null,
				'user_id' => get_current_user_id(),
				'source'  => 'interactive',
				'ttl'     => null,
				'exclude' => array(),
				// Reuse a lock token, e.g. all claims of an interactive run share the run's token.
				'token'   => '',
			)
		);

		$source  = in_array( $args['source'], self::get_lock_sources(), true ) ? $args['source'] : 'interactive';
		$limit   = is_null( $args['limit'] ) ? self::get_claim_limit( $source ) : max( 1, absint( $args['limit'] ) );
		$ttl     = is_null( $args['ttl'] ) ? self::get_lock_ttl( $source ) : absint( $args['ttl'] );
		$actions = $workflow->get_item_actions();

		if ( ! $workflow->get_id() || empty( $actions ) ) {
			return array();
		}

		$table      = $wpdb->stc_fulfillment_queue;
		$token      = '' !== (string) $args['token'] ? (string) $args['token'] : wp_generate_password( 32, false );
		$known      = array_map(
			function ( $item ) {
				return $item->get_id();
			},
			self::get_by_token( $token )
		);
		$now        = self::now();
		$conditions = array_merge(
			array(
				$wpdb->prepare( "( queue_status = 'pending' OR ( queue_status = 'locked' AND queue_lock_expires_gmt < %s ) )", $now ),
				'queue_is_stale = 0',
			),
			// The item must still have open (not done) steps for this workflow.
			array( self::get_open_steps_condition( $workflow ) ),
			self::get_filter_conditions( $workflow )
		);

		$exclude = array_filter( array_map( 'absint', (array) $args['exclude'] ) );

		if ( ! empty( $exclude ) ) {
			$conditions[] = 'queue_id NOT IN (' . implode( ',', $exclude ) . ')';
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Conditions are prepared fragments.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET queue_status = 'locked', queue_workflow_id = %d, queue_locked_by = %d, queue_lock_source = %s, queue_lock_token = %s, queue_lock_expires_gmt = %s, queue_version = queue_version + 1, queue_date_modified_gmt = %s
				WHERE " . implode( ' AND ', $conditions ) . '
				ORDER BY queue_date_queued_gmt ASC, queue_id ASC
				LIMIT %d',
				$workflow->get_id(),
				absint( $args['user_id'] ),
				$source,
				$token,
				self::now( $ttl ),
				$now,
				$limit
			)
		);
		// phpcs:enable

		// Newly claimed items only (a reused token may lock items already).
		return array_values(
			array_filter(
				self::get_by_token( $token ),
				function ( $item ) use ( $known ) {
					return ! in_array( $item->get_id(), $known, true );
				}
			)
		);
	}

	/**
	 * Locks a specific item from the exception inbox (status error), e.g. to fix a failed automation step.
	 *
	 * @param int $queue_id
	 * @param int $workflow_id
	 * @param int $user_id
	 *
	 * @return string|WP_Error The lock token.
	 */
	public static function lock_exception( $queue_id, $workflow_id, $user_id ) {
		global $wpdb;

		$token   = wp_generate_password( 32, false );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->stc_fulfillment_queue} SET queue_status = 'locked', queue_workflow_id = %d, queue_locked_by = %d, queue_lock_source = 'interactive', queue_lock_token = %s, queue_lock_expires_gmt = %s, queue_version = queue_version + 1, queue_date_modified_gmt = %s WHERE queue_id = %d AND queue_status = 'error'",
				absint( $workflow_id ),
				absint( $user_id ),
				$token,
				self::now( self::get_lock_ttl( 'interactive' ) ),
				self::now(),
				absint( $queue_id )
			)
		);

		return $updated ? $token : new WP_Error( 'queue_not_in_exceptions', _x( 'The order is not in the exception inbox (anymore).', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 409 ) );
	}

	/**
	 * @param string $token
	 *
	 * @return QueueItem[]
	 */
	public static function get_by_token( $token ) {
		global $wpdb;

		if ( empty( $token ) ) {
			return array();
		}

		return array_map(
			function ( $row ) {
				return new QueueItem( $row );
			},
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->stc_fulfillment_queue} WHERE queue_lock_token = %s AND queue_status = 'locked' ORDER BY queue_date_queued_gmt ASC, queue_id ASC", $token ) )
		);
	}

	/**
	 * Extends the locks of all items claimed with a token. Locks which expired but were not claimed by
	 * someone else in the meantime are renewed, too.
	 *
	 * @param string $token
	 * @param int|null $ttl
	 *
	 * @return int Number of items extended.
	 */
	public static function heartbeat( $token, $ttl = null ) {
		global $wpdb;

		if ( empty( $token ) ) {
			return 0;
		}

		$ttl = is_null( $ttl ) ? self::get_lock_ttl() : absint( $ttl );

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->stc_fulfillment_queue} SET queue_lock_expires_gmt = %s WHERE queue_lock_token = %s AND queue_status = 'locked'",
				self::now( $ttl ),
				$token
			)
		);

		/**
		 * Count the items held instead of using the affected rows (unchanged rows, e.g. within the same second,
		 * are not reported as affected).
		 */
		return absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->stc_fulfillment_queue} WHERE queue_lock_token = %s AND queue_status = 'locked'", $token ) ) );
	}

	/**
	 * Verifies that a write to a queue item is allowed: the item must still be locked with the token and, in case
	 * a version is passed, must not have been changed in the meantime (optimistic concurrency, e.g. offline sync).
	 *
	 * @param int $queue_id
	 * @param string $token
	 * @param int|null $version
	 *
	 * @return true|WP_Error
	 */
	public static function verify_lock( $queue_id, $token, $version = null ) {
		$item = self::get( $queue_id );

		if ( ! $item ) {
			return new WP_Error( 'queue_item_not_found', _x( 'The queue item does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		if ( 'locked' !== $item->get_status() || empty( $token ) || ! hash_equals( $item->get_lock_token(), (string) $token ) ) {
			return new WP_Error( 'queue_lock_lost', _x( 'The order is no longer reserved for you, e.g. because your lock expired and someone else continued fulfilling it.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 409 ) );
		}

		if ( ! is_null( $version ) && absint( $version ) !== $item->get_version() ) {
			return new WP_Error( 'queue_version_conflict', _x( 'The order has been changed in the meantime. Please reload it.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 409 ) );
		}

		return true;
	}

	/**
	 * Names of the mutexes held by this request, see lock_mutex().
	 *
	 * @var string[]
	 */
	protected static $mutexes = array();

	/**
	 * Takes a short-lived mutex (MySQL named lock, held until release_mutexes() or the end of the connection) to
	 * process an item. Unlike the queue lock (which may be shared by the devices of a run), the mutex ensures that
	 * only one request at a time works on an item, e.g. a retry of a slow label request must not buy a second label.
	 *
	 * @param int    $id The queue item id (or another object's id, see $type).
	 * @param string $type Object type, e.g. `run` for a run's steps.
	 *
	 * @return bool False in case another request holds the mutex. Databases not supporting named locks never block.
	 */
	public static function lock_mutex( $id, $type = 'queue' ) {
		global $wpdb;

		$name = substr( $wpdb->prefix . 'stc_fulfillment_' . sanitize_key( $type ) . '_' . absint( $id ), 0, 64 );

		if ( in_array( $name, self::$mutexes, true ) ) {
			return true;
		}

		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) );

		if ( '0' === (string) $locked ) {
			return false;
		}

		if ( '1' === (string) $locked ) {
			self::$mutexes[] = $name;
		}

		return true;
	}

	/**
	 * Releases the mutexes held by this request.
	 *
	 * @param mixed $value Passed through (filter callback).
	 *
	 * @return mixed
	 */
	public static function release_mutexes( $value = null ) {
		global $wpdb;

		foreach ( self::$mutexes as $name ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}

		self::$mutexes = array();

		return $value;
	}

	/**
	 * Increments the version of a locked item after a successful write.
	 *
	 * @param int $queue_id
	 * @param string $token
	 *
	 * @return int|WP_Error The new version.
	 */
	public static function bump_version( $queue_id, $token ) {
		global $wpdb;

		$verified = self::verify_lock( $queue_id, $token );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->stc_fulfillment_queue} SET queue_version = queue_version + 1, queue_date_modified_gmt = %s WHERE queue_id = %d AND queue_lock_token = %s", self::now(), $queue_id, $token ) );

		return self::get( $queue_id )->get_version();
	}

	/**
	 * Releases a locked item, e.g. after the workflow's last step finished or the item was skipped. The item is
	 * synced afterwards: it becomes pending again (other workflows may continue), done (shipped) or removed.
	 *
	 * @param int $queue_id
	 * @param string $token
	 *
	 * @return true|WP_Error
	 */
	public static function release( $queue_id, $token ) {
		global $wpdb;

		$item = self::get( $queue_id );

		if ( ! $item ) {
			return new WP_Error( 'queue_item_not_found', _x( 'The queue item does not exist.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 404 ) );
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->stc_fulfillment_queue} SET queue_status = 'pending', queue_workflow_id = 0, queue_locked_by = 0, queue_lock_source = '', queue_lock_token = '', queue_lock_expires_gmt = NULL, queue_version = queue_version + 1, queue_date_modified_gmt = %s WHERE queue_id = %d AND queue_lock_token = %s AND queue_status = 'locked'",
				self::now(),
				$queue_id,
				$token
			)
		);

		if ( ! $updated ) {
			return new WP_Error( 'queue_lock_lost', _x( 'The order is no longer reserved for you.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 409 ) );
		}

		QueueSync::sync_order( $item->get_order_id() );

		return true;
	}

	/**
	 * Releases all items locked with a token.
	 *
	 * @param string $token
	 *
	 * @return int Number of released items.
	 */
	public static function release_all( $token ) {
		$count = 0;

		foreach ( self::get_by_token( $token ) as $item ) {
			if ( true === self::release( $item->get_id(), $token ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Moves a locked item to the exception inbox (status error) and releases its lock.
	 *
	 * @param int $queue_id
	 * @param string $token
	 * @param string $message
	 *
	 * @return true|WP_Error
	 */
	public static function mark_error( $queue_id, $token, $message ) {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->stc_fulfillment_queue} SET queue_status = 'error', queue_last_error = %s, queue_locked_by = 0, queue_lock_source = '', queue_lock_token = '', queue_lock_expires_gmt = NULL, queue_version = queue_version + 1, queue_date_modified_gmt = %s WHERE queue_id = %d AND queue_lock_token = %s AND queue_status = 'locked'",
				wp_strip_all_tags( (string) $message ),
				self::now(),
				$queue_id,
				$token
			)
		);

		if ( ! $updated ) {
			return new WP_Error( 'queue_lock_lost', _x( 'The order is no longer reserved for you.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 409 ) );
		}

		// The order changed while it was locked (e.g. cancelled): sync now, it might not need fulfillment any more.
		$item = self::get( $queue_id );

		if ( $item && $item->is_stale() ) {
			QueueSync::sync_order( $item->get_order_id() );
		}

		return true;
	}

	/**
	 * Resets an item (e.g. from the exception inbox or a stuck lock) to pending, regardless of its lock.
	 *
	 * @param int $queue_id
	 *
	 * @return bool
	 */
	public static function reset( $queue_id ) {
		global $wpdb;

		$item = self::get( $queue_id );

		if ( ! $item ) {
			return false;
		}

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->stc_fulfillment_queue} SET queue_status = 'pending', queue_last_error = NULL, queue_workflow_id = 0, queue_locked_by = 0, queue_lock_source = '', queue_lock_token = '', queue_lock_expires_gmt = NULL, queue_version = queue_version + 1, queue_date_modified_gmt = %s WHERE queue_id = %d",
				self::now(),
				$queue_id
			)
		);

		QueueSync::sync_order( $item->get_order_id() );

		return true;
	}

	/**
	 * Sets expired locks back to pending (keeps overviews accurate, claims treat expired locks as pending anyway).
	 *
	 * @return int Number of items reset.
	 */
	public static function reset_expired_locks() {
		global $wpdb;

		return absint(
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->stc_fulfillment_queue} SET queue_status = 'pending', queue_workflow_id = 0, queue_locked_by = 0, queue_lock_source = '', queue_lock_token = '', queue_lock_expires_gmt = NULL, queue_version = queue_version + 1, queue_date_modified_gmt = %s WHERE queue_status = 'locked' AND queue_lock_expires_gmt < %s",
					self::now(),
					self::now()
				)
			)
		);
	}
}
