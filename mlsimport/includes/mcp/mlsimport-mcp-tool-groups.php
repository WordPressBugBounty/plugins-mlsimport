<?php
/**
 * AI tools (MCP): one tool that holds several actions.
 *
 * An AI app such as Claude asks for approval tool by tool, so a long tool list
 * means many approvals. Related tools are therefore grouped into one tool per
 * thing the owner decides, picked by an action input. An action sits on one of
 * three sides, and that side is the only rule that decides its tool:
 *   - read:   changes nothing. The tool is marked read-only.
 *   - change: changes something and removes nothing.
 *   - delete: removes something. The tool is marked destructive and is kept
 *     apart from the change tool, because the AI app's approval is the only
 *     human check on a delete. Approving an edit must not approve a delete too.
 *
 * An action is written like a tool (label, description, input, required,
 * callback, changes, destructive) in the file that owns its body. The body knows
 * nothing about the grouping. The two-call confirmation of a delete works as
 * before: each body passes its own fixed name to mlsimport_mcp_confirm_or_preview()
 * and the action input is removed before the body runs, so a confirmation code
 * stays tied to that one action and its inputs.
 *
 * A JSON schema cannot say what each action requires or allows, so a grouped tool
 * requires only action and its merged inputs are widened where two actions differ.
 * mlsimport_mcp_group_run() then checks a call against its own action's rules.
 *
 * Public interface:
 *   mlsimport_mcp_action_side( $action )                     read, change or delete
 *   mlsimport_mcp_group_tool( $label, $side, $actions, $intro ) one grouped tool
 *   mlsimport_mcp_group_run( $actions, $input )              run the action a call names
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/includes/mcp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The side an action sits on.
 *
 * @param array $action The action.
 * @return string read, change or delete.
 */
function mlsimport_mcp_action_side( array $action ): string {
	if ( ! empty( $action['destructive'] ) ) {
		return 'delete';
	}
	return empty( $action['changes'] ) ? 'read' : 'change';
}

/**
 * Build one grouped tool from the actions on one side.
 *
 * Step by step:
 * 1. Keep the actions on this side.
 * 2. Write one description line per action, with the inputs it requires.
 * 3. Merge the inputs. An input shared by actions keeps the first description;
 *    when the actions allow different values it is widened (see below).
 * 4. Return the tool in the shape the tool list expects.
 *
 * @param string $label   The tool's label.
 * @param string $side    read, change or delete.
 * @param array  $actions Actions keyed by action name, any side.
 * @param string $intro   Optional first sentence of the description.
 * @return array<string, mixed> The tool.
 */
function mlsimport_mcp_group_tool( string $label, string $side, array $actions, string $intro = '' ): array {
	// Step 1: only this side.
	$own = array();
	foreach ( $actions as $name => $action ) {
		if ( $side === mlsimport_mcp_action_side( $action ) ) {
			$own[ $name ] = $action;
		}
	}

	// Step 2 + 3: the description lines and the merged inputs.
	$lines = array();
	$input = array();
	foreach ( $own as $name => $action ) {
		$needs   = empty( $action['required'] ) ? '' : ' Requires: ' . implode( ', ', $action['required'] ) . '.';
		$lines[] = 'Action ' . $name . ': ' . $action['description'] . $needs;
		$input   = mlsimport_mcp_group_merge_inputs( $input, $action['input'] );
	}

	// Step 4: the tool. Its body runs only the actions of this side.
	return array(
		'label'       => $label,
		'description' => trim( $intro . ' Set action to one of the following. ' . implode( ' ', $lines ) ),
		'input'       => array(
			'action' => array(
				'type'        => 'string',
				'enum'        => array_keys( $own ),
				'description' => 'What to do. The description of this tool says which inputs each action requires.',
			),
		) + $input,
		'required'    => array( 'action' ),
		'callback'    => static function ( array $call ) use ( $own ) {
			return mlsimport_mcp_group_run( $own, $call );
		},
		'changes'     => 'read' !== $side,
		'destructive' => 'delete' === $side,
		'grouped'     => true,
	);
}

/**
 * Merge one action's inputs into the inputs of its grouped tool.
 *
 * When two actions give an input different rules (status allows scheduled on a
 * post but not on a page), the tool's schema must not refuse either of them, so
 * the limits are dropped here and mlsimport_mcp_group_run() applies the right one.
 *
 * @param array $merged The inputs so far.
 * @param array $inputs The inputs of the next action.
 * @return array The merged inputs.
 */
function mlsimport_mcp_group_merge_inputs( array $merged, array $inputs ): array {
	foreach ( $inputs as $name => $schema ) {
		if ( ! isset( $merged[ $name ] ) ) {
			$merged[ $name ] = $schema;
			continue;
		}
		$own   = array_diff_key( $schema, array( 'description' => 1 ) );
		$other = array_diff_key( $merged[ $name ], array( 'description' => 1 ) );
		if ( $own != $other ) { // phpcs:ignore Universal.Operators.StrictComparisons -- key order does not matter.
			unset( $merged[ $name ]['enum'], $merged[ $name ]['minimum'] );
		}
	}
	return $merged;
}

/**
 * Run the action a call names.
 *
 * Step by step:
 * 1. The action must be one of this tool's, so a read tool can never run a
 *    changing action and a change tool can never run a delete.
 * 2. The inputs that action requires must be there.
 * 3. Each input sent must follow that action's own rules.
 * 4. Run the body with its own inputs.
 *
 * @param array $actions The tool's actions, keyed by action name.
 * @param array $input   The action and its inputs.
 * @return mixed The action's answer, or the refusal.
 */
function mlsimport_mcp_group_run( array $actions, array $input ) {
	// Step 1: an action of this tool.
	$name = isset( $input['action'] ) && is_string( $input['action'] ) ? $input['action'] : '';
	if ( ! isset( $actions[ $name ] ) ) {
		return new WP_Error(
			'mlsimport_action_unknown',
			/* translators: %s: the action names. */
			sprintf( __( 'Set action to one of: %s.', 'mlsimport' ), implode( ', ', array_keys( $actions ) ) )
		);
	}

	// Step 2: the inputs this action requires.
	$missing = array_filter(
		$actions[ $name ]['required'],
		static function ( $required ) use ( $input ) {
			return ! isset( $input[ $required ] );
		}
	);
	if ( ! empty( $missing ) ) {
		return new WP_Error(
			'mlsimport_action_input_missing',
			/* translators: 1: the action name, 2: the missing input names. */
			sprintf( __( 'Action %1$s also needs: %2$s.', 'mlsimport' ), $name, implode( ', ', $missing ) )
		);
	}

	// Step 3: this action's own rules for each input it was sent.
	foreach ( $actions[ $name ]['input'] as $key => $schema ) {
		if ( isset( $input[ $key ] ) ) {
			$valid = rest_validate_value_from_schema( $input[ $key ], $schema, $key );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
	}

	// Step 4: the body, which knows nothing about the grouping.
	unset( $input['action'] );
	return call_user_func( $actions[ $name ]['callback'], $input );
}
