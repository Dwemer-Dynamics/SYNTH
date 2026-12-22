/**
 * Playthrough World Knowledge (templates/control-worldknowledge-dynamic.twig), CHIM 4's Playthrough Oghma: the active
 * save's appends to World Knowledge articles and the quest milestones that caused them. Appends come from
 * GET /api/v1/edit/worldknowledge-updates/updates (quest rules, manual facts and gameplay facts: who knows whom,
 * witnessed facts and their rumor spread); milestones from GET .../milestones. Appends are never edited here; one can
 * only be suppressed (it leaves prompts) or restored (POST .../{id}/suppress|restore). Every value is placed as text.
 */
SynthUi.page('worldknowledge-playthrough', ctx => {
    'use strict';
    const content = ctx.root.querySelector('#control-content');
    if (!content) return undefined;

    const CONTRACT = {
        appends: '/worldknowledge-updates/updates',
        milestones: '/worldknowledge-updates/milestones',
        limit: 50,
        statuses: {active: 'Active', suppressed: 'Suppressed', pending: 'Pending'},
        sources: {rule: 'Quest rule', manual: 'Manual', model: 'Model draft', gameplay: 'Gameplay'},
        systems: {quest: 'World Knowledge', gameplay: 'Dynamic World Knowledge'},
        kinds: {knows: 'Who knows whom', fact: 'Fact', spread: 'Rumor spread'},
        rules: {talk: 'Talked', party: 'Travelled together', relationship: 'Strong relationship', heard_of: 'Heard of in a line',
            death: 'Death', crime: 'Witnessed crime', spread: 'Rumor reached'},
        steps: {witness: 'the witnesses', hold: 'the settlement', faction: 'their factions', neighbour: 'the neighbouring settlements', common: 'all of the Commonwealth'},
        milestoneKinds: {started: 'Quest started', stage: 'Quest stage', completed: 'Quest completed', stopped: 'Quest stopped', failed: 'Quest failed', death: 'Death'},
    };
    const str = value => typeof value === 'string' || typeof value === 'number' ? String(value) : '';
    const capitalised = value => { const text = str(value).replace(/_/g, ' '); return text ? text.charAt(0).toUpperCase() + text.slice(1) : text; };

    const params = new URLSearchParams(window.location.search);
    const view = params.get('view') === 'milestones' ? 'milestones' : 'appends';
    const number = Number(params.get('offset'));
    const offset = Number.isSafeInteger(number) && number >= 0 && number <= 100000 ? number : 0;
    const status = Object.hasOwn(CONTRACT.statuses, params.get('status') ?? '') ? params.get('status') : '';
    const system = Object.hasOwn(CONTRACT.systems, params.get('system') ?? '') ? params.get('system') : '';
    const kind = Object.hasOwn(CONTRACT.kinds, params.get('kind') ?? '') ? params.get('kind') : '';
    const TAB = 'worldknowledgedynamic';
    const url = (values = {}) => ctx.url.ui('/', {section: 'control', tab: TAB, view: view === 'milestones' ? 'milestones' : '', status, system, kind, ...values});
    const label = (table, value) => (value !== '' && Object.hasOwn(table, value) ? table[value] : value) || '—';
    const h = ctx.h;
    let disposed = false;
    let controller = null;

    const load = async () => {
        const query = new URLSearchParams({limit: String(CONTRACT.limit), offset: String(offset)});
        if (view === 'appends' && status) query.set('filter[status]', status);
        if (view === 'appends' && system) query.set('filter[source]', system);
        if (view === 'appends' && kind) query.set('filter[kind]', kind);
        controller = new AbortController();
        const response = await ctx.api.send(ctx.url.edit((view === 'milestones' ? CONTRACT.milestones : CONTRACT.appends) + '?' + query), {signal: controller.signal});
        const data = response.data;
        if (response.status === 403) throw new Error('The server refused this request. Reload the page, then try again.');
        if (!response.ok || data === null || typeof data !== 'object' || !Array.isArray(data.items)) {
            throw new Error(typeof data?.error === 'string' && data.error ? data.error : 'Playthrough World Knowledge could not be loaded.');
        }
        const more = typeof data.has_more === 'boolean' ? data.has_more : Number.isSafeInteger(data.total) && offset + data.items.length < data.total;
        return {items: data.items, more, playthrough: str(data.playthrough_id)};
    };

    const toolbar = () => {
        const views = h('nav', {class: 'btn-row', 'aria-label': 'Playthrough World Knowledge views'},
            h('a', {class: 'button', href: ctx.url.ui('/', {section: 'control', tab: TAB}), 'aria-current': view === 'appends' ? 'true' : null, text: 'Appends'}),
            h('a', {class: 'button', href: ctx.url.ui('/', {section: 'control', tab: TAB, view: 'milestones'}), 'aria-current': view === 'milestones' ? 'true' : null, text: 'Quest Milestones'}),
            offset > 0 ? h('a', {class: 'button', 'data-page': 'previous', href: url({offset: Math.max(0, offset - CONTRACT.limit) || ''}), text: 'Newer'}) : null);
        // Refresh ends the filter row, or the view row when this view has no filters.
        const refresh = h('a', {class: 'button', href: url({offset: offset || ''}), text: 'Refresh'});
        if (view !== 'appends') {
            views.append(refresh);
            return h('div', {class: 'record-toolbar'}, views);
        }
        const form = h('form', {class: 'control-filters', role: 'search', 'aria-label': 'Filter appends'});
        const choose = (name, table, current) => h('select', {name}, h('option', {value: '', text: 'All'}),
            Object.entries(table).map(([value, text]) => h('option', {value, selected: value === current, text})));
        form.append(h('label', {}, 'Status', choose('status', CONTRACT.statuses, status)), h('label', {}, 'System', choose('system', CONTRACT.systems, system)),
            h('label', {}, 'Gameplay Kind', choose('kind', CONTRACT.kinds, kind)),
            h('button', {type: 'submit', text: 'Apply'}), refresh);
        form.addEventListener('submit', event => {
            event.preventDefault();
            const values = new FormData(form);
            window.location.assign(url({status: String(values.get('status') ?? ''), system: String(values.get('system') ?? ''),
                kind: String(values.get('kind') ?? ''), offset: ''}));
        });
        return h('div', {class: 'record-toolbar'}, views, form);
    };

    // SYNTH keeps a gameplay row's reason in its provenance; a quest row names its rule and milestone.
    const reasonOf = item => {
        const prov = item.provenance && typeof item.provenance === 'object' ? item.provenance : {};
        return prov.reason && typeof prov.reason === 'object' ? prov.reason : prov;
    };
    const gameplayCause = item => {
        const reason = reasonOf(item);
        const parts = [label(CONTRACT.rules, str(reason.rule))];
        if (reason.days !== undefined) parts.push(`${str(reason.days)} ${Number(reason.days) === 1 ? 'day' : 'days'}`);
        if (reason.death) parts.push(str(reason.death));
        if (reason.crime) parts.push(str(reason.crime));
        if (reason.step) parts.push(`to ${label(CONTRACT.steps, str(reason.step))}`);
        if (item.parent_update_id) parts.push(`of #${str(item.parent_update_id)}`);
        return h('span', {}, h('span', {text: parts.filter(part => part && part !== '—').join(' · ') || 'Gameplay'}),
            h('span', {class: 'muted', text: ` · ${label(CONTRACT.kinds, str(item.gameplay_kind))}`}));
    };
    const cause = item => {
        if (item.gameplay_kind) return gameplayCause(item);
        if (!item.rule_id && !item.milestone_id) return h('span', {class: 'muted', text: label(CONTRACT.sources, str(item.source))});
        return h('span', {title: item.milestone_id ? `Milestone #${str(item.milestone_id)}` : null},
            h('span', {class: 'mono', text: str(item.rule_id) || label(CONTRACT.sources, str(item.source))}),
            h('span', {class: 'muted', text: ` · ${label(CONTRACT.sources, str(item.source))}`}));
    };
    const appended = item => {
        const parts = [];
        for (const level of ['basic', 'advanced']) {
            const text = str(item[`${level}_text`]);
            const tags = str(item[`${level}_tags`]);
            if (!text && !tags) continue;
            parts.push(h('div', {class: 'wkp-level'}, h('span', {class: 'wkp-level-name', text: level === 'basic' ? 'Basic' : 'Advanced'}),
                text ? h('span', {text}) : null, tags ? h('span', {class: 'wkp-tags', text: ` + ${tags}`}) : null));
        }
        // A gameplay fact is read only by its audience; a spread step names who it reaches next.
        if (item.gameplay_kind === 'fact' || item.gameplay_kind === 'spread') {
            parts.push(h('div', {class: 'wkp-level'}, h('span', {class: 'wkp-level-name', text: item.gameplay_kind === 'fact' ? 'Known to' : 'Reaches'}),
                h('span', {class: 'wkp-tags', text: str(item.audience_tags) || 'no one yet'})));
        }
        return parts;
    };

    const setStatus = async (item, button, row) => {
        const next = item.status === 'suppressed' ? 'restore' : 'suppress';
        button.disabled = true;
        try {
            const result = await ctx.api.json(ctx.url.edit(`/worldknowledge-updates/${encodeURIComponent(str(item.update_id))}/${next}`),
                {method: 'POST', body: {}, purpose: ctx.api.EDIT});
            item.status = str(result.status) || (next === 'suppress' ? 'suppressed' : 'active');
            row.replaceWith(appendRow(item));
        } catch (error) {
            button.disabled = false;
            button.after(h('span', {class: 'control-error', role: 'alert', text: ` ${error?.message || 'The change was not saved.'}`}));
        }
    };
    const pill = value => h('span', {class: 'synth-pill' + (value === 'active' ? ' is-ok' : ''), text: label(CONTRACT.statuses, str(value))});
    const appendRow = item => {
        const button = item.status === 'pending' ? null
            : h('button', {type: 'button', class: 'wkp-action', text: item.status === 'suppressed' ? 'Restore' : 'Suppress',
                'aria-label': `${item.status === 'suppressed' ? 'Restore' : 'Suppress'} the append to ${str(item.topic)}`});
        const row = h('tr', {class: item.status === 'suppressed' ? 'is-suppressed' : null},
            h('td', {class: 'synth-mono', text: str(item.gamets)}),
            h('td', {class: 'synth-mono', text: str(item.topic)}),
            h('td', {class: 'wkp-text'}, appended(item)),
            h('td', {}, cause(item)),
            h('td', {}, pill(item.status)),
            h('td', {}, button));
        button?.addEventListener('click', () => setStatus(item, button, row));
        return row;
    };
    const milestoneRow = item => h('tr', {},
        h('td', {class: 'synth-mono', text: str(item.gamets)}),
        h('td', {text: label(CONTRACT.milestoneKinds, str(item.kind)) === str(item.kind) ? capitalised(item.kind) : label(CONTRACT.milestoneKinds, str(item.kind))}),
        h('td', {class: 'synth-mono', title: `${str(item.plugin)}:${str(item.form_id)}`, text: str(item.quest_name) || `${str(item.plugin)}:${str(item.form_id)}`}),
        h('td', {text: item.stage === null || item.stage === undefined ? '—' : str(item.stage) + (item.failed ? ' (failed)' : '')}),
        h('td', {text: '—'}),
        h('td', {text: capitalised(item.source) || '—'}),
        h('td', {text: str(item.appends)}));

    const results = () => content.querySelector('.control-results');
    const render = page => {
        const area = results();
        area.replaceChildren();
        const noun = view === 'milestones' ? 'milestones' : 'appends';
        if (!page.playthrough) {
            area.append(h('div', {class: 'record-empty', text: 'No save is active yet. Load a save in the game first.'}));
            return;
        }
        const count = page.items.length;
        if (count) area.append(h('p', {class: 'record-meta', role: 'status', text: `Showing ${offset + 1}–${offset + count} ${noun} of the active save, newest first.`}));
        if (!count) {
            area.append(h('div', {class: 'record-empty', text: offset > 0 ? 'Nothing on this page. Use Newer to return.'
                : view === 'milestones' ? 'No watched quest stage has been reached in this save yet.' : 'Nothing has been added to World Knowledge in this save yet.'}));
            return;
        }
        const columns = view === 'milestones'
            ? ['Game time', 'Kind', 'Quest or actor', 'Stage', 'Journal entry', 'Detected', 'Appends']
            : ['Game time', 'Topic', 'Appended', 'Cause', 'Status', ''];
        const table = h('table', {class: `synth-table control-table wkp-table wkp-${view}`},
            h('thead', {}, h('tr', {}, columns.map(text => h('th', {scope: 'col', text})))),
            h('tbody', {}, page.items.map(view === 'milestones' ? milestoneRow : appendRow)));
        area.append(h('div', {class: 'synth-table-scroll', role: 'region', tabindex: 0, 'aria-label': view === 'milestones' ? 'Quest milestones' : 'Playthrough World Knowledge appends'}, table));
        if (page.more) {
            const pager = content.querySelector('.record-toolbar .btn-row');
            pager.append(h('a', {class: 'button', 'data-page': 'next', href: url({offset: offset + CONTRACT.limit}), text: 'Older'}));
        }
    };

    const start = async () => {
        content.replaceChildren(toolbar(), h('div', {class: 'control-results'}, h('p', {class: 'record-meta', role: 'status', text: 'Loading Playthrough World Knowledge…'})));
        try {
            const page = await load();
            if (!disposed) render(page);
        } catch (error) {
            if (disposed || error?.name === 'AbortError') return;
            results().replaceChildren(h('p', {class: 'control-error', role: 'alert', text: error?.message || 'Playthrough World Knowledge could not be loaded.'}),
                h('p', {class: 'btn-row'}, h('a', {class: 'button', href: url({offset: offset || ''}), text: 'Retry'})));
        }
    };
    start();
    return () => { disposed = true; controller?.abort(); };
});
