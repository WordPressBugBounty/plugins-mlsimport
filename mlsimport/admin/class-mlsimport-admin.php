<?php 
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/*
 * ---------------------------------------------------------------------------
 * FILE ROLE: admin-side controller for the whole plugin.
 * ---------------------------------------------------------------------------
 * This ~3,470-line class (Mlsimport_Admin) is the admin monolith referenced in
 * CLAUDE.md. Its hooks are registered by the core Mlsimport class via the
 * Loader. Broadly it owns:
 *   - Asset enqueue for wp-admin (styles, field-selector JS, standalone React
 *     settings app, deactivation survey, searchable selects).
 *   - Admin menu + settings pages (main options page, Import History, and the
 *     standalone theme_id 990 "Design Settings" React page).
 *   - Settings registration + validation callbacks (register_setting) for the
 *     several mlsimport_admin_* option groups.
 *   - The mlsimport_item (Import Task) metaboxes: rendering the import-parameter
 *     form, showing unsupported filters as disabled, and saving its post meta.
 *   - The MLS connection test and SaaS token/metadata retrieval.
 *     SaaS account identifiers accept username or email in the existing field.
 *   - Building the RESO listing-request arguments from an Import Task's meta.
 *   - The import engine: manual (AJAX), hourly cron per item, and the
 *     background/Action Scheduler batch processors.
 *   - The daily reconciliation sweep (delete/keep local listings vs. the MLS
 *     feed) with a truncated-feed safety guard.
 *   - The plugin-deactivation exit survey (~18 AJAX handlers total live here).
 * NOTE: the enviroment/ directory name is intentionally misspelled plugin-wide;
 * "env_data" is the active theme adapter, "mls_env_data" the MLS provider one.
 * ---------------------------------------------------------------------------
 */


/**
 * The admin-specific functionality of the plugin.
 *
 * @link       http://mlsimport.com/
 * @since      1.0.0
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/admin
 */


/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/admin
 * @author     MlsImport <office@mlsimport.com>
 */
