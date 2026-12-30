<?php
/**
 * Prepare selected RESO fields for one Stored Listing Write.
 *
 * This implementation owns the rules formerly copied across theme adapters:
 * selection, scalar/array normalization, Rooms formatting, custom post-meta and
 * taxonomy mapping, labels, administrator visibility, and configured ordering.
 * It performs no WordPress writes; the listing module passes its projection to
 * the persistence boundary and the active theme adapter.
 * Private agent-only fields are excluded even when old selections or custom
 * mappings still enable them. SaaS-produced backend meta is a separate path.
 *
 * @package MLSImport
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/mlsimport-agent-only-fields.php';

/**
 * Convert raw extra_meta into common and theme-specific persistence groups.
 */
final class Mlsimport_Stored_Listing_Fields {

	/**
	 * Prepare every enabled extra_meta field in one ordered pass.
	 *
	 * Mapped values leave the adapter seam as common post meta or taxonomy data.
	 * Unmapped values retain their display label, administrator flag, and order
	 * so the adapter can store only its genuine repeater/custom-field variation.
	 *
	 * @param array<string, mixed> $property      Incoming raw MLS property.
	 * @param array<string, mixed> $configuration Active Field Configuration.
	 * @param bool                 $one_term_per_value Task option "One Features term per
	 *                                                 value" (issue #434, default off).
	 * @return array<string, array<mixed>> Common and adapter field groups.
	 */
	public function prepare( array $property, array $configuration, bool $one_term_per_value = false ): array {
		$result = array(
			'post_meta'    => array(),
			'taxonomies'   => array(),
			'theme_fields' => array(),
		);
		$extra = is_array( $property['extra_meta'] ?? null ) ? $property['extra_meta'] : array();
		$selected = is_array( $configuration['mls-fields'] ?? null )
			? $configuration['mls-fields']
			: array();
		$postmeta_map = is_array( $configuration['mls-fields-map-postmeta'] ?? null )
			? $configuration['mls-fields-map-postmeta']
			: array();
		$taxonomy_map = is_array( $configuration['mls-fields-map-taxonomy'] ?? null )
			? $configuration['mls-fields-map-taxonomy']
			: array();
		$labels = is_array( $configuration['mls-fields-label'] ?? null )
			? $configuration['mls-fields-label']
			: array();
		$admin = is_array( $configuration['mls-fields-admin'] ?? null )
			? $configuration['mls-fields-admin']
			: array();
		$order = $this->order_map( $configuration['field_order'] ?? array() );
		$private_fields = mlsimport_agent_only_fields();

		foreach ( $extra as $field => $raw_value ) {
			$field = (string) $field;
			// Apply privacy before either a custom destination or theme extra field.
			if ( in_array( $field, $private_fields, true ) || 1 !== (int) ( $selected[ $field ] ?? 0 ) ) {
				continue;
			}

			// Rooms has one cross-theme string format and one stable common key.
			if ( 'Rooms' === $field && is_array( $raw_value ) ) {
				$rooms = $this->format_rooms( $raw_value );
				if ( '' !== $rooms ) {
					$result['post_meta']['rooms'] = $rooms;
				}
				continue;
			}

			$value = $this->normalize_value( $raw_value );
			$postmeta_key = trim( (string) ( $postmeta_map[ $field ] ?? '' ) );
			if ( '' !== $postmeta_key ) {
				$result['post_meta'][ $postmeta_key ] = $value;
				continue;
			}

			$taxonomy = trim( (string) ( $taxonomy_map[ $field ] ?? '' ) );
			if ( '' !== $taxonomy && $one_term_per_value ) {
				// Option on (issue #434): split the joined value on commas into
				// one clean term per value - no field-label prefix, trimmed,
				// duplicates dropped (also across fields of the same taxonomy).
				// Array values keep their elements whole ("Elevator, Passenger" is
				// one value); only a comma-delimited string is split.
				$pieces = is_array( $raw_value ) ? array_map( 'strval', array_values( $raw_value ) ) : explode( ',', $value );
				foreach ( $pieces as $part ) {
					$part = trim( $part );
					if ( '' !== $part && ! in_array( $part, $result['taxonomies'][ $taxonomy ] ?? array(), true ) ) {
						$result['taxonomies'][ $taxonomy ][] = $part;
					}
				}
				continue;
			}
			if ( '' !== $taxonomy ) {
				$label = trim( (string) ( $labels[ $field ] ?? '' ) );
				if ( 'none' === strtolower( $label ) ) {
					$label = '';
				}
				$term  = trim( $label . ' ' . $value );
				// Several fields can be mapped to the same taxonomy (View and
				// WaterView, for example): every one adds its term. Assigning
				// here kept only the last field's term.
				if ( '' !== $term ) {
					$result['taxonomies'][ $taxonomy ][] = $term;
				}
				continue;
			}

			$result['theme_fields'][] = array(
				'field' => $field,
				'label' => '' !== trim( (string) ( $labels[ $field ] ?? '' ) )
					? trim( (string) $labels[ $field ] )
					: $field,
				'value' => $value,
				'admin' => 1 === (int) ( $admin[ $field ] ?? 0 ),
				'order' => $order[ $field ] ?? PHP_INT_MAX,
			);
		}

		usort(
			$result['theme_fields'],
			static function ( array $left, array $right ): int {
				$order_compare = (int) $left['order'] <=> (int) $right['order'];
				return 0 !== $order_compare ? $order_compare : strcmp( $left['field'], $right['field'] );
			}
		);
		return $result;
	}

