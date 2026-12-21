/**
 * Relationship Logs (templates/control-relationship-logs.twig): relationship revisions from
 * GET /api/v1/control/relationship-logs, newest first, 50 a page. Each row shows the affinity and relationship type
 * before and after, and the evaluator's note with its best and worst moments. The type filter and page live in the
 * address (?kind=&offset=). Clean up requests (R13d) posts to /api/v1/control/request-audit/clear-relationship with the
 * session token: it deletes the evaluator's request audit rows, all or older than the chosen age; the history stays.
 */
SynthUi.page('relationship-logs', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LIMIT = 50;
    const line = root.querySelector('[data-status]');
    const dialog = root.querySelector('[data-dialog]');
    const params = new URLSearchParams(window.location.search);
    const kind = ['dialogue', 'npc'].includes(params.get('kind')) ? params.get('kind') : '';
    const offset = /^(0|[1-9][0-9]{0,8})$/.test(params.get('offset') ?? '') ? Number(params.get('offset')) : 0;
    const pageUrl = changes => url.ui('/', {section: 'control', tab: 'rellogs', kind, ...changes});
    const form = root.querySelector('[data-filters]');
    form.elements.kind.value = kind;
    form.addEventListener('submit', event => { event.preventDefault(); window.location.assign(pageUrl({kind: form.elements.kind.value, offset: ''})); });

    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        const text = String(value).trim();
        if (!text) return '';
        const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
        const date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);

    const timeNode = value => {
        const raw = String(value ?? '');
        const formatted = formatLocalTime(raw);
        const split = formatted.lastIndexOf(' ');
        if (split > 0) {
            return h('time', {class: 'control-time', datetime: raw, title: raw},
                h('strong', {text: formatted.slice(split + 1)}),
                h('div', {class: 'synth-muted control-time', text: formatted.slice(0, split)}));
        }
        return h('time', {class: 'control-time', datetime: raw, title: raw, text: formatted || '—'});
    };
    const change = (before, after) => {
        if (before === after || before === null || before === undefined) return h('span', {text: after ?? '—'});
        const up = typeof after === 'number' && after > before;
        const down = typeof after === 'number' && after < before;
        return h('span', {}, h('span', {class: 'synth-muted', text: String(before) + ' → '}),
            h('strong', {class: up ? 'synth-good' : down ? 'synth-bad' : '', text: String(after ?? '—')}));
    };
    const why = item => [item.note && h('div', {text: item.note}),
        item.best && h('div', {class: 'synth-good', text: '+ ' + item.best}),
        item.worst && h('div', {class: 'synth-bad', text: '− ' + item.worst})].filter(Boolean);
    const stat = (label, value) => h('div', {class: 'synth-card'}, h('p', {class: 'synth-stat-label', text: label}), h('div', {class: 'synth-stat-value', text: value}));

    let opener = null;
    const closeDialog = () => {
        dialog?.close();
        (opener?.isConnected ? opener : root).focus?.();
    };
    dialog?.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', closeDialog));
    dialog?.addEventListener('cancel', event => { event.preventDefault(); closeDialog(); });
    dialog?.addEventListener('click', event => { if (event.target === dialog) closeDialog(); });
    const openDetail = (item, from) => {
        if (!dialog) return;
        opener = from ?? null;
        dialog.querySelector('[data-dialog-title]').textContent = item.actor + (item.subject ? ' → ' + item.subject : '');
        const rows = [
            ['Time', h('time', {class: 'control-time', datetime: String(item.recorded_at ?? ''), title: String(item.recorded_at ?? ''), text: formatLocalTime(item.recorded_at) || '—'})],
            ['Type', item.kind === 'npc' ? 'NPC-to-NPC' : 'Evaluation'],
            ['Affinity', change(item.before_affinity, item.after_affinity)],
            ['Relationship', change(item.before_type, item.after_type)],
            item.note ? ['Note', item.note] : null,
            item.best ? ['Best moment', item.best] : null,
            item.worst ? ['Worst moment', item.worst] : null,
            item.playthrough_id != null ? ['Save ID', h('span', {class: 'synth-mono', text: String(item.playthrough_id)})] : null,
        ].filter(Boolean);
        dialog.querySelector('[data-summary]').replaceChildren(...rows.map(([label, value]) => h('div', {}, h('dt', {text: label}), h('dd', {}, value))));
        dialog.showModal();
    };

    const load = async () => {
        try {
            const data = await api.json(url.root('/control/relationship-logs?' + new URLSearchParams({...(kind ? {kind} : {}), limit: String(LIMIT), offset: String(offset)})), {signal});
            const items = Array.isArray(data.items) ? data.items : [];
            const stats = root.querySelector('[data-stats]');
            stats.replaceChildren(stat(kind ? 'Changes of this type' : 'Changes', Number(data.total ?? 0).toLocaleString('en-US')), stat('In the last hour', Number(data.last_hour ?? 0).toLocaleString('en-US')));
            stats.hidden = false;
            const scope = root.querySelector('[data-scope]');
            const playthrough = items[0]?.playthrough_id;
            if (playthrough != null && items.every(item => item.playthrough_id === playthrough)) {
                scope.textContent = 'Showing changes from one save.';
                scope.title = 'Save ID: ' + playthrough;
                scope.hidden = false;
            }
            root.querySelector('[data-rows]').replaceChildren(...items.map(item => {
                const context = why(item);
                const detailBtn = h('button', {type: 'button', class: 'btn-sm', text: 'Details'});
                detailBtn.addEventListener('click', () => openDetail(item, detailBtn));
                return h('tr', {title: item.playthrough_id != null ? 'Save ID: ' + item.playthrough_id : null},
                    h('td', {class: 'control-nowrap'}, timeNode(item.recorded_at)),
                    h('td', {}, h('span', {class: 'synth-pill', text: item.kind === 'npc' ? 'NPC-to-NPC' : 'Evaluation'})),
                    h('td', {}, item.actor, item.subject ? ' → ' + item.subject : ''),
                    h('td', {},
                        h('div', {}, 'Affinity ', change(item.before_affinity, item.after_affinity),
                            h('br'), 'Relationship ', change(item.before_type, item.after_type)),
                        context.length ? h('details', {}, h('summary', {text: 'Context'}), context) : null,
                        h('div', {class: 'synth-toolbar'}, detailBtn)));
            }));
            root.querySelector('[data-region]').hidden = items.length === 0;
            status(line, items.length ? `Showing ${offset + 1}–${offset + items.length} of ${Number(data.total ?? items.length).toLocaleString('en-US')} changes.` : offset > 0 ? 'No changes on this page.' : 'No relationship changes have been recorded yet.');
            const pager = root.querySelector('[data-pager]');
            pager.hidden = offset === 0 && (data.total ?? 0) <= LIMIT;
            const previous = pager.querySelector('[data-previous]');
            const next = pager.querySelector('[data-next]');
            previous.hidden = offset === 0;
            previous.href = pageUrl({offset: Math.max(0, offset - LIMIT) || ''});
            next.hidden = offset + items.length >= (data.total ?? 0);
            next.href = pageUrl({offset: offset + LIMIT});
            pager.querySelector('[data-range]').textContent = 'Page ' + (Math.floor(offset / LIMIT) + 1) + ' of ' + Math.max(1, Math.ceil((data.total ?? 0) / LIMIT));
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Relationship history could not be read.', 'error');
        }
    };
    root.querySelector('[data-cleanup]').addEventListener('click', async () => {
        const age = root.querySelector('[data-cleanup-age]').value;
        if (!window.confirm((age ? 'Delete relationship evaluation requests older than ' + age + '?' : 'Delete ALL relationship evaluation requests?')
            + ' This cannot be undone. The relationship changes listed here stay.')) return;
        try {
            await api.json(url.root('/control/request-audit/clear-relationship'), {method: 'POST', purpose: api.EDIT, signal,
                body: {csrf_token: root.dataset.csrf || '', older_than: age}});
            status(line, age ? 'Requests older than ' + age + ' were deleted.' : 'Every relationship evaluation request was deleted.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The clean-up failed.', 'error');
        }
    });
    load();
});
