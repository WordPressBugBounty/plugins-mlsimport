<?php
/**
 * Administrator Saved Search operations shared by wp-admin and AI tools.
 * Resolves the configured results page and delegates invitations to the existing
 * Saved Search lifecycle. Recipient confirmation remains mandatory.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shared application boundary for client-search creation and editing. */
class Mlsimport_Saved_Search_Management {
	/**
	 * Edit the name and/or replace the complete criteria set of an existing search.
	 * Check permissions and immutable email first, validate the new values before
	 * writing anything, then preserve the status, token and delivery history.
	 *
	 * @param int $id Saved Search id.
	 * @param array $input Optional name and criteria; email cannot change.
	 * @return array Save outcome with ok, message and id.
	 */
	public static function update( int $id, array $input ): array {
		$error = array( 'ok' => false, 'message' => __( 'You are not allowed to do that.', 'mlsimport' ), 'id' => $id );
		if ( ! current_user_can( 'manage_options' ) || ! Mlsimport_Saved_Search::enabled() ) {
			return $error;
		}
		$search = Mlsimport_Saved_Search::get( $id );
		if ( ! $search ) {
			$error['message'] = __( 'That saved search does not exist.', 'mlsimport' );
			return $error;
		}
		if ( isset( $input['email'] ) && $input['email'] !== $search['email'] ) {
			$error['message'] = __( 'Create a new saved search to use a different email address.', 'mlsimport' );
			return $error;
		}
		$name = isset( $input['name'] ) ? sanitize_text_field( (string) $input['name'] ) : $search['name'];
		$params = isset( $input['criteria'] ) ? self::criteria( (array) $input['criteria'] ) : $search['params'];
		if ( '' === $name || empty( $params ) ) {
			$error['message'] = __( 'Provide a name and at least one search filter.', 'mlsimport' );
			return $error;
		}
		$errors = (array) apply_filters( 'mlsimport_saved_search_validation', array(), $input, $params );
		if ( $errors ) {
			$error['message'] = (string) reset( $errors );
			return $error;
		}
		// Same rebuild as creation: keep the page's routing args, replace the filters.
		$url = Mlsimport_Saved_Search::build_results_url( $search['results_url'], $params );
		wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => $name . ' <' . $search['email'] . '>' ) ) );
		update_post_meta( $id, 'mlsimport_ss_name', wp_slash( $name ) );
		update_post_meta( $id, 'mlsimport_ss_params', wp_slash( $params ) );
		update_post_meta( $id, 'mlsimport_ss_results_url', $url );
		/** Fires after an administrator edits a Saved Search, without changing its status. */
		do_action( 'mlsimport_saved_search_updated', $id, Mlsimport_Saved_Search::get( $id ) );
		return array( 'ok' => true, 'message' => __( 'Saved search updated.', 'mlsimport' ), 'id' => $id );
	}

	/**
	 * Normalize criteria through the results-page whitelist and discard display keys.
	 * Both invitation creation and editing use the same accepted filters.
	 *
	 * @param array $input Raw search filters.
	 * @return array Normalized criteria.
	 */
	public static function criteria( array $input ): array {
		$params = Mlsimport_Standalone_Shortcodes::atts_to_args( $input );
		$params = array_diff_key( $params, array_flip( Mlsimport_Saved_Search::NOT_CRITERIA ) );
		return array_filter( $params, function ( $value ) { return array() !== $value && '' !== trim( is_scalar( $value ) ? (string) $value : 'array' ); } );
	}

	/**
	 * Compare criteria as sets: selected-choice and custom-row order has no meaning.
	 * Keep stored/display order untouched; normalize only for duplicate comparison.
	 *
	 * @param array $params Stored or incoming criteria.
	 * @return array Comparable normalized criteria.
	 */
	private static function comparable( array $params ): array {
		if ( isset( $params['custom_parameters'] ) ) {
			$params['custom_parameters'] = Mlsimport_Custom_Parameters::rows( $params['custom_parameters'] );
		}
		foreach ( $params as &$value ) {
			if ( is_array( $value ) ) { sort( $value ); }
		}
		unset( $value );
		return $params;
	}

	/**
	 * Find an existing invitation or active search with the same email/criteria.
	 * Read only that Recipient's searches, then compare their normalized filters.
	 * Unsubscribed records are deliberately excluded from reuse.
	 *
	 * @param string $email Recipient address.
	 * @param array $params Normalized results-page filters.
	 * @return int Existing search id, or zero.
	 */
	public static function find_duplicate( string $email, array $params ): int {
		$ids = get_posts( array(
			'post_type' => Mlsimport_Saved_Search::POST_TYPE,
			'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids',
			'meta_key' => 'mlsimport_ss_email', 'meta_value' => $email,
		) );
		foreach ( $ids as $id ) {
			$search = Mlsimport_Saved_Search::get( (int) $id );
			if ( in_array( $search['status'], array( 'pending', 'active' ), true ) && self::comparable( $params ) == self::comparable( $search['params'] ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Invite a Recipient using the site's configured results page.
	 * First resolve the page, then pass the identity and criteria to the same
	 * validator and pending-search storage used by the visitor form.
	 *
	 * @param array $input Name, email and criteria.
	 * @return array Save outcome with ok, message and id.
	 */
	public static function create( array $input ): array {
		if ( ! current_user_can( 'manage_options' ) || ! Mlsimport_Saved_Search::enabled() ) {
			return array( 'ok' => false, 'message' => __( 'You are not allowed to do that.', 'mlsimport' ), 'id' => 0 );
		}
		$page = (int) mlsimport_standalone_option( 'results_page' );
		if ( ! $page || 'publish' !== get_post_status( $page ) || 'page' !== get_post_type( $page ) ) {
			return array( 'ok' => false, 'message' => __( 'Configure a published Search results page first.', 'mlsimport' ), 'id' => 0 );
		}
		$request = self::criteria( (array) ( $input['criteria'] ?? array() ) );
		$request['mlsimport_name'] = $input['name'] ?? '';
		$request['mlsimport_email'] = $input['email'] ?? '';
		$request['results_url'] = get_permalink( $page );
		return Mlsimport_Saved_Search::create( $request, true );
	}
}