	/**
	 * Leave out the ready-made taxonomy terms of the fields the owner unticked.
	 *
	 * The service turns theme fields (City, CityRegion, PropertyType, features)
	 * into taxonomy terms itself, so prepare() never sees them and their
	 * "Import it?" tick had no effect (issue #440). `taxonomy_fields` names the
	 * MLS field of every term: { taxonomy: { field: terms } }.
	 *
	 * Step by step:
	 * 1. Walk every taxonomy and every field that filled it.
	 * 2. Skip the field when its tick is off. Two cases are kept: StandardStatus,
	 *    because reconciliation reads the listing's status from its term, and a
	 *    field with no row in the settings (City on Centris, which names it
	 *    CityOrTownshipKey), because nobody could have unticked it.
	 * 3. Rebuild the `taxonomies` block from the fields that are left.
	 *
	 * @param array<string, mixed> $property      Incoming raw MLS property.
	 * @param array<string, mixed> $configuration Active Field Configuration.
	 * @return array<string, mixed> The property with only the allowed terms.
	 */
	public function remove_unticked_terms( array $property, array $configuration ): array {
		// An older service names no sources: nothing can be told apart.
		if ( ! is_array( $property['taxonomy_fields'] ?? null ) ) {
			return $property;
		}
		$selected   = (array) ( $configuration['mls-fields'] ?? array() );
		$taxonomies = array();
		foreach ( $property['taxonomy_fields'] as $taxonomy => $fields ) {
			foreach ( (array) $fields as $field => $terms ) {
				if ( 'StandardStatus' !== $field && 1 !== (int) ( $selected[ $field ] ?? 1 ) ) {
					continue;
				}
				$taxonomies[ $taxonomy ] = array_merge( $taxonomies[ $taxonomy ] ?? array(), array_values( (array) $terms ) );
			}
		}
		$property['taxonomies'] = $taxonomies;
		return $property;
	}

	/**
	 * Normalize scalar, list, and nested-array values to one stored string.
	 *
	 * @param mixed $value Raw RESO field value.
	 * @return string Trimmed single-line value with normalized comma spacing.
	 */
	public function normalize_value( $value ): string {
		if ( ! is_array( $value ) ) {
			return (string) preg_replace( '/\s*,\s*/', ', ', trim( (string) $value ) );
		}

		$parts = array();
		foreach ( $value as $part ) {
			if ( is_array( $part ) ) {
				$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $part ) : json_encode( $part );
				if ( false !== $encoded && null !== $encoded ) {
					$parts[] = $encoded;
				}
				continue;
			}
			$part = trim( (string) $part );
			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}
		return implode( ', ', $parts );
	}

	/**
	 * Format RESO Rooms as readable pipe-separated summaries.
	 *
	 * @param array<int, mixed> $rooms Raw RESO Rooms collection.
	 * @return string Formatted rooms, or an empty string when no row is usable.
	 */
	private function format_rooms( array $rooms ): string {
		$formatted = array();
		foreach ( $rooms as $room ) {
			if ( ! is_array( $room ) ) {
				continue;
			}
			$type = trim( (string) ( $room['RoomType'] ?? '' ) );
			if ( '' === $type ) {
				continue;
			}
			$details = array();
			$level   = trim( (string) ( $room['RoomLevel'] ?? '' ) );
			if ( '' !== $level ) {
				$details[] = $level;
			}
			$length = trim( (string) ( $room['RoomLength'] ?? '' ) );
			$width  = trim( (string) ( $room['RoomWidth'] ?? '' ) );
			$units  = trim( (string) ( $room['RoomLengthWidthUnits'] ?? '' ) );
			$size   = '' !== $length && '' !== $width ? $length . ' x ' . $width : $length . $width;
			// Some feeds (REALTOR.ca DDF) leave RoomLength/RoomWidth empty and
			// send the size only as one ready-made string in RoomDimensions,
			// e.g. "14.00 Ft x 18.17 Ft". It already carries its own units, so
			// it is used as is and RoomLengthWidthUnits is not appended.
			$dimensions = trim( (string) ( $room['RoomDimensions'] ?? '' ) );
			if ( '' === $size && '' !== $dimensions ) {
				$details[] = $dimensions;
			} elseif ( '' !== $size ) {
				$details[] = trim( $size . ' ' . $units );
			} elseif ( '' !== $units ) {
				$details[] = $units;
			}
			$formatted[] = $type . ( empty( $details ) ? '' : ': ' . implode( ', ', $details ) );
		}
		return implode( ' | ', $formatted );
	}

	/**
	 * Accept both ordered field-name lists and older field=>position maps.
	 *
	 * @param mixed $saved_order Field Configuration order value.
	 * @return array<string, int> Field name to zero-based order.
	 */
	private function order_map( $saved_order ): array {
		if ( ! is_array( $saved_order ) ) {
			return array();
		}
		$map = array();
		foreach ( $saved_order as $key => $value ) {
			if ( is_int( $key ) ) {
				$map[ (string) $value ] = $key;
			} else {
				$map[ (string) $key ] = (int) $value;
			}
		}
		return $map;
	}
}
