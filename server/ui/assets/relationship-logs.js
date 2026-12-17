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
    const params = new URLSearchParams(window.location.search);
    const kind = ['dialogue', 'npc'].includes(params.get('kind')) ? params.get('kind') : '';
    const offset = /^(0|[1-9][0-9]{0,8})$/.test(params.get('offset') ?? '') ? Number(params.get('offset')) : 0;
    const pageUrl = changes => url.ui('/', {section: 'control', tab: 'rellogs', kind, ...changes});
    const form = root.querySelector('[data-filters]');
    form.elements.kind.value = kind;
    form.addEventListener('submit', event => { event.preventDefault(); window.location.assign(pageUrl({kind: form.elements.kind.value, offset: ''})); });

    const time = value => {
        const text = String(value ?? '');
        const parts = /^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)(?:\.\d+)?(?:Z|\+00:00)?$/.exec(text);
        return parts ? [h('strong', {class: 'synth-mono', text: parts[2]}), h('div', {class: 'synth-muted', text: parts[1]})] : text;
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

    const load = async () => {
        try {
            const data = await api.json(url.root('/control/relationship-logs?' + new URLSearchParams({...(kind ? {kind} : {}), limit: String(LIMIT), offset: String(offset)})), {signal});
            const items = Array.isArray(data.items) ? data.items : [];
            const stats = root.querySelector('[data-stats]');
            stats.replaceChildren(stat(kind ? 'Changes of this type' : 'Changes', String(data.total ?? 0)), stat('In the last hour', String(data.last_hour ?? 0)));
            stats.hidden = false;
            const scope = root.querySelector('[data-scope]');
            const playthrough = items[0]?.playthrough_id;
            if (playthrough != null && items.every(item => item.playthrough_id === playthrough)) {
                scope.textContent = 'Playthrough: ' + playthrough;
                scope.hidden = false;
            }
            root.querySelector('[data-rows]').replaceChildren(...items.map(item => {
                const context = why(item);
                return h('tr', {},
                    h('td', {title: 'Playthrough ' + item.playthrough_id}, time(item.recorded_at)),
                    h('td', {}, h('span', {class: 'synth-pill', text: item.kind === 'npc' ? 'NPC-to-NPC' : 'Evaluation'})),
                    h('td', {}, item.actor, item.subject ? ' → ' + item.subject : ''),
                    h('td', {},
                        h('div', {}, 'Affinity ', change(item.before_affinity, item.after_affinity),
                            h('br'), 'Relationship ', change(item.before_type, item.after_type)),
                        context.length ? h('details', {}, h('summary', {text: 'Context'}), context) : null));
            }));
            root.querySelector('[data-region]').hidden = items.length === 0;
            status(line, items.length ? `Showing ${offset + 1}–${offset + items.length} of ${data.total ?? items.length} changes.` : offset > 0 ? 'No changes on this page.' : 'No relationship changes have been recorded yet.');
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
