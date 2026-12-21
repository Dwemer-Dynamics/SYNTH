/**
 * World Knowledge Audit (templates/control-worldknowledge-audit.twig): retrieval decisions from
 * GET /api/v1/control/worldknowledge-audit, newest first, 50 a page, one expandable row each: input, NPC, status, matched and
 * rejected topics, articles shared or withheld, access decisions (body length and quest-stage rules applied only) and the
 * fallback's outcome.
 * Status, "matched only" and the page live in the address; "Find on this page" filters the loaded rows. Read-only.
 */
SynthUi.page('worldknowledge-audit', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LIMIT = 50;
    const STATUSES = ['grounded', 'no_match', 'fallback_succeeded', 'fallback_unresolved', 'fallback_failed', 'fallback_disabled', 'fallback_unconfigured', 'disabled'];
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const table = region.querySelector('table');
    const params = new URLSearchParams(window.location.search);
    const state = {
        status: STATUSES.includes(params.get('status')) ? params.get('status') : '',
        matched: params.get('matched') === '1' ? '1' : '',
        offset: /^(0|[1-9][0-9]{0,8})$/.test(params.get('offset') ?? '') ? Number(params.get('offset')) : 0,
    };
    const pageUrl = changes => url.ui('/', {section: 'control', tab: 'worldknowledgeaudit', ...state, offset: '', ...changes});
    const label = value => value.replace(/_/g, ' ');
    const form = root.querySelector('[data-filters]');
    form.elements.status.append(...STATUSES.map(value => h('option', {value, text: label(value)})));
    form.elements.status.value = state.status;
    form.elements.matched.checked = state.matched === '1';
    form.addEventListener('submit', event => {
        event.preventDefault();
        window.location.assign(pageUrl({status: form.elements.status.value, matched: form.elements.matched.checked ? '1' : ''}));
    });
    const find = root.querySelector('[data-find]');
    find.addEventListener('input', () => {
        const needle = find.value.trim().toLowerCase();
        table.querySelectorAll('tbody').forEach(group => { group.hidden = needle !== '' && !group.dataset.text.includes(needle); });
    });

    const tone = value => (['grounded', 'fallback_succeeded'].includes(value) ? ' is-ok' : value === 'no_match' || value === 'disabled' ? '' : ' is-warning');
    const time = value => String(value ?? '').replace('T', ' ').replace(/\.\d+/, '');
    const chips = (list, empty) => (list.length ? h('div', {class: 'control-chips'}, list.map(text => h('span', {class: 'control-chip', text}))) : h('span', {class: 'synth-muted', text: empty}));
    const fallback = f => (f.attempted && f.error ? 'Attempted, failed: ' + f.error
        : f.attempted ? (f.resolved ? 'Attempted, resolved ' + f.resolved + ' topic(s)' : 'Attempted, nothing resolved')
            : f.eligible ? 'Eligible, not attempted' : 'Not eligible');
    const row = (term, value) => h('div', {}, h('dt', {text: term}), h('dd', {}, value));
    // Group both rows so local search never leaves an expanded detail behind.
    const decision = (item, index) => {
        const access = Array.isArray(item.access) ? item.access : [];
        const topics = item.grounded_topics ?? [];
        const id = 'audit-detail-' + index;
        const toggle = h('button', {type: 'button', class: 'synth-btn audit-toggle', 'aria-controls': id,
            'aria-label': 'Decision details for ' + (item.npc_name || 'No NPC') + ' at ' + time(item.created_at), 'aria-expanded': 'false',
            text: topics.length + (topics.length === 1 ? ' topic' : ' topics')});
        const summary = h('tr', {},
            h('td', {text: time(item.created_at)}),
            h('td', {}, h('span', {class: 'synth-pill' + tone(item.status), text: label(item.status)})),
            h('td', {text: item.npc_name || 'No NPC'}),
            h('td', {}, toggle, topics.join(', ')),
            h('td', {text: item.request_type}));
        const node = h('td', {class: 'audit-detail', colspan: 5},
            h('p', {class: 'synth-muted', text: (item.elapsed_ms ?? '—') + ' ms'}),
            h('p', {class: 'control-quote', text: item.input_text}),
            h('dl', {class: 'control-summary'},
                row('Matched topics', chips(item.grounded_topics ?? [], 'None')),
                row('Rejected', chips(item.rejected_topics ?? [], 'None')),
                row('Shared', chips((item.shared ?? []).map(a => a.topic + (a.level ? ' · ' + a.level : '')), 'Nothing shared')),
                row('Withheld', chips((item.withheld ?? []).map(a => a.topic), 'Nothing withheld')),
                row('Context tags', chips(item.context_tags ?? [], 'None')),
                row('Fallback', fallback(item.fallback ?? {})),
                row('Catalog', (item.catalog_version || '—') + ' · algorithm ' + item.algorithm_version)));
        if (access.length) {
            node.append(h('details', {}, h('summary', {text: 'Access decisions (' + access.length + ')'}),
                h('ul', {class: 'control-list'}, access.map(a => h('li', {text: [a.topic, a.level, a.reason, a.source,
                    a.description_chars !== undefined ? a.description_chars + ' characters' : '',
                    Array.isArray(a.quest_rules) && a.quest_rules.length ? 'quest rules: ' + a.quest_rules.join(', ') : ''].filter(v => v !== undefined && v !== null && v !== '').join(' · ')})))));
        }
        const detail = h('tr', {id, hidden: true}, node);
        toggle.addEventListener('click', () => {
            detail.hidden = !detail.hidden;
            toggle.setAttribute('aria-expanded', String(!detail.hidden));
        });
        return h('tbody', {'data-text': [item.input_text, item.npc_name, ...topics].join(' ').toLowerCase()}, summary, detail);
    };

    const load = async () => {
        const query = new URLSearchParams({limit: String(LIMIT), offset: String(state.offset)});
        if (state.status) query.set('status', state.status);
        if (state.matched) query.set('matched', '1');
        try {
            const data = await api.json(url.root('/control/worldknowledge-audit?' + query), {signal});
            const items = Array.isArray(data.items) ? data.items : [];
            table.append(...items.map(decision));
            region.hidden = items.length === 0;
            find.dispatchEvent(new Event('input'));
            const filtered = Boolean(state.status || state.matched);
            status(line, items.length ? `Showing ${state.offset + 1}–${state.offset + items.length} of ${data.total} ${filtered ? 'matching ' : ''}decisions.`
                : state.offset > 0 ? 'No decisions on this page.' : filtered ? 'No decisions match these filters.' : 'No World Knowledge retrievals have been recorded yet.');
            const pager = root.querySelector('[data-pager]');
            pager.hidden = state.offset === 0 && data.total <= LIMIT;
            const previous = pager.querySelector('[data-previous]');
            const next = pager.querySelector('[data-next]');
            previous.hidden = state.offset === 0;
            previous.href = pageUrl({offset: Math.max(0, state.offset - LIMIT) || ''});
            next.hidden = state.offset + items.length >= data.total;
            next.href = pageUrl({offset: state.offset + LIMIT});
            pager.querySelector('[data-range]').textContent = 'Page ' + (Math.floor(state.offset / LIMIT) + 1) + ' of ' + Math.max(1, Math.ceil(data.total / LIMIT));
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Retrieval decisions could not be read.', 'error');
        }
    };
    load();
});
