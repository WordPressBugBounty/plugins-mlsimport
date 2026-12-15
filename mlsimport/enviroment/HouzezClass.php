<?php 
/**
 * Theme adapter: Houzez.
 *
 * One of the per-theme adapters in enviroment/. Maps RESO-standard MLS data
 * onto Houzez post meta (fave_* keys), its property/agent post types, gallery,
 * and the additional_features repeater. Shared field normalization and listing
 * persistence stay in Stored Listing Write. Remote-image display filters remain
 * here because their representation is specific to Houzez.
 *
 * @package MLSImport
 */
if ( ! defined( 'ABSPATH' ) ) {
	// Block direct web access — only load when WordPress is bootstrapped.
	exit; // Exit if accessed directly
}

/**
 * Persist genuine Houzez variation behind the Stored adapter seam.
 *
 * @author mlsimport
 */
class HouzezClass {


	/**
	 * Wire the filters that let remote MLS images render through Houzez/WP media.
	 */
	public function __construct() {
		// Enable support for remote MLS images in media JS and thumbnails
		// Inject remote URL + fake sizes into media-library JS payloads.
		add_filter( 'wp_prepare_attachment_for_js', [ $this, 'inject_remote_image_data' ], 20 );
		// Short-circuit image_downsize so WP returns the remote URL + fake dimensions.
		add_filter( 'image_downsize', [ $this, 'override_image_downsize' ], 10, 3 );
	}


	/**
	 * return custom post field
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name
	 */
	public function get_property_post_type() {
		// Houzez property CPT slug — imported listings are stored here.
		return 'property';
	}

	/**
	 * Return the Houzez post type used for Managed Listing lookup/write.
	 *
	 * @return string Houzez property post-type slug.
	 */
	public function property_post_type(): string {
		return 'property';
	}

	/**
	 * Return the post meta key holding a listing's current price (issue #222).
	 *
	 * Named by the AWS Houzez theme schema (mls_theme_enviroments.py). The
	 * Stored Listing Write module reads the stored price under this key before
	 * it overwrites it, so a price change becomes a Listing Change Event.
	 *
	 * @return string Houzez price meta key.
	 */
	public function price_meta_key(): string {
		return 'fave_property_price';
	}

	/**
	 * Return the post meta key holding a listing's zip code.
	 *
	 * On a theme site the SaaS delivers PostalCode only under this key (it
	 * is moved out of extra_meta), so the listing facts read the zip here.
	 *
	 * @return string Houzez zip meta key.
	 */
	public function zip_meta_key(): string {
		return 'fave_property_zip';
	}

	/**
	 * Replace Houzez's repeated gallery-meta rows with one ordered final set.
	 *
	 * @param int             $property_id   Managed Listing post ID.
	 * @param array<int, int> $attachment_ids Final ordered attachment IDs.
	 * @return bool Whether the gallery representation was written.
	 */
	public function write_gallery( int $property_id, array $attachment_ids ): bool {
		delete_post_meta( $property_id, 'fave_property_images' );
		foreach ( $attachment_ids as $attachment_id ) {
			add_post_meta( $property_id, 'fave_property_images', (int) $attachment_id );
		}
		return true;
	}

