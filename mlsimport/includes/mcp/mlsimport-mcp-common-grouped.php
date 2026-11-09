<?php
/**
 * AI tools (MCP), every site: the tools an AI app sees on any site.
 *
 * Seventy-seven actions grouped into twelve tools (see mlsimport-mcp-tool-groups.php):
 *   - mls-read, mls-change: the MLSImport account, MLS connections, field mapping.
 *   - import-read, import-change: import tasks, imports, duplicates, history, logs.
 *   - settings-read, settings-change: notifications, plugin tools, requested reports.
 *   - mlsimport-delete: deletes of MLS data, tasks, connections and settings.
 *   - site-read: menus, pages, posts, media, site identity, custom CSS.
 *   - menus-change, content-change, appearance-change: three change tools, because
 *     one tool with all 13 actions would be the hardest for an AI to choose from.
 *   - site-delete: deletes of menus, menu items, pages and posts.
 *
 * Each action keeps its description, inputs and body in the file that owns it.
 * The table below says only which tool holds which action. Its side must match
 * the action's flags, because mlsimport_mcp_group_tool() keeps only that side.
 *
 * Public interface:
 *   mlsimport_mcp_common_actions()         every every-site action, keyed by action name
 *   mlsimport_mcp_common_grouped_tools()   the twelve tools, for the tool list
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/includes/mcp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every every-site action, from the files that own them.
 *
 * @return array<string, array<string, mixed>> Actions keyed by action name.
 */
function mlsimport_mcp_common_actions(): array {
	return array()
		+ mlsimport_mcp_account_actions()
		+ mlsimport_mcp_connection_actions()
		+ mlsimport_mcp_connection_manage_actions()
		+ mlsimport_mcp_mapping_actions()
		+ mlsimport_mcp_task_actions()
		+ mlsimport_mcp_task_read_actions()
		+ mlsimport_mcp_task_write_actions()
		+ mlsimport_mcp_import_actions()
		+ mlsimport_mcp_import_control_actions()
		+ mlsimport_mcp_duplicates_actions()
		+ mlsimport_mcp_history_actions()
		+ mlsimport_mcp_event_actions()
		+ mlsimport_mcp_notification_actions()
		+ mlsimport_mcp_tools_tab_actions()
		+ mlsimport_mcp_site_actions()
		+ mlsimport_mcp_destructive_actions()
		+ mlsimport_mcp_menu_actions()
		+ mlsimport_mcp_menu_item_actions()
		+ mlsimport_mcp_menu_item_edit_actions()
		+ mlsimport_mcp_menu_delete_actions()
		+ mlsimport_mcp_menu_location_actions()
		+ mlsimport_mcp_page_actions()
		+ mlsimport_mcp_front_page_actions()
		+ mlsimport_mcp_page_delete_actions()
		+ mlsimport_mcp_media_actions()
		+ mlsimport_mcp_site_identity_actions()
		+ mlsimport_mcp_post_actions()
		+ mlsimport_mcp_post_manage_actions()
		+ mlsimport_mcp_custom_css_actions()
		+ mlsimport_mcp_home_comparison_actions()
		+ mlsimport_mcp_market_report_actions();
}

/**
 * The twelve every-site tools, as the tool list expects them.
 *
 * Step by step, for each row of the table (tool => label, side, action names):
 * 1. Pick the named actions.
 * 2. Build the grouped tool from them.
 *
 * @return array<string, array<string, mixed>> Tools keyed by tool name.
 */
function mlsimport_mcp_common_grouped_tools(): array {
	$actions = mlsimport_mcp_common_actions();
	$table   = array(
		'mls-read' => array( 'Read the MLS account, connections and field mapping', 'read', array( 'account-status', 'list-available-mls', 'mls-credential-fields', 'list-mls-connections', 'get-mls-connection', 'get-field-mapping', 'site-environment', 'onboarding-status' ) ),
		'mls-change' => array( 'Change the MLS account, connections and field mapping', 'change', array( 'account-connect', 'refresh-entitlements', 'add-mls-connection', 'edit-mls-connection-credentials', 'test-mls-connection', 'reorder-mls-connections', 'gather-metadata', 'change-field-mapping' ) ),
		'import-read' => array( 'Read import tasks, imports, duplicates, history and logs', 'read', array( 'list-filter-values', 'list-tasks', 'get-task', 'count-task-listings', 'import-status', 'list-duplicates', 'import-history', 'activity-summary', 'read-log', 'listing-changes', 'listing-history' ) ),
		'import-change' => array( 'Change import tasks and run imports', 'change', array( 'create-task', 'update-task', 'run-import', 'stop-import', 'revive-import', 'reevaluate-duplicates', 'run-test-import' ) ),
		'settings-read' => array( 'Read notifications and plugin tools', 'read', array( 'get-notification-settings', 'export-settings', 'get-tool-switches', 'list-delete-terms' ) ),
		'settings-change' => array( 'Change notifications and plugin tools, and request reports', 'change', array( 'update-notification-settings', 'update-notification-filter', 'send-digest-now', 'set-tool-switches', 'clear-cache', 'request-home-comparison', 'get-market-report' ) ),
		'mlsimport-delete' => array( 'Delete MLS data, tasks and settings', 'delete', array( 'account-disconnect', 'remove-mls-connection', 'clear-field-data', 'delete-task', 'delete-properties-by-term', 'import-settings' ) ),
		'site-read' => array( 'Read menus, pages, posts, media and site identity', 'read', array( 'list-menus', 'list-menu-locations', 'list-pages', 'get-reading-settings', 'list-media', 'get-site-identity', 'list-posts', 'list-categories', 'get-custom-css' ) ),
		'menus-change' => array( 'Change menus', 'change', array( 'create-menu', 'update-menu', 'add-menu-item', 'update-menu-item', 'assign-menu-location' ) ),
		'content-change' => array( 'Change pages, posts, categories and media', 'change', array( 'update-page', 'set-front-page', 'create-post', 'update-post', 'create-category', 'upload-media' ) ),
		'appearance-change' => array( 'Change the site identity and custom CSS', 'change', array( 'update-site-identity', 'update-custom-css' ) ),
		'site-delete' => array( 'Delete menus, pages and posts', 'delete', array( 'remove-menu-item', 'delete-menu', 'delete-page', 'delete-post' ) ),
	);

	$tools = array();
	foreach ( $table as $tool => $row ) {
		// Step 1 + 2: the named actions, as one tool.
		$tools[ $tool ] = mlsimport_mcp_group_tool( $row[0], $row[1], array_intersect_key( $actions, array_flip( $row[2] ) ) );
	}
	return $tools;
}
