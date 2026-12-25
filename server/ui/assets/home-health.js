/**
 * Home's multi-connector Test Reply Models dialog (POST /api/v1/health/llm) with persistent clickable result pill.
 * Only sends provider requests when the user presses "Test Reply Models".
 */
(() => {
    'use strict';

    const root = document.querySelector('.home-page');
    if (!root) return;
    const testButton = root.querySelector('[data-health-test]');
    const reportPill = root.querySelector('[data-health-test-result]');
    const dialog = root.querySelector('.home-models');
    if (!testButton || !reportPill || !dialog) return;

    const apiRoot = root.dataset.apiRoot;
    const summaryEl = dialog.querySelector('[role="status"]');
    const rowsEl = dialog.querySelector('ul');
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    const controller = new AbortController();
    let disposed = false;
    window.addEventListener('pagehide', event => {
        if (!event.persisted) {
            disposed = true;
            controller.abort();
        }
    });

    dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const box = dialog.getBoundingClientRect();
        if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) {
            dialog.close();
        }
    });

    // Reopen the cached report without sending another provider request.
    reportPill.addEventListener('click', () => {
        if (!dialog.open) dialog.showModal();
    });

    testButton.addEventListener('click', async () => {
        if (disposed || testButton.disabled) return;
        testButton.disabled = true;
        reportPill.hidden = false;
        reportPill.dataset.state = 'pending';
        reportPill.textContent = 'Testing…';
        summaryEl.textContent = 'Testing each active reply connector once…';
        rowsEl.replaceChildren();
        dialog.showModal();

        try {
            const response = await fetch(apiRoot + '/health/llm', {
                method: 'POST',
                signal: controller.signal,
                cache: 'no-store',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Synth-Request': 'reply-models',
                },
                body: '{}',
            });
            if (disposed) return;
            if (response.status === 429) {
                reportPill.dataset.state = 'warn';
                reportPill.textContent = 'Test busy';
                summaryEl.textContent = 'Another connector test is already running. Try again shortly.';
                return;
            }
            const data = response.ok ? await response.json().catch(() => null) : null;
            if (!Array.isArray(data?.results) || !data.results.length) {
                throw new Error(data?.error || 'Could not run the reply model test.');
            }
            const results = data.results;
            const passed = results.filter(r => r.status === 'pass').length;
            const failed = results.filter(r => r.status === 'fail').length;
            const skipped = results.length - passed - failed;
            const missing = data.dialogue_ready !== true;

            reportPill.dataset.state = failed || missing ? 'error' : 'ok';
            reportPill.textContent = failed
                ? `${failed} failed`
                : missing
                    ? 'Check dialogue'
                    : `${passed} passed`;
            summaryEl.textContent = `${passed} passed · ${failed} failed · ${skipped} skipped`;

            rowsEl.innerHTML = results.map(row => {
                const label = {pass: '✓ Passed', fail: '✗ Failed', skip: 'Skipped'}[row.status] || 'Skipped';
                const model = [row.name, row.model].filter(Boolean).join(' · ');
                const roles = Array.isArray(row.roles) ? row.roles.join(' · ') : '';
                return `<li><strong>${escape(roles)}</strong>`
                    + `<span data-outcome="${escape(row.status)}">${escape(label)}${Number.isFinite(row.ms) ? ' · ' + row.ms + ' ms' : ''}</span>`
                    + (model ? `<div>${escape(model)}</div>` : '')
                    + (row.message ? `<div>${escape(row.message)}</div>` : '')
                    + '</li>';
            }).join('');

            root.dispatchEvent(new CustomEvent('synthhome:llm-test', {
                detail: {passed, failed, skipped, dialogueReady: !missing},
            }));
        } catch (error) {
            if (disposed || error?.name === 'AbortError') return;
            reportPill.dataset.state = 'error';
            reportPill.textContent = 'Test unavailable';
            summaryEl.textContent = error?.message || 'Could not run the test. Check the server connection and retry.';
        } finally {
            if (!disposed) testButton.disabled = false;
        }
    });
})();
