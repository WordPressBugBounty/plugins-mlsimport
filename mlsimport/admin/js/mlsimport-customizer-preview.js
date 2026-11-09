/**
 * Customizer PREVIEW JS (runs inside the preview iframe).
 *
 * Gives the accent colour instant live preview: when brand_color changes it
 * re-applies the same CSS custom properties the server prints in
 * mlsimport_standalone_brand_color_css() — so the preview matches exactly what
 * publishing will produce. Featured pin colour updates its own token; non-colour
 * settings use the 'refresh' transport and reload the preview server-side.
 */
( function ( wp ) {
	'use strict';

	// Bail if the Customizer API is unavailable in this context.
	if ( ! wp || ! wp.customize ) {
		return;
	}

	// Id of the <style> element this script owns inside the preview <head>.
	var STYLE_ID = 'mlsimport-customizer-accent';

	// Update only the featured-pin token. Clearing the picker restores the same
	// dark default used by the server, overriding any previously saved colour.
	wp.customize( 'mlsimport_standalone_options[featured_pin_color]', function ( setting ) {
		setting.bind( function ( value ) {
			var color = /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test( value ) ? value : '#1f2937';
			document.documentElement.style.setProperty( '--mlsimport-featured-pin', color );
		} );
	} );

	/**
	 * Build the accent CSS custom-property block for a given colour.
	 *
	 * Mirrors mlsimport_standalone_brand_color_css() on the server so the live
	 * preview matches the published result. Derives hover/darker variants via
	 * CSS color-mix().
	 *
	 * @param  {string} value Accent colour (any CSS colour value).
	 * @return {string} CSS text defining the accent custom properties.
	 */
	function accentCss( value ) {
		return ':root{'
			+ '--mlsimport-accent:' + value + ';'
			+ '--mlsimport-accent-hover:color-mix(in srgb,' + value + ' 85%,#fff);'
			+ '--mlsimport-accent2:color-mix(in srgb,' + value + ' 80%,#000);'
			+ '--mlsimport-accent2-hover:color-mix(in srgb,' + value + ' 70%,#000);'
			+ '--mlsimport-secondary:' + value + ';'
			+ '--mlsimport-good:' + value + ';'
			+ '}'
			// :root included so cards rendered outside a grid wrapper (Similar Listings
			// on a property page) get the accent too — mirrors the saved-output rule in
			// mlsimport_standalone_brand_color_css(); the two MUST stay identical or the
			// preview shows a colour the published page won't.
			+ ':root,.mlsimport-listings,.mlsimport-page-block{--mli-accent:' + value + ';}';
	}

	// Live-update the accent whenever the brand_color setting changes.
	wp.customize( 'mlsimport_standalone_options[brand_color]', function ( setting ) {
		setting.bind( function ( value ) {
			// Look up our injected style element (may not exist yet).
			var el = document.getElementById( STYLE_ID );
			// Empty value: remove any existing override and stop.
			if ( ! value ) {
				if ( el ) {
					el.parentNode.removeChild( el );
				}
				return;
			}
			// Create the style element on first use.
			if ( ! el ) {
				el = document.createElement( 'style' );
				el.id = STYLE_ID;
				document.head.appendChild( el );
			}
			// Write the freshly computed accent CSS into it.
			el.textContent = accentCss( value );
		} );
	} );
} )( window.wp );