	/**
	 * Persist Houzez coordinates, additional features, and creation defaults.
	 *
	 * Field values arrive selected, normalized, and ordered. Administrator-only
	 * rows remain plain post meta; public rows become Houzez repeater entries.
	 * Assigned Agent and display defaults are written only on creation.
	 *
	 * @param int                  $property_id Managed Listing post ID.
	 * @param array<string, mixed> $property    Raw incoming property.
	 * @param array<string, mixed> $context     Prepared fields and creation choices.
	 * @return bool Whether the theme projection completed.
	 */
	public function write_theme_projection( int $property_id, array $property, array $context ): bool {
		$meta = is_array( $property['meta'] ?? null ) ? $property['meta'] : array();
		$longitude = $meta['houzez_geolocation_long'] ?? ( $meta['property_longitude'] ?? null );
		$latitude  = $meta['houzez_geolocation_lat'] ?? ( $meta['property_latitude'] ?? null );
		if ( null !== $longitude && null !== $latitude ) {
			$location = (string) $latitude . ',' . (string) $longitude;
			update_post_meta( $property_id, 'fave_property_location', $location );
			update_post_meta( $property_id, 'property_location', $location );
		}

		$features = array();
		$written  = array();
		foreach ( (array) ( $context['fields'] ?? array() ) as $field ) {
			// GitHub issue #286: the identity field is never projected as theme
			// meta or a repeater row; its lowercased form collides with the
			// listing identity under WordPress's case-insensitive meta keys.
			if ( 'listingkey' === strtolower( (string) $field['field'] ) ) {
				continue;
			}
			if ( '' === (string) ( $field['value'] ?? '' ) ) {
				continue;
			}
			if ( ! empty( $field['admin'] ) ) {
				update_post_meta( $property_id, strtolower( (string) $field['label'] ), (string) $field['value'] );
				$written[] = strtolower( (string) $field['label'] );
				continue;
			}
			$features[] = array(
				'fave_additional_feature_title' => (string) $field['label'],
				'fave_additional_feature_value' => (string) $field['value'],
			);
		}
		// The additional-features list is rebuilt on every write, so a removed
		// field leaves it by itself. An admin-only field is its own meta row:
		// one written by the previous import and not sent now was removed at
		// the MLS and is deleted (includes/mlsimport-written-values.php).
		mlsimport_clear_dropped_meta( $property_id, 'theme', $written );
		update_post_meta( $property_id, 'additional_features', $features );
		if ( empty( $context['is_new'] ) ) {
			return true;
		}

		update_post_meta( $property_id, 'fave_agents', (int) ( $context['assigned_agent_id'] ?? 0 ) );
		update_post_meta( $property_id, 'fave_agent_display_option', 'agent_info' );
		update_post_meta( $property_id, 'fave_featured', 0 );
		update_post_meta( $property_id, 'fave_property_map', '1' );
		update_post_meta( $property_id, 'fave_property_map_street_view', 'show' );
		update_post_meta( $property_id, 'fave_single_top_area', 'global' );
		update_post_meta( $property_id, 'fave_single_content_area', 'global' );
		update_post_meta( $property_id, 'fave_additional_features_enable', 'enable' );
		if ( '' === get_post_meta( $property_id, 'fave_property_size_prefix', true ) ) {
			update_post_meta( $property_id, 'fave_property_size_prefix', 'Sq Ft' );
		}
		if ( '' === get_post_meta( $property_id, 'fave_property_land_postfix', true ) ) {
			update_post_meta( $property_id, 'fave_property_land_postfix', 'Sq Ft' );
		}
		return true;
	}


	/**
	 * return custom post field
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name
	 */
	public function get_agent_post_type() {
		// Houzez stores contacts under two CPTs: agency and agent.
		return array('houzez_agency','houzez_agent');
	}



/**
	 * Keep the shared admin callback compatible when Houzez needs no registry.
	 *
	 * Houzez stores additional details directly per listing and has no separate
	 * custom-field option that must be synchronized by this plugin.
	 *
	 * @param string $option_name Legacy plugin option prefix.
	 * @return void
	 */
	public function enviroment_custom_fields( $option_name ) {
		unset( $option_name );
	}

	/**
	 * return theme schema
	 *
	 * @since    1.0.0
	 * @access   protected
	 * @var      string    $plugin_name
	 * property_type - is type, property_status is action,property_feature is features,property_label is status,
	 * property_city is city, property_area is area,property_state is county state
	 */
	public function return_theme_schema() {
		// No schema returned for Houzez (see the taxonomy mapping notes above).

	}



