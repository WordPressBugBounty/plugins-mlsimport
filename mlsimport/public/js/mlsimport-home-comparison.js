/** Shared Elementor/Gutenberg form submission; no MLS credentials in the browser. */
(function () {
    'use strict';
    document.addEventListener('submit', async function (event) {
        const form = event.target;
        if (!form.matches('.mlsimport-home-comparison-form')) return;
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        const status = form.querySelector('[role="status"]');
        button.disabled = true;
        status.textContent = MLSImportHomeComparison.working;
        try {
            const response = await fetch(MLSImportHomeComparison.url, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
            const result = await response.json();
            status.textContent = result.message || MLSImportHomeComparison.failed;
            if (response.ok && result.queued) form.reset();
        } catch (error) {
            status.textContent = MLSImportHomeComparison.failed;
        } finally {
            button.disabled = false;
            // The status line sits under the button, often below the fold on a
            // long form; bring the result into view so the visitor sees it.
            status.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    });
}());
