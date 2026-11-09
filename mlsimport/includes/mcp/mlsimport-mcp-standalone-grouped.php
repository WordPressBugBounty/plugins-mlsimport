<?php
/**
 * AI tools (MCP), standalone mode: the tools an AI app sees for standalone sites.
 *
 * Twenty-seven actions grouped into seven tools (see mlsimport-mcp-tool-groups.php):
 *   - listings-read, listings-change: the listings.
 *   - people-read, people-change: agents and saved searches.
 *   - design-read, design-change: design settings, category terms, pages and page blocks.
 *   - standalone-delete: every delete of the three areas, in one tool, so the owner
 *     can keep approving deletes one by one while allowing everything else.
 *
 * Each action keeps its description, inputs and body in the file named below.
 *
 * Public interface:
 *   mlsimport_mcp_standalone_grouped_tools()   the seven tools, for the tool list
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/includes/mcp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The seven standalone tools, as the tool list expects them.
 *
 * @return array<string, array<string, mixed>> Tools keyed by tool name.
 */
function mlsimport_mcp_standalone_grouped_tools(): array {
	$listings = mlsimport_mcp_standalone_listing_actions()
		+ mlsimport_mcp_standalone_listing_edit_actions()
		+ mlsimport_mcp_standalone_listing_delete_actions();
	$people   = mlsimport_mcp_standalone_people_actions()
		+ mlsimport_mcp_standalone_people_write_actions()
		+ mlsimport_mcp_saved_search_actions();
	$design   = mlsimport_mcp_standalone_site_actions()
		+ mlsimport_mcp_standalone_page_actions()
		+ mlsimport_mcp_standalone_page_edit_actions();

	return array(
		'listings-read'     => mlsimport_mcp_group_tool( 'Read listings', 'read', $listings ),
		'listings-change'   => mlsimport_mcp_group_tool( 'Change listings', 'change', $listings ),
		'people-read'       => mlsimport_mcp_group_tool( 'Read agents and saved searches', 'read', $people ),
		'people-change'     => mlsimport_mcp_group_tool( 'Change agents and saved searches', 'change', $people ),
		'design-read'       => mlsimport_mcp_group_tool( 'Read design settings, terms and page blocks', 'read', $design ),
		'design-change'     => mlsimport_mcp_group_tool( 'Change design settings, terms and pages', 'change', $design ),
		'standalone-delete' => mlsimport_mcp_group_tool( 'Delete listings, agents, saved searches and page blocks', 'delete', $listings + $people + $design ),
	);
}
