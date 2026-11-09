/**
 * Saved Search editor: add/remove the existing custom-parameter row controls.
 * Clones the empty row with a fresh index so removed rows cannot cause duplicate
 * field names. All validation and saving stay on the server.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';
    var rows = document.getElementById('ss-custom-rows');
    var add = document.getElementById('ss-add-row');
    if (!rows || !add) return;
    var template = rows.lastElementChild.cloneNode(true);
    var next = rows.children.length;
    add.addEventListener('click', function () {
        var row = template.cloneNode(true);
        row.querySelectorAll('[name]').forEach(function (input) {
            input.name = input.name.replace(/\[custom_parameters\]\[\d+\]/, '[custom_parameters][' + next + ']');
            input.value = input.tagName === 'SELECT' ? 'equals' : '';
        });
        next++;
        rows.appendChild(row);
        row.querySelector('input').focus();
    });
    rows.addEventListener('click', function (event) {
        if (event.target.classList.contains('ss-remove-row')) event.target.closest('.ss-custom-row').remove();
    });
});
