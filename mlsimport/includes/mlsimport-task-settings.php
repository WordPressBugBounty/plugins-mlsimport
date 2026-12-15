<?php
/**
 * Import Task settings: the one function that stores them.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * An Import Task (post type mlsimport_item) keeps its settings as post meta:
 * how many listings to import, the title format, the price range, the filters
 * (cities, counties, statuses, property types, postal codes ...) and the
 * hourly auto-sync switch. Two callers store them and both use this file, so
 * there is one save path:
 *
 *   - the Import Task editor: Mlsimport_Admin::mlsimport_item_product_save_metaboxes()
 *     checks the request (autosave, nonce, edit rights) and passes $_POST;
 *   - the AI tool update-task (includes/mcp/mlsimport-mcp-task-write.php)
 *     passes an array of the same shape.
 *
 * The code was moved here from the editor's save handler unchanged.
 *
 * Public interface:
 *   mlsimport_task_setting_keys()                  the meta keys a save may write
 *   mlsimport_task_blank_keys()                    the keys cleared when not sent
 *   mlsimport_task_save_settings( $id, $posted )   store the settings
 *   mlsimport_task_import_statuses( $saved )       the statuses the import uses
 *   mlsimport_task_extra_values( $saved )          the hand-typed cities / counties
 *   mlsimport_task_price_range( $min, $max )       the price range sent to the MLS
 *   mlsimport_task_price_fields( $id )             the price inputs the editor shows
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every Import Task meta key a settings save may write.
 *
 * A filter "X" of the task form is stored under 'mlsimport_item_x' and, for
 * the filters that offer "Select All", its flag under 'mlsimport_item_x_check'.
 *
 * @return string[]
 */
function mlsimport_task_setting_keys(): array {
	return array(
		'mlsimport_item_how_many',
		'mlsimport_item_title_format',
		'mlsimport_item_agent',
		'mlsimport_item_use_mls_agent',
		'mlsimport_item_one_term_per_value',
		'mlsimport_item_property_status',
		'mlsimport_item_property_user',
		'mlsimport_item_min_price',
		'mlsimport_item_max_price',
		'mlsimport_item_city_check',
		'mlsimport_item_city',
		'mlsimport_item_city[]',
		'mlsimport_item_countyorparish_check',
		'mlsimport_item_countyorparish',
		'mlsimport_item_country_check',
		'mlsimport_item_country',
		'mlsimport_item_mlsstatus_check',
		'mlsimport_item_mlsstatus',
		'mlsimport_item_propertysubtype_check',
		'mlsimport_item_propertysubtype',
		'mlsimport_item_propertytype_check',
		'mlsimport_item_propertytype',
		'mlsimport_item_standardstatus_check',
		'mlsimport_item_standardstatus',
		'mlsimport_item_standardstatusprotect_check',
		'mlsimport_item_standardstatusprotect',
		'mlsimport_item_internetentirelistingdisplayyn',
		'mlsimport_item_internetaddressdisplayyn',
		'mlsimport_item_stat_cron',
		'mlsimport_item_listagentkey',
		'mlsimport_item_listagentmlsid',
		'mlsimport_item_buyeragentmlsid',
		'mlsimport_item_listofficekey',
		'mlsimport_item_postalcode',
		'mlsimport_item_listofficemlsid',
		'mlsimport_item_listingid',
		'mlsimport_item_listingkey',
		'mlsimport_item_extracity',
		'mlsimport_item_extracounty',
		'mlsimport_item_exclude_listofficemlsid',
		'mlsimport_item_exclude_listofficekey',
		'mlsimport_item_exclude_listagentmlsid',
		'mlsimport_item_exclude_listagentkey',
		'mlsimport_item_customparameters',
		'mlsimport_item_mlsareamajor',
		'mlsimport_item_subdivisionname',
	);
}

/**
 * The keys that are reset to '' when a save does not send them.
 *
 * A browser sends nothing for an empty multi-select or an unticked checkbox,
 * so "not sent" means "cleared" for these keys.
 *
 * @return string[]
 */
