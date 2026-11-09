<?php
/**
 * AI tools (MCP), Elementor sites: the tools an AI app sees for Elementor.
 *
 * Eight actions grouped into three tools (see mlsimport-mcp-tool-groups.php):
 *   - elementor-read: page, controls.
 *   - elementor-change: add, update, move, page_settings, regenerate_css.
 *   - elementor-delete: remove.
 *
 * Each action keeps its description, inputs and body in the other
 * mlsimport-mcp-elementor-*.php files.
 *
 * Public interface:
 *   mlsimport_mcp_elementor_actions()         every action, keyed by action name
 *   mlsimport_mcp_elementor_grouped_tools()   the three tools, for the tool list
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/includes/mcp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every Elementor action, from the files that own them.
 *
 * @return array<string, array<string, mixed>> Actions keyed by action name.
 */
function mlsimport_mcp_elementor_actions(): array {
	return mlsimport_mcp_elementor_read_actions()
		+ mlsimport_mcp_elementor_controls_actions()
		+ mlsimport_mcp_elementor_add_actions()
		+ mlsimport_mcp_elementor_edit_actions()
		+ mlsimport_mcp_elementor_page_actions();
}

/**
 * The three Elementor tools, as the tool list expects them.
 *
 * @return array<string, array<string, mixed>> Tools keyed by tool name.
 */
function mlsimport_mcp_elementor_grouped_tools(): array {
	$actions = mlsimport_mcp_elementor_actions();
	$intro   = 'Works on any Elementor element or widget.';
	return array(
		'elementor-read'   => mlsimport_mcp_group_tool( 'Read Elementor pages', 'read', $actions, $intro ),
		'elementor-change' => mlsimport_mcp_group_tool( 'Change Elementor pages', 'change', $actions, $intro ),
		'elementor-delete' => mlsimport_mcp_group_tool( 'Remove elements from Elementor pages', 'delete', $actions, $intro ),
	);
}
