<?php
/**
 * Administrator editor for Saved Searches, shared behavior with the AI tools.
 * This screen owns only HTTP authorization, nonce verification and presentation.
 * The search-field catalog supplies the controls; Management owns save rules.
 * New searches invite the Recipient to confirm; edits preserve their status.
 *
 * Layout: the filters sit in four sections (Location, Price & size, Property,
 * Advanced) with one label per field. List filters use the shared dropdown
 * multi-select (mlsimport-multiselect) and every input the 2025 input class, so
 * all controls share one size (sized in admin/css/mlsimport-admin.css under
 * #mlsimport-saved-search-editor). Custom parameters are a table with headers.
 *
 * @package Mlsimport
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Renders and submits the standalone client-search editor. */
class Mlsimport_Saved_Search_Editor {
	const PAGE = 'mlsimport_saved_search_edit';

	/** The plugin's 2025 input style, on every input so all share one size. */
	const INPUT = 'mlsimport-input mlsimport-2025-input';

	/** Register the administrator-only creation screen in the plugin menu. */
	public static function menu(): void {
		if ( mlsimport_is_standalone_mode() ) {
			add_submenu_page( 'mlsimport_plugin_options', __( 'Saved Search', 'mlsimport' ), __( 'Add Saved Search', 'mlsimport' ), 'manage_options', self::PAGE, array( __CLASS__, 'screen' ) );
		}
	}

