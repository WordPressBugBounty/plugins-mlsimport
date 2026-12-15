<?php
/**
 * Administrator-only capabilities for MLSImport's own post types (#426).
 *
 * WordPress gives a post type registered without a capability_type the core
 * blog-post capabilities, so Contributors, Authors and Editors can write to it.
 * MLSImport's business data (listings, agents, saved searches) is
 * administrator-only, like every other MLSImport admin surface. Each of those
 * post types is therefore registered with its own capability_type and
 * map_meta_cap, and this file grants the resulting primitive capabilities to
 * the administrator role and to nobody else.
 *
 * The grant runs on every init, right after the post type registers, not only
 * on activation: an updated site never re-runs activation, and without the
 * grant its administrators would lose the menus. add_cap() writes the roles
 * option, so the grant only writes when a capability is actually missing.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Grant a registered post type's primitive capabilities to administrators.
 *
 * Step 1 - read the post type's resolved capability map (WordPress built it
 *          from capability_type at registration).
 * Step 2 - skip the meta caps (edit_post/read_post/delete_post: map_meta_cap
 *          turns them into primitives at check time), the shared 'read', and
 *          the 'do_not_allow' sentinel.
 * Step 3 - add every remaining primitive the administrator role lacks.
 *
 * @param string $post_type Registered post type slug.
 * @return void
 */
function mlsimport_grant_admin_post_type_caps( string $post_type ): void {
	$role   = get_role( 'administrator' );
	$object = get_post_type_object( $post_type );
	if ( ! $role || ! $object ) {
		return;
	}

	$meta_caps = array( 'edit_post', 'read_post', 'delete_post' );
	foreach ( (array) $object->cap as $core_cap => $capability ) {
		// 'do_not_allow' is WordPress's "nobody" sentinel (saved searches use it
		// for create_posts); it must never become a granted role capability.
		if ( in_array( $core_cap, $meta_caps, true ) || in_array( $capability, array( 'read', 'do_not_allow' ), true ) ) {
			continue;
		}
		if ( ! $role->has_cap( $capability ) ) {
			$role->add_cap( $capability );
		}
	}
}
