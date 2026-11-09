/**
 * Monthly report coordinator. One request advances one build page; only a
 * completed report replaces the loading state. Credentials remain server-side.
 * A visitor the route refuses (not logged in, email not confirmed) sees the form
 * that mails them the link; the decision stays on the route, so it works on a
 * cached page. Print a clean copy of the completed document, retaining its data
 * date and QR.
 */
(function () {
    'use strict';
    if (!window.MLSImportReport) return;
    var config = window.MLSImportReport;

    /** The JSON headers; a nonce only for a logged-in user (see the block's render). */
    function headers() {
        var list = {'Content-Type': 'application/json'};
        if (config.nonce) list['X-WP-Nonce'] = config.nonce;
        return list;
    }

    /** Swap the report area for the block's email form. */
    function showGate(node) {
        var gate = node.closest('.mlsimport-market-report').querySelector('[data-report-gate]');
        node.hidden = true;
        node.dataset.reportState = 'gated';
        if (gate) gate.hidden = false;
    }

    /** Fetch/poll one signed scope, stopping on failure until an explicit Retry. */
    async function load(node, retry) {
        node.setAttribute('aria-busy', 'true');
        try {
            var response = await fetch(config.url, {
                method: 'POST', credentials: 'same-origin', headers: headers(),
                body: JSON.stringify({config: node.dataset.reportConfig, retry: !!retry})
            });
            if (response.status === 401) { node.setAttribute('aria-busy', 'false'); showGate(node); return; }
            if (!response.ok) throw new Error('Report request failed');
            var result = await response.json();
            if (result.state === 'preparing') {
                node.textContent = config.preparing;
                window.setTimeout(function () { if (node.isConnected) load(node, false); }, 2000);
                return;
            }
            if (result.state !== 'ready' || typeof result.html !== 'string') throw new Error('Report not ready');
            node.innerHTML = result.html; // Escaped HTML from the WordPress renderer, behind the route's access check.
            node.setAttribute('aria-busy', 'false');
            node.dataset.reportState = 'ready';
        } catch (error) {
            node.textContent = config.failed + ' ';
            var button = document.createElement('button');
            button.type = 'button'; button.textContent = config.retry;
            button.addEventListener('click', function () { node.textContent = config.preparing; load(node, true); });
            node.appendChild(button);
            node.setAttribute('aria-busy', 'false');
            node.dataset.reportState = 'failed';
        }
    }

    /**
     * Ask for the report link.
     * Step by step: send the form with the block's signed configuration, show the
     * route's answer, and on success remove the fields so the message is what remains.
     */
    async function requestLink(form) {
        var section = form.closest('.mlsimport-market-report');
        var message = form.querySelector('.mlsimport-report-gate__message');
        var submit = form.querySelector('button[type="submit"]');
        var fields = Object.fromEntries(new FormData(form).entries());
        fields.config = section.querySelector('[data-report-config]').dataset.reportConfig;
        submit.disabled = true;
        try {
            var response = await fetch(config.accessUrl, {
                method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(fields)
            });
            var result = await response.json();
            message.textContent = result.message || config.sendFailed;
            if (response.ok) {
                form.querySelectorAll(':scope > :not(.mlsimport-report-gate__message)').forEach(function (child) { child.remove(); });
                return;
            }
        } catch (error) {
            message.textContent = config.sendFailed;
        }
        submit.disabled = false;
    }

    /** Print only the completed report, after the stylesheet and QR have loaded. */
    function printReport(button) {
        var report = button.closest('.mlsimport-market-report').querySelector('.mlsimport-report-document');
        if (!report) return;
        var frame = document.createElement('iframe');
        frame.className = 'mlsimport-report-print-frame';
        frame.title = 'Market report print view';
        document.body.appendChild(frame);
        var doc = frame.contentDocument;
        doc.open(); doc.write('<!doctype html><html><head><meta charset="utf-8"></head><body></body></html>'); doc.close();
        doc.title = report.querySelector('h2').textContent;
        var style = doc.createElement('link'); style.rel = 'stylesheet'; style.href = config.css;
        doc.head.appendChild(style);
        doc.body.appendChild(report.cloneNode(true));
        var assets = [new Promise(function (resolve) { style.onload = resolve; style.onerror = resolve; })];
        doc.querySelectorAll('img').forEach(function (img) {
            assets.push(img.decode ? img.decode().catch(function () {}) : Promise.resolve());
        });
        Promise.all(assets).then(function () {
            frame.contentWindow.addEventListener('afterprint', function () { frame.remove(); }, {once:true});
            frame.contentWindow.focus(); frame.contentWindow.print();
        });
    }

    /** Bind once; dynamically inserted lead forms retain their existing handler. */
    function start() {
        document.querySelectorAll('[data-report-config]').forEach(function (node) {
            if (node.dataset.reportStarted) return;
            node.dataset.reportStarted = '1'; load(node, false);
        });
    }
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-report-print]');
        if (button) printReport(button);
    });
    document.addEventListener('submit', function (event) {
        if (!event.target.matches('[data-report-gate]')) return;
        event.preventDefault();
        requestLink(event.target);
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
}());
