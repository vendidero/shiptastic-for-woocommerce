<?php

namespace Vendidero\Shiptastic\BulkFulfillments;

defined( 'ABSPATH' ) || exit;

/**
 * Plans and executes the steps of a workflow for a queue item.
 *
 * - Step plan: the workflow's steps in order, dependencies (Action::get_requires()) are injected before the step
 *   requiring them (marked done in case any workflow did them already). Shipment scope steps are expanded per (unshipped) package shipment.
 * - Done state is read from the shared `StepLog` (repeatable actions only count when done by the same workflow).
 * - Background steps run directly, interactive steps return the view data and process submitted data.
 * - Once no step is left, the item is released (pending for other workflows, or done when shipped).
 */
class Runner {

	/**
	 * Max number of steps executed within one call (protects against misbehaving actions).
	 */
	const MAX_STEPS_PER_CALL = 50;

	/**
	 * Whether the item's order still needs fulfillment: it must exist and have an eligible status, e.g. it must not
	 * have been cancelled or refunded while it was locked. Statuses set by the workflow itself (update order status
	 * step) keep the item going.
	 *
	 * @param QueueItem $item
	 *
	 * @return true|\WP_Error
	 */
	public static function check_order( $item ) {
		$order = wc_get_order( $item->get_order_id() );

		if ( ! $order ) {
			/* translators: %s order id */
			return new \WP_Error( 'order_not_eligible', sprintf( _x( 'Order #%s no longer exists and has been removed from the queue.', 'shipments', 'shiptastic-for-woocommerce' ), $item->get_order_id() ), array( 'status' => 409 ) );
		}

		if ( $order->has_status( QueueSync::get_eligible_statuses() ) || in_array( 'update_order_status', StepLog::get_done_actions( $item->get_id() ), true ) ) {
			return true;
		}

		return new \WP_Error(
			'order_not_eligible',
			/* translators: 1: order number 2: order status */
			sprintf( _x( 'Order #%1$s no longer needs fulfillment (status: %2$s) and has been removed from the queue.', 'shipments', 'shiptastic-for-woocommerce' ), $order->get_order_number(), wc_get_order_status_name( $order->get_status() ) ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Releases an item whose order no longer needs fulfillment (see check_order()): the sync removes it from the
	 * queue. The run counts it as put back.
	 *
	 * @param QueueItem $item
	 * @param string $token
	 * @param Run|null $run
	 */
	protected static function release_ineligible( $item, $token, $run = null ) {
		if ( true !== Queue::release( $item->get_id(), $token ) ) {
			return;
		}

		if ( $run ) {
			if ( $run->is_interactive() ) {
				Run::update( $run->get_id(), array( 'increment' => array( 'processed', 'released' ) ) );
			}

			RunItems::set_status( $run->get_id(), $item->get_id(), 'released' );
		}
	}

	/**
	 * Checks the items locked with a token (e.g. prefetched orders of a run) and releases the ones whose order no
	 * longer needs fulfillment, e.g. cancelled while waiting within the run. Items being processed by another
	 * request right now are skipped (checked before their next step anyway).
	 *
	 * @param string $token
	 * @param int[] $ids Limit the check to these items.
	 *
	 * @return array[] Released items: id and message.
	 */
	public static function release_ineligible_items( $token, $ids = array() ) {
		$released = array();
		$ids      = array_filter( array_map( 'absint', (array) $ids ) );
		$run      = false;

		foreach ( Queue::get_by_token( $token ) as $item ) {
			if ( ! empty( $ids ) && ! in_array( $item->get_id(), $ids, true ) ) {
				continue;
			}

			if ( ! Queue::lock_mutex( $item->get_id() ) ) {
				continue;
			}

			$result = self::check_order( $item );

			if ( ! is_wp_error( $result ) ) {
				continue;
			}

			$run = false === $run ? Run::get_by_lock_token( $token ) : $run;

			self::release_ineligible( $item, $token, $run );

			$released[] = array(
				'id'      => $item->get_id(),
				'message' => $result->get_error_message(),
			);
		}

		return $released;
	}

	/**
	 * @param QueueItem $item
	 *
	 * @return \Vendidero\Shiptastic\SimpleShipment[] Unshipped shipments of the item's package.
	 */
	public static function get_package_shipments( $item ) {
		$order_shipment = $item->get_shipment_order();
		$shipments      = array();

		if ( ! $order_shipment ) {
			return $shipments;
		}

		foreach ( $order_shipment->get_simple_shipments() as $shipment ) {
			if ( ! $shipment->is_shipped() && QueueSync::get_package_key( $shipment->get_location(), $shipment->get_shipping_method() ) === $item->get_package_key() ) {
				$shipments[ $shipment->get_id() ] = $shipment;
			}
		}

		return $shipments;
	}

	/**
	 * @param QueueItem $item
	 *
	 * @return array action => shipment_id => entry
	 */
	protected static function get_log( $item ) {
		$log = array();

		foreach ( StepLog::get_entries( $item->get_id() ) as $entry ) {
			$log[ $entry['action'] ][ $entry['shipment_id'] ] = $entry;
		}

		// Results of renamed actions (mark_ready became update_shipment_status).
		foreach ( isset( $log['mark_ready'] ) ? $log['mark_ready'] : array() as $shipment_id => $entry ) {
			if ( ! isset( $log['update_shipment_status'][ $shipment_id ] ) ) {
				$log['update_shipment_status'][ $shipment_id ] = $entry;
			}
		}

		return $log;
	}

	/**
	 * @param array $log
	 * @param string $action_name
	 * @param int $shipment_id
	 * @param Workflow $workflow
	 *
	 * @return bool
	 */
	protected static function is_done( $log, $action_name, $shipment_id, $workflow ) {
		if ( ! isset( $log[ $action_name ][ $shipment_id ] ) ) {
			return false;
		}

		$entry  = $log[ $action_name ][ $shipment_id ];
		$action = ActionRegistry::get( $action_name );

		if ( ! in_array( $entry['status'], array( 'done', 'skipped' ), true ) ) {
			return false;
		}

		if ( $action && $action::is_repeatable() && $entry['workflow_id'] !== $workflow->get_id() ) {
			return false;
		}

		return true;
	}

	/**
	 * Plans the steps of a workflow for a queue item (steps of run level phases, see RunPhases, are not part of it):
	 *
	 * 1. order scope steps (incl. injected dependencies) listed before the first shipment scope step - and the ones
	 *    required by shipment scope steps,
	 * 2. per shipment: its shipment scope steps (phase item) followed by its after_shipment steps (shipments are
	 *    processed one after another),
	 * 3. the remaining order scope steps,
	 * 4. after_item steps (after each order).
	 *
	 * @param QueueItem $item
	 * @param Workflow $workflow
	 *
	 * @return Step[]
	 */
	public static function get_steps( $item, $workflow ) {
		$log       = self::get_log( $item );
		$shipments = self::get_package_shipments( $item );
		$entries   = array();
		$planned   = array();

		$plan = function ( $action_name, $settings, $injected, $depth = 0, $instance = '' ) use ( &$plan, &$entries, &$planned, $workflow ) {
			$action  = ActionRegistry::get( $action_name );
			$log_key = Step::build_log_key( $action_name, $instance );

			// Several steps of an action (instances) are planned each, required actions once.
			if ( ! $action || isset( $planned[ $log_key ] ) || ( $injected && isset( $planned[ $action_name ] ) ) || $depth > 10 ) {
				return;
			}

			$planned[ $log_key ]     = true;
			$planned[ $action_name ] = true;

			foreach ( $action::get_requires() as $required ) {
				if ( isset( $planned[ $required ] ) ) {
					continue;
				}

				$required_settings = $workflow->get_step_settings( $required );

				// Required actions running at the end of the run cannot be done before (validation).
				if ( ! is_null( $required_settings ) && RunPhases::is_run_level( Workflow::get_step_phase( $required, $required_settings ) ) ) {
					$required_settings = null;
				}

				$plan( $required, is_null( $required_settings ) ? array() : $required_settings, is_null( $required_settings ), $depth + 1 );
			}

			$settings = (array) $settings;
			$phase    = $injected ? $action::get_default_phase() : Workflow::get_step_phase( $action_name, $settings );

			// E.g. an injected dependency only supporting run level phases.
			if ( RunPhases::is_run_level( $phase ) ) {
				$phase = RunPhases::ITEM;
			}

			$scope = RunPhases::get_fixed_scope( $phase );

			if ( ! $scope ) {
				$scope = ( isset( $settings['scope'] ) && $action::supports_scope( $settings['scope'] ) ) ? $settings['scope'] : $action::get_default_scope();
			}

			$entries[] = array(
				'action'   => $action_name,
				'instance' => $instance,
				'settings' => array_merge( $settings, array( 'scope' => $scope ) ),
				'injected' => $injected,
				'mode'     => $workflow->get_step_mode( $action_name, $settings, $injected ),
				'scope'    => $scope,
				'phase'    => $phase,
			);
		};

		foreach ( $workflow->get_steps() as $step ) {
			if ( RunPhases::is_run_level( Workflow::get_step_phase( $step['action'], $step['settings'] ) ) ) {
				continue;
			}

			$plan( $step['action'], $step['settings'], false, 0, isset( $step['instance'] ) ? $step['instance'] : '' );
		}

		$before          = array();
		$shipment_steps  = array();
		$after           = array();
		$after_item      = array();
		$seen_shipment   = false;
		$required_by_shp = array();

		foreach ( $entries as $entry ) {
			if ( RunPhases::AFTER_ITEM === $entry['phase'] ) {
				$after_item[] = $entry;
			} elseif ( 'shipment' === $entry['scope'] ) {
				$shipment_steps[] = $entry;
				$seen_shipment    = true;
				$required_by_shp  = array_merge( $required_by_shp, Workflow::get_required_actions( $entry['action'] ) );
			} elseif ( ! $seen_shipment ) {
				$before[] = $entry;
			} else {
				$after[] = $entry;
			}
		}

		// Order scope steps required by shipment scope steps run before the shipments.
		foreach ( $after as $index => $entry ) {
			if ( in_array( $entry['action'], $required_by_shp, true ) ) {
				$before[] = $entry;
				unset( $after[ $index ] );
			}
		}

		// Per shipment: its steps first, then the steps running after each shipment (stable).
		$shipment_steps = array_merge(
			array_values(
				array_filter(
					$shipment_steps,
					function ( $entry ) {
						return RunPhases::AFTER_SHIPMENT !== $entry['phase'];
					}
				)
			),
			array_values(
				array_filter(
					$shipment_steps,
					function ( $entry ) {
						return RunPhases::AFTER_SHIPMENT === $entry['phase'];
					}
				)
			)
		);

		$steps  = array();
		$create = function ( $entry, $shipment_id ) use ( $log, $workflow ) {
			return new Step(
				array(
					'action'      => $entry['action'],
					'instance'    => $entry['instance'],
					'shipment_id' => $shipment_id,
					'mode'        => $entry['mode'],
					'settings'    => $entry['settings'],
					'phase'       => $entry['phase'],
					'injected'    => $entry['injected'],
					'is_done'     => self::is_done( $log, Step::build_log_key( $entry['action'], $entry['instance'] ), $shipment_id, $workflow ),
				)
			);
		};

		foreach ( $before as $entry ) {
			$steps[] = $create( $entry, 0 );
		}

		if ( ! empty( $shipment_steps ) ) {
			foreach ( ! empty( $shipments ) ? array_keys( $shipments ) : array( 0 ) as $shipment_id ) {
				foreach ( $shipment_steps as $entry ) {
					$steps[] = $create( $entry, $shipment_id );
				}
			}
		}

		foreach ( array_merge( array_values( $after ), $after_item ) as $entry ) {
			$steps[] = $create( $entry, 0 );
		}

		// Steps not applying (e.g. printing without documents) are not shown, neither are the ones skipped because of that.
		foreach ( $steps as $step ) {
			$log_key = $step->get_log_key();

			if ( $step->is_done ) {
				$step->hidden = ! empty( $log[ $log_key ][ $step->shipment_id ]['data']['not_applicable'] );
			} elseif ( ( $action = $step->get_action() ) && ! $action->is_applicable( new StepContext( $item, $workflow, $step ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				$step->hidden = true;
			}
		}

		/**
		 * Filter to adjust the planned steps of a workflow for a queue item.
		 *
		 * @param Step[]    $steps
		 * @param QueueItem $item
		 * @param Workflow  $workflow
		 *
		 * @package Vendidero/Shiptastic
		 */
		return apply_filters( 'woocommerce_shiptastic_fulfillment_steps', $steps, $item, $workflow );
	}

	/**
	 * @param QueueItem $item
	 * @param Workflow $workflow
	 * @param string $scope Limit to steps of an action (automation of a single step) and its injected dependencies
	 *                      (e.g. creating shipments), empty for all steps.
	 *
	 * @return Step|null
	 */
	public static function get_next_step( $item, $workflow ) {
		foreach ( self::get_steps( $item, $workflow ) as $step ) {
			if ( ! $step->is_done ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * Runs a single step in the background (automation) for a locked item and records the result.
	 *
	 * @param int $queue_id
	 * @param Workflow $workflow
	 * @param string $token
	 * @param Step $step
	 * @param string $source background|scheduled
	 *
	 * @return StepResult
	 */
	public static function run_step( $queue_id, $workflow, $token, $step, $source = 'background' ) {
		$verified = Queue::verify_lock( $queue_id, $token );

		if ( is_wp_error( $verified ) ) {
			return StepResult::from_wp_error( $verified );
		}

		$action = $step->get_action();

		if ( ! $action || ! $action::supports_mode( 'background' ) ) {
			/* translators: %s action title */
			return StepResult::error( sprintf( _x( '%s requires user interaction.', 'shipments', 'shiptastic-for-woocommerce' ), $action ? $action::get_title() : $step->action ), 'requires_interaction' );
		}

		$item = Queue::get( $queue_id );
		self::refresh_order_cache( $item->get_order_id() );

		$eligible = self::check_order( $item );

		if ( is_wp_error( $eligible ) ) {
			self::release_ineligible( $item, $token, '' !== (string) $token ? Run::get_by_lock_token( $token ) : null );

			return StepResult::from_wp_error( $eligible );
		}

		$step_result = $action->run( new StepContext( $item, $workflow, $step, $source, $token ) );

		return self::record_result( $item, $workflow, $step, $step_result, $token );
	}

	/**
	 * Records the result of a step (log, roll-up, version).
	 *
	 * @param QueueItem $item
	 * @param Workflow $workflow
	 * @param Step $step
	 * @param StepResult|mixed $step_result
	 * @param string $token
	 *
	 * @return StepResult
	 */
	protected static function record_result( $item, $workflow, $step, $step_result, $token ) {
		if ( ! is_a( $step_result, '\Vendidero\Shiptastic\BulkFulfillments\StepResult' ) ) {
			$step_result = StepResult::error( _x( 'The action returned an invalid result.', 'shipments', 'shiptastic-for-woocommerce' ) );
		}

		StepLog::record(
			$item->get_id(),
			$step->get_log_key(),
			array(
				'status'      => $step_result->get_status(),
				'shipment_id' => $step->shipment_id,
				'data'        => $step_result->get_data(),
				'workflow_id' => $workflow->get_id(),
				'error'       => $step_result->is_error() ? $step_result->get_message() : '',
			)
		);

		if ( ! $step_result->is_error() ) {
			self::maybe_record_rollup( $item, $workflow, $step );
			Queue::bump_version( $item->get_id(), $token );
		}

		// The run the item is processed in (shared lock token): the report lists the steps per order.
		if ( '' !== (string) $token && ( $run = Run::get_by_lock_token( $token ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			RunItems::add_step( $run->get_id(), $item->get_id(), $step, $step_result );
		}

		return $step_result;
	}

	protected static function refresh_order_cache( $order_id ) {
		if ( $cache = \Vendidero\Shiptastic\Caches\Helper::get_cache_object( 'shipment-orders' ) ) {
			$cache->remove( $order_id );
		}
	}

	/**
	 * Executes the workflow for a locked queue item: runs background steps until an interactive step needs input,
	 * an error occurs or no step is left (the item is released then).
	 *
	 * @param int $queue_id
	 * @param Workflow $workflow
	 * @param string $token The lock token.
	 * @param array $args source (interactive|background|scheduled), step (key of the step the data belongs to), data,
	 *                    auto_steps (max. number of the workflow's automatic steps to run within this call, null for
	 *                    unlimited: the app runs them one by one to show the progress), manual (key of an automatic
	 *                    step to handle interactively, e.g. to fix an error, in case its action supports it)
	 *
	 * @return array status (completed|needs_input|automatic|error), step (Step|null: automatic = the automatic step
	 *               to run next), message, code, view_data, version,
	 *               automated (Step[]: workflow steps which ran automatically and succeeded within this call)
	 */
	public static function execute( $queue_id, $workflow, $token, $args = array() ) {
		$args     = wp_parse_args(
			$args,
			array(
				'source'     => 'interactive',
				'step'       => '',
				'data'       => null,
				// The run the item is processed in (e.g. an interactive run): files of the steps are added to its export.
				'run'        => null,
				'auto_steps' => null,
				'manual'     => '',
			)
		);
		$auto_ran = 0;

		$run    = is_a( $args['run'], Run::class ) ? $args['run'] : null;
		$result = array(
			'status'    => 'error',
			'step'      => null,
			'message'   => '',
			'code'      => '',
			'view_data' => array(),
			'version'   => 0,
			'automated' => array(),
		);

		for ( $i = 0; $i < self::MAX_STEPS_PER_CALL; $i++ ) {
			$verified = Queue::verify_lock( $queue_id, $token );

			if ( is_wp_error( $verified ) ) {
				return array_merge(
					$result,
					array(
						'message' => $verified->get_error_message(),
						'code'    => $verified->get_error_code(),
					)
				);
			}

			$item = Queue::get( $queue_id );
			self::refresh_order_cache( $item->get_order_id() );

			$result['version'] = $item->get_version();

			// The order was cancelled, refunded, deleted etc. meanwhile: no further steps (e.g. no label is bought).
			$eligible = self::check_order( $item );

			if ( is_wp_error( $eligible ) ) {
				self::release_ineligible( $item, $token, $run );

				return array_merge(
					$result,
					array(
						'message' => $eligible->get_error_message(),
						'code'    => $eligible->get_error_code(),
					)
				);
			}

			// The steps starting the item's batch (e.g. a picking list) failed: retry or skip them first.
			if ( $run && ( $blocking = RunSteps::get_blocking( $run, $queue_id ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
				return array_merge(
					$result,
					array(
						'message' => $blocking->get_error_message(),
						'code'    => $blocking->get_error_code(),
					)
				);
			}

			$step = self::get_next_step( $item, $workflow );

			if ( ! $step ) {
				/**
				 * Count the order only for the call actually releasing it: repeated or concurrent calls (e.g. retries
				 * of the app) find the item released already and must not count it once more.
				 */
				$released = true === Queue::release( $queue_id, $token );

				if ( $released && $run ) {
					// Interactive runs count their orders here (automation runs within RunProcessor).
					if ( $run->is_interactive() ) {
						Run::update( $run->get_id(), array( 'increment' => array( 'processed', 'succeeded' ) ) );
					}

					// Steps at the end of the run cover the orders completed within it.
					RunItems::set_status( $run->get_id(), $queue_id, 'completed' );
				}

				return array_merge( $result, array( 'status' => 'completed' ) );
			}

			$action  = $step->get_action();
			$context = new StepContext( $item, $workflow, $step, $args['source'], $token );

			// Steps not applying (any more), e.g. printing without documents: skipped silently.
			if ( $action && ! $action->is_applicable( $context ) ) {
				StepLog::record(
					$item->get_id(),
					$step->get_log_key(),
					array(
						'status'      => 'skipped',
						'shipment_id' => $step->shipment_id,
						'data'        => array( 'not_applicable' => true ),
						'workflow_id' => $workflow->get_id(),
					)
				);

				self::maybe_record_rollup( $item, $workflow, $step );
				Queue::bump_version( $item->get_id(), $token );
				continue;
			}

			// An automatic step handled interactively (e.g. the user jumps into a failed step to fix it).
			if ( 'background' === $step->mode && '' !== (string) $args['manual'] && $args['manual'] === $step->get_key() && $action::supports_mode( 'interactive' ) ) {
				$step->mode = 'interactive';
			}

			$result['step'] = $step;

			if ( 'background' === $step->mode ) {
				// Injected dependencies (e.g. creating shipments) always run, the workflow's automatic steps up to the limit.
				if ( ! $step->injected && ! is_null( $args['auto_steps'] ) ) {
					if ( $auto_ran >= absint( $args['auto_steps'] ) ) {
						return array_merge( $result, array( 'status' => 'automatic' ) );
					}

					++$auto_ran;
				}

				$step_result = $action->run( $context );
			} elseif ( 'interactive' !== $args['source'] ) {
				return array_merge(
					$result,
					array(
						'status'  => 'needs_input',
						/* translators: %s action title */
						'message' => sprintf( _x( '%s requires user interaction.', 'shipments', 'shiptastic-for-woocommerce' ), $action::get_title() ),
						'code'    => 'requires_interaction',
					)
				);
			} elseif ( ! is_null( $args['data'] ) && $args['step'] === $step->get_key() ) {
				$step_result  = $action->process( $context, (array) $args['data'] );
				$args['data'] = null;
			} else {
				return array_merge(
					$result,
					array(
						'status'    => 'needs_input',
						'view_data' => self::get_view_data( $item, $step, $context ),
					)
				);
			}

			$step_result = self::record_result( $item, $workflow, $step, $step_result, $token );

			if ( $run && ! $step_result->is_error() ) {
				$run = RunExport::add_files( $run, $item, $step, $step_result );
			}

			// Steps the user configured to run automatically (injected dependencies, e.g. creating shipments, are not shown).
			if ( ! $step_result->is_error() && 'background' === $step->mode && ! $step->injected ) {
				$result['automated'][] = $step;
			}

			if ( $step_result->is_error() ) {
				return array_merge(
					$result,
					array(
						'message' => $step_result->get_message(),
						'code'    => $step_result->get_code(),
					)
				);
			}
		}

		return array_merge(
			$result,
			array(
				'message' => _x( 'Too many steps executed.', 'shipments', 'shiptastic-for-woocommerce' ),
				'code'    => 'too_many_steps',
			)
		);
	}

	/**
	 * The view data of an interactive step. Data submitted before (a reopened or failed step) is passed as `previous`
	 * to prefill the form.
	 *
	 * @param QueueItem $item
	 * @param Step $step
	 * @param StepContext $context
	 *
	 * @return array
	 */
	protected static function get_view_data( $item, $step, $context ) {
		$view_data = (array) $step->get_action()->get_view_data( $context );
		$log       = self::get_log( $item );

		if ( isset( $log[ $step->get_log_key() ][ $step->shipment_id ] ) && ! empty( $log[ $step->get_log_key() ][ $step->shipment_id ]['data'] ) ) {
			$view_data['previous'] = $log[ $step->get_log_key() ][ $step->shipment_id ]['data'];
		}

		return $view_data;
	}

	/**
	 * View data of the open steps which can be done offline (Step::is_offline_capable()), keyed by step key. Prefetched
	 * with the queue item so that the app can continue with the following steps without a connection.
	 *
	 * @param QueueItem $item
	 * @param Workflow $workflow
	 * @param string $token
	 *
	 * @return array
	 */
	public static function get_offline_views( $item, $workflow, $token = '' ) {
		$views = array();

		/**
		 * Filter to disable prefetching the view data of the following steps (offline support).
		 *
		 * @param bool      $prefetch
		 * @param QueueItem $item
		 * @param Workflow  $workflow
		 *
		 * @package Vendidero/Shiptastic
		 */
		if ( ! apply_filters( 'woocommerce_shiptastic_fulfillment_prefetch_views', true, $item, $workflow ) ) {
			return $views;
		}

		foreach ( self::get_steps( $item, $workflow ) as $step ) {
			if ( $step->is_done || ! $step->is_offline_capable() ) {
				continue;
			}

			try {
				$views[ $step->get_key() ] = self::get_view_data( $item, $step, new StepContext( $item, $workflow, $step, 'interactive', $token ) );
			} catch ( \Exception $e ) {
				// Not available offline, loaded once the step is reached online.
				continue;
			}
		}

		return $views;
	}

	/**
	 * Reopens a done interactive step of a locked item (e.g. the user navigates back), its data is kept to prefill
	 * the form. Shipment scope steps reopen the order scope roll-up as well.
	 *
	 * @param int $queue_id
	 * @param Workflow $workflow
	 * @param string $token
	 * @param string $key The step key, e.g. pick or pack:123
	 *
	 * @return true|\WP_Error
	 */
	public static function reopen( $queue_id, $workflow, $token, $key ) {
		$verified = Queue::verify_lock( $queue_id, $token );

		if ( is_wp_error( $verified ) ) {
			return $verified;
		}

		$item = Queue::get( $queue_id );
		$step = null;

		foreach ( self::get_steps( $item, $workflow ) as $candidate ) {
			if ( $candidate->get_key() === $key ) {
				$step = $candidate;
				break;
			}
		}

		if ( ! $step || ! $step->is_done || 'interactive' !== $step->mode ) {
			return new \WP_Error( 'step_not_reopenable', _x( 'This step cannot be reopened.', 'shipments', 'shiptastic-for-woocommerce' ), array( 'status' => 400 ) );
		}

		// Packing a shipment again after its label was bought would change the packaging/weight the label is based on.
		if ( 'pack' === $step->action && $step->shipment_id && ( $shipment = wc_stc_get_shipment( $step->shipment_id ) ) && $shipment->has_label() ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			/* translators: %s shipment id */
			return new \WP_Error( 'step_not_reopenable', sprintf( _x( 'Shipment #%s has a label already. Delete the label first to pack it again.', 'shipments', 'shiptastic-for-woocommerce' ), $shipment->get_id() ), array( 'status' => 400 ) );
		}

		$log = self::get_log( $item );

		foreach ( array_unique( array( $step->shipment_id, 0 ) ) as $shipment_id ) {
			if ( ! isset( $log[ $step->get_log_key() ][ $shipment_id ] ) ) {
				continue;
			}

			StepLog::record(
				$queue_id,
				$step->get_log_key(),
				array(
					'status'      => 'open',
					'shipment_id' => $shipment_id,
					'data'        => $log[ $step->get_log_key() ][ $shipment_id ]['data'],
					'workflow_id' => $workflow->get_id(),
				)
			);
		}

		Queue::bump_version( $queue_id, $token );

		return true;
	}

	/**
	 * Shipment scope actions are tracked per shipment. Once all package shipments are done, an order scope entry is
	 * recorded as well (used to tell whether the item still has open steps for a workflow when claiming).
	 *
	 * @param QueueItem $item
	 * @param Workflow $workflow
	 * @param Step $step
	 */
	protected static function maybe_record_rollup( $item, $workflow, $step ) {
		if ( ! $step->shipment_id ) {
			return;
		}

		$log = self::get_log( $item );

		foreach ( array_keys( self::get_package_shipments( $item ) ) as $shipment_id ) {
			if ( ! self::is_done( $log, $step->get_log_key(), $shipment_id, $workflow ) ) {
				return;
			}
		}

		StepLog::record(
			$item->get_id(),
			$step->get_log_key(),
			array(
				'status'      => 'done',
				'workflow_id' => $workflow->get_id(),
			)
		);
	}

	/**
	 * Moves a locked item to the exception inbox (e.g. the user chose to skip a failed item).
	 *
	 * @param int $queue_id
	 * @param string $token
	 * @param string $message
	 *
	 * @return true|\WP_Error
	 */
	/**
	 * Moves an item to the exceptions. Without a reason (e.g. skipped by the user), nothing is stored: the default
	 * reason is translated when shown (see QueueItem::get_last_error()), in the language of the reader.
	 *
	 * @param int    $queue_id
	 * @param string $token
	 * @param string $message The reason, e.g. the error of the failed step.
	 *
	 * @return true|\WP_Error
	 */
	public static function skip( $queue_id, $token, $message = '' ) {
		return Queue::mark_error( $queue_id, $token, (string) $message );
	}
}