function mlsimport_task_blank_keys(): array {
	return array(
		'mlsimport_item_use_mls_agent',
		'mlsimport_item_one_term_per_value',
		'mlsimport_item_standardstatus',
		'mlsimport_item_standardstatusprotect',
		'mlsimport_item_city',
		'mlsimport_item_countyorparish',
		'mlsimport_item_country',
		'mlsimport_item_propertysubtype',
		'mlsimport_item_propertytype',
		'mlsimport_item_listingid',
		'mlsimport_item_listingkey',
		'mlsimport_item_customparameters',
		'mlsimport_item_mlsareamajor',
		'mlsimport_item_subdivisionname',
	);
}

/**
 * Store the settings of one Import Task.
 *
 * The caller has already decided that the save is allowed (the editor checks
 * the nonce and edit rights; an AI tool checks the administrator capability).
 *
 * Step by step:
 * 1. Connection binding (#277): stamp the task's MLS once, at creation. The
 *    helper is immutable for a bound task, so a sent value can never re-bind
 *    it; that is why the MLS id is not one of the generic keys below.
 * 2. Store each setting that was sent, sanitized (arrays recursively).
 * 3. Reset to '' every "blank key" that was not sent, so a cleared selection
 *    really clears.
 * 4. Status is the one filter that must never end up empty: the stored listing
 *    writer accepts a listing only when its status is in this list, so an
 *    empty list skips every listing (and deletes the stored ones) while the
 *    run still reports them as saved. The editor shows Active when nothing is
 *    saved, so an empty selection (key not sent, or sent empty) is stored as
 *    Active: what the screen shows is what the writer reads.
 *
 * @param int   $post_id Import Task post id.
 * @param array $posted  The settings, keyed like the task form's fields
 *                       ('mlsimport_item_city' => array( ... ), ...).
 * @return void
 */
function mlsimport_task_save_settings( int $post_id, array $posted ): void {
	// Step 1: bind the task to its MLS Connection (first save only).
	mlsimport_bind_task_connection(
		$post_id,
		isset( $posted['mlsimport_item_mls_id'] ) ? (int) $posted['mlsimport_item_mls_id'] : 0
	);

	// Step 2: store each sent key (recursively sanitized; key sanitized too).
	foreach ( mlsimport_task_setting_keys() as $key ) {
		if ( isset( $posted[ $key ] ) ) {
			update_post_meta( $post_id, sanitize_key( $key ), mlsimport_sanitize_multi_dimensional_array( $posted[ $key ] ) );
		}
	}

	// Step 3: reset every blank key that was not sent.
	foreach ( mlsimport_task_blank_keys() as $key ) {
		if ( ! isset( $posted[ $key ] ) ) {
			update_post_meta( $post_id, $key, '' );
		}
	}

	// Step 4: an empty Status selection is stored as Active (see above).
	if ( empty( $posted['mlsimport_item_standardstatus'] ) ) {
		update_post_meta( $post_id, 'mlsimport_item_standardstatus', array( 'Active' ) );
	}
}

/**
 * The statuses an Import Task imports, read from its saved "Listing status".
 *
 * Step 4 of the save above stores Active for an empty selection, but only
 * when a task is SAVED. A task saved before 7.2.6 can still hold '' or a
 * plain string, and an empty list made the import delete every stored
 * listing it received (issue #412). The import therefore reads the saved
 * value the way the task editor shows it.
 *
 * Step by step:
 * 1. Cast to a list: a plain string becomes a one-item list; '' and null
 *    become an empty list.
 * 2. Drop blank entries (a list like array( '' )).
 * 3. Nothing left: use Active, the status the editor shows when nothing is
 *    saved. Otherwise keep the list as saved, re-indexed.
 *
 * @param mixed $saved The stored mlsimport_item_standardstatus value.
 * @return string[] The statuses the import accepts (never empty).
 */
function mlsimport_task_import_statuses( $saved ): array {
	// Steps 1 and 2: list form, without blank entries.
	$statuses = array_values( array_filter( (array) $saved, 'strlen' ) );

	// Step 3: never an empty list.
	return empty( $statuses ) ? array( 'Active' ) : $statuses;
}

