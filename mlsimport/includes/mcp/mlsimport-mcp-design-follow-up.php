<?php
/**
 * AI tools (MCP), standalone mode: the question the AI asks after a design change.
 *
 * When design-change (action update-design-settings) changes a setting, the owner often does not know
 * what else can be changed in the same place. The tool's answer therefore
 * carries follow_up, a sentence telling the AI to offer the other options of
 * that settings section, for example after the gallery type was changed on the
 * Property Page.
 *
 * It is a normal line of the answer, not a pop-up (MCP elicitation), so the AI
 * app decides whether to ask it. The sections and labels come from
 * mlsimport_standalone_settings_schema(), so a new setting is offered by itself.
 *
 * Public interface:
 *   mlsimport_mcp_design_follow_up( $changed )   the question, or '' when none
 *
 * @package    Mlsimport
 * @subpackage Mlsimport/includes/mcp
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The question to ask after these design settings were changed.
 *
 * Step by step, for each settings section:
 * 1. Split its settings into the ones just changed and the other ones.
 * 2. Skip the section when nothing in it changed or nothing else is left in it.
 * 3. Otherwise add one sentence naming the section and its other options.
 *
 * @param string[] $changed Names of the settings that were just changed.
 * @return string The question for each section touched, or '' when there is nothing to offer.
 */
function mlsimport_mcp_design_follow_up( array $changed ): string {
	$questions = array();
	foreach ( mlsimport_standalone_settings_schema() as $section ) {
		// Step 1: changed settings against the rest of this section.
		$touched = false;
		$others  = array();
		foreach ( $section['fields'] as $field ) {
			if ( in_array( $field['key'], $changed, true ) ) {
				$touched = true;
			} else {
				$others[] = wp_strip_all_tags( (string) $field['label'] );
			}
		}

		// Step 2: only a section that was changed and has something else to offer.
		if ( ! $touched || empty( $others ) ) {
			continue;
		}

		// Step 3: the sentence the AI acts on.
		$questions[] = sprintf(
			/* translators: 1: settings section title, 2: comma-separated option names. */
			__( 'Ask the owner: "Would you like to see what other %1$s options you can change?" If yes, show these with their current values: %2$s.', 'mlsimport' ),
			$section['title'],
			implode( ', ', $others )
		);
	}
	return implode( ' ', $questions );
}
