/**
 * Keep the Elementor Market Report's city, county, neighborhood and property type
 * choices aligned with the selected MLS. Only the report widget is affected; no network calls, the
 * lists are localized by mlsimport_market_report_editor_assets().
 *
 * Step by step, when the widget's panel opens and whenever its MLS changes:
 *   1. Give each control the selected MLS's list. City and county keep an empty
 *      first choice so the owner can clear them.
 *   2. Only when the MLS changed, clear the old picks: they belong to the old MLS.
 *   3. Render the control again, so its dropdown shows the new list. Neighborhood
 *      is hidden for an MLS that lists none.
 */
(function ($) {
    'use strict';
    var bound = false;
    function bind() {
        if (bound || !window.elementor || !window.elementor.hooks || !window.MLSImportReportChoices) return;
        bound = true;
        elementor.hooks.addAction('panel/open_editor/widget/mlsimport-market-report', function (panel, model) {
            var settings = model.get('settings');
            var editor = panel.getCurrentPageView();
            function update(mlsChanged) {
                Object.keys(MLSImportReportChoices).forEach(function (name) {
                    var control = editor.getControlViewByName(name);
                    if (!control) return;
                    var isMultiple = 'property_types' === name;
                    // Step 1: the selected MLS's list.
                    var choices = MLSImportReportChoices[name][settings.get('mls_id')] || {};
                    control.model.set('options', isMultiple ? choices : $.extend({'': ''}, choices));
                    // Step 2: the old MLS's picks.
                    if (mlsChanged) {
                        settings.set(name, isMultiple ? [] : '');
                    }
                    // Step 3: the dropdown.
                    control.render();
                    if ('subdivision' === name) {
                        control.$el.toggle(Object.keys(choices).length > 0);
                    }
                });
            }
            editor.listenTo(settings, 'change:mls_id', function () { update(true); });
            update(false);
        });
    }
    $(window).on('elementor:init', bind);
    bind();
})(jQuery);