/**
 * The names typed by hand in an "extra" filter (extra cities, extra counties).
 *
 * The field is free text, comma separated, and people type a space after the
 * comma: "Miami, Tampa". The space used to stay in the name (" Tampa"), which
 * no MLS record matches, so only the first name returned listings.
 *
 * Step by step:
 * 1. Split the text on commas.
 * 2. Trim the spaces around every name.
 * 3. Drop empty names (a trailing or doubled comma).
 *
 * @param mixed $saved The stored free text (mlsimport_item_extracity / _extracounty).
 * @return string[] Clean names, in the order typed; empty when nothing was typed.
 */
function mlsimport_task_extra_values( $saved ): array {
	// Steps 1 and 2: one trimmed name per comma-separated part.
	$names = array_map( 'trim', explode( ',', is_scalar( $saved ) ? (string) $saved : '' ) );

	// Step 3: without the empty parts, re-indexed.
	return array_values( array_filter( $names, 'strlen' ) );
}

/**
 * The price range an Import Task sends to the MLS, from its two saved prices.
 *
 * Three things used to go wrong with the saved prices:
 *   - a task whose range nobody touched was saved as 0 to 10,000,000 (the
 *     editor, the setup wizard and the AI tools all pre-fill it), so listings
 *     above ten million were silently left out;
 *   - a cleared range came back as 0 to 10,000,000 on the next save;
 *   - "1,000,000" was read as 1.
 *
 * Step by step:
 * 1. Read each price as a number; thousands separators are allowed, blank or
 *    unreadable text is 0.
 * 2. A maximum of 0 means "no upper limit".
 * 3. No minimum together with no maximum, or with the pre-filled 10,000,000,
 *    is not a range the user chose: return an empty array (no price limit).
 * 4. Otherwise return both bounds. The SaaS needs two numbers, so "no upper
 *    limit" is sent as a ceiling no listing reaches.
 *
 * @param mixed $saved_min The stored mlsimport_item_min_price.
 * @param mixed $saved_max The stored mlsimport_item_max_price.
 * @return array<string, float> array() for no limit, else
 *                              array( 'list_price_min' => x, 'list_price_max' => y ).
 */
function mlsimport_task_price_range( $saved_min, $saved_max ): array {
	// Step 1: plain numbers ("1,000,000" -> 1000000). Everything except
	// digits and the decimal point is dropped; what is left must be a number.
	$number = static function ( $value ): float {
		$digits = preg_replace( '/[^0-9.]/', '', is_scalar( $value ) ? (string) $value : '' );
		return is_numeric( $digits ) ? (float) $digits : 0.0;
	};
	$minimum = $number( $saved_min );
	$maximum = $number( $saved_max );

	// Steps 2 and 3: nothing chosen, or only the pre-filled default.
	if ( $minimum <= 0 && ( $maximum <= 0 || 10000000.0 === $maximum ) ) {
		return array();
	}

	// Step 4: both bounds, with a ceiling standing in for "no upper limit".
	return array(
		'list_price_min' => $minimum,
		'list_price_max' => $maximum > 0 ? $maximum : 999999999999.0,
	);
}

/**
 * The two price inputs of the Import Task editor, as the text they show.
 *
 * The editor shows exactly the range that mlsimport_task_price_range() sends:
 * blank inputs when no price limit is sent, plain numbers otherwise, and a
 * blank maximum when there is no upper limit.
 *
 * @param int $task_id Import Task post id.
 * @return array{min:string, max:string} Input values.
 */
function mlsimport_task_price_fields( int $task_id ): array {
	$range = mlsimport_task_price_range(
		get_post_meta( $task_id, 'mlsimport_item_min_price', true ),
		get_post_meta( $task_id, 'mlsimport_item_max_price', true )
	);
	// No limit is sent: both inputs are blank.
	if ( empty( $range ) ) {
		return array( 'min' => '', 'max' => '' );
	}

	return array(
		'min' => (string) $range['list_price_min'],
		'max' => $range['list_price_max'] < 999999999999.0 ? (string) $range['list_price_max'] : '',
	);
}