class Mlsimport_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since    1.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;
	// Back-reference to the core Mlsimport instance (set externally).
	public $main;
	// ThemeImport API client instance (OAuth + all SaaS API calls).
	public $theme_importer;
	// Active theme adapter object (e.g. ResidenceClass); stdClass when no theme.
	public $env_data;
	// Active MLS provider adapter object; stdClass when none configured.
	public $mls_env_data;
	/** @var string Clear adapter error checked before the first listings request. */
	private $stored_listing_configuration_error = '';
	// Reserved handle for a batch/queue processor (declared, assigned elsewhere).
	protected $process_all;
	// One shared Import Task runner, created only when a caller needs it.
	private $import_task_execution;
	// Field-import definition array (populated per request where used).
	public $field_import;
    // Map of supported theme_id => human name (990 standalone, 991-994 themes).
    public $themes;
	/**
	 * Initialize the class and set its properties.
	 *
	 * @since    1.0.0
	 * @param      string $plugin_name       The name of this plugin.
	 * @param      string $version    The version of this plugin.
	 */
	public function __construct( $plugin_name, $version ) {

		// Store the plugin slug (used as the option-key prefix) and version.
		$this->plugin_name = $plugin_name;
		$this->version     = $version;

		// RESO fields that are enum/lookup-driven and shown on the Import Task form.
		$this->field_import = array(
			'City',
			'CountyOrParish',
			'MlsStatus',
			'PropertySubType',
			'PropertyType',
			'StandardStatus',
			'InternetEntireListingDisplayYN',
			'InternetAddressDisplayYN',
		);

		// theme_id => administrator-facing name. Adapter classes are selected by
		// Mlsimport_Stored_Listing_Adapter_Factory, never derived from these labels.
		$this->themes = array(
			990 => 'Standalone',
			991 => 'WpResidence',
			992 => 'Houzez',
			993 => 'RealHomes',
			994 => 'Wpestate',
		);
	}

	/**
	 * Return the one shared Import Task execution module for this request.
	 *
	 * Manual actions, setup, and hourly cron use this method instead of creating
	 * separate runners. Lazy creation also keeps ordinary admin page requests
	 * from allocating import objects when no import work is requested.
	 *
	 * @return Mlsimport_Import_Task_Execution Shared execution module.
	 */
	public function mlsimport_import_task_execution(): Mlsimport_Import_Task_Execution {
		if ( ! $this->import_task_execution instanceof Mlsimport_Import_Task_Execution ) {
			$environment                 = new Mlsimport_Import_Task_Execution_WordPress_Environment( $this );
			$this->import_task_execution = new Mlsimport_Import_Task_Execution( $environment );
		}

		return $this->import_task_execution;
	}
	/**
	 * Wire up the theme and MLS provider adapter objects for this request.
	 *
	 * Resolves the theme_id, asks the explicit factory for its adapter,
	 * injects one Stored Listing Write into ThemeImport, and instantiates the Provider Family
	 * adapter (mls_env_data). Provider selection comes from the saved type with
	 * the numeric MLS ID used only for older configurations.
	 *
	 * The theme id comes from mlsimport_resolve_theme_id(), the same resolver the
	 * wizard and the Tools tab use to preselect the theme dropdown: a saved
	 * choice wins, otherwise the active parent theme is detected, otherwise the
	 * site is standalone (990). Reading the raw option here instead defaulted
	 * to 0 on every fresh install, the factory threw, env_data became an empty
	 * stdClass, and the Tools tab plus two onboarding steps fataled on
	 * get_property_post_type() before the user had picked anything (#324).
	 *
	 * @param string $plugin_name      Plugin slug passed to ThemeImport.
	 * @param string $mls_enviroment   Legacy argument retained for call compatibility.
	 * @param string $theme_enviroment Legacy ignored theme-environment name.
	 * @since    1.0.0
	 */
	public function admin_setup( $plugin_name, $mls_enviroment, $theme_enviroment ) {

		// Load saved options (MLS id below) and resolve the theme id the site
		// already reports: saved choice, else detected theme, else standalone.
		$options  = get_option( $this->plugin_name . '_admin_options' );
		$theme_id = mlsimport_resolve_theme_id();
		unset( $theme_enviroment );
		$this->stored_listing_configuration_error = '';
		try {
			$factory              = new Mlsimport_Stored_Listing_Adapter_Factory();
			$this->env_data       = $factory->create( $theme_id );
			$environment          = new Mlsimport_Stored_Listing_WordPress_Environment();
			$writer               = new Mlsimport_Stored_Listing_Write( $environment, $this->env_data );
			$this->theme_importer = new ThemeImport( $plugin_name, $writer );
		} catch ( UnexpectedValueException $exception ) {
			// Keep ordinary settings screens usable, but expose the exact error to
			// Import Run execution before it requests or mutates a listing.
			$this->env_data                           = new stdClass();
			$this->theme_importer                     = new ThemeImport( $plugin_name );
			$this->stored_listing_configuration_error = $exception->getMessage();
		}

		// Resolve the same Provider Family adapter used by connection, Stored, and
		// Direct MLS callers. The legacy environment-name parameter is ignored.
		$mls_id = isset( $options['mlsimport_mls_name'] )
			? sanitize_text_field( trim( (string) $options['mlsimport_mls_name'] ) )
			: '';
		$this->mls_env_data = Mlsimport_Provider_Family::adapter(
			Mlsimport_Provider_Family::saved_type( $mls_id ),
			$mls_id,
			$this->theme_importer
		);
	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * Enqueues the main admin CSS plus the onboarding and field-selector styles.
	 *
	 * @since    1.0.0
	 */
	public function enqueue_styles() {
		// Main admin stylesheet.
		wp_enqueue_style( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'css/mlsimport-admin.css', array(), MLSIMPORT_VERSION, 'all' );
		// Onboarding wizard styles.
		wp_enqueue_style( 'mlsimport-onboarding', plugin_dir_url( __FILE__ ) . 'css/mlsimport-onboarding.css', array(), MLSIMPORT_VERSION, 'all' );
		// Drag-and-drop field selector styles.
		wp_enqueue_style( 'mlsimport-field-selector', plugin_dir_url( __FILE__ ) . 'css/mlsimport-field-selector.css', array(), MLSIMPORT_VERSION, 'all' );
		// Connections tab styles (#280) + drawer styles (#281) — on its
		// settings-page tab (shared gate with the scripts enqueue below).
		if ( $this->mlsimport_is_connections_tab_screen() ) {
			wp_enqueue_style( 'mlsimport-connections', plugin_dir_url( __FILE__ ) . 'css/mlsimport-connections.css', array( $this->plugin_name ), MLSIMPORT_VERSION, 'all' );
			wp_enqueue_style( 'mlsimport-connections-drawer', plugin_dir_url( __FILE__ ) . 'css/mlsimport-connections-drawer.css', array( 'mlsimport-connections' ), MLSIMPORT_VERSION, 'all' );
		}
	}

	/**
	 * Whether the current request renders the settings page's Connections tab.
	 *
	 * The single gate shared by the Connections styles and scripts enqueues.
	 * Since the tab consolidation the Connections tab is also the page
	 * DEFAULT (no ?tab=) and the retired display_options alias, so the check
	 * must go through the tab resolver — a raw $_GET['tab'] comparison would
	 * miss both of those URL forms.
	 *
	 * @return bool True when the Connections tab is being rendered.
	 */
	private function mlsimport_is_connections_tab_screen(): bool {
		return isset( $_GET['page'] ) && 'mlsimport_plugin_options' === $_GET['page']
			&& 'connections' === mlsimport_settings_active_tab( isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : '' );
	}




	/**
	 * Register the JavaScript for the admin area.
	 *
	 * Enqueues the core admin script, the single Field Configuration controller,
	 * and conditionally (by page/hook) injects inline bootstraps for
	 * metadata fetch and MLS autocomplete, plus the searchable-select and
	 * deactivation-survey scripts on their respective screens.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @since    1.0.0
	 */
	public function enqueue_scripts($hook_suffix) {
		// jQuery UI autocomplete backs the MLS-name search box.
		wp_enqueue_script( 'jquery-ui-autocomplete' );
		// Pull the cached MLS list (used later for the autocomplete bootstrap).
		$mls_import_list = mlsimport_saas_request_list();
		// Resolve every autocomplete MLS ID through PHP's Provider Family module.
		// The browser receives final credential field names and contains no ranges.
		$provider_mls_ids = array();
		$decoded_mls_list = is_string( $mls_import_list ) ? json_decode( $mls_import_list, true ) : array();
		if ( is_array( $decoded_mls_list ) ) {
			foreach ( $decoded_mls_list as $mls_row ) {
				if ( is_array( $mls_row ) && isset( $mls_row['value'] ) ) {
					$provider_mls_ids[] = (string) $mls_row['value'];
				}
			}
		}
		// Keep the currently saved MLS usable even when an older cached list no
		// longer contains it or the list request temporarily failed.
		$current_options = get_option( $this->plugin_name . '_admin_options', array() );
		if ( is_array( $current_options ) && ! empty( $current_options['mlsimport_mls_name'] ) ) {
			$provider_mls_ids[] = (string) $current_options['mlsimport_mls_name'];
		}
		// Every REGISTERED connection too: the drawer's edit mode injects that
		// connection's credential fields even when the cached list lacks it.
		foreach ( array_keys( Mlsimport_Connections::all() ) as $registered_mls_id ) {
			$provider_mls_ids[] = (string) $registered_mls_id;
		}
		$provider_mls_ids = array_values( array_unique( $provider_mls_ids ) );
		$saved_provider_type   = (string) get_option( 'mlsimport_provider_type', '' );
		$saved_provider_mls_id = (string) get_option( 'mlsimport_provider_type_mls_id', '' );
		$provider_browser_config = Mlsimport_Provider_Family::browser_config_for_ids(
			$provider_mls_ids,
			$saved_provider_type,
			$saved_provider_mls_id
		);
		// Core admin script + AJAX endpoint.
		wp_enqueue_script( 'mlsimport-admin', plugin_dir_url( __FILE__ ) . 'js/mlsimport-admin.js', array( 'jquery' ), $this->version, true );
		wp_localize_script(
			'mlsimport-admin',
			'mlsimport_vars',
			array(
				'ajax_url'          => admin_url( 'admin-ajax.php' ),
				'provider_families' => $provider_browser_config,
			)
		);
	
		// One controller owns filtering, ordering, every mutation, and the ordered
		// save queue. No second script or cross-script window state is required.
		wp_enqueue_script( 'mlsimport-field-selector', plugin_dir_url( ( __FILE__ ) ) . 'js/mlsimport-field-selector.js', array( 'jquery', 'jquery-ui-sortable', 'jquery-ui-tooltip' ), MLSIMPORT_VERSION, true );
		wp_localize_script(
			'mlsimport-field-selector',
			'mlsimport_params',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'mlsimport_field_selector_nonce' ),
				'action'   => 'mlsimport_change_field_configuration',
				'messages' => array(
					'retry'  => esc_html__( 'Retry save', 'mlsimport' ),
					'reload' => esc_html__( 'Reload configuration', 'mlsimport' ),
				),
			)
		);



		// On the settings page Field Options tab: if metadata was never fetched,
		// auto-trigger the metadata pull on DOM ready. The check is scoped the
		// same way the tab itself is (?mls=<registered id> or the current
		// connection) — the JS posts the rendered scope back, so a scoped tab
		// whose seed gather failed retries for ITS connection.
		if ('toplevel_page_mlsimport_plugin_options' === $hook_suffix &&
			isset($_GET['page']) && $_GET['page'] === 'mlsimport_plugin_options' &&
			isset($_GET['tab']) && $_GET['tab'] === 'field_options') {
			$mlsimport_field_scope            = mlsimport_field_mapping_request_scope( isset( $_GET['mls'] ) ? wp_unslash( $_GET['mls'] ) : null );
			$mlsimport_mls_metadata_populated = mlsimport_get_connection_option( 'mlsimport_mls_metadata_populated', '', $mlsimport_field_scope );
			if ( 'yes' !==  $mlsimport_mls_metadata_populated  ) {
				$inline_script = 'jQuery(document).ready(function($){ mlsimport_saas_get_metadata(); });';
				wp_add_inline_script('mlsimport-admin', $inline_script);
			}
		}

		/*
		 * Same auto-metadata bootstrap, but for the onboarding wizard screen.
		 *
		 * Gated on the page slug only. The wizard's $hook_suffix is NOT
		 * 'admin_page_mlsimport-onboarding': it is registered as a submenu of the
		 * "MLS Import Settings" menu, and WordPress builds a submenu hook from the
		 * sanitized parent menu TITLE, so the real hook is
		 * 'mls-import-settings_page_mlsimport-onboarding'. Testing the old string
		 * meant this block never ran, the metadata pull was never triggered, and the
		 * wizard's Field Mapping step sat on "Please Stand By!" forever.
		 */
		if ( isset($_GET['page']) && $_GET['page'] === 'mlsimport-onboarding' ) {
			$mlsimport_mls_metadata_populated = mlsimport_get_connection_option( 'mlsimport_mls_metadata_populated', '' );
			if ('yes' !== $mlsimport_mls_metadata_populated) {
				$inline_script = 'jQuery(document).ready(function($){  mlsimport_saas_get_metadata(); });';
				wp_add_inline_script('mlsimport-admin', $inline_script);
			}
		}




		// (The old Display Options tab's inline MLS-autocomplete seeding was
		// removed with the tab consolidation: the retired credentials form no
		// longer exists, and the drawer receives the MLS list via the
		// mlsimportConnections localization below. The onboarding wizard seeds
		// its own copy in includes/mlsimport-onboarding.php.)

		// Connections tab behavior (#280): drag-reorder (jQuery UI sortable),
		// per-row test, the account connect/disconnect — and the connection
		// drawer (#281 add / edit mode, jQuery UI autocomplete). Gated by the
		// same resolved-tab predicate as the styles enqueue.
		if ( $this->mlsimport_is_connections_tab_screen() ) {
			wp_enqueue_script( 'mlsimport-connections', plugin_dir_url( __FILE__ ) . 'js/mlsimport-connections.js', array( 'jquery', 'jquery-ui-sortable' ), MLSIMPORT_VERSION, true );
			// The drawer script reads the per-MLS provider credential fields
			// from mlsimport_vars.provider_families, localized above onto the
			// always-enqueued core admin script.
			wp_enqueue_script( 'mlsimport-connections-drawer', plugin_dir_url( __FILE__ ) . 'js/mlsimport-connections-drawer.js', array( 'jquery', 'jquery-ui-autocomplete', 'mlsimport-connections', 'mlsimport-admin' ), MLSIMPORT_VERSION, true );
			// Edit-mode prefill: each registered connection's display name and
			// stored credentials, keyed by the FLAT field names its provider
			// adapter declares (the same names the drawer injects inputs for).
			$drawer_connections = array();
			foreach ( Mlsimport_Connections::all() as $connection_mls_id => $connection_record ) {
				$connection_adapter = Mlsimport_Provider_Family::adapter(
					(string) $connection_record['provider_type'],
					(string) $connection_mls_id
				);
				$drawer_connections[ (string) $connection_mls_id ] = array(
					'name'  => (string) $connection_record['mls_name'],
					'creds' => mlsimport_connections_credential_options( $connection_record, $connection_adapter->credential_fields() ),
				);
			}
			wp_localize_script(
				'mlsimport-connections',
				'mlsimportConnections',
				array(
					'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
					'nonce'        => wp_create_nonce( 'mlsimport_connections_screen' ),
					// The inline connect form posts to the existing
					// mlsimport_save_account action, which checks this nonce.
					'accountNonce' => wp_create_nonce( 'mlsimport_onboarding_nonce' ),
					// Add-MLS drawer data (#281): the SaaS MLS list for the
					// picker (label/value pairs decoded above), the ids that
					// are already connections, and the generic credential
					// labels the injected inputs use.
					'mlsList'      => is_array( $decoded_mls_list ) ? $decoded_mls_list : array(),
					'registered'   => array_map( 'strval', array_keys( Mlsimport_Connections::all() ) ),
					// Edit-mode prefill map (built above).
					'connections'  => $drawer_connections,
					'credLabels'   => array(
						'client_id'     => esc_html__( 'API Client ID — provided by your MLS', 'mlsimport' ),
						'client_secret' => esc_html__( 'API Client Secret — provided by your MLS', 'mlsimport' ),
						'mls_token'     => esc_html__( 'API Server token — provided by your MLS', 'mlsimport' ),
						'username'      => esc_html__( 'MLS Username — provided by your MLS', 'mlsimport' ),
						'password'      => esc_html__( 'MLS Password — provided by your MLS', 'mlsimport' ),
					),
					'i18n'         => array(
						'test'              => esc_html__( 'Test', 'mlsimport' ),
						'testing'           => esc_html__( 'Testing…', 'mlsimport' ),
						'connectFailed'     => esc_html__( 'Could not connect — please check your username or email and password.', 'mlsimport' ),
						'disconnectConfirm' => esc_html__( 'Disconnect this site from your mlsimport.com account? Imports will stop until you reconnect.', 'mlsimport' ),
							'removeConfirm'     => esc_html__( 'Remove this MLS connection? Its credentials and field mapping are deleted; already-imported listings and tasks stay.', 'mlsimport' ),
						/* translators: 1: step number, 2: step name, 3: slot being filled, 4: plan connection cap. */
						'drawerStepNote'    => esc_html__( 'Step %1$s of 3 — %2$s · slot %3$s of %4$s', 'mlsimport' ),
						'drawerStepNames'   => array(
							esc_html__( 'pick your MLS', 'mlsimport' ),
							esc_html__( 'credentials', 'mlsimport' ),
							esc_html__( 'connection test', 'mlsimport' ),
						),
						/* translators: 1: MLS name. Provider type and id are internal and not shown. */
						'drawerSummary'     => esc_html__( '%1$s', 'mlsimport' ),
						'drawerAddTitle'    => esc_html__( 'Add MLS', 'mlsimport' ),
						'drawerEditTitle'   => esc_html__( 'Edit MLS connection', 'mlsimport' ),
						/* translators: 1: step number, 2: step name. */
						'drawerStepNoteEdit' => esc_html__( 'Step %1$s of 3 — %2$s', 'mlsimport' ),
						'drawerEditSaved'   => esc_html__( '✓ Connection test passed — credentials updated.', 'mlsimport' ),
						'drawerNextNoteEdit' => esc_html__( 'Next: a passed test saves the new credentials — imports use them right away.', 'mlsimport' ),
						// Painted the moment the add request answers (#325); the
						// separate seed request then settles it to one of the two below.
						'drawerSeeding'     => esc_html__( '✓ Connection test passed — connection saved. Seeding field mapping…', 'mlsimport' ),
						'drawerSaved'       => esc_html__( '✓ Connection test passed — connection saved.', 'mlsimport' ),
						'drawerSavedNoSeed' => esc_html__( '✓ Connection saved — field mapping could not be seeded yet; open Field Options to retry.', 'mlsimport' ),
						// Server refusals arrive with their own message; this
						// string only covers a failed request itself.
						'drawerFailed'      => esc_html__( 'The request failed — please try again.', 'mlsimport' ),
						'drawerNoFields'    => esc_html__( 'We could not determine this MLS\'s credential fields — please contact us.', 'mlsimport' ),
					),
				)
			);
		}

		// Searchable City/County multi-select — only on the Import Task edit screen.
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_type = $screen ? (string) $screen->post_type : '';
		// Also on the Listing Changes page: its notification filter reuses the
		// same City picker.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_listing_changes = isset( $_GET['page'] ) && 'mlsimport_listing_changes' === sanitize_key( wp_unslash( $_GET['page'] ) );
		if ( $is_listing_changes || $this->mlsimport_is_import_task_edit_screen( (string) $hook_suffix, $post_type ) ) {
			wp_enqueue_script( 'mlsimport-searchable-select', plugin_dir_url( __FILE__ ) . 'js/mlsimport-searchable-select.js', array(), MLSIMPORT_VERSION, true );
		}

		// Deactivation exit survey — only needed on the Plugins screen.
		if ( 'plugins.php' === $hook_suffix ) {
			// Enqueue the survey modal script and hand it the nonce, options and i18n.
			wp_enqueue_script( 'mlsimport-deactivation-survey', plugin_dir_url( __FILE__ ) . 'js/mlsimport-deactivation-survey.js', array( 'jquery' ), MLSIMPORT_VERSION, true );
			wp_localize_script( 'mlsimport-deactivation-survey', 'mlsimport_deact_survey', array(
				'ajax_url'        => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( 'mlsimport_exit_survey' ),
				'plugin_basename' => plugin_basename( MLSIMPORT_PLUGIN_PATH . 'mlsimport.php' ),
				'options'         => $this->get_exit_survey_options(),
				'i18n'            => array(
					'title'             => esc_html__( 'Before you go — quick question', 'mlsimport' ),
					'intro'             => esc_html__( 'Why are you deactivating MLS Import? Your answer helps us improve.', 'mlsimport' ),
					'other_placeholder' => esc_html__( 'Tell us more (optional)', 'mlsimport' ),
					'submit'            => esc_html__( 'Submit & Deactivate', 'mlsimport' ),
					'skip'              => esc_html__( 'Skip & Deactivate', 'mlsimport' ),
				),
			) );
		}

	}





	/**
	 * Register the administration menu for this plugin into the WordPress Dashboard menu.
	 *
	 * Adds the top-level "MLS Import Settings" page and the "Import History"
	 * submenu; in standalone mode it also adds the separate "Design Settings"
	 * React page and enqueues its bundle only on that hook.
	 *
	 * @since    1.0.0
	 */
	public function add_plugin_admin_menu() {
		// Top-level settings menu (capability: administrator).
		add_menu_page(
			esc_html__( 'MLS Import Settings', 'mlsimport'),
			esc_html__( 'MLS Import Settings', 'mlsimport' ),
			'administrator',
			'mlsimport_plugin_options',
			array( $this, 'display_plugin_setup_page' ),
			MLSIMPORT_PLUGIN_URL . '/img/mlsimport_menu.png',
			// Fractional slot right after Import Tasks (21). Fractions are only
			// honoured by add_menu_page, so the two settings pages take 21.1/21.2
			// and leave integer slots 22/23 for the Properties/Agents CPTs — keeping
			// all MLSImport menus grouped above core Comments (25).
			21.1
		);

		// Import History submenu under the settings menu.
		add_submenu_page(
			'mlsimport_plugin_options',
			esc_html__( 'Import History', 'mlsimport' ),
			esc_html__( 'Import History', 'mlsimport' ),
			'administrator',
			'mlsimport_history',
			array( $this, 'display_history_page' )
		);

		// Listing Changes submenu (#222): price / status changes, removals and
		// back-on-market events reported by the MLS. Its own page and list table;
		// Import History is untouched.
		add_submenu_page(
			'mlsimport_plugin_options',
			esc_html__( 'Alerts', 'mlsimport' ),
			esc_html__( 'Alerts', 'mlsimport' ),
			'administrator',
			'mlsimport_listing_changes',
			array( $this, 'display_listing_changes_page' )
		);

		// Standalone (theme_id 990) front-end design. Its own top-level menu,
		// deliberately separate from MLS import settings because it controls
		// the public-facing visuals. React app; see admin/settings-app/.
		if ( function_exists( 'mlsimport_is_standalone_mode' ) && mlsimport_is_standalone_mode() ) {
			// Separate top-level menu for the standalone front-end design app.
			$standalone_hook = add_menu_page(
				esc_html__( 'MLS Import Design Settings', 'mlsimport' ),
				esc_html__( 'MLS Import Design Settings', 'mlsimport' ),
				'manage_options',
				'mlsimport_standalone_settings',
				array( $this, 'display_standalone_settings_page' ),
				MLSIMPORT_PLUGIN_URL . '/img/mlsimport_menu.png',
				21.2
			);

			// Load the React bundle only when this exact page hook is rendering.
			add_action(
				'admin_enqueue_scripts',
				function ( $current_hook ) use ( $standalone_hook ) {
					if ( $current_hook === $standalone_hook ) {
						$this->enqueue_standalone_settings_app();
					}
				}
			);
		}
	}

	/**
	 * Render the AI Assistant page: the on/off switch, the address, Connected AI
	 * apps and AI Activity. The card itself lives in includes/mcp/mlsimport-mcp-admin.php.
	 *
	 * @return void
	 */
	public function display_ai_assistant_page() {
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'MLS Import AI Assistant', 'mlsimport' ) . '</h1>';
		mlsimport_mcp_render_tools_card();
		echo '</div>';
	}

	/**
	 * Render the Standalone Design page — just the React mount point. All
	 * fields, save and validation live in the app (admin/settings-app/) and the
	 * settings REST endpoint.
	 *
	 * @return void
	 */
	public function display_standalone_settings_page() {
		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'MLS Import Design Settings', 'mlsimport' ) . '</h1>';
		echo '<div id="mlsimport-standalone-app"></div>';
		echo '</div>';
	}

	/**
	 * Enqueue the compiled Standalone Design React bundle and its WP component
	 * styles. Dependencies + cache-busting version come from the build's
	 * generated index.asset.php.
	 *
	 * @return void
	 */
	private function enqueue_standalone_settings_app() {
		// The build emits index.asset.php with dependencies + a content hash;
		// bail quietly if the app was never built.
		$asset_file = MLSIMPORT_PLUGIN_PATH . 'admin/settings-app/build/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		// The MLS-logo control opens the native WordPress media modal (wp.media).
		wp_enqueue_media();

		// wp-color-picker (Iris) powers the native colour control in the React app;
		// it pulls in jQuery + iris, so the window.jQuery global is available.
		wp_enqueue_script(
			'mlsimport-standalone-settings',
			MLSIMPORT_PLUGIN_URL . 'admin/settings-app/build/index.js',
			array_merge( $asset['dependencies'], array( 'wp-color-picker' ) ),
			$asset['version'],
			true
		);
		// Enable JS translation loading for the app's strings.
		wp_set_script_translations( 'mlsimport-standalone-settings', 'mlsimport' );

		// The field tree the React app renders from — tabs/sub-tabs/fields generated
		// from the ONE registry (mlsimport_standalone_settings_app_config). The app
		// reads window.mlsimportFields instead of a hard-coded list, so a field added
		// to the registry appears here (and, via the schema, in the Customizer) with
		// no JS change.
		if ( function_exists( 'mlsimport_standalone_settings_app_config' ) ) {
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportFields = ' . wp_json_encode( mlsimport_standalone_settings_app_config() ) . ';',
				'before'
			);
		}

		// Feed the "Arrange Sections" control its catalog (slug + label) from the
		// property section registry, so the list matches what the front end renders.
		if ( function_exists( 'mlsimport_standalone_section_catalog' ) ) {
			$catalog = array();
			foreach ( mlsimport_standalone_section_catalog() as $slug => $label ) {
				$catalog[] = array( 'slug' => $slug, 'label' => $label );
			}
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportSections = ' . wp_json_encode( $catalog ) . ';',
				'before'
			);
		}

		// The Overview "Arrange Fields" control reads the Overview tile catalog — the
		// stat tiles the Overview section can draw (Updated, MLS #, Bedrooms, …).
		if ( function_exists( 'mlsimport_standalone_overview_fields_catalog' ) ) {
			$overview_fields = array();
			foreach ( mlsimport_standalone_overview_fields_catalog() as $slug => $label ) {
				$overview_fields[] = array( 'slug' => $slug, 'label' => $label );
			}
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportOverviewFields = ' . wp_json_encode( $overview_fields ) . ';',
				'before'
			);
		}

		// The agent "Arrange Sections" control reads its own catalog (the agent page's
		// reorderable content-column sections), kept separate from the property catalog.
		if ( function_exists( 'mlsimport_standalone_agent_section_catalog' ) ) {
			$agent_catalog = array();
			foreach ( mlsimport_standalone_agent_section_catalog() as $slug => $label ) {
				$agent_catalog[] = array( 'slug' => $slug, 'label' => $label );
			}
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportAgentSections = ' . wp_json_encode( $agent_catalog ) . ';',
				'before'
			);
		}

		// The archive "Taxonomy filters" control reads its own catalog (the search
		// form's toggleable filter fields), so the on/off toggle list matches what
		// the taxonomy/CPT archive search bar can render.
		if ( function_exists( 'mlsimport_standalone_archive_filters_catalog' ) ) {
			$archive_filters = array();
			foreach ( mlsimport_standalone_archive_filters_catalog() as $slug => $label ) {
				$archive_filters[] = array( 'slug' => $slug, 'label' => $label );
			}
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportArchiveFilters = ' . wp_json_encode( $archive_filters ) . ';',
				'before'
			);
		}

		// The VOW gate's status on/off list reads its own catalog (the RESO
		// statuses Mlsimport_Vow_Gate can hide from visitors who are not registered).
		if ( class_exists( 'Mlsimport_Vow_Gate' ) ) {
			$vow_statuses = array();
			foreach ( Mlsimport_Vow_Gate::status_catalog() as $slug => $label ) {
				$vow_statuses[] = array( 'slug' => $slug, 'label' => $label );
			}
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportVowStatuses = ' . wp_json_encode( $vow_statuses ) . ';',
				'before'
			);
		}

		// The saved MLS logo's preview URL, so the media control can show the
		// current image before the user opens the picker.
		if ( function_exists( 'mlsimport_standalone_mls_logo_url' ) ) {
			wp_add_inline_script(
				'mlsimport-standalone-settings',
				'window.mlsimportLogoUrl = ' . wp_json_encode( mlsimport_standalone_mls_logo_url() ) . ';',
				'before'
			);
		}

		// Component + color-picker styles the React controls rely on, then the
		// app's own stylesheet. Cache-bust by file mtime so edits to the CSS are
		// picked up immediately — the plugin version (MLSIMPORT_VERSION) doesn't
		// change between design tweaks, so keying the ?ver on it left browsers
		// serving a stale cached copy under the same URL.
		$standalone_css_path = MLSIMPORT_PLUGIN_PATH . 'admin/css/mlsimport-standalone-settings.css';
		$standalone_css_ver  = file_exists( $standalone_css_path )
			? (string) filemtime( $standalone_css_path )
			: ( defined( 'MLSIMPORT_VERSION' ) ? MLSIMPORT_VERSION : false );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_style(
			'mlsimport-standalone-settings',
			MLSIMPORT_PLUGIN_URL . 'admin/css/mlsimport-standalone-settings.css',
			array( 'wp-components' ),
			$standalone_css_ver
		);
	}

	/**
	 * Renders the Import History admin page.
	 *
	 * @return void
	 */
	public function display_history_page() {
		// Delegates the whole page to the history partial template.
		include_once plugin_dir_path( __FILE__ ) . 'partials/mlsimport-history.php';
	}

	/**
	 * Renders the Listing Changes admin page (#222).
	 *
	 * @return void
	 */
	public function display_listing_changes_page() {
		// Delegates the whole page to the listing-changes partial template.
		include_once plugin_dir_path( __FILE__ ) . 'partials/mlsimport-listing-changes.php';
	}








	/**
	 * Add a "Settings" action link to this plugin's row on the Plugins page.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array Links with the Settings link prepended.
	 * @since    1.0.0
	 */
	public function add_action_links( $links ) {
		// Build the Settings link and place it before the default action links.
		$settings_link = array(
			'<a href="' . admin_url( 'admin.php?page=mlsimport_plugin_options' ) . '">' . esc_html__( 'Settings', 'mlsimport') . '</a>',
		);
		return array_merge( $settings_link, $links );
	}








	/**
	 * Render the main settings page for this plugin.
	 *
	 * Loads the admin-display partial (whose filename is prefixed with the slug).
	 *
	 * @since    1.0.0
	 */
	public function display_plugin_setup_page() {
		// Delegates the whole page to the slug-prefixed admin-display partial.
		include_once 'partials/' . $this->plugin_name . '-admin-display.php';
	}






	/**
	 * Sanitize/whitelist the main plugin options on save (register_setting callback).
	 *
	 * Copies only the known keys from $input (esc_attr'd), then invalidates the
	 * connection-test / metadata flags and cached tokens/schema so the next page
	 * load re-tests the connection with the new credentials.
	 *
	 * @param array $input Raw submitted options.
	 * @return array Whitelisted, escaped options.
	 * @since    1.0.0
	 */
	public function validate_admin_options( $input ) {
		// Compare the selected MLS before and after this save. Provider credentials
		// remain stored, but state belonging to a different MLS is invalidated.
		$previous_options = get_option( $this->plugin_name . '_admin_options', array() );
		$previous_options = is_array( $previous_options ) ? $previous_options : array();
		$previous_mls_id  = isset( $previous_options['mlsimport_mls_name'] )
			? (string) $previous_options['mlsimport_mls_name']
			: '';

		// Whitelist of accepted option keys (value = label/help metadata, unused
		// beyond documentation here); anything not listed is dropped on save.
		$valid         = array();
		$settings_list = array(
			'auth_username'                     => array(
				'name'    => esc_html__( 'Api auth_username ', 'mlsimport' ),
				'details' => 'to be added',
			),
			'auth_password'                     => array(
				'name'    => esc_html__( 'Api auth_password', 'mlsimport' ),
				'details' => 'to be added',
			),
			'client_id'                         => array(
				'name'    => esc_html__( 'Api client_id', 'mlsimport' ),
				'details' => 'to be added',
			),
			'client_secret'                     => array(
				'name'    => esc_html__( 'client_secret', 'mlsimport' ),
				'details' => 'to be added',
			),
			'redirect_uri'                      => array(
				'name'    => esc_html__( 'redirect_uri', 'mlsimport' ),
				'details' => 'to be added',
			),
			'title_format'                      => array(
				'name'    => esc_html__( 'title_format', 'mlsimport' ),
				'details' => 'to be added',
			),
			'force_rand'                        => array(
				'name'    => esc_html__( 'title_format', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_username'                => array(
				'name'    => esc_html__( 'MLSImport.com Username or email', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_password'                => array(
				'name'    => esc_html__( 'MLSImport.com Password', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_mls_name'                => array(
				'name'    => esc_html__( 'MLSImport Name', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_mls_token'               => array(
				'name'    => esc_html__( 'MLSImport Token', 'mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_tresle_client_id'        => array(
				'name'    => esc_html__( 'MLSImport Tresle Client id', 'mlsimport' ),
				'details' => 'to be added',
			),

                        'mlsimport_tresle_client_secret'    => array(
                                'name'    => esc_html__( 'MLSImport Client Secret', 'mlsimport' ),
                                'details' => 'to be added',
                        ),

                        'mlsimport_connectmls_username'     => array(
                                'name'    => esc_html__( 'MLSImport ConnectMLS Username', 'mlsimport' ),
                                'details' => 'to be added',
                        ),

                        'mlsimport_connectmls_password'     => array(
                                'name'    => esc_html__( 'MLSImport ConnectMLS Password', 'mlsimport' ),
                                'details' => 'to be added',
                        ),

                        'mlsimport_rapattoni_client_id'     => array(
                                'name'    => esc_html__( 'MLSImport Rapattoni Client id','mlsimport'),
                                'details' => 'to be added',
                        ),

			'mlsimport_rapattoni_client_secret' => array(
				'name'    => esc_html__( 'MLSImport Rapattoni Secret', 'mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_rapattoni_username'      => array(
				'name'    => esc_html__( 'MLSImport Rapattoni Username', 'mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_rapattoni_password'      => array(
				'name'    => esc_html__( 'MLSImport Rapattoni Password', 'mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_paragon_client_id'       => array(
				'name'    => esc_html__( 'MLSImport Paragon Client id','mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_paragon_client_secret'   => array(
				'name'    => esc_html__( 'MLSImport Paragon Secret', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_realtorca_client_id'       => array(
				'name'    => esc_html__( 'MLSImport Realtor.ca Client id','mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_realtorca_client_secret'   => array(
				'name'    => esc_html__( 'MLSImport Realtor.ca Secret', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_brightmls_client_id'       => array(
				'name'    => esc_html__( 'MLSImport BrightMLS Client id', 'mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_brightmls_client_secret'   => array(
				'name'    => esc_html__( 'MLSImport BrightMLS Secret', 'mlsimport' ),
				'details' => 'to be added',
			),

			'mlsimport_theme_used'              => array(
				'name'    => esc_html__( 'Your Wordpress Theme', 'mlsimport' ),
				'details' => 'to be added',
			),
			'mlsimport_mls_name_front'          => array(
				'name'    => '',
				'details' => 'to be added',
			),
			'mlsimport-disable-logs'            => array(
				'name'    => '',
				'details' => 'to be added',
			),
		);

		// Copy each whitelisted key; missing/empty => ''. Credential fields
		// (passwords/secrets/tokens) are stored verbatim — esc_attr() would
		// entity-encode & < > " ' and corrupt them on every re-save (#204).
		// Non-credential fields keep the historical esc_attr() treatment.
		foreach ( $settings_list as $key => $setting ) {
			if ( ! isset( $input[ $key ] ) || empty( $input[ $key ] ) ) {
				$valid[ $key ] = '';
				// The theme select lives on the Tools tab, so a form that posts
				// this option group without it (the account form) must not blank
				// the saved theme. A blank theme was sent as theme_id 0 to the
				// SaaS, which then mapped nothing onto the theme keys while the
				// adapter still detected WpResidence (#358). The saved choice
				// survives a save that does not carry the field.
				if ( 'mlsimport_theme_used' === $key && isset( $previous_options[ $key ] ) ) {
					$valid[ $key ] = $previous_options[ $key ];
				}
			} elseif ( mlsimport_is_credential_key( $key ) ) {
				$valid[ $key ] = trim( (string) $input[ $key ] );
			} else {
				$valid[ $key ] = esc_attr( $input[ $key ] );
			}
		}

		$new_mls_id = isset( $valid['mlsimport_mls_name'] ) ? (string) $valid['mlsimport_mls_name'] : '';
		if ( $previous_mls_id !== $new_mls_id ) {
			Mlsimport_Provider_Family::clear_active_state();
		} else {
			// Same MLS but possibly new credentials: force the next request to log in again.
			Mlsimport_Provider_Family::clear_access_tokens();
		}

		// Credentials may have changed: force a fresh connection test + metadata
		// pull. The populated flag is per-connection (#275) — clear it for the
		// MLS being SAVED, leaving other connections' gathered state isolated.
		delete_option( 'mlsimport_connection_test' );
		mlsimport_delete_connection_option( 'mlsimport_mls_metadata_populated', (int) $new_mls_id );

		// Reset cached encoding and drop cached token/schema transients.
		update_option( 'mlsimport_encoding_array', '' );
		delete_transient( 'mlsimport_token_request' );
		delete_transient( 'mlsimport_schema' );
		delete_transient( 'mlsimport_plugin_data_schema' );

		delete_transient( 'mlsimport_saas_token' );
		return $valid;
	}





	/**
	 * Validate the MLS-sync option group on save (register_setting callback).
	 *
	 * Copies a fixed whitelist of sync/import parameter keys straight through.
	 *
	 * @param array $input Raw submitted sync settings.
	 * @return array Whitelisted sync settings.
	 * @since    1.0.0
	 */
	public function validate_admin_mls_sync( $input ) {
		$valid = array();

		// Fixed whitelist of sync parameters (price, title, agent/user, the enum
		// filters and their "select-all" _check flags).
		$field_import = array( 'force_rand', 'min_price', 'max_price', 'title_format', 'property_agent', 'property_user', 'City', 'City_check', 'CountyOrParish', 'CountyOrParish_check', 'MlsStatus', 'MlsStatus_check', 'PropertySubType', 'PropertySubType_check', 'PropertyType', 'PropertyType_check',
		'StandardStatus_delete', 'StandardStatus_delete_check', 'InternetEntireListingDisplayYN', 'InternetAddressDisplayYN' );
		// Pass each whitelisted key through unchanged.
		foreach ( $field_import as $key ) {
			$valid[ $key ] = $input[ $key ];
		}

		return $valid;
	}



	/**
	 * Register all plugin option groups with the Settings API and bind each to
	 * its validation callback. Hooked on admin_init.
	 */
	public function options_update() {
		// Field Configuration is intentionally absent: it is form-free and only the
		// deep module's compact command endpoint may mutate its option.
		register_setting( $this->plugin_name . '_admin_options', $this->plugin_name . '_admin_options', array( $this, 'validate_admin_options' ) );
		register_setting( $this->plugin_name . '_admin_mls_sync', $this->plugin_name . '_admin_mls_sync', array( $this, 'validate_admin_mls_sync' ) );
		// The standalone option is registered in class-mlsimport-standalone-settings.php
		// (on init, with show_in_rest) so the dedicated React design page can read/write it.
	}

	/**
	 * Update-option hook for the field-select group: ask the active theme
	 * adapter to (re)register its custom fields/taxonomies for the mapped fields.
	 */
	public function update_option_mlsimport_admin_fields_select() {

		// Delegate to the theme adapter to sync its custom fields.
		$this->env_data->enviroment_custom_fields( $this->plugin_name );
	}


	/**
	 * Register the "Hidden Fields" metabox on the theme's property post type.
	 *
	 * Only added when the theme adapter exposes get_property_post_type().
	 */
	public function mlsimport_meta_options() {
		// Add the metabox to whatever post type the active theme uses for listings.
		if ( method_exists( $this->env_data, 'get_property_post_type' ) ) {
			add_meta_box( 'mlsimport_hidden_fields', esc_html__( 'Mls Import Hidden Fields', 'mlsimport' ), array( $this, 'mlsimport_hidden_fields' ), $this->env_data->get_property_post_type(), 'normal', 'low' );
		}
	}

	/**
	 * Render the "Hidden Fields" metabox for a single property post.
	 *
	 * Shows the ListingKey, the source Import Task (inserted/updated), any
	 * protected statuses, every admin-flagged imported field value, and the
	 * property change history.
	 */
	public function mlsimport_hidden_fields() {
		global $post;

		// The active projection keeps disappeared MLS fields out of the metabox.
		$options = mlsimport_active_field_configuration();

		// Which Import Task created / last updated this property, and its RESO key.
		$MLSimport_item_inserted = get_post_meta( $post->ID, 'MLSimport_item_inserted', true );
		$MLSimport_item_updated = get_post_meta( $post->ID, 'MLSimport_item_updated', true );
		$listing_key = get_post_meta( $post->ID, '_mlsimport_listing_key', true );

		// Get the import task ID to retrieve protected statuses
		// (prefer the inserting task, fall back to the updating task).
		$import_task_id = !empty( $MLSimport_item_inserted ) ? $MLSimport_item_inserted : ( !empty( $MLSimport_item_updated ) ? $MLSimport_item_updated : null );
		$mlsImportItemStatusProtect = $import_task_id ? get_post_meta( $import_task_id, 'mlsimport_item_standardstatusprotect', true ) : null;

		// Check if the ListingKey exists
		if ( !empty( $listing_key ) ) {
			echo 'ListingKey: ' . esc_html( $listing_key ) . '<br>';
		}

		// Check if MLSimport_item_inserted exists
		if ( !empty( $MLSimport_item_inserted ) ) {
			echo 'Added via MLS item id: ' . esc_html( $MLSimport_item_inserted ) . ' - ' . esc_html( get_the_title( $MLSimport_item_inserted ) ) . '<br>';
		}

		// Check if MLSimport_item_updated exists
		if ( !empty( $MLSimport_item_updated ) ) {
			echo 'Updated via MLS item id: ' . esc_html( $MLSimport_item_updated ) . ' - ' . esc_html( get_the_title( $MLSimport_item_updated ) ) . '<br>';
		}

		// Show any protected statuses (array or scalar) configured on the task.
		if(!empty($mlsImportItemStatusProtect)) {
			if(is_array($mlsImportItemStatusProtect)) {
				echo 'Protected statuses: ' .  esc_html( implode(', ', $mlsImportItemStatusProtect) ) . '<br>';
			} else {
				echo 'Protected statuses: ' .  esc_html($mlsImportItemStatusProtect) . '<br>';
			}
		}

		// Print each admin-flagged field: label + stored meta value.
		foreach ( ( is_array( $options ) && ! empty( $options['mls-fields-admin'] ) ? $options['mls-fields-admin'] : array() ) as $key => $value ) {
			// Only fields explicitly marked for admin display (flag === 1).
			if ( 1 === intval($options['mls-fields-admin'][ $key ] ) ) {
				// Prefer a custom label if one was set for this field.
				$display_label = $key;
				if ( isset( $options['mls-fields-label'][ $key ] ) &&  '' !== $options['mls-fields-label'][ $key ] ) {
					$display_label = $options['mls-fields-label'][ $key ];
				}

				// Resolve the stored value. Standalone (990) stores every imported
				// field as mlsimport_<Field> (with an _x_ fallback); the theme modes
				// store them lowercase (except ListingKey). Reading the wrong casing
				// is why hidden fields (e.g. ParcelNumber) showed here without a value.
				if ( function_exists( 'mlsimport_is_standalone_mode' ) && mlsimport_is_standalone_mode() && function_exists( 'mlsimport_property_field_value' ) ) {
					$field_value = mlsimport_property_field_value( (int) $post->ID, (string) $key );
				} else {
					// Issue #286: the identity is protected meta, never a lowercased
					// theme custom field.
					$meta_key    = ( 'ListingKey' !== $key ) ? strtolower( $key ) : '_mlsimport_listing_key';
					$field_value = (string) get_post_meta( $post->ID, $meta_key, true );
				}
				?>

				<strong><?php echo esc_html($display_label);?>:</strong>
				<?php echo esc_html( $field_value ); ?> </br>
				<?php
			}
		}
		?>
		
		<h2 style="font-weight:bold;padding-left:0px;"><?php esc_html_e( 'Mls Import History', 'mlsimport' ); ?></h2>
		<?php
		// Property change history (only populated when history logging is enabled).
		$meta = get_post_meta( $post->ID, 'mlsimport_property_history', true );
		if ( '' === trim( $meta )  ) { ?>
			<strong><?php esc_html_e( 'Property history is blank - you can enable it in Settings/ Tools page', 'mlsimport' ); ?></strong>
		<?php
		} else {
			print wp_kses_post($meta);
		}
	}




	/**
	 * AJAX (Tools page): clear all MLSImport caches/transients and the
	 * metadata-populated flag, forcing the next request to re-fetch everything.
	 *
	 * Nonce + administrator capability here; the clearing itself is
	 * mlsimport_tools_clear_cache() (includes/mlsimport-admin-tools.php),
	 * shared with the clear-cache AI tool.
	 */
	function mlsimport_delete_cache() {

		// CSRF: Tools-page nonce.
		check_ajax_referer( 'mlsimport_tool_actions', 'security' );

		// A nonce proves where the request came from, not who sent it.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', '', array( 'response' => 403 ) );
		}

		mlsimport_tools_clear_cache();

		die( 'deleted' );
	}

	/**
	 * AJAX (Tools page): reset the field-mapping configuration so the field
	 * selector starts fresh (also clears the metadata-populated flag).
	 *
	 * Nonce + administrator capability here; the clearing itself is
	 * mlsimport_tools_clear_fields_data() (includes/mlsimport-admin-tools.php),
	 * shared with the clear-field-data AI tool. This button clears the
	 * CURRENT connection only (#275).
	 */
	function mlsimport_clear_fields_data() {

		// CSRF: Tools-page nonce.
		check_ajax_referer( 'mlsimport_tool_actions', 'security' );

		// A nonce proves where the request came from, not who sent it.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Unauthorized', '', array( 'response' => 403 ) );
		}

		mlsimport_tools_clear_fields_data();

		die( 'deleted' );
	}

	/**
	 * AJAX (Tools page): return the terms of a taxonomy for the "delete
	 * properties by term" picker. Admin-only; validates the taxonomy exists.
	 *
	 * @return void Emits a JSON success payload of {slug,name,count} rows.
	 */
	function mlsimport_get_taxonomy_terms() {
		// CSRF + capability.
		check_ajax_referer( 'mlsimport_tool_actions', 'security' );
		if ( ! current_user_can( 'administrator' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		// Reject unknown taxonomies.
		$taxonomy = sanitize_text_field( wp_unslash( $_POST['taxonomy'] ) );
		if ( ! taxonomy_exists( $taxonomy ) ) {
			wp_send_json_error( 'Invalid taxonomy' );
		}

		// The term list is shared with the list-delete-terms AI tool.
		wp_send_json_success( mlsimport_tools_taxonomy_terms( $taxonomy ) );
	}

	/**
	 * AJAX (Tools page): delete imported properties matching selected taxonomy
	 * terms, in batches of 5. Admin-only. Reports progress so the client can
	 * loop until done; refreshes term counts once the last batch completes.
	 *
	 * The batch itself is mlsimport_tools_delete_properties_batch()
	 * (includes/mlsimport-admin-tools.php), shared with the
	 * delete-properties-by-term AI tool.
	 *
	 * @return void Emits a JSON success payload {deleted,remaining,total,done}.
	 */
	function mlsimport_delete_properties() {
		// CSRF + capability.
		check_ajax_referer( 'mlsimport_tool_actions', 'security' );

		if ( ! current_user_can( 'administrator' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		// Selected taxonomy and its chosen term slugs.
		$taxonomy = sanitize_text_field( wp_unslash( $_POST['mlsimport_delete_category'] ) );
		$terms    = array();

		// Collect and sanitize the selected term slugs.
		if ( isset( $_POST['mlsimport_delete_category_term'] ) && is_array( $_POST['mlsimport_delete_category_term'] ) ) {
			foreach ( $_POST['mlsimport_delete_category_term'] as $term ) {
				$terms[] = sanitize_text_field( wp_unslash( $term ) );
			}
		}

		// Require a taxonomy.
		if ( '' === $taxonomy ) {
			wp_send_json_error( esc_html__( 'Please select a taxonomy', 'mlsimport' ) );
		}

		// Require at least one term.
		if ( empty( $terms ) ) {
			wp_send_json_error( esc_html__( 'Please select at least one term', 'mlsimport' ) );
		}

		// Delete one batch and report progress back to the client loop.
		wp_send_json_success( mlsimport_tools_delete_properties_batch( $taxonomy, $terms ) );
	}







	/**
	 * Convert a PHP shorthand byte value (e.g. "256M", "1G", "-1") to bytes.
	 *
	 * @param  string|int $value Raw ini/constant value.
	 * @return int               Bytes, or -1 for an unlimited (-1) setting.
	 */
	private function mlsimport_parse_bytes( $value ) {
			$value = trim( (string) $value );
			if ( '' === $value ) {
					return 0;
			}
			if ( '-1' === $value ) {
					return -1; // Unlimited.
			}
			$unit   = strtolower( substr( $value, -1 ) );
			$number = (int) $value;
			switch ( $unit ) {
					case 'g':
							$number *= 1024 * 1024 * 1024;
							break;
					case 'm':
							$number *= 1024 * 1024;
							break;
					case 'k':
							$number *= 1024;
							break;
			}
			return $number;
	}

	/**
	 * Print admin warnings when the PHP/WordPress environment is too constrained
	 * for large imports (effective memory below 256MB, or a positive
	 * max_execution_time below 600s). Suppressed during AJAX and on the
	 * onboarding screen.
	 *
	 * Memory is judged from the effective runtime limit: the larger of
	 * WP_MEMORY_LIMIT (wp-config) and the actual PHP ini memory_limit
	 * (which may be raised at the server/php.ini level), and -1 counts as
	 * unlimited. This avoids a false warning when memory is fine but only set
	 * outside wp-config.php.
	 */
	public function mlsimport_saas_setting_up() {
			// Do not output warnings during AJAX requests
			if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ||
					( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
					return;
			}

			// Skip all warnings on the onboarding wizard.
			$is_onboarding = isset( $_GET['page'] ) && 'mlsimport-onboarding' === $_GET['page'];
			if ( $is_onboarding ) {
					return;
			}

			// Effective memory limit: the larger of wp-config's WP_MEMORY_LIMIT and
			// the actual PHP runtime limit; either being -1 means unlimited.
			$min_bytes   = 256 * 1024 * 1024;
			$wp_bytes    = $this->mlsimport_parse_bytes( WP_MEMORY_LIMIT );
			$php_bytes   = $this->mlsimport_parse_bytes( ini_get( 'memory_limit' ) );
			$memory_ok   = ( -1 === $wp_bytes ) || ( -1 === $php_bytes )
							|| ( $wp_bytes >= $min_bytes ) || ( $php_bytes >= $min_bytes );

			// Memory-limit warning.
			if ( ! $memory_ok ) { ?>
					<div class="mlsimport_warning long_warning">
							<?php
							printf(
								/* translators: 1: current WordPress memory limit, 2: URL to the WordPress documentation on increasing memory. */
								wp_kses(
									__( '<strong>WordPress Memory Limit</strong> is set to <strong>%1$s</strong>. Allocated Memory should be at least <strong>256MB</strong>. Please refer to: <a href="%2$s" target="_blank">Increasing memory allocated to PHP</a>', 'mlsimport' ),
									array(
										'strong' => array(),
										'a'      => array(
											'href'   => array(),
											'target' => array(),
										),
									)
								),
								esc_html( WP_MEMORY_LIMIT ),
								'https://wordpress.org/support/article/editing-wp-config-php/#increasing-memory-allocated-to-php'
							);
							?>
					</div>
			<?php
			}

			// Execution-time warning: 0 or -1 means unlimited (fine); only a
			// positive value below 600s is flagged.
			$max_time = (int) ini_get( 'max_execution_time' );
			if ( $max_time > 0 && $max_time < 600 ) {
			?>
				<div class="mlsimport_warning long_warning">
				<?php
				printf(
					/* translators: %s: current max_execution_time value. */
					wp_kses(
						__( 'Your <strong>max_execution_time</strong> setting in php is set to <strong>%s</strong>. Importing hundreds of listings requires extra time. Please set max_execution_time to <strong>0 (unlimited)</strong>. If that is not possible, set it to a minimum of <strong>600 (10 minutes)</strong>.', 'mlsimport' ),
						array( 'strong' => array() )
					),
					esc_html( $max_time )
				);
				?>
				</div>

			<?php
			}
	}

        /**
         * Test the configured MLS credentials against the SaaS API.
         *
		 * Resolves the selected Provider Family, asks its adapter for the exact
		 * active credentials, PATCHes only those values to the 'clients' endpoint,
		 * and stores/clears the connection flag from the API result.
         *
         * @since    4.0.1
         * @return array|void The API response, or void on an early return.
         */
	public function mlsimport_saas_check_mls_connection() {

		// Resolve the active Provider Family once. A saved type is authoritative;
		// older settings without one use the module's numeric compatibility map.
		$options    = get_option( $this->plugin_name . '_admin_options' );
		$options    = is_array( $options ) ? $options : array();
		$mls_id     = isset( $options['mlsimport_mls_name'] )
			? sanitize_text_field( trim( $options['mlsimport_mls_name'] ) )
			: '';
		$saved_type = Mlsimport_Provider_Family::saved_type( $mls_id );
		$provider   = Mlsimport_Provider_Family::adapter( $saved_type, $mls_id, $this->theme_importer );

		// Build one safe payload. Missing credentials and unsupported saved types
		// stop here, before the network request, with the module's stable error.
		if ( ! $provider->supported() ) {
			delete_option( 'mlsimport_connection_test' );
			return array(
				'success' => false,
				'error'   => $provider->error(),
			);
		}

		$payload_result = $provider->connection_test_payload( $options, $mls_id );
		if ( ! $payload_result['success'] ) {
			delete_option( 'mlsimport_connection_test' );
			return array(
				'success' => false,
				'error'   => $payload_result['error'],
				'missing' => $payload_result['missing'],
			);
		}
		$values = $payload_result['payload'];

		// PATCH the credentials to the SaaS 'clients' endpoint, which validates
		// them against the live MLS and reports back whether it "tested".
		// NOTE: mlsimport_connections_patch_test() (Connections screen —
		// shared by the per-row Test #280 and the Add-MLS drawer #281) mirrors
		// this PATCH + #276 contract sequence for record-scoped tests — a
		// contract change must land in that helper and here.
		$answer = $this->theme_importer->globalApiRequestSaas( 'clients', $values, 'PATCH' );
		// Some clients responses include the authoritative MLS configuration. Save
		// its type beside this MLS ID so later requests no longer need ID fallback.
		if ( isset( $answer['mls_data']['type'] ) ) {
			Mlsimport_Provider_Family::remember_type( $answer['mls_data']['type'], $mls_id );
		}

		// The PATCH is mls_id-scoped (#276): apply the returned mls_data block to
		// exactly this connection's registry record. The echo guard inside refuses
		// a block that does not name this MLS, so a misrouted/legacy response can
		// never overwrite another connection.
		if ( isset( $answer['mls_data'] ) && is_array( $answer['mls_data'] ) ) {
			mlsimport_apply_client_block( $answer['mls_data'], (int) $mls_id );
		}
		// The stable not_entitled rejection marks THIS connection only; the error
		// itself still returns to the caller below, so it is never silent.
		if ( mlsimport_response_not_entitled( $answer ) ) {
			mlsimport_mark_connection_not_entitled( (int) $mls_id );
		}




		// Persist the connection-test flag only on a confirmed successful test;
		// any other outcome clears it (and the metadata flag) so the UI re-tests.
		$mlsimport_tested_ok = isset( $answer['success'] ) && true === $answer['success']
			&& isset( $answer['tested'] ) && true === $answer['tested'];
		if ( $mlsimport_tested_ok ) {
			update_option( 'mlsimport_connection_test', 'yes' );
			mlsimport_telemetry_set_once( 'mls_connected_at', time() );
		} else {
			delete_option( 'mlsimport_connection_test' );
			mlsimport_delete_connection_option( 'mlsimport_mls_metadata_populated' );
		}

		// Mirror the outcome into this connection's registry record (#277):
		// the cron gate reads record status for every non-current connection,
		// so the record must stay truthful, not only the global flag above.
		mlsimport_connection_record_test_result( (int) $mls_id, $mlsimport_tested_ok );

		return $answer;
	}

        /**
         * AJAX handler for the plugin-deactivation exit survey.
         *
         * Thin wrapper: it verifies the nonce and capability, sanitizes input,
         * delegates the real work to mlsimport_exit_survey_record(), and POSTs
         * the result to the SaaS API. The POST is fire-and-forget — a failed or
         * not-yet-deployed endpoint must never stop the admin from deactivating.
         */
        public function mlsimport_exit_survey_submit() {
                check_ajax_referer( 'mlsimport_exit_survey', 'security' );
                if ( ! current_user_can( 'administrator' ) ) {
                        wp_send_json_error( 'Unauthorized' );
                }

                $input = array(
                        'reason'  => sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) ),
                        'details' => sanitize_textarea_field( wp_unslash( $_POST['details'] ?? '' ) ),
                );

                // Only record a recognized reason; an unknown value is dropped
                // silently rather than blocking the user or storing junk.
                if ( $this->mlsimport_exit_survey_is_valid_reason( $input['reason'] ) ) {
                        $payload = $this->mlsimport_exit_survey_record( $input );
                        try {
                                ThemeImport::globalApiRequestSaas( 'user-activity', $payload, 'POST' );
                        } catch ( \Throwable $e ) {
                                // Swallow: deactivation proceeds regardless of transport failure.
                        }
                }

                wp_send_json_success();
        }

        /**
         * Whether a submitted exit-survey reason is one of the known options.
         *
         * Pure predicate — no WordPress functions, no translation.
         */
        private function mlsimport_exit_survey_is_valid_reason( string $reason ): bool {
                return in_array( $reason, $this->mlsimport_exit_survey_reasons(), true );
        }

        /**
         * Whether the current admin request is the Import Task (mlsimport_item)
         * post edit screen. Used to scope the Select2 asset enqueue so the
         * searchable-select library does not load across all of wp-admin.
         *
         * @param string $hook_suffix Current admin page hook suffix.
         * @param string $post_type   Post type of the screen being rendered.
         */
        private function mlsimport_is_import_task_edit_screen( string $hook_suffix, string $post_type ): bool {
                return 'mlsimport_item' === $post_type
                        && in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true );
        }

        /**
         * Extra CSS class for an Import Task select field. City and County lists
         * can hold 300+ entries, so they are upgraded to a searchable multi-select
         * (Select2) via this marker class; every other field keeps the plain select.
         *
         * @param string $field_key Field key from the $field_import definition.
         * @return string Leading-space class string, or '' when not searchable.
         */
        private function mlsimport_searchable_select_class( string $field_key ): string {
                return in_array( $field_key, array( 'City', 'CountyOrParish' ), true )
                        ? ' mlsimport-searchable-select'
                        : '';
        }

        /**
         * Exit-survey testable core: resolve identity and count, build payload.
         *
         * Calls no dying functions — the AJAX wrapper handles nonce/capability
         * and wp_send_json_*. Always returns the payload to transmit.
         *
         * @param array $input Sanitized survey input (reason, details).
         */
        private function mlsimport_exit_survey_record( array $input ): array {
                $opts = get_option( 'mlsimport_admin_options', array() );
                if ( empty( $opts['mlsimport_install_uuid'] ) ) {
                        $opts['mlsimport_install_uuid'] = wp_generate_uuid4();
                        update_option( 'mlsimport_admin_options', $opts );
                }

                $count = (int) get_option( 'mlsimport_deactivation_count', 0 ) + 1;
                update_option( 'mlsimport_deactivation_count', $count );

                $reason  = (string) ( $input['reason'] ?? '' );
                $options = $this->get_exit_survey_options();

                return array(
                        'event_type'         => 'exit_survey',
                        'reason'             => $reason,
                        'reason_label'       => $options[ $reason ] ?? '',
                        'details'            => (string) ( $input['details'] ?? '' ),
                        'account'            => (string) ( $opts['mlsimport_username'] ?? '' ),
                        'install_uuid'       => $opts['mlsimport_install_uuid'],
                        'deactivation_count' => $count,
                        'environment'        => wp_get_environment_type(),
                        'site_url'           => home_url(),
                        'admin_email'        => (string) get_option( 'admin_email' ),
                        'timestamp'          => time(),
                );
        }

        /**
         * The known exit-survey reason keys — the single source of truth.
         *
         * Pure: keys only, no labels, no translation. The label map
         * (get_exit_survey_options) builds on top of this for the modal.
         *
         * @return string[]
         */
        private function mlsimport_exit_survey_reasons(): array {
                return array(
                        'built_website',
                        'no_leads',
                        'technical_issues',
                        'too_expensive',
                        'switched_tool',
                        'other',
                );
        }

        /**
         * Exit-survey reason key => display label, for the modal and payload.
         *
         * Uses translation, so it is not exercised by the pure unit suite —
         * is_valid_reason() relies on mlsimport_exit_survey_reasons() instead.
         *
         * @return array<string,string>
         */
        private function get_exit_survey_options(): array {
                return array(
                        'built_website'    => esc_html__( "Built the website, don't need ongoing sync", 'mlsimport' ),
                        'no_leads'         => esc_html__( 'Not getting leads from my site', 'mlsimport' ),
                        'technical_issues' => esc_html__( "Technical issues I couldn't fix", 'mlsimport' ),
                        'too_expensive'    => esc_html__( 'Too expensive', 'mlsimport' ),
                        'switched_tool'    => esc_html__( 'Switched to another tool', 'mlsimport' ),
                        'other'            => esc_html__( 'Other', 'mlsimport' ),
                );
        }






	/**
	 * Return a valid SaaS API bearer token, using the cached transient when
	 * present, otherwise requesting a fresh one and caching it for ~58 minutes.
	 *
	 * @since    4.0.1
	 * @return string|array The token string, or the raw answer/'' on failure.
	 */
	public function mlsimport_saas_get_mls_api_token_from_transient() {

		// Prefer the cached token.
		$token = get_transient( 'mlsimport_saas_token' );

		// Cache miss/empty: request a new token and cache it on success.
		if ( false === $token || '' ===  $token  ) {
			$token_json_answer = $this->mlsimport_saas_get_mls_api_token();

			if ( isset( $token_json_answer['success'] ) && true ===  $token_json_answer['success']  ) {
				$token = $token_json_answer['token'];

				// 3500s < the token's 1h life, leaving headroom before expiry.
				set_transient( 'mlsimport_saas_token', $token, 3500 );
			}
		}

		return $token;
	}


	/**
	 * Request a fresh SaaS API token using the stored account username/password.
	 *
	 * If the selected MLS changed since the last run, all cached token/metadata
	 * transients and the field-select option are purged first so nothing leaks
	 * across providers. Returns '' when credentials are missing.
	 *
	 * @since    4.0.1
	 * @return array|string The 'token' API response, or '' when unconfigured.
	 */
	protected function mlsimport_saas_get_mls_api_token() {
		$values  = array();
		$options = get_option( $this->plugin_name . '_admin_options' );
 	
		// Check if the MLS provider has changed since the last run
		$prev_mls = get_option( 'mlsimport_prev_mls_name', '' );


		$username = '';
		if ( isset( $options['mlsimport_username'] ) ) {
			$username = sanitize_text_field( trim( $options['mlsimport_username'] ) );
		}

		$password = '';
		if ( isset( $options['mlsimport_password'] ) ) {
			// Credentials are sent verbatim: sanitize_text_field() strips
			// %[hex][hex] sequences and would corrupt the password (#204).
			$password = trim( (string) $options['mlsimport_password'] );
		}
		$mls_name = '';
		if ( isset( $options['mlsimport_mls_name'] ) ) {
			$mls_name = sanitize_text_field( trim( $options['mlsimport_mls_name'] ) );
		}

		$mls_token = '';
		if ( isset( $options['mlsimport_mls_token'] ) ) {
			$mls_token = sanitize_text_field( trim( $options['mlsimport_mls_token'] ) );
		}

		// Provider switch detected: purge all cross-provider cached state.
		if ( $prev_mls !== '' && $prev_mls !== $mls_name ) {
			delete_transient( 'mlsimport_token_request' );
			delete_transient( 'mlsimport_metadata_api_call_data_service_property' );
			delete_transient( 'mls_import_meta_enums' );
			delete_transient( 'mls_import_meta' );
			delete_transient( 'mlsimport_plugin_data_schema' );
			delete_transient( 'mlsimport_ready_to_go_mlsimport_data' );
			delete_transient( 'mlsimport_saas_token' );

			// Flat legacy copies only: per-connection "_{mls_id}" state (#275)
			// deliberately survives an MLS switch so returning to a prior MLS
			// restores its mapping. The save path clears the SAVED MLS's own
			// populated flag, which is what forces the fresh gather.
			delete_option( 'mlsimport_mls_metadata_populated' );

			delete_option( 'mlsimport_admin_fields_select' );
		}

		// Remember the current MLS so the next call can detect a switch.
		update_option( 'mlsimport_prev_mls_name', $mls_name );



		// Credentials to exchange for a token.
		$values['username'] = $username;
		$values['password'] = $password;

		// No account credentials -> nothing to request.
		if ( '' ===  $username  || '' === $password ) {
			return '';
		}

		// POST to the SaaS 'token' endpoint and return its response.
		$theme_Start = new ThemeImport();
		$answer      = $theme_Start::globalApiRequestSaas( 'token', $values, 'POST' );

		// Remember WHY the server said no (403 no subscription vs 401 bad
		// password) so the "not connected" screens can say the right thing.
		mlsimport_account_status_record( $answer );

		return $answer;
	}






	/**
	 * Register the "Set Import data" metabox on the mlsimport_item post type.
	 *
	 * @since    3.0.1
	 */
	public function mlsimport_item_product_metaboxes() {
		// The metabox renders the import-parameter form for an Import Task.
		add_meta_box( 'mlsimport_item_metaboxes-sectionid', __( 'Set Import data', 'mlsimport' ), array( $this, 'mlsimport_saas_display_meta_options' ), 'mlsimport_item', 'normal', 'default' );
	}



	/**
	 * Save the Import Task metabox fields to post meta (save_post callback).
	 *
	 * Only acts on mlsimport_item posts. Checks the request (autosave, nonce,
	 * edit rights) and hands the posted form to mlsimport_task_save_settings()
	 * (includes/mlsimport-task-settings.php), the one function that stores an
	 * Import Task's settings.
	 *
	 * @param int     $post_id Post being saved.
	 * @param WP_Post $post    Post object.
	 * @since    3.0.1
	 */
	public function mlsimport_item_product_save_metaboxes( $post_id, $post ) {

		// Guard against non-post contexts.
		if ( ! is_object( $post ) || ! isset( $post->post_type ) ) {
			return;
		}

		// Only handle Import Task posts.
		if ( 'mlsimport_item' !==  $post->post_type  ) {
			return;
		}

		// Never persist metabox fields from autosaves or revision saves.
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// The nonce rendered by mlsimport_saas_display_meta_options().
		if ( ! isset( $_POST['estate_agent_noncename'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['estate_agent_noncename'] ) ), plugin_basename( __FILE__ ) ) ) {
			return;
		}

		// Import Tasks are admin-only: require edit rights on this task.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// The one save of an Import Task's settings, shared with the AI tool
		// update-task (includes/mlsimport-task-settings.php).
		mlsimport_task_save_settings( (int) $post_id, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
	}


	/**
	 * Render the Import Task metabox content.
	 *
	 * Ensures a live SaaS token + MLS connection, prints a warning and stops if
	 * either is missing, otherwise runs a listing count request and hands off to
	 * generateMetaOptionsHtml() to build the parameter form.
	 *
	 * Rendering this screen is a READ: when the count request fails, its own
	 * error is printed and nothing else happens (issue #295). It does not
	 * diagnose the failure for the user, and it never re-tests the MLS
	 * connection - that PATCHes credentials to the SaaS and rewrites the
	 * connection flags, which merely opening a task must not do.
	 *
	 * @param WP_Post $post The post object.
	 */
        public function mlsimport_saas_display_meta_options($post) {
                // Nonce for the metabox save.
                wp_nonce_field(plugin_basename(__FILE__), 'estate_agent_noncename');
                global $mlsimport;

                // Ensure a token, print env warnings.
                $token = $mlsimport->admin->mlsimport_saas_get_mls_api_token_from_transient();
                $mlsimport->admin->mlsimport_saas_setting_up();

                // Judge the connection THIS task is bound to (#361), not the
                // global flag of the current MLS; the current MLS is still
                // re-tested once when it is not marked connected.
                $is_mls_connected = mlsimport_task_screen_connected((int) $post->ID) ? 'yes' : '';

                // No token -> account not authenticated; stop with a notice
                // that names the reason (no subscription vs wrong password).
                if (trim($token) === '') {
                        echo mlsimport_account_not_connected_html(); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by the builder.
                        return;
                }

                // Token OK but MLS connection failed -> stop with a notice.
                if ('yes' !== $is_mls_connected) {
                        echo '<div class="mlsimport_warning">' . esc_html__('The connection to your MLS was NOT succesful. Please check the authentication token is correct and check your MLS Data Access Application is approved.', 'mlsimport') . '</div>';
                        return;
                }

                // Load current task settings for the form.
                $postId = $post->ID;
                $mlsimportItemHowMany   = esc_html(get_post_meta($postId, 'mlsimport_item_how_many', true));
                $mlsimportItemStatCron  = esc_html(get_post_meta($postId, 'mlsimport_item_stat_cron', true));
                $lastDate                               = get_post_meta($postId, 'mlsimport_last_date', true);
                $status                                 = get_option('mlsimport_force_stop_' . $postId);
                $fieldImport                    = $this->mlsimport_task_fields( mlsimport_task_mls_id( (int) $postId ), true );
                // The TASK's own connection (#277): a bound task displays and
                // requests against its binding; a new/unstamped task resolves
                // to the current connection inside the helper.
                $mlsimportMlsId                 = mlsimport_task_mls_id((int) $postId);

               // Ask the MLS how many listings currently match this task.
               $mlsRequest = $this->mlsimport_make_listing_requests($postId);
			//  print_r($mlsRequest);

               // Surface any API error message inline.
               // This warning is the screen's ONLY explanation of a failed count
               // (issue #295), so it must never come out empty. A rejection the
               // SaaS reports as an error OBJECT - notably the not_entitled 403
               // - carries its reason there and no top-level message, and this
               // request path does not normalize error objects the way
               // globalApiRequestSaas() does.
               $hasError = isset($mlsRequest['success']) && !$mlsRequest['success'];
               if ($hasError) {
                       $errorMessage = $mlsRequest['message'] ?? $mlsRequest['error']['message'] ?? esc_html__('The MLS request failed.', 'mlsimport');
                       // An unsupported Internet display field gets a "Go to
                       // the option" link that scrolls to its dropdown below;
                       // the helper returns '' for every other message.
                       echo '<div class="mlsimport_warning">' . esc_html($errorMessage) . mlsimport_friendly_mls_error_anchor( (string) $errorMessage ) . '</div>';
               }

               // The count is readable only when the response carries 'results'.
               // Every successful listings response does; every failure - an
               // upstream MLS error, an entitlement rejection, a rejected
               // request built here - carries success=false instead, and its
               // real cause was already printed above. So an unreadable count
               // adds nothing to say (issue #295): no second, guessed
               // explanation, and above all no connection re-test - that is a
               // remote credential PATCH, scoped to the CURRENT connection
               // rather than this task's, fired by merely opening a screen.
               $foundItems = isset($mlsRequest['results']) ? intval($mlsRequest['results']) : null;

               // Build and print the parameter form.
               echo $this->generateMetaOptionsHtml($postId, $foundItems, $lastDate, $mlsimportItemHowMany, $mlsimportItemStatCron, $mlsimportMlsId, $fieldImport, $hasError);
       }




	/**
	 * Render the task form. Disable a whole fieldset for each unsupported
	 * filter so its controls cannot be edited or submitted with the task.
	 *
	 * @param int $postId The post ID.
	 * @param int|null $foundItems The number of found items, or null when the
	 *                              count request failed and no count is known.
	 * @param string $lastDate The last date checked.
	 * @param string $mlsimportItemHowMany How many items to import.
	 * @param string $mlsimportItemStatCron The status of the cron job.
	 * @param int $mlsimportMlsId The MLS import ID.
	 * @param array $fieldImport The fields to import.
	 * @return string The generated HTML.
	 */
       private function generateMetaOptionsHtml($postId, $foundItems, $lastDate, $mlsimportItemHowMany, $mlsimportItemStatCron, $mlsimportMlsId, $fieldImport, $hasError = false) {


		// Buffer all HTML and return it as a string.
		ob_start();

                // Decode the saved MLS enums so City/County/PropertyType options can
                // carry their human-readable labels alongside the raw values.
                $metadata_api_call_city          = array();
                $metadata_api_call_county        = array();
                $metadata_api_call_property_type = array();
                $metadata_api_call_country       = array();
		// Enums come from the TASK's connection (#277) so a task bound to a
		// non-current MLS still offers ITS cities/counties/types.
		$mlsimport_mls_metadata_mls_enums = mlsimport_get_connection_option( 'mlsimport_mls_metadata_mls_enums', '', mlsimport_task_mls_id( (int) $postId ) );
		if ('' !== $mlsimport_mls_metadata_mls_enums) {
			$metadata_api_call_full = json_decode($mlsimport_mls_metadata_mls_enums, true);
			if (isset($metadata_api_call_full['global_array']['PropertyEnums'])) {
				$property_enums = $metadata_api_call_full['global_array']['PropertyEnums'];
                                if (isset($property_enums['City']) && is_array($property_enums['City'])) {
                                        $metadata_api_call_city = $property_enums['City'];
                                }

                                if (isset($property_enums['CountyOrParish']) && is_array($property_enums['CountyOrParish'])) {
                                        $metadata_api_call_county = $property_enums['CountyOrParish'];
                                }

                                if (isset($property_enums['PropertyType']) && is_array($property_enums['PropertyType'])) {
                                        $metadata_api_call_property_type = $property_enums['PropertyType'];
                                }

                                // Country (#362): code => name, e.g. CR => Costa Rica.
                                if (isset($property_enums['Country']) && is_array($property_enums['Country'])) {
                                        $metadata_api_call_country = $property_enums['Country'];
                                }
                        }
                }

		?>
		<div class="mlsimport_item_search_url" style="display:none;"><?php echo esc_html__('Last date/time we check :', 'mlsimport') . ' ' . esc_html($lastDate); ?></div>
		<ul>
			<li>1. Set the import parameters.</li>
			<li>2. Hit Publish or Update, otherwise import will not work correctly.</li>
			<li>3. Click the Start Import button. Most MLS limit the import number to 1000. If you need to import more create additional import items.</li>
			<li>4. Press the Update button after you make any change in the import settings.</li>
		</ul>

		<?php if (is_numeric($foundItems) && $foundItems >= 500): ?>
			<div class="mlsimport_notification">
				<?php esc_html_e('You found a large number of listings. While MlsImport import can handle such a large number, you need to make sure that your server can do this operation. This import will take some time. Make sure your server has the capacity, there are no time limits for a long-running process and consider splitting the import between multiple MLS Import Tasks.', 'mlsimport'); ?>
			</div>
		<?php endif; ?>

		<div class="mlsimport_import_no">
			<?php if (null === $foundItems): ?>
				<?php // The request failed; its real cause is in the warning above. ?>
				<?php esc_html_e('We could not read a listing count. See the error above.', 'mlsimport'); ?>
			<?php else: ?>
				<?php esc_html_e('We found', 'mlsimport'); ?>
				<strong><?php echo esc_html($foundItems); ?></strong> listings. If you decide to import all of them make sure your server database can handle the load. Please do a database backup before initial import.
			<?php endif; ?>
		</div>

		<?php
		// Connection binding (#277): every task belongs to ONE connection for
		// life. Three render states, first field of the form:
		// - already bound            => locked (visible, not editable);
		// - unbound, >1 connections  => required picker of registered ones;
		// - unbound, <=1 connections => nothing (auto-stamped on save).
		$mlsimport_bound_mls   = (int) get_post_meta( $postId, 'mlsimport_item_mls_id', true );
		$mlsimport_connections = Mlsimport_Connections::all();
		if ( $mlsimport_bound_mls > 0 ) :
			// Label from the registry when available; a deleted connection
			// still shows its raw id so the administrator sees what broke.
			$mlsimport_bound_label = isset( $mlsimport_connections[ $mlsimport_bound_mls ] ) && '' !== $mlsimport_connections[ $mlsimport_bound_mls ]['mls_name']
				? $mlsimport_connections[ $mlsimport_bound_mls ]['mls_name']
				: __( 'MLS', 'mlsimport' ) . ' ' . $mlsimport_bound_mls;
			?>
			<fieldset class="mlsimport-fieldset" id="mlsimport_item_mls_binding">
				<label class="mlsimport-label"><?php esc_html_e( 'MLS Connection', 'mlsimport' ); ?></label>
				<select class="mlsimport-select mlsimport-2025-select" disabled data-bound-mls="<?php echo esc_attr( $mlsimport_bound_mls ); ?>">
					<option selected><?php echo esc_html( $mlsimport_bound_label ); ?></option>
				</select>
				<p class="mlsimport-exp"><?php esc_html_e( 'This task is bound to its MLS connection for life. To import from another MLS, create a new task.', 'mlsimport' ); ?></p>
			</fieldset>
		<?php elseif ( count( $mlsimport_connections ) > 1 ) : ?>
			<fieldset class="mlsimport-fieldset" id="mlsimport_item_mls_binding">
				<label class="mlsimport-label" for="mlsimport_item_mls_id"><?php esc_html_e( 'MLS Connection', 'mlsimport' ); ?></label>
				<select id="mlsimport_item_mls_id" name="mlsimport_item_mls_id" class="mlsimport-select mlsimport-2025-select" required>
					<?php foreach ( $mlsimport_connections as $mlsimport_connection ) : ?>
						<option value="<?php echo esc_attr( $mlsimport_connection['mls_id'] ); ?>">
							<?php echo esc_html( '' !== $mlsimport_connection['mls_name'] ? $mlsimport_connection['mls_name'] : __( 'MLS', 'mlsimport' ) . ' ' . $mlsimport_connection['mls_id'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<p class="mlsimport-exp"><?php esc_html_e( 'Choose which MLS connection this task imports from. The choice is permanent after the task is saved.', 'mlsimport' ); ?></p>
			</fieldset>
		<?php endif; ?>

		<fieldset class="mlsimport-fieldset">
			<label class="mlsimport-label" for="mlsimport_item_how_many">
				<?php esc_html_e('How Many to import. Use 0 if you want to import all listings found.', 'mlsimport'); ?>
			</label>
			<input type="text" id="mlsimport_item_how_many" name="mlsimport_item_how_many" 
				class="mlsimport-input mlsimport-2025-input " value="<?php echo esc_attr($mlsimportItemHowMany); ?>"/>
		</fieldset>

		<fieldset class="mlsimport-fieldset mlsimport_auto_switch">
			<?php esc_html_e('Enable Auto Update every hour?', 'mlsimport'); ?>
			<label class="mlsimport_switch">
				<input type="hidden" value="0" name="mlsimport_item_stat_cron">
				<input type="checkbox" class="mlsimport-import-checkbox" value="1" name="mlsimport_item_stat_cron"<?php if (intval($mlsimportItemStatCron) !== 0) echo esc_html(' checked'); ?>>
				<span class="slider round"></span>
			</label>
		</fieldset>

               <?php if ($mlsimportItemStatCron !== '' && !$hasError): ?>
                       <div id="mlsimport_item_status">Ready to import!</div>
                       <div id="mlsimport_item_progress" class="mlsimport-progress-bar">
                               <div class="mlsimport-progress-bar-inner" style="width:0%;"></div>
                       </div>
                       <input class="button mlsimport_button  save_data " type="button" id="mlsimport-start_item"
                               data-post-number="<?php echo intval($foundItems); ?>"
                               data-post_id="<?php echo intval($postId); ?>" value="Start Import">
                       <input class="button mlsimport_button error_action" type="button" id="mlsimport_stop_item"
                               data-post-number="<?php echo intval($foundItems); ?>"
                               data-post_id="<?php echo intval($postId); ?>" value="Stop Import">
               <?php endif; ?>

		<input type="hidden" id="mlsimport_item_actions" value="<?php echo esc_attr(wp_create_nonce("mlsimport_item_actions")); ?>"/>
		<div class="mlsimport_param_wrapper"><h2><?php esc_html_e('Import Parameters', 'mlsimport'); ?></h2>

			<?php
			$mlsimportItemTitleFormat = esc_html(get_post_meta($postId, 'mlsimport_item_title_format', true));
			?>

			<fieldset class="mlsimport-fieldset">
				<label class="mlsimport-label" for="mlsimport_item_title_format">
					<?php esc_html_e('Title Format', 'mlsimport'); ?>
				</label>

				<p class="mlsimport-exp"><?php esc_html_e('You can use {Address}, {City}, {CountyOrParish}, {StateOrProvince}, {PostalCode}, {PropertyType}, {Bedrooms}, {Bathrooms}, {ListingKey}, {ListingId},{StreetNumberNumeric} or {StreetName}', 'mlsimport'); ?></p>
				<input type="text" id="mlsimport_item_title_format" name="mlsimport_item_title_format" 
					class="mlsimport-input mlsimport-2025-input"
					value="<?php echo '' !== $mlsimportItemTitleFormat ? trim(esc_html($mlsimportItemTitleFormat)) : esc_html('{Address},{City},{CountyOrParish},{PropertyType}'); ?>"/>
			</fieldset>

			<?php
			$mlsimportItemAgent = esc_html(get_post_meta($postId, 'mlsimport_item_agent', true));
			?>

			<fieldset class="mlsimport-fieldset">
				<label class="mlsimport-label" for="mlsimport_item_agent">
					<?php esc_html_e('Select Agent', 'mlsimport'); ?>
				</label>
				<select class="mlsimport-select mlsimport-2025-select" name="mlsimport_item_agent" id="mlsimport_item_agent">
					<?php
					$permitedTags = mlsimport_allowed_html_tags_content();
					$selectAgent =$this->theme_importer->mlsimportSaasThemeImportSelectAgent($mlsimportItemAgent);
					print wp_kses($selectAgent, $permitedTags);
					?>
				</select>
			</fieldset>

			<?php if ( mlsimport_is_standalone_mode() ) :
				$mlsimportItemUseMlsAgent = get_post_meta($postId, 'mlsimport_item_use_mls_agent', true);
			?>
			<fieldset class="mlsimport-fieldset">
				<label class="mlsimport-label" for="mlsimport_item_use_mls_agent">
					<?php esc_html_e('Which agent shows on these properties', 'mlsimport'); ?>
				</label>
				<p class="mlsimport-exp"><?php esc_html_e('Off: every property from this task shows the agent you picked above. On: each property shows its own listing agent instead — the name, phone, email and office that came with that listing in the MLS feed, and the agent picked above is ignored. No agent profiles are created either way.', 'mlsimport'); ?></p>
				<label class="mlsimport-switch">
					<input type="checkbox" id="mlsimport_item_use_mls_agent" name="mlsimport_item_use_mls_agent" value="1" <?php checked('1', (string) $mlsimportItemUseMlsAgent); ?> />
					<?php esc_html_e('Show each property\'s own listing agent from the MLS feed', 'mlsimport'); ?>
				</label>
			</fieldset>
			<?php endif; ?>

			<?php $mlsimportItemOneTerm = get_post_meta($postId, 'mlsimport_item_one_term_per_value', true); ?>
			<fieldset class="mlsimport-fieldset">
				<label class="mlsimport-label" for="mlsimport_item_one_term_per_value">
					<?php esc_html_e('Features terms', 'mlsimport'); ?>
				</label>
				<p class="mlsimport-exp"><?php esc_html_e('Off: a multi-value field mapped to a taxonomy (Parking Features, Lot Features...) becomes one term with the field name in front and all values joined. On: each value becomes its own term, with no field name in front and no duplicates. Applies the next time a listing is written.', 'mlsimport'); ?></p>
				<label class="mlsimport-switch">
					<input type="checkbox" id="mlsimport_item_one_term_per_value" name="mlsimport_item_one_term_per_value" value="1" <?php checked('1', (string) $mlsimportItemOneTerm); ?> />
					<?php esc_html_e('One Features term per value', 'mlsimport'); ?>
				</label>
			</fieldset>

			<?php
			$mlsimportItemPropertyStatus = esc_html(get_post_meta($postId, 'mlsimport_item_property_status', true));
			if ('' === $mlsimportItemPropertyStatus) {
				$mlsimportItemPropertyStatus = 'publish';
			}
			$statusArray = array('publish', 'draft');
			?>
			<fieldset class="mlsimport-fieldset">
				<label class="mlsimport-label" for="mlsimport_item_property_status">
					<?php esc_html_e('Select Property Status on import', 'mlsimport'); ?>
				</label>
				<select class="mlsimport-select mlsimport-2025-select" name="mlsimport_item_property_status" id="mlsimport_item_property_status">
					<?php foreach ($statusArray as $value): ?>
						<option value="<?php echo esc_attr($value); ?>" <?php if ($value === $mlsimportItemPropertyStatus) echo esc_html('selected'); ?>>
							<?php echo esc_html($value); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</fieldset>

			<?php
			$mlsimportItemPropertyUser = esc_html(get_post_meta($postId, 'mlsimport_item_property_user', true));
			?>
			<fieldset class="mlsimport-fieldset">
				<label class="mlsimport-label" for="mlsimport_item_property_user">
					<?php esc_html_e('User', 'mlsimport'); ?>
				</label>
				<select class="mlsimport-select mlsimport-2025-select" id="mlsimport_item_property_user" name="mlsimport_item_property_user">
					<?php
					$selectUser = $this->theme_importer->mlsimportSaasThemeImportSelectUser($mlsimportItemPropertyUser);
					print wp_kses($selectUser, $permitedTags);
					?>
				</select>
			</fieldset>

			<?php
			// Price sits outside the field catalog. Use the same provider rule
			// for both ends of the range and the same notice as the other filters.
			$unsupported_notice    = __( 'MLS does not support this filter', 'mlsimport' );
			$price_supported       = $this->mlsimport_task_provider( (int) $mlsimportMlsId )->price_filter_supported();
			$mlsimportPriceFields  = mlsimport_task_price_fields( (int) $postId );
			$mlsimportItemMinPrice = $mlsimportPriceFields['min'];
			$mlsimportItemMaxPrice = $mlsimportPriceFields['max'];
			?>
			<fieldset class="mlsimport-fieldset" <?php disabled( ! $price_supported ); ?>>
				<label class="mlsimport-label">
					<?php esc_html_e('Price Between', 'mlsimport'); ?>
				</label>
				<?php if ( ! $price_supported ) : ?>
					<p class="mlsimport-exp"><strong><?php echo esc_html( $unsupported_notice ); ?></strong></p>
				<?php endif; ?>
				<input type="text" class="mlsimport-select mlsimport-input mlsimport-2025-input  " id="mlsimport_item_min_price" name="mlsimport_item_min_price" value="<?php echo esc_attr($mlsimportItemMinPrice); ?>" placeholder="<?php esc_attr_e('no minimum', 'mlsimport'); ?>"> and
				<input type="text" class="mlsimport-select mlsimport-input mlsimport-2025-input " id="mlsimport_item_max_price" name="mlsimport_item_max_price" value="<?php echo esc_attr($mlsimportItemMaxPrice); ?>" placeholder="<?php esc_attr_e('no maximum', 'mlsimport'); ?>">
			</fieldset>
			<?php
			// Render one fieldset per import parameter.
			foreach ($fieldImport as $key => $field):
				// Skip fields flagged hidden.
				if (!empty($field['hidden'])) {
					continue;
				}
				// Derive the meta key + its companion "_check" (select-all) key.
				$nameCheck = strtolower('mlsimport_item_' . $key . '_check');
				$name = strtolower('mlsimport_item_' . $key);

				// Current saved value + select-all flag for this field.
				$value = get_post_meta($postId, $name, true);
				$valueCheck = get_post_meta($postId, $nameCheck, true);
				// Disabled extra inputs stay visible without an interactive toggle.
				$unsupported  = ! empty( $field['unsupported'] );
				$toggle_extra = ! $unsupported && in_array( $key, array( 'extraCity', 'extraCounty' ), true );
				$extraClass   = $toggle_extra ? ' mlsimport_hidden_field_button button mlsimport_button' : '';
				?>
				<fieldset class="mlsimport-fieldset" <?php disabled( $unsupported ); ?>>
					<label class="mlsimport-label <?php echo esc_attr($extraClass); ?>" for="<?php echo esc_attr($name); ?>">
						<?php echo esc_html($field['label']); ?>
					</label>
					<?php if ( $toggle_extra ) : ?>
					<div class="mlsimport-input-wrapper" style="display:none">
						<?php endif; ?>
						<?php if ( $unsupported ) : ?>
						<p class="mlsimport-exp">
							<strong><?php echo esc_html( $unsupported_notice ); ?></strong>
						</p>
						<?php else : ?>
						<p class="mlsimport-exp"><?php echo wp_kses_post( $this->mlsimport_notes_for_mls( $mlsimportMlsId, $name, $field['description'] ) ); ?>
							<?php
							// Whether the "select all" checkbox is currently on.
							$isCheckboxAdmin = 0;
							if (1 === intval($valueCheck)) {
								$isCheckboxAdmin = 1;
							}

                                                        // Fields that must NOT offer a "select all" checkbox.
                                                        $selectAllNone = [
                                                                'InternetAddressDisplayYN',
                                                                'InternetEntireListingDisplayYN',
                                                                'PostalCode',
                                                                'ListAgentKey',
                                                                'ListAgentMlsId',
                                                                'BuyerAgentMlsId',
                                                                                                                              'ListOfficeKey',
                                                                                                                              'ListOfficeMlsId',
                                                                                                                              'StandardStatus',
																'ListingId',
																'ListingKey',
																'extraCity',
																'extraCounty',
																'Exclude_ListOfficeKey',
                                                                'Exclude_ListOfficeMlsId',
                                                                'Exclude_ListAgentKey',
                                                                'Exclude_ListAgentMlsId',
                                                                'CustomParameters',
                                                                'MLSAreaMajor',
                                                                'SubdivisionName',
                                                        ];

							// The TASK's own connection id (#277). This read used to be
							// $mlsId, a variable that no longer exists in this scope —
							// so the test was always false and PropertyType kept a
							// Select All checkbox on providers that must not offer one.
							if ((int) $mlsimportMlsId > 5000) {
								$selectAllNone[] = 'PropertyType';
							}

							if (!in_array($key, $selectAllNone)): ?>
								<?php
								esc_html_e('- Or Select All ', 'mlsimport');
							
								?>
								<input type="hidden" name="<?php echo esc_attr($nameCheck); ?>" value="0"/>
								<input type="checkbox" class="mlsimport-import-checkbox" name="<?php echo esc_attr($nameCheck); ?>" value="1" <?php print esc_attr(checked($isCheckboxAdmin, 1, 0)); ?>/>
							<?php endif; ?>
						</p>
						<?php endif; ?>

						<?php
						$permittedStatus = ['active', 'active under contract', 'coming soon', 'activeundercontract', 'comingsoon', 'pending'];

						if ($field['type'] === 'select'): ?>
							<?php
							// Multi-select fields need the multiple attr + [] name.
							$multiple = '';
							if ('yes' === $field['multiple']) {
								$multiple = 'multiple';
								$name .= '[]';
							}

							// Default StandardStatus to Active when nothing saved.
							if ('StandardStatus' === $key && '' === $value) {
								$value = ['Active'];
							}

					

							// City/County lists can hold 300+ entries — render a filter
							// input above the full native multi-select listbox.
							// Only attach the JavaScript option toggles to editable lists.
							$searchableClass   = $unsupported ? '' : $this->mlsimport_searchable_select_class($key);
							$isSearchable      = '' !== $searchableClass;
							$searchPlaceholder = $isSearchable
								? esc_html__('Type to search…', 'mlsimport')
								: '';

							// Additional conditions can be placed here.
							?>
							<?php if ($isSearchable): ?>
								<div class="mlsimport-selected-chips" aria-live="polite"></div>
								<input type="text" class="mlsimport-select-search" placeholder="<?php echo esc_attr($searchPlaceholder); ?>" aria-label="<?php echo esc_attr($searchPlaceholder); ?>" autocomplete="off">
							<?php endif; ?>
                                                        <select class="mlsimport-select mlsimport-2025-select<?php echo esc_attr($searchableClass); ?>" id="<?php echo esc_attr($name); ?>" name="<?php echo esc_attr($name); ?>"<?php echo $isSearchable ? ' size="12"' : ''; ?> <?php echo esc_attr($multiple); ?>>
                                                                <?php foreach ($field['values'] as $selectKey): ?>

                                                                        <?php if ('' !== $selectKey): ?>
                                                                                <?php
                                                                                // Match saved value against the raw key AND its
                                                                                // enum-mapped label, so either form stays selected.
                                                                                $option_value = $selectKey;
                                                                                $option_label = $selectKey;
                                                                                $comparison_values = array($option_value);

                                                                                // Label = the enum's mapped name (identity for
                                                                                // name=>name MLSs, city name for code=>name
                                                                                // providers like Centris). Value stays the key.
                                                                                if ('City' === $key && isset($metadata_api_call_city[$selectKey])) {
                                                                                        $option_label = mlsimport_enum_option_label($selectKey, $metadata_api_call_city);
                                                                                        $comparison_values[] = $metadata_api_call_city[$selectKey];
                                                                                } elseif ('CountyOrParish' === $key && isset($metadata_api_call_county[$selectKey])) {
                                                                                        $option_label = mlsimport_enum_option_label($selectKey, $metadata_api_call_county);
                                                                                        $comparison_values[] = $metadata_api_call_county[$selectKey];
                                                                                } elseif ('PropertyType' === $key && isset($metadata_api_call_property_type[$selectKey])) {
                                                                                        $option_label = mlsimport_enum_option_label($selectKey, $metadata_api_call_property_type);
                                                                                        $comparison_values[] = $metadata_api_call_property_type[$selectKey];
                                                                                } elseif ('Country' === $key && isset($metadata_api_call_country[$selectKey])) {
                                                                                        $option_label = mlsimport_enum_option_label($selectKey, $metadata_api_call_country);
                                                                                }

                                                                                $comparison_values = array_values(array_unique(array_filter($comparison_values, static function ($compare_value) {
                                                                                        return '' !== $compare_value && null !== $compare_value;
                                                                                })));

                                                                                // Selected if any comparison value matches the saved
                                                                                // value (array for multi-selects, scalar otherwise).
                                                                                $is_selected = false;
                                                                                if (is_array($value)) {
                                                                                        $is_selected = count(array_intersect($comparison_values, $value)) > 0;
                                                                                } else {
                                                                                        $is_selected = in_array($value, $comparison_values, true);
                                                                                }
                                                                                ?>
                                                                                <option value="<?php echo esc_attr($option_value); ?>" <?php echo $is_selected ? 'selected' : ''; ?>>
                                                                                        <?php echo esc_html($option_label); ?>
                                                                                </option>
                                                                        <?php endif; ?>

                                                                <?php endforeach; ?>
                                                        </select>

						<?php elseif ($field['type'] === 'input'): ?>
							<input type="text" class="mlsimport-select mlsimport-input mlsimport-2025-input" id="<?php echo esc_attr($name); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
						<?php endif; ?>
						<?php if ( $toggle_extra ) : ?>
					</div>
				<?php endif; ?>
				</fieldset>
			<?php endforeach; ?>

		</div>
		<?php
		// Return the buffered form markup.
		return ob_get_clean();
	}


	



	// Placeholder hook target for injecting additional Import Task fields (no-op).
	public function mlsimport_add_extra_fields() {
	}

	/**
	 * Per-field help text override, keyed by MLS + meta field.
	 *
	 * Currently only special-cases MLS 111 (Rae Edmonton), which has no status
	 * field; every other case returns the field's default description unchanged.
	 *
	 * @param int    $mlsimport_mls_id Numeric MLS id.
	 * @param string $name             Meta field name (e.g. mlsimport_item_standardstatus).
	 * @param string $description      Default description to fall back to.
	 * @return string
	 */
	function mlsimport_notes_for_mls( $mlsimport_mls_id, $name, $description ) {
		// 111 - Rae Edmonton

		if ( 111 ===  intval($mlsimport_mls_id) &&  'mlsimport_item_standardstatus' === $name  ) {
			return esc_html__( 'Your MLS does not use this field - all listings are considered Active.', 'mlsimport' );
		} else {
			return $description;
		}
	}


	/**
	 * Return the "last checked" timestamp for an Import Task, seeding it if unset.
	 *
	 * @param int $item_id Import Task post id.
	 * @return string A 'Y-m-d\TH:i' timestamp.
	 */
	public function mlsimport_saas_get_last_date( $item_id ) {
		// Stored watermark used as the modification-time filter for syncs.
		$last_date = get_post_meta( $item_id, 'mlsimport_last_date', true );

		// First run: initialize it.
		if ( '' === $last_date  ) {
			$last_date = $this->mlsimport_saas_update_last_date( $item_id );
		}
		return $last_date;
	}


	/**
	 * Set the Import Task's "last checked" watermark to 2 hours ago and store it.
	 *
	 * The 2-hour backdate provides overlap so listings modified right around the
	 * run boundary are not missed. Note: also echoes the value as a side effect.
	 *
	 * @param int $item_id Import Task post id.
	 * @return string The stored 'Y-m-d\TH:i' timestamp.
	 */
	public function mlsimport_saas_update_last_date( $item_id ) {

		// Current site time minus 2 hours, formatted as an ISO-ish local stamp.
		$unix_time         = current_time( 'timestamp', 0 ) - ( 2 * 60 * 60 );
		$last_date_to_save = date( 'Y-m-d\TH:i', $unix_time );
		update_post_meta( $item_id, 'mlsimport_last_date', $last_date_to_save );

		return $last_date_to_save;
	}





	/**
        * Check and process MLSimport item for modified listings in the last 2 hours.
        * Optimized for memory: logs memory, unsets large arrays, and triggers garbage collection.
        *
        * @param int $item_id
        * @return int Number of listings found in the MLS feed, or 0 on failure.
        */
	public function mlsimport_saas_start_cron_links_per_item( int $item_id ): int {
		// A task becomes eligible only after its first manual import completed.
		// The rule lives in mlsimport_cron_task_is_eligible() so the Status
		// badge applies the identical test (GitHub issue #330). The skip used to
		// be a bare return: a task whose only manual run died sat unsynced for
		// weeks with nothing recorded anywhere. Now it opens ONE deduplicated
		// incident per task, resolved the first hour the task is eligible.
		$eligible = mlsimport_cron_task_is_eligible(
			(int) get_post_meta( $item_id, 'mlsimport_initial_import_completed', true ),
			(string) get_post_meta( $item_id, 'mlsimport_spawn_status', true )
		);
		$incident = 'task_initial_import_incomplete:' . $item_id;
		if ( ! $eligible ) {
			mlsimport_alert_open( $incident, 'task_initial_import_incomplete', array( 'task_id' => $item_id ) );
			return 0;
		}
		mlsimport_alert_resolve( $incident );

		$start = $this->mlsimport_import_task_execution()->start(
			array(
				'task_id' => $item_id,
				'source'  => 'automatic',
			)
		);
		// Hourly work is already in the background. If another import owns the
		// site-wide slot, this task simply waits for the next normal hourly run.
		if ( true !== ( $start['accepted'] ?? false ) ) {
			return 0;
		}

		// This task now holds the slot: that is an attempt, whatever happens
		// next. The stamp is the hourly queue's second key (issue #330), so a
		// task that eats its hour goes to the back of the line even when the
		// run never completes and the success watermark never moves. Written
		// in UTC like the success watermark: the queue compares the two as
		// plain strings, so they must share one clock.
		update_post_meta( $item_id, 'mlsimport_last_attempt', gmdate( 'Y-m-d\TH:i' ) );

		// Same rules as the manual worker: a large hourly sync must not be
		// killed by the web/cron request time limit mid-run, and term counts
		// are recomputed once after the run instead of per assignment.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		wp_defer_term_counting( true );
		$result = $this->mlsimport_import_task_execution()->execute( (string) $start['run_id'] );
		wp_defer_term_counting( false );
		// A 'running' result is a chunk hand-off (issue #330): the cron request
		// spent its 45-second budget on this task and a background worker now
		// carries the run to the end, keeping the site-wide slot. The hourly
		// loop moves on; tasks behind this one are refused by that slot and
		// get their turn on the next run, ordered by last attempt.
		mlsimport_saas_single_write_import_custom_logs(
			'running' === (string) $result['state']
				? 'Automatic import for task ' . $item_id . ' handed off at ' . (int) ( $result['saved'] + $result['failed'] ) . ' listings; background worker queued.' . PHP_EOL
				: 'Automatic import for task ' . $item_id . ' finished with state ' . (string) $result['state'] . '.' . PHP_EOL,
			'cron'
		);
		gc_collect_cycles();

		return (int) $result['found'];
	}






/**
 * Backward-compatible entry point for the deep reconciliation module.
 *
 * Cron now calls the per-connection runner directly. This method has no
 * in-plugin callers and is retained only as a compatibility shim for
 * third-party code; it delegates to the same runner (#279), so no caller
 * can reach an unscoped destructive run once connections exist.
 *
 * @return array<int, array<string, int|string>> Reconciliation Outcome per
 *         connection (key 0 = the single legacy unscoped run).
 */
public function mlsimport_saas_start_doing_reconciliation() {
    // Backward-compatible entry point for callers outside the cron hook. The
    // complete destructive decision path lives behind the deep module seam,
    // sequenced per connection by the runner.
    return mlsimport_reconciliation_run_connections();
}

	/**
	 * Fetch the reconciliation feed (all current ListingKeys) from the SaaS API.
	 *
	 * A positive mls_id scopes the request to one connection (#279):
	 * GET reconciliation?mls_id=X, whose response must echo the mls_id back
	 * before the caller may use it (the #276 echo guard). With 0 (default)
	 * the request stays the legacy unscoped account snapshot.
	 *
	 * @param int $mls_id Connection to scope the snapshot to; 0 = unscoped.
	 * @return array The API response, expected to carry an 'all_data' key.
	 */
	public function mlsimport_saas_get_mls_reconciliation_data( $mls_id = 0 ) {

		// GET /reconciliation, query-scoped to one connection when requested.
		$method = 'reconciliation' . ( (int) $mls_id > 0 ? '?mls_id=' . (int) $mls_id : '' );
		$answer = $this->theme_importer->globalApiRequestCurlSaas( $method, array(), 'GET' );
		return $answer;
	}

	/**
	 * Ask the MLS, live, which of these ListingKeys it still has (#420).
	 *
	 * POST /listings with check_keys runs the SaaS key check: the same
	 * sign-in and entitlement gate as an import, the daily snapshot's status
	 * rule, and nothing imported. The answer is
	 * {success, mls_id, found: [live keys]}, or an error.
	 *
	 * @param int                $mls_id Connection the keys belong to.
	 * @param array<int, string> $keys   At most 500 ListingKeys.
	 * @return array|string The decoded answer, or an error string.
	 */
	public function mlsimport_saas_check_listings( $mls_id, array $keys ) {
		return $this->theme_importer->globalApiRequestCurlSaas(
			'listings',
			array(
				'mls_id'     => (int) $mls_id,
				'check_keys' => array_values( $keys ),
			),
			'POST'
		);
	}

	/**
	 * Return all published posts' values for a given meta key, with their post ids.
	 *
	 * @param string $key Meta key to fetch.
	 * @return array Rows of {meta_value, ID}.
	 */
	public function mlsimport_saas_get_all_meta_values($key) {
	global $wpdb;
	$result = $wpdb->get_results(
		$wpdb->prepare(
			"
			SELECT pm.meta_value, p.ID
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = %s
			AND p.post_status = 'publish'
			",
			$key
		),
		ARRAY_A // Lighter than OBJECT, unless you need objects
	);
	return $result;
        }



	/**
	 * Run a single listings request for an Import Task and return the API result.
	 *
	 * Builds the RESO query arguments, rejects invalid combinations (Rapattoni
	 * requiring a property type; over-long argument strings), POSTs to the SaaS
	 * 'listings' endpoint, normalizes a non-array failure into a success=false
	 * array, records feed-count telemetry, and returns the response array.
	 *
	 * @param int    $item_id        Import Task post id.
	 * @param string $last_date      Modification-time watermark (optional).
	 * @param string $skip           Pagination offset (optional).
	 * @param string $top            Page size (optional).
	 * @param bool   $is_hourly_sync Whether this call is from the hourly cron.
	 * @return array The (normalized) API response.
	 */
	public function mlsimport_make_listing_requests( $item_id, $last_date = '', $skip = '', $top = '', $is_hourly_sync = false ) {
		// Build the full RESO query argument set from the task's meta.
		$arguments = $this->mlsimport_saas_make_listing_requests_arguments( $item_id, $last_date, $skip, $top, $is_hourly_sync );

		// The Provider Family module returns a private marker when its request
		// rules reject the inputs. Convert that into the existing public error shape.
		if ( isset( $arguments['mlsimport_provider_error'] ) ) {
			$error = $arguments['mlsimport_provider_error'];
			return array(
				'success' => false,
				'type'    => isset( $error['code'] ) ? $error['code'] : 'provider_error',
				'message' => isset( $error['message'] ) ? $error['message'] : esc_html__( 'The MLS request could not be prepared.', 'mlsimport' ),
			);
		}

		// Guard against an over-long query string (too many parameters selected).
		$potential_leght = strlen( wp_json_encode( $arguments ) );
		if ( $potential_leght > 1750 ) {
			return array(
				'success'         => false,
				'potential_leght' => $potential_leght,
				'message'         => esc_html__( 'You have too many parameters selected. Split the import beween multiple MLS Import Tasks: For ex : Import per County instead of selecting 10 cities or import listing between certain price range.', 'mlsimport' ),
			);
		}
	
		// A connection the SaaS rejected with the stable not_entitled code skips
		// its imports until it is re-entitled (#276) — no request is sent, the
		// caller gets a visible failure, and every other connection is unaffected.
		if ( is_array( $arguments ) && mlsimport_connection_not_entitled( (int) ( $arguments['mls_id'] ?? 0 ) ) ) {
			return array(
				'success' => false,
				'type'    => 'not_entitled',
				'message' => esc_html__( 'Your account is not entitled to this MLS. Imports for it are paused.', 'mlsimport' ),
			);
		}

		//print_r($arguments);
		//print '----------------------------'.PHP_EOL;
		// POST the query to the SaaS 'listings' endpoint.
		$answer = $this->theme_importer->globalApiRequestCurlSaas( 'listings', $arguments, 'POST' );

		// globalApiRequestCurlSaas() returns a plain string on failure (token
		// validation, network/WP error, JSON decode). Callers expect an array,
		// so normalize the failure into the success=>false shape they handle.
		if ( ! is_array( $answer ) ) {
			$answer = array(
				'success' => false,
				'message' => is_string( $answer ) ? $answer : esc_html__( 'The request to the MLS could not be completed.', 'mlsimport' ),
			);
		}

		// An MLS that does not define InternetEntireListingDisplayYN or
		// InternetAddressDisplayYN rejects the whole query with raw OData text.
		// Replace it with the sentence naming the task option to set to "no";
		// every caller (task screen count, hourly count) reads this 'message'.
		if ( isset( $answer['message'] ) && is_string( $answer['message'] ) ) {
			$answer['message'] = mlsimport_friendly_mls_error( $answer['message'] );
		}

		// The server rejected this mls_id against the account's entitlements
		// (#276): mark this one connection so its later imports skip. The error
		// response itself still flows back to the caller — never a silent fallback.
		if ( mlsimport_response_not_entitled( $answer ) && is_array( $arguments ) ) {
			mlsimport_mark_connection_not_entitled( (int) ( $arguments['mls_id'] ?? 0 ) );
		}

		// Echo the computed argument length back on the response for diagnostics.
		$answer['potential_leght'] = $potential_leght;

		// Record the pre-filter MLS feed count for telemetry. Every import path
		// — manual, hourly cron, and onboarding — routes through this method, so
		// recording here is the single rule that keeps the metric complete.
		if ( isset( $answer['results'] ) ) {
			mlsimport_telemetry_set( 'last_feed_found', (int) $answer['results'] );
		}

		// Record the request outcome into sync-health telemetry (issue #207):
		// success stamps last_sync_success; failure stamps last_sync_failed plus
		// a real failure class instead of the former always-"unknown" code.
		// The pull's connection id (#283) scopes the per-connection stamps and
		// the syncs counter — it is the task's bound mls_id from the arguments.
		mlsimport_telemetry_record_sync_result( $answer, (int) ( $arguments['mls_id'] ?? 0 ) );

		return ( $answer );
	}






	/**
	 * Assemble the RESO listings query arguments from an Import Task's meta.
	 *
	 * Reads the task's saved filters (price, city/county, area, subdivision,
	 * postal code, status, property (sub)type, internet-display flags, agent /
	 * office keys and their exclusions, custom parameters) and maps them to the
	 * SaaS API parameter names, applying provider-specific quirks (Edmonton has
	 * no status; Rapattoni collapses property_type; Realtor.ca / PropTx need a
	 * specific modification-time format).
	 *
	 * @param int    $item_id        Import Task post id.
	 * @param string $last_date      Modification-time watermark (optional).
	 * @param string $skip           Pagination offset (optional).
	 * @param string $top            Page size (optional).
	 * @param bool   $is_hourly_sync Whether this call is from the hourly cron.
	 * @return array|string The argument array, or '' when core options are missing.
	 */
	public function mlsimport_saas_make_listing_requests_arguments( $item_id, $last_date = '', $skip = '', $top = '', $is_hourly_sync = false ) {

		// MLS id is mandatory — resolved through the TASK's own connection
		// binding (#277), never the global selection. Unstamped legacy tasks
		// fall back to the current connection inside the resolver.
		$options = get_option( $this->plugin_name . '_admin_options' );
		$mls_id  = mlsimport_task_mls_id( (int) $item_id );
		if ( $mls_id <= 0 ) {
			return '';
		}

		// Theme id is mandatory (selects the server-side field schema; the
		// theme schema is GLOBAL per decision #263, so this stays flat). A site
		// that never saved the setting (set up by chat, or without the wizard)
		// uses the theme the plugin detects - standalone (990) when the active
		// theme is not one of the real-estate themes. Returning nothing here
		// sent an empty request, answered with "Invalid JSON in request body".
		$theme_id = mlsimport_resolve_theme_id();

		// Base parameters every request carries.
		$values             = array();
		$values['mls_id']   = $mls_id;
		$values['theme_id'] = $theme_id;
		// Flag hourly-sync calls so the backend can treat them differently.
		if ( $is_hourly_sync ) {
			$values['hourly_sync'] = 1;
		}

		// Pagination (only when a page size was supplied).
		if ( '' !==  $top  ) {
			$values['top']  = $top;
			$values['skip'] = intval( $skip );
		}

		// Price range: only a range the user really set is sent. A blank range
		// and the pre-filled 0 to 10,000,000 add nothing (no price limit); see
		// mlsimport_task_price_range() for the full rule.
		$values += mlsimport_task_price_range(
			get_post_meta( $item_id, 'mlsimport_item_min_price', true ),
			get_post_meta( $item_id, 'mlsimport_item_max_price', true )
		);

		// add city
		$values = $this->mls_import_return_multiple_param_value( 'city', $item_id, 'city', $values );

		// add county
		$values = $this->mls_import_return_multiple_param_value( 'countyorparish', $item_id, 'county_or_parish', $values );

		// add country (#362) - multi-country feeds such as Omni MLS South America
		$values = $this->mls_import_return_multiple_param_value( 'country', $item_id, 'country', $values );

		// add MLSAreaMajor
		$values = $this->mls_import_saas_add_to_parms_input( 'MLSAreaMajor', $item_id, 'mls_area_major', $values );

		// add SubdivisionName
		$values = $this->mls_import_saas_add_to_parms_input( 'SubdivisionName', $item_id, 'subdivision_name', $values );

		// add postal code
		$values = $this->mls_import_saas_add_to_parms_input( 'PostalCode', $item_id, 'postal_code', $values );

		// add status

		// Add the shared status input. The active adapter removes it when that MLS
		// has no status field, keeping the exception out of this request builder.
		$values = $this->mls_import_return_multiple_param_value( 'StandardStatus', $item_id, 'status', $values );

		// add property_subtype
		$values = $this->mls_import_return_multiple_param_value( 'PropertySubType', $item_id, 'property_subtype', $values );

		// add property_type
		$values = $this->mls_import_return_multiple_param_value( 'PropertyType', $item_id, 'property_type', $values );

		// add internet_entirelisting_displayyn
		$values = $this->mls_import_saas_add_to_parms_input( 'InternetEntireListingDisplayYN', $item_id, 'internet_entirelisting_displayyn', $values );

		// add internet_address_displayyn
		$values = $this->mls_import_saas_add_to_parms_input( 'InternetAddressDisplayYN', $item_id, 'internet_address_displayyn', $values );

                // add ListAgentKey
                $values = $this->mls_import_saas_add_to_parms_input( 'ListAgentKey', $item_id, 'list_agentkey', $values );
                // add ListAgentKey
                $values = $this->mls_import_saas_add_to_parms_input( 'ListAgentMlsId', $item_id, 'list_agentmlsid', $values );
               // add BuyerAgentMlsId
               $values = $this->mls_import_saas_add_to_parms_input( 'BuyerAgentMlsId', $item_id, 'buyer_agentmlsid', $values );
                // add ListOfficeKey
                $values = $this->mls_import_saas_add_to_parms_input( 'ListOfficeKey', $item_id, 'list_officekey', $values );
		// add ListOfficeMlsId
		$values = $this->mls_import_saas_add_to_parms_input( 'ListOfficeMlsId', $item_id, 'list_officemlsid', $values );

		// add ListingId
		$values = $this->mls_import_saas_add_to_parms_input( 'ListingId', $item_id, 'listingid', $values );

		// add ListingKey - single-property filter for MLS APIs (e.g. PropTx/AMPRE)
		// that do not support filtering by ListingId (GitHub issue #198).
		$values = $this->mls_import_saas_add_to_parms_input( 'ListingKey', $item_id, 'listingkey', $values );

		//add Exclude_ListOfficeKey
		$values = $this->mls_import_saas_add_to_parms_input( 'Exclude_ListOfficeKey', $item_id, 'exclude_list_officekey', $values );
		// add Exclude_ListOfficeMlsId
		$values = $this->mls_import_saas_add_to_parms_input( 'Exclude_ListOfficeMlsId', $item_id, 'exclude_list_officemlsid', $values );



		//add Exclude_ListAgentKey
		$values = $this->mls_import_saas_add_to_parms_input( 'Exclude_ListAgentKey', $item_id, 'exclude_list_agentkey', $values );
		// add Exclude_ListAgentMlsId
		$values = $this->mls_import_saas_add_to_parms_input( 'Exclude_ListAgentMlsId', $item_id, 'exclude_list_agentmlsid', $values );
		// add CustomParameters
		$values = $this->mls_import_saas_add_to_parms_input( 'CustomParameters', $item_id, 'custom_parameters', $values );


		// Hand only provider-specific request preparation to the active adapter.
		// The task's connection record carries its own provider type (#277); the
		// single-slot saved type / numeric map covers legacy configurations only.
		$mlsimport_connection_record = Mlsimport_Connections::get( $mls_id );
		$saved_type                  = null !== $mlsimport_connection_record && '' !== $mlsimport_connection_record['provider_type']
			? $mlsimport_connection_record['provider_type']
			: Mlsimport_Provider_Family::saved_type( $mls_id );
		$provider   = Mlsimport_Provider_Family::adapter( $saved_type, $mls_id, $this->theme_importer );
		if ( ! $provider->supported() ) {
			return array( 'mlsimport_provider_error' => $provider->error() );
		}

		$prepared = $provider->prepare_stored_request( $values, $last_date );
		if ( ! $prepared['success'] ) {
			return array( 'mlsimport_provider_error' => $prepared['error'] );
		}

		return $prepared['arguments'];
	}



	/**
	 * Copy a single scalar Import Task meta value into the arguments array.
	 *
	 * Reads mlsimport_item_<key> and, when non-empty, stores it under $new_name.
	 *
	 * @param string $key        Field key (used to build the meta key).
	 * @param int    $post_id    Import Task post id.
	 * @param string $new_name   API parameter name to store under.
	 * @param array  $all_values Accumulating arguments array.
	 * @return array The updated arguments array.
	 */
	public function mls_import_saas_add_to_parms_input( $key, $post_id, $new_name, $all_values ) {
		// Read the scalar meta value and add it only when set.
		$name  = strtolower( 'mlsimport_item_' . $key );
		$value = get_post_meta( $post_id, $name, true );
		if ( '' !== $value  ) {
			$all_values[ $new_name ] = $value;
		}

		return $all_values;
	}


	/**
	 * Copy a multi-value (list) Import Task meta value into the arguments array.
	 *
	 * Reads the list value plus its "_check" (select-all) flag; for city/county
	 * it also merges any comma-separated "extra" free-text values. The value is
	 * added only when select-all is off and it is non-empty — except 'status',
	 * which is always written.
	 *
	 * @param string $key        Field key (used to build the meta keys).
	 * @param int    $post_id    Import Task post id.
	 * @param string $new_name   API parameter name to store under.
	 * @param array  $all_values Accumulating arguments array.
	 * @return array The updated arguments array.
	 */
	public function mls_import_return_multiple_param_value( $key, $post_id, $new_name, $all_values ) {
		// The selected list value and its companion select-all flag.
		$name_check = strtolower( 'mlsimport_item_' . $key . '_check' );
		$name       = strtolower( 'mlsimport_item_' . $key );

		$value = get_post_meta( $post_id, $name, true );

		// City and county also accept names typed by hand ("extra" fields,
		// comma separated). The typed names are cleaned by
		// mlsimport_task_extra_values() - "Miami, Tampa" is two names without
		// spaces - and added after the selected ones.
		$extra_keys = array(
			'countyorparish' => 'mlsimport_item_extracounty',
			'city'           => 'mlsimport_item_extracity',
		);
		if ( isset( $extra_keys[ $key ] ) ) {
			$extra_values = mlsimport_task_extra_values( get_post_meta( $post_id, $extra_keys[ $key ], true ) );
			if ( ! empty( $extra_values ) ) {
				// The selected value can be '' (nothing), one name, or a list.
				if ( ! is_array( $value ) ) {
					$value = '' === $value ? array() : array( $value );
				}
				$value = array_merge( $value, $extra_values );
			}
		}

		// Only include the list when "select all" is off and there is a value.
		$value_check = get_post_meta( $post_id, $name_check, true );

		if ( 0 ===  intval($value_check)  && '' !== $value  ) {
			$all_values[ $new_name ] = $value;
		}

		// status exception: always send status, regardless of the check flag.
		if ( 'status' === $new_name  ) {
			$all_values[ $new_name ] = $value;
		}

		return $all_values;
	}



	/**
	 * The Import Task filters one MLS Connection offers, ready to use.
	 *
	 * The one place that builds the task form's field list, shared by the
	 * Import Task editor and the AI tools (list-filter-values, get-task,
	 * update-task).
	 *
	 * Step by step:
	 * 1. Build the shared field list with that connection's enum values.
	 * 2. Let the connection's provider adjust the fields it owns (#277): same
	 *    resolution rule as the request builder - the connection record's
	 *    provider type wins, the single-slot saved type / numeric map covers
	 *    legacy configurations only. (Example: CREA DDF has no PropertyType
	 *    filter; Rapattoni takes one PropertyType only.)
	 *
	 * @param int  $mls_id The MLS Connection (a task's own connection).
	 * @param bool $include_unsupported Show unavailable filters in the editor only.
	 * @return array Field key => definition (label, description, type, multiple, values).
	 */
	public function mlsimport_task_fields( int $mls_id, bool $include_unsupported = false ) {
		// Step 1: the shared list.
		$fields = $this->mlsimport_saas_return_mls_fields( $mls_id );

		// Step 2: the provider's own adjustments.
		$supported = $this->mlsimport_task_provider( $mls_id )->prepare_import_task_fields( $fields );
		if ( ! $include_unsupported ) {
			return $supported;
		}

		// Keep the catalog order and any provider-specific control changes.
		// Only the editor needs placeholders for fields the provider removed.
		foreach ( $fields as $key => $field ) {
			$fields[ $key ] = $supported[ $key ] ?? ( $field + array( 'unsupported' => true ) );
		}
		return $fields;
	}

	/**
	 * The provider adapter of one MLS Connection, for Import Task screens.
	 *
	 * Same resolution rule as the request builder (#277): the connection
	 * record's provider type wins, the single-slot saved type / numeric map
	 * covers legacy configurations only.
	 *
	 * @param int $mls_id The MLS Connection (a task's own connection).
	 * @return ResoBase
	 */
	public function mlsimport_task_provider( int $mls_id ) {
		$record = Mlsimport_Connections::get( $mls_id );
		return Mlsimport_Provider_Family::adapter(
			null !== $record && '' !== $record['provider_type']
				? $record['provider_type']
				: Mlsimport_Provider_Family::saved_type( $mls_id ),
			$mls_id,
			$this->theme_importer
		);
	}

	/**
	 * Build the Import Task field definition list (labels, types, enum values).
	 *
	 * Reads the saved MLS enums option, extracts the available City / County /
	 * status / property (sub)type value lists, and returns the ordered field
	 * definition array the metabox renders from. Falls back StandardStatus to
	 * MlsStatus when the MLS has no StandardStatus enum. Emits a warning when no
	 * metadata has been fetched yet.
	 *
	 * @param int $mls_id Connection whose enums to read (#277); 0 = current.
	 * @return array Field key => definition (label, description, type, multiple, values).
	 */
	public function mlsimport_saas_return_mls_fields( int $mls_id = 0 ) {

		// Saved MLS enum metadata (JSON) for the requested connection (#275/
		// #277); empty until fields have been fetched.
		$mlsimport_mls_metadata_mls_enums = mlsimport_get_connection_option( 'mlsimport_mls_metadata_mls_enums', '', $mls_id );

		// Warn the user when no metadata is available yet.
		if ( '' ===   $mlsimport_mls_metadata_mls_enums ) {
			?>
			<div class="mlsimport_warning long_warning">Please select the import fields(from MLS Import Settings) before starting a MLS import process.</div>
		<?php
		}

		// Decode and reach into the enum container.
		$metadata_api_call_full = json_decode( $mlsimport_mls_metadata_mls_enums, true );

		if ( isset( $metadata_api_call_full['global_array'] ) ) {
			$metadata_api_call = $metadata_api_call_full['global_array'];
		}

		// Extract each enum list as a flat array of option keys (empty if absent).
		$city_array = array();
		if ( isset( $metadata_api_call['PropertyEnums']['City'] ) && is_array( $metadata_api_call['PropertyEnums']['City'] ) ) {
			$city_array = array_keys( $metadata_api_call['PropertyEnums']['City'] );
		}

		$county_array = array();
		if ( isset( $metadata_api_call['PropertyEnums']['CountyOrParish'] ) && is_array( $metadata_api_call['PropertyEnums']['CountyOrParish'] ) ) {
			$county_array = array_keys( $metadata_api_call['PropertyEnums']['CountyOrParish'] );
		}

		$mlsstatus_array = array();
		if ( isset( $metadata_api_call['PropertyEnums']['MlsStatus'] ) && is_array( $metadata_api_call['PropertyEnums']['MlsStatus'] ) ) {
			$mlsstatus_array = array_keys( $metadata_api_call['PropertyEnums']['MlsStatus'] );
		}

		$propertysubtype_array = array();
		if ( isset( $metadata_api_call['PropertyEnums']['PropertySubType'] ) && is_array( $metadata_api_call['PropertyEnums']['PropertySubType'] ) ) {
			$propertysubtype_array = array_keys( $metadata_api_call['PropertyEnums']['PropertySubType'] );
		}

                $propertytype_array = array();
                if ( isset( $metadata_api_call['PropertyEnums']['PropertyType'] ) && is_array( $metadata_api_call['PropertyEnums']['PropertyType'] ) ) {
                        $propertytype_array = array_keys( $metadata_api_call['PropertyEnums']['PropertyType'] );
                }


		$standardstatus_array = array();
		if ( isset( $metadata_api_call['PropertyEnums']['StandardStatus'] ) && is_array( $metadata_api_call['PropertyEnums']['StandardStatus'] ) ) {
			$standardstatus_array 		= array_keys( $metadata_api_call['PropertyEnums']['StandardStatus'] );
		}

		// if we do not have standart status
		// Fall back to MlsStatus values when the MLS exposes no StandardStatus.
		if ( empty( $standardstatus_array ) ) {
			$standardstatus_array 			= $mlsstatus_array;
		}

	


		// Free-text "extra" inputs render empty; they hold comma-separated values.
		$extracounty_values = '';
		$extracity_values   = '';

		// Ordered field definitions consumed by the Import Task metabox renderer.
		$field_import = array(
			'City'                           => array(
				'label'       => esc_html__( 'Select cities', 'mlsimport' ),
				'description' => esc_html__( 'Select the cities from where we will import data.', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'yes',
				'values'      => $city_array,
			),

			'extraCity'                      => array(
				'label'       => esc_html__( 'Add extra Cities', 'mlsimport' ),
				'description' => esc_html__( 'Add extra cities, separated by comma. They need to be written exactly like they are stored in MLS (for example all caps)', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
				'values'      => $extracity_values,
			),

			'CountyOrParish'                 => array(
				'label'            => esc_html__( 'Select Counties', 'mlsimport' ),
				'description'      => esc_html__( 'Select the counties from where we will import data.', 'mlsimport' ),
				'type'             => 'select',
				'multiple'         => 'yes',
				'values'           => $county_array,
				'show_extra_field' => true,
			),

                        'extraCounty'                    => array(
                                'label'       => esc_html__( 'Add extra Counties', 'mlsimport' ),
                                'description' => esc_html__( 'Add extra counties, separated by comma. They need to be written exactly like they are stored in MLS (for example all caps)', 'mlsimport' ),
                                'type'        => 'input',
                                'multiple'    => 'no',
                                'values'      => $extracounty_values,
                        ),

                       'MLSAreaMajor'                  => array(
                               'label'       => esc_html__( 'MLS Area Major', 'mlsimport' ),
                               'description' => esc_html__( 'Filter listings by MLSAreaMajor.', 'mlsimport' ),
                               'type'        => 'input',
                               'multiple'    => 'no',
                       ),

                       'SubdivisionName'               => array(
                               'label'       => esc_html__( 'Subdivision Name', 'mlsimport' ),
                               'description' => esc_html__( 'Filter listings by SubDivisionName.', 'mlsimport' ),
                               'type'        => 'input',
                               'multiple'    => 'no',
                       ),

			'PostalCode'                     => array(
				'label'       => esc_html__( 'Select Postal Code', 'mlsimport' ),
				'description' => esc_html__( 'Enter one or more postal codes to import listings from, separated by commas (e.g. 12345, 23456).', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
			),

			'PropertySubType'                => array(
				'label'       => esc_html__( 'Select Property Category', 'mlsimport' ),
				'description' => esc_html__( 'Property Category', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'yes',
				'values'      => $propertysubtype_array,
			),
			'PropertyType'                   => array(
				'label'       => esc_html__( 'Select Property Action Category', 'mlsimport' ),
				'description' => esc_html__( 'Property Action Category', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'yes',
				'values'      => $propertytype_array,
			),
			'StandardStatus'                 => array(
				'label'       => esc_html__( 'Select Status', 'mlsimport' ),
				'description' => __( 'The list is auto-populated with MLS available statuses.  To select multiple statuses, use Ctrl (Windows) or Command (Mac).', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'yes',
				'values'      => $standardstatus_array,
			),
			'StandardStatusProtect'                => array(
				'label'       => esc_html__( 'Protected Statuses', 'mlsimport' ),
				'description' => __( 'Properties with these statuses will NEVER be deleted from your website during reconciliation, even if they are no longer found in the MLS. Use this to protect Closed, Expired, or other non-active listings from automatic deletion.', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'yes',
				'values'      => $standardstatus_array,
			),

			'InternetEntireListingDisplayYN' => array(
				'label'       => esc_html__( 'Internet Entire Listing Display ', 'mlsimport'),
				'description' => esc_html__( 'A yes/no field that states the seller has allowed the listing to be displayed on Internet sites.', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'no',
				'values'      => array(
					'yes',
					'no',
				),
			),
			'InternetAddressDisplayYN'       => array(
				'label'       => esc_html__( 'Internet Address display', 'mlsimport' ),
				'description' => esc_html__( 'A yes/no field that states the seller has allowed the listing address to be displayed on Internet sites.', 'mlsimport' ),
				'type'        => 'select',
				'multiple'    => 'no',
				'values'      => array(
					'yes',
					'no',
				),
			),
			'ListAgentKey'                   => array(
				'label'       => esc_html__( 'ListAgentKey', 'mlsimport' ),
				'description' => esc_html__( 'Import listings from a specific Agent (contact your MLS for this information)', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
			),
                        'ListAgentMlsId'                 => array(
                                'label'       => esc_html__( 'ListAgentMlsId', 'mlsimport' ),
                                'description' => esc_html__( 'Import listings from a specific Agent (contact your MLS for this information)', 'mlsimport' ),
                                'type'        => 'input',
                                'multiple'    => 'no',
                        ),
                       'BuyerAgentMlsId'                 => array(
                               'label'       => esc_html__( 'BuyerAgentMlsId', 'mlsimport' ),
                               'description' => esc_html__( 'Import listings from a specific Buyer Agent (contact your MLS for this information)', 'mlsimport' ),
                               'type'        => 'input',
                               'multiple'    => 'no',
                       ),
                        'ListOfficeKey'                  => array(
                                'label'       => esc_html__( 'ListOfficeKey', 'mlsimport' ),
                                'description' => esc_html__( 'Import listings from a specific Office (contact your MLS for this information)', 'mlsimport'),
                                'type'        => 'input',
                                'multiple'    => 'no',
			),
			'ListOfficeMlsId'                => array(
				'label'       => esc_html__( 'ListOfficeMlsId', 'mlsimport' ),
				'description' => esc_html__( 'Import listings from a specific Office (contact your MLS for this information)', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
			),
			'ListingId'                      => array(
				'label'       => esc_html__( 'ListingId', 'mlsimport' ),
				'description' => esc_html__( 'Import One Property Only via parameter ListingID. If this does not work for you, please contact us to check if the field exists in your MLS.', 'mlsimport'),
				'type'        => 'input',
				'multiple'    => 'no',
			),
			'ListingKey'                     => array(
				'label'       => esc_html__( 'ListingKey', 'mlsimport' ),
				'description' => esc_html__( 'Import One Property Only via parameter ListingKey. Use this when your MLS does not support filtering by ListingId (for example PropTx/AMPRE).', 'mlsimport'),
				'type'        => 'input',
				'multiple'    => 'no',
			),
			'Exclude_ListOfficeMlsId'                => array(
				'label'       => esc_html__( 'Exclude listings with ListOfficeMlsId', 'mlsimport' ),
				'description' => esc_html__( 'Exclude listings that belong to one or more ListOfficeMlsId.', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
			),
			'Exclude_ListOfficeKey'                      => array(
				'label'       => esc_html__( 'Exclude listings with ListOfficeKey', 'mlsimport' ),
				'description' => esc_html__( 'Exclude listings that belong to one or more ListOfficeKey', 'mlsimport'),
				'type'        => 'input',
				'multiple'    => 'no',
			),


			'Exclude_ListAgentMlsId'                => array(
				'label'       => esc_html__( 'Exclude listings with ListAgentMlsId', 'mlsimport' ),
				'description' => esc_html__( 'Exclude listings that belong to one or more ListAgentMlsId.', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
			),
			'Exclude_ListAgentKey'                      => array(
				'label'       => esc_html__( 'Exclude listings with ListAgentKey ', 'mlsimport' ),
				'description' => esc_html__( 'Exclude listings that belong to one or more ListAgentKey ', 'mlsimport'),
				'type'        => 'input',
				'multiple'    => 'no',
			),
			'CustomParameters'                      => array(
				'label'       => esc_html__( 'Custom parameters', 'mlsimport' ),
				'description' => esc_html__( 'Add a filter condition (for example: WaterfrontYN eq true). It will be forwarded to the RESO API request.', 'mlsimport' ),
				'type'        => 'input',
				'multiple'    => 'no',
			),


		);

		// Country (#362): only multi-country feeds get the control - today Omni
		// MLS South America (1614). The enum alone is not enough: Trestle
		// metadata gives single-country feeds (e.g. 1611 Honolulu) a full
		// 246-code Country list too. The values come from the MLS's Country
		// enum. Placed right after the county inputs so the location filters
		// stay together.
		$multi_country_mls_ids = array( 1614 );
		$country_mls_id        = $mls_id > 0 ? $mls_id : mlsimport_current_mls_id();
		if ( in_array( $country_mls_id, $multi_country_mls_ids, true )
			&& ! empty( $metadata_api_call['PropertyEnums']['Country'] ) && is_array( $metadata_api_call['PropertyEnums']['Country'] ) ) {
			$country_field = array(
				'Country' => array(
					'label'       => esc_html__( 'Select Countries', 'mlsimport' ),
					'description' => esc_html__( 'Select the countries from where we will import data.', 'mlsimport' ),
					'type'        => 'select',
					'multiple'    => 'yes',
					'values'      => array_keys( $metadata_api_call['PropertyEnums']['Country'] ),
				),
			);
			$position     = array_search( 'extraCounty', array_keys( $field_import ), true ) + 1;
			$field_import = array_slice( $field_import, 0, $position, true ) + $country_field + array_slice( $field_import, $position, null, true );
		}

		return $field_import;
	}







	/**
	 * AJAX: kick off a manual import for one Import Task.
	 *
	 * Authorizes the request, then starts the run through
	 * mlsimport_start_manual_import() (includes/mlsimport-manual-import-start.php)
	 * with the count the page already showed. Answers {success:false, reason}
	 * when another import is running, otherwise {success:true, run_id}.
	 *
	 * @return void Emits JSON.
	 */
	public function mlsimport_move_files_per_item() {
		check_ajax_referer( 'mlsimport_item_actions', 'security' );

		$post_id    = isset( $_POST['post_id'] ) ? intval( $_POST['post_id'] ) : 0;
		$how_many   = isset( $_POST['how_many'] ) ? intval( $_POST['how_many'] ) : 0;
		$max_number = isset( $_POST['post_number'] ) ? intval( $_POST['post_number'] ) : 0;
		$is_onboard = isset( $_POST['is_onboard'] ) ? intval( $_POST['is_onboard'] ) : 0;

		// Reject the request before the shared runner or any task state changes.
		if ( 'mlsimport_item' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to manage this import task.', 'mlsimport' ) ), 403 );
		}

		// The page already counted the matching listings. Keep that exact count
		// and selected limit so the background worker does not count them again.
		// The start itself (run slot, log lines, worker queue) is the plugin's
		// single manual-start function, shared with the wizard and the AI tool.
		$start = mlsimport_start_manual_import( $post_id, $how_many, $max_number, $is_onboard );
		if ( true !== $start['started'] ) {
			wp_send_json(
				array(
					'success' => false,
					'reason'  => $start['reason'],
					'message' => esc_html( $start['message'] ),
				)
			);
		}

		wp_send_json(
			array(
				'success' => true,
				'run_id'   => (string) $start['run_id'],
			)
		);
	}

	/**
	 * Queue the background import worker for an accepted Import Run.
	 *
	 * Called only after start() accepted the run, which means this request now
	 * holds the one site-wide run lock. Therefore every worker action already
	 * sitting in Action Scheduler belongs to a dead or replaced run: an
	 * in-progress action is a worker that died mid-run (a crash, a memory
	 * fatal), and its leftover claim blocks Action Scheduler — which runs one
	 * claim at a time — from ever dispatching a new worker; a pending action is
	 * a superseded start that would only wake, discover it lost the lock, and
	 * exit. Both are cleared here so the queue always self-heals on client
	 * sites, with no manual database intervention.
	 *
	 * @param string $run_id Accepted run identity to hand to the worker.
	 * @return void
	 */
	public function mlsimport_enqueue_import_worker( string $run_id ): void {
		try {
			$store = ActionScheduler::store();
			$dead  = $store->query_actions(
				array(
					'hook'     => 'mlsimport_background_process_per_item',
					'status'   => ActionScheduler_Store::STATUS_RUNNING,
					'per_page' => 20,
				)
			);
			foreach ( $dead as $dead_action_id ) {
				$store->mark_failure( $dead_action_id );
				mlsimport_debuglogs_per_plugin( 'Failed dead import worker action ' . $dead_action_id . ' before queueing a new worker.' . PHP_EOL );
			}
			as_unschedule_all_actions( 'mlsimport_background_process_per_item' );
		} catch ( Throwable $exception ) {
			// Queue cleanup must never block starting the new worker.
			mlsimport_debuglogs_per_plugin( 'Import queue cleanup failed: ' . $exception->getMessage() . PHP_EOL );
		}

		// Only the small run identity crosses the HTTP/background boundary. The
		// runner reads the request and progress from WordPress when it wakes.
		as_enqueue_async_action(
			'mlsimport_background_process_per_item',
			array( 'args' => array( 'run_id' => $run_id ) )
		);
		spawn_cron();
	}

	/**
	 * Return the adapter configuration error that blocks Stored mode imports.
	 *
	 * @return string Empty when a supported adapter was composed.
	 */
	public function mlsimport_stored_listing_configuration_error(): string {
		return $this->stored_listing_configuration_error;
	}












	/**
	 * Action Scheduler adapter for the shared Import Task runner.
	 *
	 * The queue carries only a run id. Fetching, saving, stopping, progress, and
	 * completion all remain inside the shared execution module used by cron too.
	 *
	 * @param array|string $input_arg Run payload, or the run id for direct callers.
	 * @return void
	 */
	public function mlsimport_background_process_per_item_function( $input_arg ) {
		$run_id = is_array( $input_arg ) ? (string) ( $input_arg['run_id'] ?? '' ) : (string) $input_arg;
		if ( '' === $run_id ) {
			mlsimport_saas_single_write_import_custom_logs( 'Import worker received no run id.' . PHP_EOL, 'manual' );
			return;
		}

		// A host-killed worker dies without any PHP-level trace: the fatal only
		// lands in the server error log the administrator may not have. This
		// shutdown hook writes the real cause (timeout, memory, fatal) into the
		// plugin's own import log, so one failed run is enough to diagnose.
		register_shutdown_function(
			static function () use ( $run_id ) {
				$last_error = error_get_last();
				if ( null === $last_error
					|| ! in_array( $last_error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
					return;
				}
				mlsimport_saas_single_write_import_custom_logs(
					'Import worker FATAL (run ' . substr( $run_id, 0, 8 ) . '): ' . $last_error['message']
					. ' in ' . $last_error['file'] . ':' . $last_error['line']
					. '. Memory ' . round( memory_get_usage( true ) / 1048576 ) . 'MB, peak '
					. round( memory_get_peak_usage( true ) / 1048576 ) . 'MB.' . PHP_EOL,
					'manual'
				);
			}
		);
		$worker_started_at = microtime( true );
		mlsimport_saas_single_write_import_custom_logs(
			'Import worker start (run ' . substr( $run_id, 0, 8 ) . '). Memory '
			. round( memory_get_usage( true ) / 1048576 ) . 'MB.' . PHP_EOL,
			'manual'
		);

		// A long import must not be bound by the web request time limit: at
		// ~2.3s per listing, PHP's max_execution_time (1200s here) hard-kills
		// the worker around listing 516 of a 1000+ run. The proven previous
		// version called set_time_limit(0) in its import path for this reason.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		// Proven-previous-version parity: defer term counting for the whole
		// run. WordPress then skips the count queries fired on every term
		// assignment (7 taxonomies x every listing) and recounts once when
		// deferral is switched back off after the run.
		wp_defer_term_counting( true );

		$result = $this->mlsimport_import_task_execution()->execute( $run_id );
		// Recount the deferred term totals now that this worker is done. A
		// hand-off recounts per chunk, which keeps counts correct even if a
		// later chunk in the chain dies.
		wp_defer_term_counting( false );
		// A 'running' result is a chunk hand-off (issue #199): this worker
		// spent its time budget and already queued the follow-up worker. Every
		// exit line carries timing, totals, and memory so one run's log is a
		// complete health trace of the whole worker chain.
		$worker_trace = ' Elapsed ' . round( microtime( true ) - $worker_started_at, 1 ) . 's,'
			. ' saved ' . (int) $result['saved'] . ', failed ' . (int) $result['failed'] . ','
			. ' memory ' . round( memory_get_usage( true ) / 1048576 ) . 'MB,'
			. ' peak ' . round( memory_get_peak_usage( true ) / 1048576 ) . 'MB.'
			. ( '' !== (string) $result['error'] ? ' Error: ' . (string) $result['error'] : '' );
		mlsimport_saas_single_write_import_custom_logs(
			'running' === (string) $result['state']
				? 'Import chunk handed off at ' . (int) ( $result['saved'] + $result['failed'] ) . ' listings; next worker queued.' . $worker_trace . PHP_EOL
				: 'Import worker finished with state ' . (string) $result['state'] . '.' . $worker_trace . PHP_EOL,
			'manual'
		);
		gc_collect_cycles();
	}









	/**
	 * AJAX: poll import status/logs for a task (drives the progress UI).
	 *
	 * Admin-only; accepts either the import-task or onboarding nonce. Reads the
	 * status log file plus progress meta and returns a JSON payload flagged
	 * 'done' (stopped/completed) or 'wip' (in progress).
	 *
	 * @return void Emits JSON then dies.
	 */
	public function mlsimport_logger_per_item() {
		// Authorization: only administrators may read import logs/status
		// (consistent with mlsimport_get_taxonomy_terms()).
		if ( ! current_user_can( 'administrator' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		// CSRF: accept the nonce from either legitimate caller — the import-task
		// screen (mlsimport_item_actions) or the onboarding wizard (mlsimport_onboarding_nonce).
		if ( ! check_ajax_referer( 'mlsimport_item_actions', 'security', false )
			&& ! check_ajax_referer( 'mlsimport_onboarding_nonce', 'security', false ) ) {
			wp_send_json_error( array( 'message' => 'invalid nonce' ), 403 );
		}
		$post_id=0;
		if(isset($_POST['post_id'] )){
			$post_id = intval( $_POST['post_id'] );
		}

		// Watchdog (issue #199): this poll fires every few seconds while an
		// administrator watches the progress screen, making it the natural
		// revival trigger.
		$this->mlsimport_revive_import_for_task( $post_id );

		$progress = $this->mlsimport_import_task_execution()->status( $post_id );
		$status   = (string) ( $progress['state'] ?? '' );
		$done     = '' === $status || Mlsimport_Import_Task_Execution::is_finished_state( $status );
		$path     = WP_PLUGIN_DIR . '/mlsimport/logs/status_logs.log';
		$logs     = is_readable( $path ) ? (string) file_get_contents( $path ) : '';

		// Keep the old JSON field names so the current browser code continues to
		// work while their values now come from the one shared progress record.
		wp_send_json(
			array(
				'is_done'                       => $done ? 'done' : 'wip',
				'status'                        => $status,
				'logs'                          => $logs,
				'mlsimport_progress_properties' => (int) ( $progress['handled'] ?? 0 ),
				'mlsimport_progress_batches'    => (int) ( $progress['handled'] ?? 0 ),
				'mlsimport_task_to_import'      => (int) ( $progress['expected'] ?? 0 ),
				// The import worker records its own memory with each progress
				// update; showing this AJAX request's memory instead would only
				// mislead (it grows with the log file it returns).
				'memory'                        => $progress['memory'] ?? round( memory_get_usage( true ) / 1048576, 2 ),
				'post_id'                       => $post_id,
				'result'                        => $progress['result'] ?? array(),
			)
		);
	}






	/**
	 * AJAX: request a force-stop of a running import for one task.
	 *
	 * Sets the per-task force-stop option to 'yes' and clears its object-cache
	 * entry so the in-flight background loop notices on its next iteration.
	 *
	 * @return void Emits JSON success.
	 */
	public function mlsimport_stop_import_per_item() {


		// CSRF + read the task id.
		check_ajax_referer( 'mlsimport_item_actions', 'security' );
		$post_id=0;
		if(isset($_POST['post_id'] )){
				$post_id = intval( $_POST['post_id'] );
		}
		// Admin boundary: the target must be an Import Task the user can edit.
		if ( 'mlsimport_item' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to manage this import task.', 'mlsimport' ) ), 403 );
		}
		wp_send_json_success( array( 'accepted' => $this->mlsimport_stop_import_for_task( $post_id ) ) );
	}

	/**
	 * Ask the running import of one Import Task to stop.
	 *
	 * The one stop sequence, shared by the Import Task screen's Stop button
	 * (mlsimport_stop_import_per_item()) and the AI tool stop-import. The
	 * caller has already authorized the request.
	 *
	 * Step by step:
	 * 1. Record the Stop request on the active run of the task.
	 * 2. Keep the old per-task option for third-party callers that inspect it;
	 *    the shared runner itself uses the run-scoped request of step 1.
	 * 3. Write the stop to the import log and the plugin debug log.
	 *
	 * @param int $task_id Import Task post id.
	 * @return bool True when an active run of that task was found and asked to stop.
	 */
	public function mlsimport_stop_import_for_task( int $task_id ): bool {
		// Step 1: the run-scoped Stop request.
		$stop = $this->mlsimport_import_task_execution()->stop( $task_id );
		// Step 2: the legacy option.
		update_option( 'mlsimport_force_stop_' . $task_id, 'yes', false );
		// Step 3: the logs.
		mlsimport_saas_single_write_import_custom_logs( 'Stopped  for ' . $task_id . PHP_EOL );
		mlsimport_debuglogs_per_plugin( 'Stopped  for ' . $task_id . PHP_EOL );

		return (bool) $stop['accepted'];
	}

	/**
	 * Restart the worker of a manual import that went silent (issue #199).
	 *
	 * Chunked manual imports depend on each worker queueing its follow-up; a
	 * host-killed worker breaks that chain. The one revival sequence, shared
	 * by the progress poll (mlsimport_logger_per_item()) and the AI tool
	 * revive-import. The call is a cheap no-op unless the run has been silent
	 * long enough. Both real outcomes - a revival and the stalled-run
	 * failure - are logged, since each one means a worker died.
	 *
	 * @param int $task_id Import Task post id.
	 * @return array<string, bool|string> Whether a worker was queued ('revived'), with 'reason'.
	 */
	public function mlsimport_revive_import_for_task( int $task_id ): array {
		$revive = $this->mlsimport_import_task_execution()->revive( $task_id );
		if ( true === ( $revive['revived'] ?? false ) ) {
			mlsimport_saas_single_write_import_custom_logs( 'Watchdog revived the import worker chain for task ' . $task_id . '.' . PHP_EOL, 'manual' );
		} elseif ( 'stalled' === ( $revive['reason'] ?? '' ) ) {
			mlsimport_saas_single_write_import_custom_logs( 'Watchdog declared the import run for task ' . $task_id . ' stalled and failed it.' . PHP_EOL, 'manual' );
		}
		return $revive;
	}



	/**
	 * AJAX: fetch the MLS metadata (theme schema + field data + enums) for the
	 * configured theme and cache it in options, marking metadata as populated.
	 *
	 * Thin wrapper since #281: nonce + capability here, the actual gather /
	 * persist / reconcile sequence lives in the shared connection-scoped core
	 * mlsimport_gather_connection_metadata() (includes/mlsimport-metadata-
	 * gather.php). An optional posted mls_id scopes the gather to one
	 * registered connection (per-connection field mapping UI); without one the
	 * request resolves to the CURRENT connection — exactly the historic
	 * behavior of this handler, including response shapes and status codes.
	 *
	 * A NON-current scope re-runs that connection's record-scoped credential
	 * test first: the SaaS 'GET clients' returns the metadata of the MLS the
	 * account record last held, so without the PATCH the scoped connection
	 * would be seeded with another MLS's metadata (the step-1 caveat in
	 * mlsimport-metadata-gather.php).
	 *
	 * @return void
	 */
	public function mlsimport_saas_get_metadata_function() {
		// CSRF.
		check_ajax_referer( 'mlsimport_saas_get_metadata', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to gather MLS metadata.', 'mlsimport' ) ), 403 );
		}

		// Resolve the requested scope; absent/unknown => current connection.
		$mls_id = mlsimport_field_mapping_request_scope( isset( $_POST['mls_id'] ) && is_scalar( $_POST['mls_id'] ) ? wp_unslash( $_POST['mls_id'] ) : null );

		// Non-current scope: point the SaaS account record at THIS connection's
		// MLS before gathering, or the gather would fetch the wrong metadata.
		if ( $mls_id > 0 && $mls_id !== mlsimport_current_mls_id() ) {
			$record = mlsimport_connections_run_test( $mls_id );
			if ( null === $record || 'yes' !== ( $record['status'] ?? '' ) ) {
				wp_send_json_error(
					array(
						'message' => esc_html__( 'Gathering MLS metadata failed. Nothing was changed - it will retry on the next page load.', 'mlsimport' ),
						'detail'  => esc_html__( 'The connection test for this MLS failed - fix its credentials on the Connections tab first.', 'mlsimport' ),
					),
					502
				);
			}
		}

		// One shared gather core, scoped to the resolved connection.
		$gather = mlsimport_gather_connection_metadata( $mls_id );

		// A response without the metadata shape changed nothing — retryable 502.
		if ( 'request_failed' === $gather['code'] ) {
			wp_send_json_error(
				array(
					'message' => $gather['message'],
					'detail'  => $gather['detail'],
				),
				502
			);
		}

		// Reconcile failure returns the raw Field Configuration result (500),
		// matching the historic response body for this case.
		if ( ! $gather['success'] ) {
			wp_send_json_error( $gather['result'], 500 );
		}

		wp_send_json_success( array( 'revision' => $gather['revision'] ) );
	}












	/**
	 * Append a timestamped message to the cron log file.
	 *
	 * Arrays are JSON-encoded; ensures the WP filesystem is initialized before
	 * writing (append + exclusive lock).
	 *
	 * @param string|array $message Message to log.
	 * @return void
	 */
	public function mlsimport_debuglog_cron( $message ) {
		// Encode arrays for readability.
		if ( is_array( $message ) ) {
			$message = wp_json_encode( $message );
		}
		// Prefix with a human-readable timestamp.
		$message = date( 'F j, Y, g:i a' ) . ' -> ' . $message;
		// Ensure WP_Filesystem is available (harmless if already set up).
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		// Append to the cron log with an exclusive lock.
		$path = WP_PLUGIN_DIR . '/mlsimport/logs/cron_logs.log';

		file_put_contents( $path, $message, FILE_APPEND | LOCK_EX );
	}

}
