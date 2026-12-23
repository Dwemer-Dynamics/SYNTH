/**
 * The read-only record browser (templates/entity.twig): the entity's schema from /api/v1/edit/{entity}/_schema, then
 * its records, 50 a page, with the edit API's text search (q). Cells show at most 160 characters; the full value is the
 * cell's title. Nothing is written.
 */
SynthUi.page('entity', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const entity = ctx.data.entity;
    const line = root.querySelector('[data-entity-status]');
    const head = root.querySelector('[data-entity-head]');
    const rows = root.querySelector('[data-entity-rows]');
    const range = root.querySelector('[data-entity-range]');
    const previous = root.querySelector('[data-entity-previous]');
    const next = root.querySelector('[data-entity-next]');
    const form = root.querySelector('[data-entity-search]');
    const limit = 50;
    let fields = null;
    let request = 0;
    let offset = 0;
    let q = '';

    const text = value => {
        if (value === null || value === undefined) return '';
        return typeof value === 'object' ? JSON.stringify(value) : String(value);
    };
    // playthrough_id reads Playthrough ID; the column name stays the heading's title.
    const heading = name => name === 'gamets' ? 'Game Time' : name.split('_')
        .map(word => word === 'id' ? 'ID' : word.charAt(0).toUpperCase() + word.slice(1)).join(' ');
    const cell = value => {
        const full = text(value);
        return h('td', {title: full.length > 160 ? full : '', text: full.length > 160 ? full.slice(0, 160) + '…' : full});
    };

    const load = async () => {
        const version = ++request;
        if (document.activeElement === previous || document.activeElement === next) {
            root.querySelector('.synth-table-scroll').focus();
        }
        status(line, 'Loading records…');
        previous.disabled = next.disabled = true;
        try {
            // A failed schema read must be retried before rendering any records.
            if (!fields) {
                const schema = (await api.json(url.edit('/' + encodeURIComponent(entity) + '/_schema'), {signal})).entity;
                if (signal.aborted || version !== request) return;
                const readable = (schema?.fields ?? []).filter(field => !field.write_only);
                if (!readable.length) throw new Error('No readable record fields are available.');
                fields = readable;
                if (schema.description) root.querySelector('.synth-page-head-note').textContent = schema.description;
                head.replaceChildren(h('tr', {}, fields.map(field => h('th', {scope: 'col', title: field.name, text: heading(field.name)}))));
            }
            const page = await api.json(url.edit('/' + encodeURIComponent(entity) + '?' + SynthUi.url.query({limit, offset, q})), {signal});
            if (signal.aborted || version !== request) return;
            const items = Array.isArray(page.items) ? page.items : [];
            rows.replaceChildren(...items.map(item => h('tr', {}, fields.map(field => cell(item[field.name])))));
            const total = Number(page.total) || 0;
            range.textContent = total ? (offset + 1) + '–' + (offset + items.length) + ' of ' + total : '';
            status(line, total ? '' : (q ? 'No record matches this search.' : 'There are no records yet.'));
            previous.disabled = offset === 0;
            next.disabled = offset + items.length >= total;
        } catch (error) {
            if (signal.aborted || version !== request || error.name === 'AbortError') return;
            rows.replaceChildren();
            range.textContent = '';
            status(line, error.message, 'error');
        }
    };

    form.addEventListener('submit', event => {
        event.preventDefault();
        q = form.elements.q.value.trim();
        offset = 0;
        load();
    });
    previous.addEventListener('click', () => { offset = Math.max(0, offset - limit); load(); });
    next.addEventListener('click', () => { offset += limit; load(); });
    load();
});
