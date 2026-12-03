<?php

namespace Vendidero\Shiptastic\BulkFulfillments;

defined( 'ABSPATH' ) || exit;

/**
 * A fulfillment action (step type), e.g. create shipments, pick, pack. Actions are registered via
 * `ActionRegistry` (filter `woocommerce_shiptastic_fulfillment_actions`) and may be provided by third parties.
 *
 * Capabilities are static, execution happens per step with a `StepContext`:
 * - background mode: `run()`
 * - interactive mode: `get_view_data()` (data for the client) and `process()` (submitted data)
 */
abstract class Action {

	abstract public static function get_name();

	abstract public static function get_title();

	abstract public static function get_description();

	/**
	 * @return string[] order and/or shipment
	 */
	public static function get_scopes() {
		return array( 'order' );
	}

	/**
	 * The phases a step of this action may run in (the first phase is the default), see RunPhases: before_queue
	 * (start of batch), item (per order/shipment), after_shipment, after_item (after each order) and after_queue (end
	 * of run). Actions supporting several phases let workflow editors choose per step (setting `phase`).
	 *
	 * Steps of run level phases (before_queue, after_queue) run automatically (background mode required) with a
	 * RunContext instead of a StepContext. after_shipment requires the shipment scope, after_item the order scope.
	 *
	 * @return string[]
	 */
	public static function get_phases() {
		return array( RunPhases::ITEM );
	}

	public static function get_default_phase() {
		$phases = static::get_phases();

		return $phases[0];
	}

	public static function supports_phase( $phase ) {
		return in_array( $phase, static::get_phases(), true );
	}

	/**
	 * The modes a step of this action may run in. Actions supporting both modes let workflow editors choose per step
	 * (the first mode is the default). Without a dedicated interactive view, the interactive mode of a background
	 * capable action shows a generic review screen and runs the action once confirmed.
	 *
	 * @return string[] interactive and/or background
	 */
	public static function get_modes() {
		return array( 'interactive' );
	}

	/**
	 * @return string The mode used unless the workflow (step) chooses another one.
	 */
	public static function get_default_mode() {
		$modes = static::get_modes();

		return $modes[0];
	}

	/**
	 * Actions which must be done (by any workflow) before this action can run. Missing actions are
	 * injected automatically.
	 *
	 * @return string[]
	 */
	public static function get_requires() {
		return array( 'create_shipments' );
	}

	/**
	 * Whether the action runs again within each workflow (e.g. printing). Otherwise, an action done by one
	 * workflow is considered done for all workflows.
	 *
	 * @return bool
	 */
	public static function is_repeatable() {
		return false;
	}

	/**
	 * Whether a workflow may contain several steps of the action, e.g. printing documents at different times with
	 * different settings. Defaults to repeatable actions (an action done once for all workflows runs once anyway).
	 *
	 * @return bool
	 */
	public static function allows_multiple() {
		return static::is_repeatable();
	}

	/**
	 * Whether the action needs a connection to the server/third parties (e.g. carrier APIs) and thus cannot
	 * be performed offline.
	 *
	 * @return bool
	 */
	public static function requires_network() {
		return false;
	}

	/**
	 * Whether a done order scope step of this action is reopened once the total quantities of the package's shipments
	 * change (e.g. items added within the shipments overlay). Shipment scope steps are always reopened for changed shipments.
	 *
	 * @return bool
	 */
	public static function resets_on_shipment_changes() {
		return false;
	}

	/**
	 * Settings fields used by the workflow editor, keyed by setting name: type (select, multiselect, checkbox, number,
	 * text), label, default, options. Multiselects (value: list of option values, empty = all options) are presented like
	 * the list filters of the workflow and support the texts all_label, add_label and empty_label. show_if shows a setting
	 * only in case other settings of the step have certain values: setting name => value (or a list of values), e.g.
	 * array( 'close' => true ).
	 *
	 * @return array
	 */
	public static function get_settings_schema() {
		return array();
	}

	public static function supports_mode( $mode ) {
		return in_array( $mode, static::get_modes(), true );
	}

	public static function supports_scope( $scope ) {
		return in_array( $scope, static::get_scopes(), true );
	}

	public static function get_default_scope() {
		$scopes = static::get_scopes();

		return in_array( 'order', $scopes, true ) ? 'order' : $scopes[0];
	}

	/**
	 * Markup (with Interactivity API directives) rendered once per app load for this action's view, shown while the
	 * action is the current step. Defaults to includes/admin/views/fulfillment/actions/{name}.php (underscores replaced by hyphens). The current step's
	 * view data is available as `state.view`, local form data as `state.form`.
	 *
	 * @return string
	 */
	public static function get_template() {
		$template = App::render_view( 'actions/' . str_replace( '_', '-', static::get_name() ) );

		// Background capable actions without a dedicated view: generic review screen (interactive mode).
		if ( '' === $template && static::supports_mode( 'interactive' ) && static::supports_mode( 'background' ) ) {
			$template = App::render_view( 'actions/confirm' );
		}

		return $template;
	}

	/**
	 * Optional script module providing the action's client logic (id, src). Defaults to
	 * assets/js/fulfillment/actions/{name}.js (served minified from build/fulfillment/actions/) in case it exists. The module extends the `shiptastic/fulfillment` store,
	 * e.g. with `callbacks.collect_{name}()` returning the data to submit for the step.
	 *
	 * @return array|null
	 */
	public static function get_script_module() {
		$file = 'actions/' . static::get_name() . '.js';

		if ( ! file_exists( App::get_module_path( $file ) ) ) {
			return null;
		}

		return array(
			'id'  => 'shiptastic/fulfillment-' . static::get_name(),
			'src' => App::get_module_url( $file ),
		);
	}

	/**
	 * Whether the step applies to the order/shipment (or run level phase), e.g. printing documents only in case
	 * documents exist. Steps not applying are not shown and are skipped silently once reached (in case they still do
	 * not apply then, e.g. a label created by a previous step). Evaluated whenever the steps are planned, keep it cheap.
	 *
	 * @param StepContext|RunContext $context
	 *
	 * @return bool
	 */
	public function is_applicable( $context ) {
		return true;
	}

	/**
	 * Runs the step in background mode. Steps of run level phases (before_queue, after_queue) receive a RunContext
	 * (the run's orders/shipments of the batch or the completed orders) instead of a StepContext.
	 *
	 * @param StepContext|RunContext $context
	 *
	 * @return StepResult
	 */
	public function run( $context ) {
		return StepResult::error( sprintf( _x( '%s cannot run in the background.', 'shipments', 'shiptastic-for-woocommerce' ), static::get_title() ) );
	}

	/**
	 * Data needed by the client to render the step (interactive mode).
	 *
	 * @param StepContext $context
	 *
	 * @return array
	 */
	public function get_view_data( $context ) {
		$shipment = $context->get_shipment();

		return array(
			'description' => static::get_description(),
			'shipmentId'  => $shipment ? $shipment->get_id() : 0,
		);
	}

	/**
	 * Processes data submitted by the client (interactive mode).
	 *
	 * @param StepContext $context
	 * @param array $data Unsanitized data.
	 *
	 * @return StepResult
	 */
	public function process( $context, $data ) {
		// Background capable actions: confirmed via the generic review screen.
		if ( static::supports_mode( 'background' ) ) {
			return $this->run( $context );
		}

		return StepResult::error( sprintf( _x( '%s does not support interactive mode.', 'shipments', 'shiptastic-for-woocommerce' ), static::get_title() ) );
	}
}