	/**
	 * Filter wp_prepare_attachment_for_js to inject remote image URL and fake sizes.
	 *
	 * This ensures Meta Box and the WordPress media library display thumbnails
	 * for images that are stored remotely (i.e., imported via MLS).
	 *
	 * @param array $response Attachment response data prepared for JS.
	 * @return array Modified response with remote image URL and sizes if applicable.
	 */
	public function inject_remote_image_data( $response ) {
		if ( empty( $response['id'] ) ) {
			return $response;
		}

		$attachment_id = $response['id'];

		// Only modify attachments imported by MLS
		if ( intval( get_post_meta( $attachment_id, 'is_mlsimport', true ) ) === 1 ) {
			$attachment = get_post( $attachment_id );
			if ( ! $attachment ) {
				return $response;
			}

			// Determine the correct remote URL: the attached file holds it (the
			// guid is empty for URLs over 255 characters), else the external URL.
			$file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
			$url  = filter_var( $file, FILTER_VALIDATE_URL )
				? $file
				: get_post_meta( $attachment_id, 'houzez_external_url', true );

			// Inject the URL and fake thumbnail size into the response
			if ( $url ) {
				$response['url'] = $url;
				$response['sizes'] = [
					'thumbnail' => [
						'url'    => $url,
						'width'  => 150,
						'height' => 150,
					],
				];
			
			}
		}

		return $response;
	}

	/**
	 * Filter image_downsize to return remote image data instead of local file paths.
	 *
	 * An MLS photo is a remote file: WordPress has no local copy and no stored
	 * sizes for it. This lets wp_get_attachment_image() and friends still work,
	 * by answering with the remote URL and the size that was asked for.
	 *
	 * Issue #413: this used to answer 150 x 150 for every size. Houzez 4.4.4
	 * draws the first photo of a property card at the reported width, so the
	 * photo was 150 pixels wide in the middle of the card.
	 *
	 * Step by step:
	 * 1. Leave every attachment that is not an MLS photo to WordPress.
	 * 2. Find the remote URL (the attached file, else the saved external URL).
	 * 3. Report the width and height of the requested size (see
	 *    requested_image_size()); the file itself is always the full MLS photo.
	 *
	 * @param bool|array   $out  Whether to short-circuit the image downsize. Default false.
	 * @param int          $id   Attachment ID.
	 * @param string|array $size Requested image size: a registered name or array( width, height ).
	 * @return array|false Array of image data (URL, width, height, crop) or false to fall back.
	 */
	public function override_image_downsize( $out, $id, $size ) {
		// Step 1: only MLS-imported attachments.
		if ( intval( get_post_meta( $id, 'is_mlsimport', true ) ) !== 1 ) {
			return false;
		}

		$attachment = get_post( $id );
		if ( ! $attachment ) {
			return false;
		}

		// Step 2: the remote image URL, kept as the attached file (the guid is
		// empty for URLs over 255 characters), else the external URL.
		$file = (string) get_post_meta( $id, '_wp_attached_file', true );
		$url  = filter_var( $file, FILTER_VALIDATE_URL )
			? $file
			: get_post_meta( $id, 'houzez_external_url', true );

		if ( ! $url ) {
			return false;
		}

		// Step 3: the remote URL at the size that was asked for.
		list( $width, $height ) = $this->requested_image_size( $size );
		return [ $url, $width, $height, false ];
	}

	/**
	 * The width and height of a requested image size.
	 *
	 * Step by step:
	 * 1. A size given in pixels, array( width, height ), is used as it is.
	 * 2. A registered size name (thumbnail, a Houzez card size ...) gives the
	 *    width and height it was registered with.
	 * 3. Anything else ('full', an unknown name) gives 0 x 0: the real size of
	 *    a remote photo is not known, and with 0 WordPress prints no width or
	 *    height on the image, so the theme's own CSS decides.
	 *
	 * @param string|array $size Requested image size.
	 * @return int[] array( width, height ).
	 */
	private function requested_image_size( $size ): array {
		// Step 1: a size in pixels.
		if ( is_array( $size ) ) {
			return [ (int) ( $size[0] ?? 0 ), (int) ( $size[1] ?? 0 ) ];
		}

		// Step 2: a registered size name.
		$registered = wp_get_registered_image_subsizes();
		if ( isset( $registered[ $size ] ) ) {
			return [ (int) $registered[ $size ]['width'], (int) $registered[ $size ]['height'] ];
		}

		// Step 3: unknown.
		return [ 0, 0 ];
	}


}
