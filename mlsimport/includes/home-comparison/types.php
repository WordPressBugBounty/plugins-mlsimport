<?php
/**
 * Home Comparison property types: one short plain list that works on every MLS.
 *
 * MLS type lists are long, differ per feed and mix homes with land, parking and
 * commercial values, so homeowners never see them. They pick one plain choice
 * (House, Condo, Townhouse, Multi-family, Manufactured / Mobile) and this file
 * translates it for the selected MLS:
 *
 *   - mlsimport_home_comparison_classify()     one MLS value => choice, or ''.
 *   - mlsimport_home_comparison_type_values()  the saved MLS values behind each choice.
 *   - mlsimport_home_comparison_types()        the choices this MLS can offer.
 *   - mlsimport_home_comparison_type_labels()  choice => the words people read.
 *
 * Which MLS field holds the type comes from the adapter's home_comparison_rules():
 * REALTOR.ca uses StructureType, because its PropertySubType "Single Family" covers
 * both houses and apartments. No per-MLS setup is needed, so a new MLS works at once.
 *
 * @package Mlsimport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plain choices, in the order the form shows them.
 *
 * @return array<string,string> Choice => label.
 */
function mlsimport_home_comparison_type_labels(): array {
	return array(
		'house'        => __( 'House', 'mlsimport' ),
		'condo'        => __( 'Condo', 'mlsimport' ),
		'townhouse'    => __( 'Townhouse', 'mlsimport' ),
		'multi_family' => __( 'Multi-family', 'mlsimport' ),
		'manufactured' => __( 'Manufactured / Mobile', 'mlsimport' ),
	);
}

/**
 * Decide which plain choice one MLS value belongs to.
 *
 * Step by step:
 *   1. Lower-case the value and keep only letters, so "Single Family Residence",
 *      "SingleFamilyResidence" and "single-family residence" read the same.
 *   2. Refuse anything that is not a home: "Vacant Land Condo", "Commercial
 *      Apartment" and "Warehouse" contain home words but are not homes.
 *   3. Try the choices from most to least specific, first match wins: "Condo
 *      Townhouse" is a townhouse, "Detached Condo" is a condo, and only what is
 *      left over can be a house.
 *
 * @param string $value MLS type value.
 * @return string Choice key, or '' when the value is not offered.
 */
function mlsimport_home_comparison_classify( string $value ): string {
	// Step 1: letters only.
	$text = preg_replace( '/[^a-z]/', '', strtolower( $value ) );

	// Step 2: never a home.
	foreach ( array( 'commercial', 'land', 'residential', 'warehouse', 'parking', 'office', 'retail', 'rooming' ) as $word ) {
		if ( false !== strpos( $text, $word ) ) {
			return '';
		}
	}

	// Step 3: most specific first; House stays last because "house" is the widest word.
	$choices = array(
		'townhouse'    => array( 'townhouse', 'townhome' ),
		'multi_family' => array( 'duplex', 'triplex', 'fourplex', 'quadruplex', 'quintuplex', 'multiplex', 'multifamily', 'twoapartment' ),
		'condo'        => array( 'condo', 'apartment', 'coop', 'coownership' ),
		'manufactured' => array( 'manufactured', 'mobile', 'modular' ),
		'house'        => array( 'singlefamily', 'detached', 'link', 'house', 'villa', 'patiohome', 'gardenhome' ),
	);
	foreach ( $choices as $choice => $words ) {
		foreach ( $words as $word ) {
			if ( false !== strpos( $text, $word ) ) {
				return $choice;
			}
		}
	}
	return '';
}

/**
 * The saved MLS values behind each choice, for the selected MLS.
 *
 * Step by step:
 *   1. Ask the MLS adapter which saved list holds the type.
 *   2. Read that list. Its keys are what the MLS filter expects; the labels are
 *      only classified as well because a key can be a code.
 *   3. Group the keys by choice; a value that belongs to no choice is dropped.
 *
 * @param int $mls_id MLS connection id.
 * @return array<string,string[]> Choice => MLS values, only choices with a match.
 */
function mlsimport_home_comparison_type_values( int $mls_id ): array {
	// Step 1: the adapter names the field.
	$connection = Mlsimport_Connections::get( $mls_id );
	if ( ! $connection ) {
		return array();
	}
	$rules = Mlsimport_Provider_Family::adapter( $connection['provider_type'], $mls_id )->home_comparison_rules();

	// Step 2: the saved list, which may be stored as JSON.
	$enums = mlsimport_get_connection_option( 'mlsimport_mls_metadata_mls_enums', array(), $mls_id );
	$enums = is_string( $enums ) ? json_decode( $enums, true ) : $enums;
	$list  = (array) ( $enums['global_array']['PropertyEnums'][ $rules['type_field'] ] ?? array() );

	// Step 3: group by choice.
	$values = array();
	foreach ( $list as $key => $label ) {
		$choice = mlsimport_home_comparison_classify( (string) $key );
		if ( '' === $choice ) {
			$choice = mlsimport_home_comparison_classify( mlsimport_enum_option_label( $key, $list ) );
		}
		if ( '' !== $choice ) {
			$values[ $choice ][] = (string) $key;
		}
	}
	return $values;
}

/**
 * The choices this MLS can offer. Empty means the form hides Property type and
 * compares on bedrooms, size and location only, so the form never dead-ends.
 *
 * @param int $mls_id MLS connection id.
 * @return array<string,string> Choice => label, in display order.
 */
function mlsimport_home_comparison_types( int $mls_id ): array {
	$choices = array_intersect_key( mlsimport_home_comparison_type_labels(), mlsimport_home_comparison_type_values( $mls_id ) );

	/**
	 * Filter the property type choices offered on the Home Comparison form.
	 *
	 * @param array $choices Choice => label.
	 * @param int   $mls_id  MLS connection id.
	 */
	return (array) apply_filters( 'mlsimport_home_comparison_types', $choices, $mls_id );
}