	/**
	 * Render the editor, handling a submitted invitation or edit first.
	 * Verify administrator access and nonce before delegating any mutation. Keep
	 * invalid input visible for correction; successful saves show the stored data.
	 * No token is rendered and the email becomes read-only after creation.
	 *
	 * @return void
	 */
	public static function screen(): void {
		if ( ! current_user_can( 'manage_options' ) || ! mlsimport_is_standalone_mode() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mlsimport' ) );
		}
		$id = absint( $_POST['search_id'] ?? $_GET['search_id'] ?? 0 );
		$search = $id ? Mlsimport_Saved_Search::get( $id ) : null;
		if ( $id && ! $search ) {
			wp_die( esc_html__( 'That saved search does not exist.', 'mlsimport' ) );
		}
		$values = $search ? array( 'name' => $search['name'], 'email' => $search['email'], 'criteria' => $search['params'] ) : array( 'name' => '', 'email' => '', 'criteria' => array() );
		$result = null;
		if ( ! empty( $_POST ) ) {
			check_admin_referer( self::PAGE );
			$values = wp_unslash( $_POST );
			$values['criteria'] = (array) ( $values['criteria'] ?? array() );
			$result = $id ? Mlsimport_Saved_Search_Management::update( $id, $values ) : Mlsimport_Saved_Search_Management::create( $values );
			// A mail failure still has a saved pending record; display it as an edit.
			if ( $result['id'] ) {
				$id = $result['id'];
				$search = Mlsimport_Saved_Search::get( $id );
				if ( $result['ok'] || ! isset( $_POST['search_id'] ) ) {
					$values = array( 'name' => $search['name'], 'email' => $search['email'], 'criteria' => $search['params'] );
				}
			}
		}
		echo '<div class="wrap"><h1>' . esc_html( $id ? __( 'Edit Saved Search', 'mlsimport' ) : __( 'Add Saved Search', 'mlsimport' ) ) . '</h1>';
		echo '<p><a href="' . esc_url( admin_url( 'edit.php?post_type=mlsimport_search' ) ) . '">' . esc_html__( 'Back to Saved Searches', 'mlsimport' ) . '</a></p>';
		if ( $result ) {
			echo '<div class="notice ' . ( $result['ok'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $result['message'] ) . '</p></div>';
		}
		if ( $search ) {
			echo '<p>' . esc_html__( 'Status:', 'mlsimport' ) . ' ' . esc_html( $search['status'] ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'The recipient will receive an invitation. Alerts begin only after they confirm.', 'mlsimport' ) . '</p>';
		}
		echo '<form method="post" id="mlsimport-saved-search-editor">';
		wp_nonce_field( self::PAGE );
		if ( $id ) {
			echo '<input type="hidden" name="search_id" value="' . esc_attr( $id ) . '">';
		}
		echo '<table class="form-table"><tbody><tr><th><label for="ss-name">' . esc_html__( 'Recipient name', 'mlsimport' ) . '</label></th><td><input id="ss-name" name="name" class="' . self::INPUT . '" required value="' . esc_attr( $values['name'] ?? '' ) . '"></td></tr>';
		echo '<tr><th><label for="ss-email">' . esc_html__( 'Recipient email', 'mlsimport' ) . '</label></th><td><input id="ss-email" type="email" name="email" class="' . self::INPUT . '" required ' . ( $id ? 'readonly ' : '' ) . 'value="' . esc_attr( $search['email'] ?? $values['email'] ?? '' ) . '">';
		if ( $id ) {
			echo '<p class="description">' . esc_html__( 'Create a new search to use a different email address.', 'mlsimport' ) . '</p>';
		}
		echo '</td></tr></tbody></table>';
		self::fields( (array) ( $values['criteria'] ?? array() ) );
		submit_button( $id ? __( 'Save changes', 'mlsimport' ) : __( 'Send confirmation invitation', 'mlsimport' ) );
		echo '</form></div>';
		Mlsimport_Term_Select::enqueue();
		wp_enqueue_script( 'mlsimport-saved-search-editor', MLSIMPORT_PLUGIN_URL . 'admin/js/mlsimport-saved-search-editor.js', array(), MLSIMPORT_VERSION, true );
	}

	/**
	 * Render every catalog filter, including choices hidden on public forms,
	 * grouped in four sections: Location, Price & size, Property, Advanced.
	 *
	 * Step by step:
	 * 1. The first three sections list their fields by key.
	 * 2. Advanced takes every catalog field not listed above, plus Keywords and
	 *    Agent ID, so a field added to the catalog later still shows up.
	 * 3. Each section is a heading and a form table of rows (see row()); the
	 *    custom parameters close the Advanced section.
	 *
	 * @param array $params Current criteria.
	 * @return void
	 */
	private static function fields( array $params ): void {
		$sections = array(
			__( 'Location', 'mlsimport' )     => array( 'location', 'city', 'area', 'county', 'state', 'zip', 'high_school_district', 'polygon' ),
			__( 'Price & size', 'mlsimport' ) => array( 'price', 'beds_baths', 'sqft', 'lot', 'hoa' ),
			__( 'Property', 'mlsimport' )     => array( 'property_type', 'listing_type', 'status', 'features', 'label', 'year', 'garage', 'stories' ),
		);
		$listed = array_merge( ...array_values( $sections ) );
		$sections[ __( 'Advanced', 'mlsimport' ) ] = array_merge( array_values( array_diff( Mlsimport_Page_Block_Search_Fields::catalog(), $listed ) ), array( 'keywords', 'agent' ) );

		foreach ( $sections as $title => $keys ) {
			echo '<h2>' . esc_html( $title ) . '</h2><table class="form-table"><tbody>';
			foreach ( $keys as $key ) {
				self::row( $key, $params );
			}
			echo '</tbody></table>';
		}
		self::custom_fields( $params );
	}

	/**
	 * Render one filter row: the field's label on the left, its control on the right.
	 *
	 * Step by step:
	 * 1. Keywords, Agent ID and Map boundary are results-page filters with no
	 *    catalog entry: one text input each.
	 * 2. A taxonomy field is the shared dropdown multi-select. Its values use the
	 *    catalog's name/slug rule, and a saved value that is no longer a term stays
	 *    selectable so editing cannot silently erase it. With nothing to pick, the
	 *    row says so instead of showing an empty box.
	 * 3. A column field with one input gets a <label for> on the left and no second
	 *    label. A pair (range, beds & baths) names each input by its placeholder.
	 *
	 * @param string $key    Catalog field key, or keywords / agent / polygon.
	 * @param array  $params Current criteria.
	 * @return void
	 */
	private static function row( string $key, array $params ): void {
		$extra = array( 'keywords' => __( 'Keywords', 'mlsimport' ), 'agent' => __( 'Agent ID', 'mlsimport' ), 'polygon' => __( 'Map boundary', 'mlsimport' ) );
		if ( isset( $extra[ $key ] ) ) {
			echo '<tr><th><label for="ss-' . esc_attr( $key ) . '">' . esc_html( $extra[ $key ] ) . '</label></th><td><input class="' . self::INPUT . '" id="ss-' . esc_attr( $key ) . '" name="criteria[' . esc_attr( $key ) . ']" value="' . esc_attr( $params[ $key ] ?? '' ) . '"></td></tr>';
			return;
		}
		$def    = Mlsimport_Page_Block_Search_Fields::definition( $key );
		$single = 'column' === $def['group'] && 1 === count( $def['params'] );
		$th     = $single ? '<label for="ss-' . esc_attr( $def['params'][0] ) . '">' . esc_html( $def['label'] ) . '</label>' : esc_html( $def['label'] );
		echo '<tr><th>' . $th . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		if ( 'taxonomy' === $def['group'] ) {
			$selected = (array) ( $params[ $key ] ?? array() );
			if ( count( $selected ) === 1 ) { $selected = explode( ',', (string) reset( $selected ) ); }
			$options = array();
			$terms = get_terms( array( 'taxonomy' => $def['tax'], 'hide_empty' => false ) );
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				$options[ $term->{$def['value']} ] = $term->name;
			}
			foreach ( $selected as $value ) { if ( '' !== $value && ! isset( $options[ $value ] ) ) { $options[ $value ] = $value; } }
			if ( ! $options ) {
				echo '<p class="description">' . esc_html__( 'No terms yet.', 'mlsimport' ) . '</p></td></tr>';
				return;
			}
			echo '<select multiple class="mlsimport-multiselect" data-placeholder="' . esc_attr__( 'Any', 'mlsimport' ) . '" aria-label="' . esc_attr( $def['label'] ) . '" name="criteria[' . esc_attr( $key ) . '][]">';
			foreach ( $options as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . ( in_array( (string) $value, $selected, true ) ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td></tr>';
			return;
		}
		$type = in_array( $def['control'], array( 'range', 'number', 'beds_baths' ), true ) ? 'number' : ( 'date' === $def['control'] ? 'date' : 'text' );
		foreach ( $def['params'] as $index => $param ) {
			if ( $single ) {
				echo '<input class="' . self::INPUT . '" type="' . esc_attr( $type ) . '" step="any" id="ss-' . esc_attr( $param ) . '" name="criteria[' . esc_attr( $param ) . ']" value="' . esc_attr( $params[ $param ] ?? '' ) . '">';
				continue;
			}
			$hint = 'range' === $def['control'] ? ( $index ? __( 'Max', 'mlsimport' ) : __( 'Min', 'mlsimport' ) ) : ( 'beds' === $param ? __( 'Beds', 'mlsimport' ) : __( 'Baths', 'mlsimport' ) );
			echo '<input class="' . self::INPUT . ' ss-half" type="' . esc_attr( $type ) . '" step="any" placeholder="' . esc_attr( $hint ) . '" aria-label="' . esc_attr( $def['label'] . ' ' . $hint ) . '" name="criteria[' . esc_attr( $param ) . ']" value="' . esc_attr( $params[ $param ] ?? '' ) . '"> ';
		}
		echo '</td></tr>';
	}

	/**
	 * Render editable custom-parameter rows and a template for additional rows.
	 * The existing Custom Parameters parser supplies the same field/compare/value
	 * contract used by results blocks. Blank new rows are ignored on save.
	 *
	 * The rows sit in a table: one header row names the columns (MLS field,
	 * Comparison, Value), so each row carries only its controls, each with an
	 * aria-label. The tbody keeps id ss-custom-rows and each row the class
	 * ss-custom-row, which the editor script uses to add and remove rows.
	 *
	 * @param array $params Current criteria.
	 * @return void
	 */
	private static function custom_fields( array $params ): void {
		$rows = Mlsimport_Custom_Parameters::rows( $params['custom_parameters'] ?? array() );
		$rows[] = array( 'field' => '', 'compare' => 'equals', 'value' => '' );
		$field   = __( 'MLS field', 'mlsimport' );
		$compare = __( 'Comparison', 'mlsimport' );
		$val     = __( 'Value', 'mlsimport' );
		echo '<h2>' . esc_html__( 'Custom parameters', 'mlsimport' ) . '</h2><p>' . esc_html__( 'Match an imported MLS field. Every row must match.', 'mlsimport' ) . '</p>';
		echo '<table class="ss-custom-table"><thead><tr><th>' . esc_html( $field ) . '</th><th>' . esc_html( $compare ) . '</th><th>' . esc_html( $val ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Remove', 'mlsimport' ) . '</span></th></tr></thead><tbody id="ss-custom-rows">';
		foreach ( $rows as $index => $row ) {
			$name = 'criteria[custom_parameters][' . $index . ']';
			echo '<tr class="ss-custom-row"><td><input class="' . self::INPUT . '" aria-label="' . esc_attr( $field ) . '" name="' . esc_attr( $name ) . '[field]" value="' . esc_attr( $row['field'] ) . '" placeholder="PoolPrivateYN"></td>';
			echo '<td><select class="mlsimport-2025-select" aria-label="' . esc_attr( $compare ) . '" name="' . esc_attr( $name ) . '[compare]">';
			foreach ( array( 'equals' => __( 'Equals', 'mlsimport' ), 'not_equals' => __( 'Not equal to', 'mlsimport' ), 'greater_than' => __( 'Greater than', 'mlsimport' ), 'less_than' => __( 'Less than', 'mlsimport' ), 'contains' => __( 'Contains', 'mlsimport' ) ) as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $row['compare'], $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td><td><input class="' . self::INPUT . '" aria-label="' . esc_attr( $val ) . '" name="' . esc_attr( $name ) . '[value]" value="' . esc_attr( $row['value'] ) . '"></td>';
			echo '<td><button type="button" class="button ss-remove-row">' . esc_html__( 'Remove', 'mlsimport' ) . '</button></td></tr>';
		}
		echo '</tbody></table><p><button type="button" class="button" id="ss-add-row">' . esc_html__( 'Add parameter', 'mlsimport' ) . '</button></p>';
	}
}
