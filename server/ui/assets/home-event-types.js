/**
 * Home Event Types drill-down modal: opens complete recorded event-type counts from GET /api/v1/home/event-types
 * with click-to-filter links into Events (/?section=roleplay&tab=events&playthrough=...&event_type=...).
 */
(() => {
    'use strict';

    const root = document.querySelector('.home-page');
    if (!root) return;
    const button = root.querySelector('[data-home-event-types]');
    if (!button) return;

    const apiRoot = root.dataset.apiRoot;
    const uiBase = root.dataset.uiBase;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));

    let disposed = false;
    let scope = null;
    let epoch = 0;
    let retire = null;

    const select = value => {
        if (disposed) return;
        epoch++;
        retire?.();
        scope = typeof value === 'string' && /^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/.test(value) ? value : null;
        button.disabled = false;
    };

    window.SynthHomeEventTypes = {select};
    window.addEventListener('pagehide', event => {
        if (!event.persisted) {
            disposed = true;
            epoch++;
            retire?.();
        }
    });

    button.addEventListener('click', () => {
        if (disposed || retire) return;
        const selected = scope;
        const token = epoch;
        const dialog = document.createElement('dialog');
        dialog.className = 'hd-catalog home-event-types-dialog';
        dialog.setAttribute('aria-labelledby', 'home-event-types-heading');
        dialog.innerHTML = '<div class="synth-dialog-head">'
            + '<h2 id="home-event-types-heading">Event Types</h2>'
            + '<button type="button" class="synth-dialog-close" data-close aria-label="Close">×</button>'
            + '</div>'
            + '<p class="synth-muted">Recorded events in this playthrough. Select a type to open it in Events.</p>'
            + '<p class="hd-counts-line" data-counts></p>'
            + '<div class="hd-catalog-pages" role="group" aria-label="Event type pages">'
            + '<p role="status" class="synth-status" data-status>Loading…</p>'
            + '<button type="button" class="hd-btn hd-btn-small" data-prev disabled>Previous</button>'
            + '<button type="button" class="hd-btn hd-btn-small" data-next disabled>Next</button>'
            + '<button type="button" class="hd-btn hd-btn-small" data-refresh disabled>Refresh</button>'
            + '</div>'
            + '<div class="synth-table-scroll" tabindex="0" role="region" aria-label="Recorded event types" data-region hidden>'
            + '<table class="synth-table"><thead><tr><th scope="col">Event type</th><th scope="col">Count</th></tr></thead><tbody></tbody></table>'
            + '</div>'
            + '<div class="synth-dialog-foot"><button type="button" class="hd-btn hd-btn-small" data-close>Close</button></div>';

        document.body.append(dialog);
        let closed = false, reading = false, offset = 0, total = 0, sequence = 0, controller = null;
        const previous = dialog.querySelector('[data-prev]');
        const next = dialog.querySelector('[data-next]');
        const refresh = dialog.querySelector('[data-refresh]');
        const statusEl = dialog.querySelector('[data-status]');
        const region = dialog.querySelector('[data-region]');
        const tbody = dialog.querySelector('tbody');
        const countsLine = dialog.querySelector('[data-counts]');
        const current = () => !disposed && !closed && token === epoch;

        const controls = () => {
            previous.disabled = reading || offset === 0;
            next.disabled = reading || offset + 50 >= total;
            refresh.disabled = reading;
            previous.hidden = next.hidden = total <= 50;
        };

        const close = () => {
            if (closed) return;
            closed = true;
            sequence++;
            controller?.abort();
            dialog.close();
            dialog.remove();
            retire = null;
            if (!disposed && token === epoch) button.focus();
        };
        retire = close;

        dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', close));
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        dialog.addEventListener('click', event => {
            if (event.target !== dialog) return;
            const box = dialog.getBoundingClientRect();
            if (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom) close();
        });

        const load = async requested => {
            if (!current() || reading) return;
            const generation = ++sequence;
            reading = true;
            controller?.abort();
            controller = new AbortController();
            controls();
            statusEl.textContent = 'Loading recorded event types…';
            try {
                const qs = new URLSearchParams({limit: '50', offset: String(requested)});
                if (selected) qs.set('playthrough', selected);
                const response = await fetch(apiRoot + '/home/event-types?' + qs.toString(), {
                    signal: controller.signal,
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: {Accept: 'application/json'},
                });
                const value = await response.json().catch(() => null);
                if (!current() || generation !== sequence) return;
                if (!response.ok || !value || value.ok !== true || !Array.isArray(value.items)) {
                    throw new Error(value?.error || 'Event types could not be loaded.');
                }
                tbody.innerHTML = value.items.map(item => {
                    const type = String(item.event_type ?? '');
                    const linkParams = new URLSearchParams({section: 'roleplay', tab: 'events', event_type: type});
                    if (selected) linkParams.set('playthrough', selected);
                    const cell = type === ''
                        ? '(empty recorded type)'
                        : `<a href="${escape(uiBase + '/?' + linkParams.toString())}">${escape(type)}</a>`;
                    return `<tr><td>${cell}</td><td>${Number(item.event_count || 0).toLocaleString()}</td></tr>`;
                }).join('');
                offset = value.total ? requested : 0;
                total = Number(value.total || 0);
                region.hidden = total === 0;
                countsLine.textContent = `${Number(value.total_events || 0).toLocaleString()} recorded events across ${total.toLocaleString()} types.`;
                statusEl.textContent = total > 50
                    ? `${offset + 1}–${offset + value.items.length} of ${total.toLocaleString()} types`
                    : (total ? '' : 'No recorded events yet.');
            } catch (error) {
                if (current() && generation === sequence && error.name !== 'AbortError') {
                    statusEl.textContent = (error.message || 'Event types could not be loaded.') + ' Refresh to retry.';
                }
            } finally {
                if (current() && generation === sequence) {
                    reading = false;
                    controls();
                }
            }
        };

        previous.addEventListener('click', () => { if (offset > 0) load(Math.max(0, offset - 50)); });
        next.addEventListener('click', () => { if (offset + 50 < total) load(offset + 50); });
        refresh.addEventListener('click', () => load(0));
        dialog.showModal();
        dialog.querySelector('[data-close]').focus();
        load(0);
    });
})();
