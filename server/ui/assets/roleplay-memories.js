/**
 * Memories (templates/roleplay-memories.twig), CHIM 4's page: what NPCs remember in one playthrough, as a book or as a list.
 * Book (the default): the chosen NPC's memories as a handwritten journal, oldest first (journal-book.js), with Export PDF;
 * without a chosen NPC it offers the NPCs named in recent memories. List (?layout=list): the timeline below.
 *
 * Reads only: memories from the read-only edit API (GET /api/v1/edit/memory, newest first), the Save picker from
 * window.SynthRoleplaySaves (roleplay-events.js), NPC names and their stored middle-term recollections from GET
 * /api/v1/edit/npc. The chosen NPC (?npc=) narrows the memories to those naming them. The inspector shows the stored text,
 * its source and its recorded fields; Recollections lists the NPC's stored digest versions. Editing, forgetting, History
 * with Undo, Sync and the recollection rebuild are added by roleplay-memory-edits.js through the synth:memory-* events.
 */
SynthUi.page('roleplay-memories', ctx => {
    'use strict';
    const {root, h, api, signal, url} = ctx;
    const content = root.querySelector('[data-content]');
    const params = new URLSearchParams(window.location.search);
    const PAGE = 50;
    // The book reads at most this many memories of one NPC, newest first, then lays them out oldest first.
    const BOOK_LIMIT = 500;
    const narrow = window.matchMedia('(max-width: 900px)');
    const aborted = error => error?.name === 'AbortError';
    const text = (name, max = 128) => Array.from((params.get(name) ?? '').trim()).slice(0, max).join('');
    const validId = id => (typeof id === 'number' || typeof id === 'string') && /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));

    const filters = {q: text('q'), source: text('source'), status: params.get('status') ?? 'active'};
    if (!['active', 'forgotten', 'all'].includes(filters.status)) filters.status = 'active';
    const npcName = text('npc', 200);
    const layout = params.get('layout') === 'list' ? 'list' : 'book';
    let view = params.get('view') === 'digests' && npcName ? 'digests' : 'timeline';
    const rawOffset = params.get('offset') ?? '0';
    const offset = /^(0|[1-9][0-9]{0,8})$/.test(rawOffset) ? Number(rawOffset) - Number(rawOffset) % PAGE : 0;
    const requestedMemory = validId(params.get('memory') ?? '') ? Number(params.get('memory')) : null;
    const adminFilterCount = [filters.source !== '', filters.status !== 'active'].filter(Boolean).length;

    const sourceLabel = type => ({context: 'Scene episode', events: 'Scene episode', individual: 'Reflection', diary: 'Diary', npc_diary: 'Diary',
        bgl_diary: 'Diary', letter: 'Letter', bgl_letter: 'Letter', editor_event: 'Injected event'}[type] || (type ? 'Source: ' + type : 'Unknown source'));
    const people = item => String(item.companions ?? '').split(/[,|;]/).map(name => name.trim()).filter(Boolean);
    const scopeLabel = item => {
        const n = people(item).length;
        return n ? 'Shared · ' + n + (n === 1 ? ' person' : ' people') : 'Shared';
    };
    // The memory's stored real time as a date and a time ("Dec 21, 2026" and "5:58 PM").
    const clock = item => {
        const stamp = Number(item.localts) > 0 ? SynthUi.formatLocalTime(Number(item.localts)) : '';
        const split = stamp.lastIndexOf(' ');
        return split > 0 ? {date: stamp.slice(0, split).replace(/ /g, ' '), time: stamp.slice(split + 1).replace(/ /g, ' ')} : null;
    };
    const dateOf = item => clock(item)?.date ?? (item.gamets !== null && item.gamets !== undefined ? 'Game time ' + item.gamets : 'Time not recorded');
    const pageUrl = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'memory', playthrough: params.get('playthrough') ?? '',
        layout: layout === 'list' ? 'list' : '', npc: npcName, q: filters.q, source: filters.source,
        status: filters.status === 'active' ? '' : filters.status, ...changes});
    const remember = changes => {
        const next = new URLSearchParams(window.location.search);
        for (const [key, value] of Object.entries(changes)) { if (value === null || value === '') next.delete(key); else next.set(key, value); }
        history.replaceState(history.state, '', window.location.pathname + '?' + next);
    };
    // Memory list query: the chosen NPC is matched by name in the stored text and people; a text search then narrows
    // the page in the browser, because the edit API takes one search text.
    const memoryQuery = values => {
        const query = new URLSearchParams({limit: String(PAGE), order: '-rowid', ...values});
        if (filters.status !== 'all') query.set('filter[status]', filters.status);
        if (filters.source) query.set('filter[source_type]', filters.source);
        const search = npcName || filters.q;
        if (search) query.set('q', search);
        return query;
    };
    const matchesText = item => !npcName || !filters.q
        || [item.summary, item.companions, item.tags, item.location].some(value => String(value ?? '').toLowerCase().includes(filters.q.toLowerCase()));

    // ---- Toolbar: Book / List, Save, the NPC scope and its search; the search and Filters row shows in List only. ----
    const saveSelect = h('select', {name: 'playthrough', required: true}, h('option', {value: '', text: 'Choose a save'}));
    const modeButtons = ['book', 'list'].map(name => h('button', {type: 'button', class: 'btn-secondary', 'data-layout': name, 'aria-pressed': String(layout === name), text: name === 'book' ? 'Book' : 'List'}));
    const exportButton = h('button', {type: 'button', class: 'secondary-button', 'data-memory-export': true, hidden: true, disabled: true, title: 'Opens the print dialog; choose Save as PDF', text: 'Export PDF'});
    const query = h('input', {type: 'search', 'data-npc-query': true, maxlength: '128', autocomplete: 'off', placeholder: 'Find an NPC by name', 'aria-label': 'Find an NPC by name', 'aria-controls': 'memory-npc-results', 'aria-describedby': 'memory-npc-hint'});
    const results = h('ul', {class: 'memory-npc-results', id: 'memory-npc-results', 'aria-label': 'Matching NPCs', hidden: true});
    const clearNpc = npcName ? h('button', {type: 'button', class: 'memory-npc-clear', 'data-npc-clear': true, text: 'Show all NPCs'}) : null;
    const statusSelect = h('select', {name: 'status'}, h('option', {value: 'active', text: 'Remembered'}), h('option', {value: 'forgotten', text: 'Forgotten'}), h('option', {value: 'all', text: 'Remembered and forgotten'}));
    statusSelect.value = filters.status;
    const filterError = h('p', {role: 'alert', 'data-filter-error': true});
    const form = h('form', {class: 'memory-filters', novalidate: true},
        h('div', {class: 'memory-filter-row'},
            h('div', {class: 'memory-modebar'}, h('div', {class: 'rd-views', role: 'group', 'aria-label': 'View'}, modeButtons), exportButton),
            h('label', {}, 'Save', saveSelect),
            h('div', {class: 'memory-npc', role: 'group', 'aria-labelledby': 'memory-npc-label'},
                h('span', {class: 'memory-npc-label', id: 'memory-npc-label', text: 'Showing'}),
                h('span', {class: 'memory-npc-current', 'data-npc-current': true},
                    npcName ? h('span', {class: 'memory-npc-chosen', text: npcName}) : h('span', {class: 'memory-npc-chosen memory-npc-all', text: 'All NPCs'}), clearNpc),
                h('div', {class: 'memory-npc-search'}, query, h('span', {class: 'visually-hidden', id: 'memory-npc-hint', text: 'Results appear below as you type. Press Down to move into them.'}), results))),
        h('div', {class: 'memory-filter-row'},
            h('label', {class: 'memory-search'}, h('input', {type: 'search', name: 'q', maxlength: '128', 'aria-label': 'Search text or tags', placeholder: 'Search text or tags', value: filters.q})),
            h('button', {type: 'submit', text: 'Search'}),
            h('details', {class: 'memory-more-filters', open: adminFilterCount > 0},
                h('summary', {}, 'Filters', adminFilterCount ? h('span', {class: 'memory-filter-count', text: ` (${adminFilterCount} active)`}) : null),
                h('div', {class: 'memory-more-body'},
                    h('label', {}, 'Show', statusSelect),
                    h('details', {class: 'memory-advanced-filters', open: filters.source !== ''}, h('summary', {text: 'Advanced'}),
                        h('div', {class: 'memory-more-body'}, h('label', {}, 'Source Type', h('input', {name: 'source', maxlength: '128', placeholder: 'Any source', value: filters.source}))))))),
        filterError);
    const status = h('p', {class: 'memory-live', role: 'status', 'data-memory-status': true});
    content.replaceChildren(h('div', {class: 'memory-overview' + (layout === 'book' ? ' is-book' : '')}, form), status);

    const go = changes => window.location.assign(pageUrl({offset: '', memory: '', view: '', ...changes}));
    form.addEventListener('submit', event => {
        event.preventDefault();
        filterError.textContent = '';
        if (!saveSelect.value) { filterError.textContent = 'Choose a save.'; saveSelect.focus(); return; }
        go({playthrough: saveSelect.value, q: form.elements.q.value.trim(), source: form.elements.source.value.trim(),
            status: statusSelect.value === 'active' ? '' : statusSelect.value});
    });
    // A save change drops the NPC chosen in the previous save.
    saveSelect.addEventListener('change', () => { if (saveSelect.value) go({playthrough: saveSelect.value, npc: ''}); });
    modeButtons.forEach(button => button.addEventListener('click', () => {
        if (button.dataset.layout !== layout) go({layout: button.dataset.layout === 'list' ? 'list' : '', memory: ''});
    }));
    const choose = name => go({npc: name});
    clearNpc?.addEventListener('click', () => choose(''));

    // ---- NPC search: names from the NPC list, matched as typed; duplicates are one name, as memories name people. ----
    let npcController = null, npcSequence = 0, npcTimer = 0;
    const hideResults = () => { results.hidden = true; results.replaceChildren(); };
    const searchNpcs = async () => {
        const term = query.value.trim();
        npcController?.abort();
        const token = ++npcSequence;
        if (!term) { hideResults(); status.textContent = ''; return; }
        npcController = new AbortController();
        status.textContent = 'Finding NPCs…';
        try {
            const list = await api.json(url.edit('/npc?' + new URLSearchParams({q: term, limit: '200'})), {signal: npcController.signal});
            if (token !== npcSequence) return;
            const names = [...new Set((list.items ?? []).map(item => String(item.npc_name ?? '')).filter(name => name && name.toLowerCase().includes(term.toLowerCase())))];
            const shown = names.slice(0, 50);
            results.replaceChildren(...shown.map(name => {
                const button = h('button', {type: 'button', class: 'memory-npc-option'}, h('span', {text: name}));
                button.addEventListener('click', () => choose(name));
                return h('li', {}, button);
            }));
            if (!shown.length) results.append(h('li', {class: 'memory-npc-none', text: 'No NPC in this playthrough matches.'}));
            results.hidden = false;
            status.textContent = shown.length ? `${shown.length}${names.length > 50 ? '+' : ''} matching NPC${shown.length === 1 ? '' : 's'}${names.length > 50 ? '; type more of the name to narrow the list' : ''}.` : 'No NPC in this playthrough matches.';
        } catch (error) {
            if (aborted(error) || token !== npcSequence) return;
            hideResults();
            status.textContent = 'NPCs could not be found: ' + (error.message || 'the server did not answer.');
        }
    };
    query.addEventListener('input', () => { clearTimeout(npcTimer); npcTimer = setTimeout(searchNpcs, 250); });
    query.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); clearTimeout(npcTimer); searchNpcs(); }
        else if (event.key === 'ArrowDown') { const first = results.querySelector('button'); if (first) { event.preventDefault(); first.focus(); } }
        else if (event.key === 'Escape' && !results.hidden) { event.preventDefault(); hideResults(); }
    });
    results.addEventListener('keydown', event => {
        const options = [...results.querySelectorAll('button')], index = options.indexOf(document.activeElement);
        if (index < 0) return;
        if (event.key === 'ArrowDown') { event.preventDefault(); options[Math.min(options.length - 1, index + 1)].focus(); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); (index === 0 ? query : options[index - 1]).focus(); }
        else if (event.key === 'Escape') { event.preventDefault(); hideResults(); query.focus(); }
    });

    const errorBox = message => h('p', {class: 'error', role: 'alert', text: message});

    // ---- Book view (the default): the chosen NPC's memories as a handwritten journal. ----
    const renderBook = async () => {
        const shelf = h('div', {class: 'memory-book'});
        content.append(shelf);
        if (!npcName) {
            // Without an NPC the book offers the people named in the newest memories; the NPC search above finds anyone.
            shelf.replaceChildren(h('p', {class: 'memory-loading', text: 'Looking for NPCs who remember…'}));
            try {
                const recent = await api.json(url.edit('/memory?' + memoryQuery({offset: '0'})), {signal});
                const names = [...new Set((recent.items ?? []).flatMap(people))].slice(0, 12);
                if (!names.length) {
                    shelf.replaceChildren(h('p', {class: 'memory-empty', text: 'No NPC has a memory of their own yet. Find an NPC above, or switch to List to see every memory.'}));
                    return;
                }
                const buttons = names.map(name => {
                    const button = h('button', {type: 'button', class: 'btn-secondary', text: name});
                    button.addEventListener('click', () => choose(name));
                    return button;
                });
                shelf.replaceChildren(h('div', {class: 'memory-book-chooser'}, h('p', {text: 'Whose recollections?'}),
                    h('div', {class: 'memory-book-names'}, buttons), h('p', {class: 'memory-note', text: 'Or find any NPC with the search above.'})));
            } catch (error) {
                if (!aborted(error)) shelf.replaceChildren(errorBox('Memories could not be read: ' + (error.message || 'the server did not answer.')));
            }
            return;
        }
        exportButton.hidden = false;
        shelf.replaceChildren(h('p', {class: 'memory-loading', text: `Reading what ${npcName} remembers…`}));
        try {
            const items = [];
            let total = Infinity;
            while (items.length < total && items.length < BOOK_LIMIT) {
                const page = await api.json(url.edit('/memory?' + memoryQuery({offset: String(items.length)})), {signal});
                total = page.total;
                if (!page.items?.length) break;
                items.push(...page.items);
            }
            if (!items.length) {
                shelf.replaceChildren(h('p', {class: 'memory-empty', text: `${npcName} remembers nothing in this playthrough yet.`}));
                return;
            }
            const book = {
                name: npcName, kicker: 'The recollections of', noun: ['memory', 'memories'], label: `Memories of ${npcName}`,
                announce: message => { status.textContent = message; },
                entries: [...items].reverse().map(item => ({
                    id: item.rowid, date: dateOf(item), time: clock(item)?.time ?? null,
                    paragraphs: String(item.summary ?? '').split(/\n\s*\n/).map(part => part.trim()).filter(Boolean),
                })),
            };
            window.SynthJournalBook.mount(shelf, {...book, open: items[0].rowid});
            status.textContent = items.length < total ? `The book holds the newest ${items.length} of ${total} memories.` : '';
            exportButton.disabled = false;
            exportButton.addEventListener('click', () => {
                exportButton.disabled = true;
                status.textContent = 'The print dialog is open; choose Save as PDF.';
                window.SynthJournalBook.print({...book, fileName: `Memories of ${book.name}`, done: () => { exportButton.disabled = false; }});
            });
        } catch (error) {
            if (!aborted(error)) shelf.replaceChildren(errorBox('Memories could not be read: ' + (error.message || 'the server did not answer.')));
        }
    };

    // ---- List view: Timeline and, for a chosen NPC, Recollections (stored middle-term digests). ----
    const renderList = async () => {
        const tabButtons = [
            h('button', {type: 'button', role: 'tab', id: 'memory-tab-timeline', 'aria-controls': 'memory-panel-timeline', 'data-view': 'timeline', text: 'Timeline'}),
            h('button', {type: 'button', role: 'tab', id: 'memory-tab-digests', 'aria-controls': 'memory-panel-digests', 'data-view': 'digests', hidden: true, text: 'Recollections'}),
        ];
        const tabs = h('div', {class: 'memory-views', role: 'tablist', 'aria-label': 'Memory views', hidden: true}, tabButtons);
        const timeline = h('div', {'data-timeline': true, tabindex: '-1'}, h('p', {class: 'memory-loading', text: 'Loading memories…'}));
        const emptyInspector = () => [h('h2', {class: 'memory-inspector-title', id: 'memory-inspector-title', text: 'Memory details'}),
            h('p', {class: 'memory-inspector-empty', text: 'Choose a memory to read its full text, source and prompt evidence.'})];
        const inspector = h('aside', {class: 'memory-inspector', id: 'memory-inspector', 'aria-labelledby': 'memory-inspector-title', tabindex: '-1'}, emptyInspector());
        const timelinePanel = h('div', {class: 'memory-layout', id: 'memory-panel-timeline', role: 'tabpanel', 'aria-labelledby': 'memory-tab-timeline'},
            h('section', {class: 'memory-timeline', 'aria-labelledby': 'memory-timeline-title'},
                h('h2', {class: 'visually-hidden', id: 'memory-timeline-title', text: 'Timeline' + (npcName ? ' of memories ' + npcName + ' knows' : '')}), timeline),
            inspector);
        const digestPanel = h('section', {class: 'memory-digests', id: 'memory-panel-digests', role: 'tabpanel', 'aria-labelledby': 'memory-tab-digests', hidden: true});
        content.append(tabs, timelinePanel, digestPanel);

        const selectView = (name, focus = false, persist = true) => {
            if (persist) view = name;
            for (const tab of tabButtons) {
                const on = tab.dataset.view === name;
                tab.setAttribute('aria-selected', String(on));
                tab.tabIndex = on ? 0 : -1;
                if (on && focus) tab.focus();
            }
            timelinePanel.hidden = name !== 'timeline';
            digestPanel.hidden = name !== 'digests';
            if (persist) remember({view: name === 'digests' ? 'digests' : null});
        };
        tabs.addEventListener('click', event => { const tab = event.target.closest('[role=tab]'); if (tab && !tab.hidden) selectView(tab.dataset.view); });
        tabs.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            const visible = tabButtons.filter(tab => !tab.hidden), index = visible.indexOf(document.activeElement);
            if (index < 0) return;
            event.preventDefault();
            const target = event.key === 'Home' ? 0 : event.key === 'End' ? visible.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + visible.length) % visible.length;
            selectView(visible[target].dataset.view, true);
        });

        // Recollections: the chosen NPC's stored middle-term versions (extended_data.middle_term_memory, game time -> text).
        const loadDigests = async () => {
            if (!npcName) return;
            try {
                const list = await api.json(url.edit('/npc?' + new URLSearchParams({q: npcName, limit: '50'})), {signal});
                const rows = (list.items ?? []).filter(item => String(item.npc_name ?? '').toLowerCase() === npcName.toLowerCase());
                const npc = rows.find(item => item.actor_identity_id === null || item.actor_identity_id === undefined) ?? rows[0] ?? null;
                const tab = tabButtons[1];
                if (!npc) {
                    digestPanel.replaceChildren();
                    if (view === 'digests') selectView('timeline');
                    return;
                }
                let extended = npc.extended_data;
                if (typeof extended === 'string') { try { extended = JSON.parse(extended); } catch { extended = null; } }
                const stored = extended && typeof extended.middle_term_memory === 'object' && extended.middle_term_memory !== null ? extended.middle_term_memory : {};
                const digests = Object.entries(stored).filter(([, value]) => typeof value === 'string').map(([gamets, value]) => ({gamets, text: value}))
                    .sort((a, b) => { try { const x = BigInt(a.gamets), y = BigInt(b.gamets); return x < y ? 1 : x > y ? -1 : 0; } catch { return 0; } });
                tab.hidden = false;
                tab.textContent = `Recollections (${digests.length})`;
                digestPanel.replaceChildren(h('h2', {class: 'memory-section-title', text: `Recollections for ${npcName}`}),
                    h('p', {class: 'memory-note', text: 'Stored rolling summaries, newest first, each labelled by the last game time it covers. A prompt uses the latest eligible version subject to memory settings; that a version is stored does not show it was used, or exactly which events it covers.'}),
                    digests.length
                        ? h('ol', {class: 'memory-digest-list'}, digests.map((item, index) => h('li', {class: 'memory-digest'},
                            h('h3', {}, index === 0 ? 'Latest stored version' : 'Earlier version', ' ', h('small', {text: '· covers to game time ' + item.gamets})),
                            h('p', {class: 'memory-full-text', text: item.text}))))
                        : h('p', {class: 'memory-empty', text: 'No recollections are stored for this NPC in this playthrough.'}));
                selectView(view);
                tabs.hidden = false;
                document.dispatchEvent(new CustomEvent('synth:memory-digests', {detail: {ctx, npcName, digests, panel: digestPanel, reload: loadDigests}}));
            } catch (error) {
                if (aborted(error)) return;
                const tab = tabButtons[1];
                tab.hidden = false;
                tab.textContent = 'Recollections';
                const retry = h('button', {type: 'button', 'data-digest-retry': true, text: 'Retry loading recollections'});
                retry.addEventListener('click', () => { retry.disabled = true; retry.textContent = 'Retrying…'; loadDigests(); });
                digestPanel.replaceChildren(h('h2', {class: 'memory-section-title', text: 'Recollections'}),
                    h('p', {class: 'memory-error', role: 'alert', text: 'Recollections could not be loaded: ' + (error.message || 'the server did not answer.')}), retry);
                tabs.hidden = false;
                selectView(view);
            }
        };

        // Inspector: the stored text, its source and its recorded fields, from the row already read.
        let items = [], rowButtons = [];
        const markSelected = id => {
            for (const button of rowButtons) {
                const on = Number(button.dataset.memoryId) === id;
                button.setAttribute('aria-pressed', String(on));
                button.closest('li').classList.toggle('is-selected', on);
            }
        };
        const openDetail = (id, opener = null, {moveFocus = false} = {}) => {
            const item = items.find(row => Number(row.rowid) === id);
            if (!item) {
                inspector.replaceChildren(h('h2', {class: 'memory-inspector-title', id: 'memory-inspector-title', text: 'Memory #' + id}),
                    h('p', {class: 'memory-error', role: 'alert', text: 'This memory is no longer in this timeline or no longer matches the NPC and filters.'}));
                remember({memory: null});
                return;
            }
            markSelected(id);
            remember({memory: String(id)});
            const back = h('button', {type: 'button', class: 'memory-back', text: 'Back to results'});
            back.addEventListener('click', () => { (opener && opener.isConnected ? opener : rowButtons[0] || timeline).focus(); });
            const when = clock(item);
            const meta = [when?.time, item.location].filter(Boolean).join(' · ');
            const facts = [['Memory ID', '#' + item.rowid], ['Source type', item.source_type], ['Topic', item.topic || 'none'], ['Classifier', item.classifier || 'none'],
                ['Game time', item.gamets ?? 'not recorded'], ['Status', item.status === 'forgotten' ? 'Forgotten' : 'Remembered'], ['Revision', item.revision ?? 0],
                ['Stored at', when ? when.date + ' ' + when.time : 'not recorded']];
            const {summary, tags, companions, ...record} = item;
            const body = h('div', {'data-detail': true},
                h('p', {class: 'memory-inspector-meta'}, h('span', {class: 'memory-scope is-shared', text: scopeLabel(item)}), ' ', h('span', {'data-when': true, text: meta ? '· ' + meta : ''})),
                h('p', {class: 'memory-full-text', 'data-text': true, text: summary ?? ''}),
                h('details', {class: 'memory-details'}, h('summary', {text: 'Source'}),
                    h('div', {class: 'memory-origin', 'data-origin': true},
                        h('p', {}, h('span', {class: 'memory-kind', text: sourceLabel(item.source_type)})),
                        item.packed_message ? h('p', {class: 'memory-full-text', text: String(item.packed_message).slice(0, 4000)}) : h('p', {class: 'memory-missing', text: 'This memory keeps its stored text above.'}))),
                h('details', {class: 'memory-details'}, h('summary', {text: 'Prompt evidence'}), h('div', {class: 'memory-evidence', 'data-recalls': true}, h('p', {text: 'No captured use available.'}))),
                h('details', {class: 'memory-details'}, h('summary', {text: 'Details'}),
                    h('dl', {class: 'memory-facts'}, facts.flatMap(([term, value]) => [h('dt', {text: term}), h('dd', {text: String(value ?? '')})])),
                    h('h4', {text: 'Tags'}), h('pre', {'data-tags': true, text: tags || '(none)'}),
                    h('h4', {text: 'People'}), h('pre', {'data-characters': true, text: companions || '(not recorded)'}),
                    h('h4', {text: 'Recorded fields'}), h('pre', {'data-record': true, text: JSON.stringify(record, null, 2)})));
            inspector.replaceChildren(back, h('h2', {class: 'memory-inspector-title', id: 'memory-inspector-title', text: `${sourceLabel(item.source_type)} · ${dateOf(item)}`}), body);
            if (moveFocus) { inspector.focus({preventScroll: true}); inspector.scrollIntoView({block: 'start', behavior: 'smooth'}); }
            document.dispatchEvent(new CustomEvent('synth:memory-detail', {detail: {ctx, item, body, reopen: () => openDetail(id, opener)}}));
        };

        // Timeline list: one page, grouped under day headings; each row is a focusable button.
        let listSequence = 0;
        const narrowed = filters.q !== '' || adminFilterCount > 0;
        const loadList = async retry => {
            const token = ++listSequence;
            status.textContent = 'Loading memories…';
            timeline.setAttribute('aria-busy', 'true');
            try {
                const list = await api.json(url.edit('/memory?' + memoryQuery({offset: String(offset)})), {signal});
                if (token !== listSequence) return;
                if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Memories could not be read.');
                items = list.items.filter(item => validId(item.rowid) && matchesText(item));
                const shownTotal = npcName && filters.q ? items.length : list.total;
                const pageLink = (label, next) => h('a', {href: pageUrl({offset: next ? String(next) : ''}), text: label});
                const pages = h('nav', {class: 'event-actions activity-pages memory-pages', 'aria-label': 'Memory pages'},
                    offset ? pageLink('Previous', Math.max(0, offset - PAGE)) : null,
                    offset + list.items.length < list.total ? pageLink('Next', offset + PAGE) : null,
                    pageLink('Refresh', offset));
                const pageCount = Math.max(1, Math.ceil(list.total / PAGE));
                const pageNote = pageCount > 1 ? ` · Page ${Math.floor(offset / PAGE) + 1} of ${pageCount}` : '';
                const summary = h('p', {class: 'memory-summary', role: 'status',
                    text: `${shownTotal} memor${shownTotal === 1 ? 'y' : 'ies'}${npcName ? ' known by ' + npcName : ''}${npcName && filters.q ? ' on this page' : ''}${pageNote} · newest first`});
                if (!items.length) {
                    const clear = h('a', {href: pageUrl({q: '', source: '', status: ''}), text: 'Clear search and filters'});
                    const empty = list.total > 0 && !(npcName && filters.q)
                        ? h('p', {class: 'memory-empty'}, 'This page is past the last record. ', h('a', {href: pageUrl({offset: ''}), text: 'Go to the first page'}))
                        : narrowed ? h('p', {class: 'memory-empty'}, `No records match these filters${npcName ? ' for ' + npcName : ''}. `, clear)
                        : h('p', {class: 'memory-empty', text: npcName ? npcName + ' knows no stored memories in this playthrough yet.' : 'No memories are stored in this playthrough yet.'});
                    timeline.replaceChildren(summary, empty, pages);
                    status.textContent = 'No memories to show.';
                } else {
                    const box = h('div', {class: 'memory-timeline-list', role: 'region', 'aria-label': 'Memory timeline', tabindex: '-1'});
                    let day = null, rowsList = null;
                    for (const item of items) {
                        const date = dateOf(item);
                        if (date !== day) {
                            day = date;
                            rowsList = h('ol', {class: 'memory-rows'});
                            box.append(h('h3', {class: 'memory-day', text: day}), rowsList);
                        }
                        const forgotten = item.status === 'forgotten';
                        rowsList.append(h('li', {class: forgotten ? 'is-forgotten' : null},
                            h('input', {type: 'checkbox', class: 'memory-select', 'data-select': String(item.rowid), 'aria-label': 'Select memory #' + item.rowid}),
                            h('button', {type: 'button', class: 'memory-row', 'data-memory-id': String(item.rowid), 'aria-pressed': 'false', 'aria-controls': 'memory-inspector'},
                                h('span', {class: 'memory-row-meta'}, h('span', {class: 'memory-row-time', text: clock(item)?.time ?? ''}),
                                    forgotten ? h('span', {class: 'memory-forgotten', text: 'Forgotten'}) : null, item.companions || scopeLabel(item)),
                                h('span', {class: 'memory-row-text', text: item.summary ?? ''}))));
                    }
                    timeline.replaceChildren(summary, box, pages);
                    status.textContent = '';
                }
                if (retry) timeline.focus();
                rowButtons = [...timeline.querySelectorAll('.memory-row')];
                document.dispatchEvent(new CustomEvent('synth:memory-list', {detail: {ctx, npcName, timeline, items, total: list.total, reload: () => loadList(true)}}));
                for (const button of rowButtons) button.addEventListener('click', () => openDetail(Number(button.dataset.memoryId), button, {moveFocus: narrow.matches}));
                timeline.querySelector('.memory-timeline-list')?.addEventListener('keydown', event => {
                    const index = rowButtons.indexOf(document.activeElement);
                    if (index < 0 || !['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
                    event.preventDefault();
                    const target = event.key === 'Home' ? 0 : event.key === 'End' ? rowButtons.length - 1 : Math.max(0, Math.min(rowButtons.length - 1, index + (event.key === 'ArrowDown' ? 1 : -1)));
                    rowButtons[target].focus();
                });
                const wanted = Number(new URLSearchParams(window.location.search).get('memory')) || requestedMemory;
                if (wanted && validId(wanted)) {
                    const row = rowButtons.find(button => Number(button.dataset.memoryId) === wanted);
                    openDetail(wanted, row || null);
                    row?.scrollIntoView({block: 'nearest'});
                } else {
                    inspector.replaceChildren(...emptyInspector());
                }
            } catch (error) {
                if (aborted(error) || token !== listSequence) return;
                const retryButton = h('button', {type: 'button', 'data-list-retry': true, text: 'Retry'});
                retryButton.addEventListener('click', () => { retryButton.disabled = true; retryButton.textContent = 'Retrying…'; loadList(true); });
                timeline.replaceChildren(h('div', {class: 'memory-error-box'}, h('p', {class: 'memory-error', role: 'alert', text: 'Memories could not be loaded: ' + (error.message || 'the server did not answer.')}), retryButton));
                status.textContent = '';
                if (retry) retryButton.focus();
            } finally {
                if (token === listSequence) timeline.removeAttribute('aria-busy');
            }
        };

        selectView('timeline', false, false);
        await Promise.all([loadList(false), loadDigests()]);
    };

    // The save comes first: the memories are the save playing now, so another save (or none) gets CHIM's notice.
    (async () => {
        let saves = null;
        try {
            saves = await window.SynthRoleplaySaves(ctx, saveSelect);
        } catch (error) {
            if (aborted(error)) return;
        }
        if (signal.aborted) return;
        if (!saves?.chosen || saves.blocked) {
            const notice = h('p', {class: 'memory-notice', text: saves?.blocked || 'No save is playing now. Choose a save.'});
            if (saves?.blocked) notice.setAttribute('role', 'alert');
            content.append(notice);
            return;
        }
        if (layout === 'book') await renderBook(); else await renderList();
    })();
});
