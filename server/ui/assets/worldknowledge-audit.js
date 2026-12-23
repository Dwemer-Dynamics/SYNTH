/**
 * Privacy-Preserving 5-Column World Knowledge Retrieval Audit (templates/control-worldknowledge-audit.twig).
 *
 * Reads GET /api/v1/edit/worldknowledge-audit?limit=&offset=&request_id=&status=&routing_outcome=
 * Displays ONLY privacy-safe columns: Time, Request ID (linked to Request Logs), Status, Routing, Topics
 * with an expandable per-topic decision breakdown (included, own_subject, quest_rules, article_limit,
 * character_budget, duplicate_text, denied, missing). Never renders raw player input, NPC names, or tags.
 */
SynthUi.page('worldknowledge-audit', ctx => {
    'use strict';

    const {root, h, api, status, signal, url} = ctx;
    const LIMIT = 50;
    const UUID_RE = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

    const STATUSES = [
        ['ok', 'OK'],
        ['grounded', 'Grounded'],
        ['fallback_succeeded', 'Routed'],
        ['no_match', 'No Match'],
        ['disabled', 'Disabled'],
        ['unavailable', 'Unavailable'],
        ['catalog_missing', 'Catalog Missing'],
        ['error', 'Error'],
    ];

    const ROUTING_OUTCOMES = [
        ['not_attempted', 'Not Attempted'],
        ['native', 'Native Match'],
        ['routed', 'Routed Topic'],
        ['none', 'Router Chose None'],
        ['no_match', 'No Match'],
        ['no_shortlist', 'No Shortlist'],
        ['no_connector', 'No Connector'],
        ['timeout', 'Timed Out'],
        ['failed', 'Failed'],
        ['error', 'Error'],
    ];

    const DECISION_LABELS = {
        included: 'Included',
        own_subject: 'Own Subject (Excluded)',
        quest_rules: 'Quest Rules Gate',
        article_limit: 'Article Limit Reached',
        character_budget: 'Character Budget Reached',
        duplicate_text: 'Duplicate Text (Skipped)',
        denied: 'Access Denied',
        missing: 'Article Missing',
    };

    const REASON_LABELS = {
        line: 'Named in line',
        player_line: 'Named in line',
        routed: 'Topic router',
        location: 'Current location',
        force_location: 'Forced location',
        force_race: 'Forced race',
        vocabulary: 'Wasteland vocabulary',
    };

    const SOURCE_LABELS = {
        factory: 'Stock',
        'factory+custom': 'Stock + Custom',
        custom: 'Custom',
        'factory+dynamic': 'Stock + Dynamic',
        'factory+custom+dynamic': 'Stock + Custom + Dynamic',
        'custom+dynamic': 'Custom + Dynamic',
    };

    const statusLine = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const tbody = root.querySelector('[data-rows]');
    const form = root.querySelector('[data-filters]');
    const clearBtn = root.querySelector('[data-clear]');
    const refreshBtn = root.querySelector('[data-refresh]');
    const pager = root.querySelector('[data-pager]');
    const prevBtn = pager.querySelector('[data-previous]');
    const nextBtn = pager.querySelector('[data-next]');
    const rangeEl = pager.querySelector('[data-range]');

    const statusMap = new Map(STATUSES);
    const routingMap = new Map(ROUTING_OUTCOMES);
    form.elements.status?.append(...STATUSES.map(([v, label]) => h('option', {value: v, text: label})));
    form.elements.routing_outcome.append(...ROUTING_OUTCOMES.map(([v, label]) => h('option', {value: v, text: label})));

    const params = new URLSearchParams(window.location.search);
    const state = {
        status: statusMap.has(params.get('status')) ? params.get('status') : '',
        routing_outcome: routingMap.has(params.get('routing_outcome')) ? params.get('routing_outcome') : '',
        request_id: UUID_RE.test(params.get('request_id') || '') ? params.get('request_id') : '',
        offset: /^(0|[1-9][0-9]{0,4})$/.test(params.get('offset') || '') ? Number(params.get('offset')) : 0,
    };
    if (form.elements.status) form.elements.status.value = state.status;
    form.elements.routing_outcome.value = state.routing_outcome;
    form.elements.request_id.value = state.request_id;

    const fmtTime = iso => SynthUi.formatLocalTime(iso) || String(iso || '');
    const pillTone = value => (['ok', 'grounded', 'fallback_succeeded'].includes(value)
        ? ' is-ok'
        : ['no_match', 'disabled'].includes(value) ? '' : ' is-warning');

    const renderTopicBreakdown = topics => {
        if (!Array.isArray(topics) || topics.length === 0) {
            return h('p', {class: 'synth-muted wk-audit-empty', text: 'No topics were considered for this decision.'});
        }
        return h('table', {class: 'wk-audit-topic-table'},
            h('thead', {}, h('tr', {}, ['Topic', 'Why Considered', 'Decision', 'Source', 'Access'].map(t => h('th', {scope: 'col', text: t})))),
            h('tbody', {}, topics.map(t => {
                const decisionKey = String(t.decision || t.status || '');
                const reasonKey = String(t.reason || t.why || '');
                const sourceKey = String(t.source || '');
                const extraRules = Array.isArray(t.quest_rules) && t.quest_rules.length
                    ? ` (${t.quest_rules.join(', ')})`
                    : '';
                return h('tr', {},
                    h('td', {class: 'synth-mono', text: String(t.topic || '—')}),
                    h('td', {text: REASON_LABELS[reasonKey] || (reasonKey ? reasonKey.replace(/_/g, ' ') : '—')}),
                    h('td', {text: (DECISION_LABELS[decisionKey] || (decisionKey ? decisionKey.replace(/_/g, ' ') : '—')) + extraRules}),
                    h('td', {text: SOURCE_LABELS[sourceKey] || (sourceKey || '—')}),
                    h('td', {text: t.access ? String(t.access) : '—'})
                );
            }))
        );
    };

    const renderRows = page => {
        const items = Array.isArray(page.items) ? page.items : [];
        if (!items.length) {
            region.hidden = true;
            pager.hidden = state.offset === 0;
            const filtered = !!(state.status || state.routing_outcome || state.request_id);
            status(statusLine, state.offset > 0
                ? 'No decisions on this page. Use Newer to go back.'
                : (filtered ? 'No World Knowledge decisions match these filters.' : 'No World Knowledge decisions have been recorded yet.'));
            return;
        }

        const first = state.offset + 1;
        const last = state.offset + items.length;
        status(statusLine, `Showing ${first}–${last} (ring retains up to ${Number(page.retained || 1000).toLocaleString()} decisions, newest first).`);
        region.hidden = false;

        const nodes = [];
        items.forEach((item, index) => {
            const topics = Array.isArray(item.topics) ? item.topics : [];
            const topicNames = topics.map(t => String(t?.topic || '')).filter(Boolean);
            const detailId = `wk-audit-detail-${index}`;

            const toggle = h('button', {
                type: 'button',
                class: 'btn-sm wk-audit-toggle',
                'aria-expanded': 'false',
                'aria-controls': detailId,
                'aria-label': `Toggle topic breakdown for ${item.request_id || 'decision'} (${topics.length} topics)`,
                text: `${topics.length} ${topics.length === 1 ? 'topic' : 'topics'}`,
            });

            const reqCell = item.request_id
                ? h('td', {class: 'synth-mono'},
                    h('a', {
                        href: url.ui('/', {section: 'control', tab: 'requests', request: item.request_id}),
                        title: 'View correlated Request Log entry',
                        text: item.request_id,
                    })
                )
                : h('td', {class: 'synth-muted', text: '—'});

            const summaryRow = h('tr', {class: 'wk-audit-row', 'data-request-id': item.request_id || ''},
                h('td', {title: String(item.created_at || ''), text: fmtTime(item.created_at) || '—'}),
                reqCell,
                h('td', {}, h('span', {class: 'synth-pill' + pillTone(item.status), text: statusMap.get(item.status) || item.status || '—'})),
                h('td', {text: routingMap.get(item.routing_outcome) || item.routing_outcome || '—'}),
                h('td', {class: 'wk-audit-topics-cell'},
                    toggle,
                    topicNames.length ? h('span', {class: 'wk-audit-names synth-mono', text: topicNames.join(', ')}) : h('span', {class: 'synth-muted', text: 'None'})
                )
            );

            const detailRow = h('tr', {class: 'wk-audit-detail', id: detailId, hidden: true},
                h('td', {colspan: 5}, renderTopicBreakdown(topics))
            );

            toggle.addEventListener('click', () => {
                const open = toggle.getAttribute('aria-expanded') !== 'true';
                toggle.setAttribute('aria-expanded', String(open));
                detailRow.hidden = !open;
                summaryRow.classList.toggle('is-open', open);
            });

            nodes.push(summaryRow, detailRow);
        });

        tbody.replaceChildren(...nodes);

        const hasMore = !!page.has_more;
        pager.hidden = !(state.offset > 0 || hasMore);
        prevBtn.disabled = state.offset === 0;
        nextBtn.disabled = !hasMore;
        rangeEl.textContent = `${first}–${last}`;
    };

    const load = async () => {
        status(statusLine, 'Loading retrieval audit…');
        const reqVal = state.request_id.trim();
        if (reqVal !== '' && !UUID_RE.test(reqVal)) {
            status(statusLine, 'Enter a full UUID for Request ID (e.g. 12345678-1234-4123-8123-123456789abc).', 'error');
            return;
        }
        try {
            const qs = SynthUi.url.query({
                limit: LIMIT,
                offset: state.offset,
                status: state.status,
                routing_outcome: state.routing_outcome,
                request_id: reqVal,
            });
            const page = await api.json(url.edit('/worldknowledge-audit') + (qs ? '?' + qs : ''), {signal});
            renderRows(page);
        } catch (err) {
            if (err?.name === 'AbortError') return;
            region.hidden = true;
            status(statusLine, err?.message || 'Could not load World Knowledge audit.', 'error');
        }
    };

    form.addEventListener('submit', event => {
        event.preventDefault();
        state.status = form.elements.status?.value ?? '';
        state.routing_outcome = form.elements.routing_outcome.value;
        state.request_id = form.elements.request_id.value.trim();
        state.offset = 0;
        load();
    });

    clearBtn?.addEventListener('click', () => {
        state.status = '';
        state.routing_outcome = '';
        state.request_id = '';
        state.offset = 0;
        if (form.elements.status) form.elements.status.value = '';
        form.elements.routing_outcome.value = '';
        form.elements.request_id.value = '';
        load();
    });

    refreshBtn?.addEventListener('click', load);

    prevBtn.addEventListener('click', () => {
        state.offset = Math.max(0, state.offset - LIMIT);
        load();
    });
    nextBtn.addEventListener('click', () => {
        state.offset += LIMIT;
        load();
    });

    load();
});
