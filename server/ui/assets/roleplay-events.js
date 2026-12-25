/**
 * The Events, Adventure and AI Responses pages' shared Save picker (CHIM 4's activity scope), then the Events page itself.
 *
 * SynthRoleplaySaves fills a Save select from the read-only edit API (GET /api/v1/edit/playthrough-profile), choosing the
 * save named by ?playthrough= or else the one playing now. The recorded tables (events, replies, journal) hold the save
 * playing now, so a page asked for another save says so instead of showing rows that are not that save's.
 */
window.SynthRoleplaySaves = async (ctx, select) => {
    'use strict';
    const {api, url, h, signal} = ctx;
    const list = await api.json(url.edit('/playthrough-profile?limit=500&order=-last_gamets'), {signal});
    const items = Array.isArray(list?.items) ? list.items.filter(item => item && (typeof item.id === 'string' || Number.isSafeInteger(item.id))) : [];
    const active = items.find(item => item.is_active === true) ?? null;
    const asked = new URLSearchParams(window.location.search).get('playthrough') ?? '';
    const chosen = asked ? items.find(item => String(item.id) === asked) ?? null : active;
    select.append(...items.map(item => h('option', {value: String(item.id),
        text: [item.name || 'Unnamed save', item.player_name].filter(Boolean).join(' · ') + (item.is_active === true ? ' (playing)' : '')})));
    select.value = chosen ? String(chosen.id) : '';
    let blocked = '';
    if (asked && !chosen) blocked = 'The selected save no longer exists. Choose another save.';
    else if (asked && chosen !== active) blocked = active ? 'Only the save playing now is kept on this page. Choose it to see its records.' : 'No save is playing now. Load this save in Fallout 4 to see its records.';
    return {total: items.length, active, chosen, blocked};
};

/**
 * Events (templates/roleplay-events.twig): one page of core_context_event from the read-only edit API
 * (GET /api/v1/edit/context-event), newest first, filtered by type and text. Filters and page live in the address.
 * Deletes go to POST /api/v1/edit/event-edits ({action: 'delete', ids} or {action: 'delete', latest}); the bar after a
 * delete and Recently Deleted undo them ({action: 'undo', removal_id}) for 30 days. Hide Type and the "Show <type>" chips
 * save {action: 'hidden_types', types}; the list leaves those types out (exclude[type][]) unless the type filter names one.
 */
SynthUi.page('roleplay-events', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const form = root.querySelector('[data-filters]');
    const saveSelect = root.querySelector('[data-save]');
    const typeSelect = root.querySelector('[data-type]');
    const hideLabel = root.querySelector('[data-hide-label]');
    const hideSelect = root.querySelector('[data-hide-type]');
    const chips = root.querySelector('[data-hidden-chips]');
    const hiddenNote = root.querySelector('[data-hidden-note]');
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const pager = root.querySelector('[data-pager]');
    const pages = root.querySelector('[data-pages]');
    const edits = root.querySelector('[data-edit-bar]');
    const selectAll = root.querySelector('[data-select-all]');
    const deleteSelected = root.querySelector('[data-delete-selected]');
    const undoBar = root.querySelector('[data-undo-bar]');
    const recentDialog = root.querySelector('[data-recent-dialog]');
    const LIMIT = 50;
    let hiddenTypes = null;
    let typeNames = [];
    let saves = null;

    const params = new URLSearchParams(window.location.search);
    const text = name => (params.get(name) ?? '').trim().slice(0, 200);
    const whole = (name, fallback) => /^(0|[1-9][0-9]{0,8})$/.test(params.get(name) ?? '') ? Number(params.get(name)) : fallback;
    const state = {playthrough: text('playthrough'), type: text('type').slice(0, 128), q: text('q'), offset: whole('offset', 0)};
    state.offset -= state.offset % LIMIT;
    const filtered = Boolean(state.type || state.q);
    const pageUrl = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'events', ...state, offset: '', ...changes});

    form.elements.q.value = state.q;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        window.location.assign(pageUrl({playthrough: String(data.get('playthrough') ?? ''), type: String(data.get('type') ?? ''), q: String(data.get('q') ?? '').trim()}));
    });

    // The type list with counts; a type named in the address stays selectable even when no line has it now.
    const loadTypes = async () => {
        let types = [];
        try {
            types = (await api.json(url.root('/roleplay/event-types'), {signal})).types ?? [];
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        if (signal.aborted) return;
        const names = (Array.isArray(types) ? types : []).filter(item => typeof item?.type === 'string').map(item => [item.type, item.type + ' (' + Number(item.total) + ')']);
        typeNames = names.map(([name]) => name);
        if (state.type && !names.some(([name]) => name === state.type)) names.unshift([state.type, state.type]);
        typeSelect.append(...names.map(([value, label]) => h('option', {value, text: label})));
        typeSelect.value = state.type;
        showHidden();
    };

    // Hide Type beside Type, and one "Show <type>" chip per hidden type (CHIM 4's inline hidden types).
    const showHidden = () => {
        if (hiddenTypes === null) return;
        const visible = Array.from(rows.querySelectorAll('.activity-tag'), tag => tag.textContent).filter(Boolean);
        const names = [...new Set([...typeNames, ...visible])].filter(name => !hiddenTypes.includes(name)).sort();
        hideSelect.replaceChildren(h('option', {value: '', text: 'None'}), ...names.map(name => h('option', {value: name, text: name})));
        // As CHIM's, Hide Type appears once there is a save to scope (or a type is already hidden).
        hideLabel.hidden = !(saves?.total || hiddenTypes.length);
        const buttons = hiddenTypes.map(name => {
            const button = h('button', {type: 'button'}, 'Show ', h('span', {class: 'synth-keep-case', text: name}));
            button.addEventListener('click', () => changeHidden(hiddenTypes.filter(other => other !== name)));
            return button;
        });
        if (hiddenTypes.length > 1) {
            const all = h('button', {type: 'button', text: 'Show all types'});
            all.addEventListener('click', () => changeHidden([]));
            buttons.push(all);
        }
        chips.replaceChildren(...buttons);
        hiddenNote.hidden = !hiddenTypes.length;
    };
    hideSelect.addEventListener('change', () => {
        if (hideSelect.value) changeHidden([...hiddenTypes, hideSelect.value]);
        hideSelect.value = '';
    });
    // Saves the hidden types, then restarts at the newest page so the totals and selection use the same filter.
    const changeHidden = async types => {
        if (writing || live || suspended || signal.aborted) return;
        try {
            await edit({action: 'hidden_types', types});
            const next = new URL(window.location.href);
            next.searchParams.delete('offset');
            if (types.includes(next.searchParams.get('type'))) next.searchParams.delete('type');
            window.location.replace(next);
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The hidden types could not be saved.', {kind: 'error'});
        }
    };

    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? String(value ?? '');
    const isoOfSeconds = seconds => Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toISOString() : '';
    // The local [date, time] of a Unix time, as CHIM's two-line Time cell.
    const timeParts = seconds => {
        const date = new Date(Number(seconds) * 1000);
        if (!(Number(seconds) > 0) || Number.isNaN(date.getTime())) return ['', ''];
        return [date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}), date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'})];
    };
    const gameDay = gamets => Number(gamets) > 0 ? 'Day ' + (Math.floor(Number(gamets) / 10000000) + 1) : '—';
    const validId = id => (typeof id === 'number' || (typeof id === 'string' && /^[1-9][0-9]*$/.test(id)))
        && Number.isSafeInteger(Number(id)) && Number(id) > 0;
    // The event projection allows nullable text and returns bigint columns as integers or decimal strings.
    const timestamp = value => Number.isSafeInteger(value)
        || (typeof value === 'string' && /^-?[0-9]+$/.test(value) && Number.isSafeInteger(Number(value)));
    const validRow = item => validId(item?.rowid)
        && ['type', 'data', 'people', 'location'].every(key => item[key] === null || typeof item[key] === 'string')
        && timestamp(item.gamets) && timestamp(item.localts) && Number(item.localts) <= 8640000000000;
    const chosen = () => [...rows.querySelectorAll('input[data-pick]:checked')].map(box => Number(box.value));
    const refreshChoice = () => {
        const count = chosen().length;
        deleteSelected.disabled = count === 0;
        deleteSelected.textContent = count ? 'Delete Selected (' + count + ')' : 'Delete Selected';
        const boxes = rows.querySelectorAll('input[data-pick]');
        selectAll.checked = boxes.length > 0 && count === boxes.length;
        selectAll.indeterminate = count > 0 && count < boxes.length;
    };
    selectAll.addEventListener('change', () => {
        rows.querySelectorAll('input[data-pick]').forEach(box => { box.checked = selectAll.checked; });
        refreshChoice();
    });

    const base = (root.dataset.uiBase || '').replace(/\/ui\/?$/, '');
    const fallback = url.ui('/images/npc/portrait-unknown.svg');
    // Legacy rows have only pipe-separated names. Never fetch a picture by name.
    const people = item => (item.people ?? '').split('|').filter(name => name.trim()).map(name => {
        const picture = item.portraits?.[name];
        let src = fallback;
        if (typeof picture === 'string' && /^profile\/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp|gif)$/.test(picture)) {
            src = base + '/data/pictures/' + picture;
        } else if (typeof picture === 'string' && /^media\/[a-f0-9]{64}$/.test(picture)) {
            src = base + '/media.php/' + picture;
        }
        const image = h('img', {alt: '', width: 22, height: 22, loading: 'lazy', decoding: 'async'});
        image.addEventListener('load', () => {
            const isHeadshot = (image.naturalWidth === 768 || image.naturalWidth === 576 || image.naturalWidth === 512) && image.naturalHeight === 768;
            image.classList.toggle('saved-headshot', isHeadshot);
        });
        image.addEventListener('error', () => {
            if (src === fallback) image.remove();
            else image.src = src = fallback;
        });
        image.src = src;
        return h('span', {class: 'event-person'}, image, h('span', {text: name}));
    });

    // The Record cell: the ID and, outside live view, Delete. A row action never reads or changes the selection.
    const record = id => {
        const cell = h('td', {}, h('div', {class: 'event-record'}, h('span', {text: '#' + id})));
        if (!live) {
            const button = h('button', {type: 'button', class: 'btn-linklike', text: 'Delete', 'aria-label': 'Delete event #' + id});
            button.addEventListener('click', () => {
                if (rows.contains(button)) remove({ids: [Number(id)]}, 'event #' + id);
            });
            cell.firstChild.append(button);
        }
        return cell;
    };

    // CHIM's numbered pages: up to ten pages all listed, longer logs the first, the last and two neighbours each side.
    const pagination = total => {
        const current = state.offset / LIMIT + 1;
        const last = Math.max(1, Math.ceil(total / LIMIT));
        const numbers = new Set([1, last]);
        const start = last <= 10 ? 1 : Math.max(1, current - 2);
        const end = last <= 10 ? last : Math.min(last, current + 2);
        for (let page = start; page <= end; page++) numbers.add(page);
        const sorted = [...numbers].sort((a, b) => a - b);
        const link = (page, label) => h('a', {href: pageUrl({offset: (page - 1) * LIMIT || ''}), 'aria-label': label ?? 'Page ' + page, text: label ?? String(page)});
        const parts = [];
        if (current > 1) parts.push(h('a', {href: pageUrl({offset: (current - 2) * LIMIT || ''}), text: 'Previous'}));
        if (last > 1) {
            sorted.forEach((page, index) => {
                if (index > 0 && page > sorted[index - 1] + 1) parts.push(h('span', {'aria-hidden': 'true', text: '…'}));
                parts.push(page === current ? h('span', {'aria-current': 'page'}, h('span', {class: 'visually-hidden', text: 'Page '}), String(page)) : link(page));
            });
            if (current < last) parts.push(h('a', {href: pageUrl({offset: current * LIMIT}), text: 'Next'}));
            parts.push(h('span', {class: 'activity-page-count', text: `Page ${current} of ${last}`}));
        }
        pages.replaceChildren(...parts, tools, h('a', {href: pageUrl({offset: state.offset || ''}), text: 'Refresh'}));
    };

    const render = list => {
        rows.replaceChildren(...list.items.map(item => {
            const [date, clock] = timeParts(item.localts);
            return h('tr', {'data-row': item.rowid},
                h('td', {class: 'event-select'}, !live && validId(item.rowid) ? h('input', {type: 'checkbox', autocomplete: 'off', value: String(item.rowid), 'data-pick': true, 'aria-label': 'Select event #' + item.rowid}) : ''),
                h('td', {}, h('span', {class: 'activity-tag', text: item.type ?? ''})),
                h('td', {}, h('span', {class: 'activity-text', text: item.data ?? ''})),
                h('td', {}, people(item)),
                h('td', {class: 'event-clock', title: 'gamets ' + item.gamets, text: gameDay(item.gamets)}),
                h('td', {class: 'event-utc', title: isoOfSeconds(item.localts) || String(item.localts)}, date, clock ? h('br') : null, clock ? h('small', {class: 'muted', text: clock}) : null),
                h('td', {text: item.location || 'Not recorded'}),
                record(item.rowid));
        }));
        rows.querySelectorAll('input[data-pick]').forEach(box => box.addEventListener('change', refreshChoice));
        refreshChoice();
        showHidden();
        region.hidden = list.items.length === 0;
        pager.hidden = false;
        line.classList.toggle('activity-empty', list.items.length === 0 && saves?.total !== 0);
        if (live) {
            const summary = list.items.length ? `Live · ${list.total} events · newest ${list.items.length} by recording order` : 'No events to show.';
            if (line.textContent !== summary) status(line, summary);
            updated.textContent = ' · updated ' + new Date().toLocaleTimeString();
            return;
        }
        // CHIM's empty states: no save at all first, then the filters, then an empty log.
        status(line, list.items.length === 0
            ? (state.offset > 0 ? 'No events on this page.'
                : filtered || (!state.type && hiddenTypes.length) ? 'No events in this playthrough match these filters.'
                : saves?.total === 0 ? 'No save has been made yet.' : 'No events are recorded in this playthrough.')
            : `${list.total} events, newest first`);
        if (list.items.length === 0 && !filtered && saves?.total === 0) pager.hidden = true;
        pagination(list.total);
    };

    const retry = h('button', {type: 'button', text: 'Retry', hidden: true});
    line.after(retry);
    const actions = root.querySelectorAll('[data-delete-latest]');
    let generation = 0;
    let writing = false;
    let acknowledgement = '';

    let suspended = false;
    const retireRows = () => {
        toggle.disabled = !live;
        retry.hidden = region.hidden = true;
        actions.forEach(button => { button.disabled = true; });
        rows.replaceChildren();
        refreshChoice();
    };

    // Undo can supersede a pending refresh. Only the newest read owns the rows and address.
    const load = async (message = acknowledgement, corrected = false) => {
        if (signal.aborted || suspended) return;
        const request = ++generation;
        const current = () => !signal.aborted && request === generation;
        acknowledgement = message;
        const offset = live ? 0 : state.offset;
        const readSignal = live ? flight.signal : signal;
        if (!live) retireRows();
        if (!live || region.hidden) status(line, message + 'Loading events…');
        try {
            if (live) hiddenTypes = null;
            if (hiddenTypes === null) {
                const saved = (await api.json(url.edit('/event-edits'), {signal: readSignal})).hidden_types;
                if (!current()) return;
                if (!Array.isArray(saved) || !saved.every(type => typeof type === 'string')) throw new Error();
                hiddenTypes = saved;
                showHidden();
            }
            const query = new URLSearchParams({limit: String(LIMIT), offset: String(offset), order: '-rowid', portraits: '1'});
            if (state.type) query.set('filter[type]', state.type);
            else hiddenTypes.forEach(type => query.append('exclude[type][]', type));
            if (state.q) query.set('q', state.q);
            const list = await api.json(url.edit('/context-event?' + query), {signal: readSignal});
            if (!current()) return;
            if (list.ok !== true || list.entity !== 'context-event' || list.limit !== LIMIT || list.offset !== offset
                || !Array.isArray(list.items) || !Number.isSafeInteger(list.total) || list.total < 0
                || list.items.length > LIMIT || list.items.some(item => !validRow(item))
                || new Set(list.items.map(item => Number(item.rowid))).size !== list.items.length) throw new Error();
            if (offset && offset >= list.total && !list.items.length) {
                if (corrected) throw new Error();
                state.offset = Math.max(0, Math.ceil(list.total / LIMIT) - 1) * LIMIT;
                history.replaceState(history.state, '', pageUrl({offset: state.offset || ''}));
                return load(message, true);
            }
            if ((!list.items.length && list.total) || offset + list.items.length > list.total) throw new Error();
            render(list);
            if (live) return;
            toggle.disabled = false;
            acknowledgement = '';
            actions.forEach(button => { button.disabled = false; });
        } catch {
            if (!current()) return;
            if (live) {
                retireRows();
                updated.textContent = '';
                pauseLive(hiddenTypes === null ? 'Paused: hidden types could not be read.' : 'Paused: the event list could not be refreshed.');
                return;
            }
            const reason = hiddenTypes === null ? 'Hidden types could not be read. Events have not been loaded.'
                : 'Could not refresh the event list.';
            status(line, message + reason, 'error');
            retry.hidden = false;
        }
    };
    retry.addEventListener('click', () => { if (!live && !retry.hidden) load(); });

    // Auto Refresh sits with the page links, as CHIM's; while live it reads Stop Live beside the Live marker and Pause.
    // Monitoring is local to this visit. Keep the ordinary page and its Undo offer intact.
    const toggle = h('button', {type: 'button', class: 'activity-button', title: 'Toggle live monitoring', text: 'Auto Refresh', disabled: true});
    const badge = h('span', {class: 'activity-live-indicator', hidden: true, text: 'Live'});
    const pause = h('button', {type: 'button', hidden: true, 'aria-pressed': 'false', text: 'Pause'});
    const tools = h('span', {class: 'activity-tools'}, toggle, badge, pause);
    const updated = h('span', {class: 'muted'});
    line.after(updated);
    let live = false;
    let paused = false;
    let timer;
    let flight = null;
    let undoVisible = false;

    // A cancelled read can still settle late. Its successor waits for that settlement.
    const cancelRead = () => {
        ++generation;
        clearTimeout(timer);
        flight?.abort();
    };
    const pauseLive = message => {
        paused = true;
        cancelRead();
        pause.textContent = 'Resume';
        pause.setAttribute('aria-pressed', 'true');
        status(line, message);
    };
    // Stop restores the toolbar before an aborted request necessarily finishes.
    const holdUndo = busy => {
        undoBar.querySelector('[data-undo]').disabled = busy;
        root.querySelector('[data-recent]').disabled = busy;
    };
    const poll = async () => {
        if (!live || paused || suspended || signal.aborted || document.hidden || flight) return;
        flight = new AbortController();
        await load();
        const cancelled = flight.signal.aborted;
        flight = null;
        if (suspended || signal.aborted) return;
        if (!live) {
            holdUndo(false);
            return load();
        }
        if (paused) return;
        if (cancelled) return poll();
        timer = setTimeout(poll, 5000);
    };
    const setLive = enabled => {
        cancelRead();
        live = enabled;
        paused = false;
        if (live) {
            ++recentRequest;
            undoVisible = !undoBar.hidden;
        }
        pause.disabled = false;
        holdUndo(live || Boolean(flight));
        undoBar.hidden = live || !undoVisible;
        edits.hidden = selectAll.disabled = selectAll.hidden = live;
        pause.hidden = badge.hidden = !live;
        toggle.textContent = live ? 'Stop Live' : 'Auto Refresh';
        pause.textContent = 'Pause';
        pause.setAttribute('aria-pressed', 'false');
        updated.textContent = '';
        hiddenTypes = null;
        retireRows();
    };
    const changed = () => form.elements.q.value.trim() !== state.q || typeSelect.value !== state.type;
    toggle.addEventListener('click', () => {
        if (toggle.disabled || writing || suspended || signal.aborted || document.hidden || recentDialog.open) return;
        if (!live && changed()) {
            status(line, 'Apply your filters before starting Auto Refresh.');
            return;
        }
        setLive(!live);
        if (live) return poll();
        status(line, 'Loading events…');
        if (!flight) load();
    });
    pause.addEventListener('click', () => {
        if (!live || document.hidden) return;
        if (changed()) return filtersChanged();
        if (!paused) return pauseLive('Paused. Events are still recorded; Resume shows them.');
        paused = false;
        pause.textContent = 'Pause';
        pause.setAttribute('aria-pressed', 'false');
        status(line, 'Resuming…');
        poll();
    });
    const filtersChanged = () => {
        if (!live) return;
        pause.disabled = changed();
        pauseLive(pause.disabled ? 'Apply your filters to return to the event list.' : 'Paused. Resume when ready.');
    };
    form.addEventListener('input', filtersChanged);
    form.addEventListener('change', filtersChanged);
    form.addEventListener('submit', filtersChanged);
    document.addEventListener('visibilitychange', () => {
        if (live && document.hidden && !paused) pauseLive('Paused while away. Resume when ready.');
    }, {signal});
    document.addEventListener('click', event => {
        if (live && event.target.closest('a[href]') && !event.defaultPrevented) pauseLive('Paused.');
    }, {signal});
    window.addEventListener('popstate', () => {
        if (live) {
            suspended = true;
            setLive(false);
            window.location.reload();
        }
    }, {signal});
    signal.addEventListener('abort', cancelRead);

    // ---- Writes: delete (chosen rows or the newest N), undo and the hidden types. ----
    const edit = async body => {
        if (live || suspended || signal.aborted) throw new DOMException('', 'AbortError');
        writing = true;
        try {
            const result = await api.json(url.edit('/event-edits'), {method: 'POST', body, purpose: api.EDIT, signal});
            signal.throwIfAborted();
            return result;
        } finally {
            writing = false;
        }
    };
    const offerUndo = (removalId, message) => {
        undoBar.querySelector('[data-undo-text]').textContent = message;
        undoBar.dataset.removal = String(removalId);
        undoBar.hidden = false;
    };
    const undo = async removalId => {
        if (writing || live || flight || suspended || signal.aborted) return false;
        try {
            const result = await edit({action: 'undo', removal_id: removalId});
            undoBar.hidden = true;
            toast(result.skipped
                ? `Restored ${result.restored} events; ${result.skipped} could not return because their IDs are in use again.`
                : `Restored ${result.restored} events.`);
            await load('Undo confirmed. ');
            return true;
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The delete could not be undone.', {kind: 'error'});
            return false;
        }
    };
    undoBar.querySelector('[data-undo]').addEventListener('click', () => undo(Number(undoBar.dataset.removal)));

    const remove = async (body, what) => {
        if (writing || live || suspended || signal.aborted) return;
        if (!window.confirm(`Delete ${what}? A delete can be undone for 30 days from Recently Deleted. Events linked to accepted diaries are kept. Memories and diaries stay unchanged.`)) return;
        try {
            const result = await edit({action: 'delete', ...body});
            if (!result.removal_id) {
                toast(result.protected ? 'Events linked to a diary were kept.' : 'Those events were already gone.');
            } else {
                offerUndo(result.removal_id, `Deleted ${result.deleted} event${result.deleted === 1 ? '' : 's'}.`
                    + (result.protected ? ` Kept ${result.protected} linked to a diary.` : '')
                    + (result.absent ? ` ${result.absent} were already gone.` : ''));
            }
            await load(result.removal_id ? 'Events deleted. ' : result.protected ? 'Diary events kept. ' : 'Events were already gone. ');
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The events could not be deleted.', {kind: 'error'});
        }
    };
    deleteSelected.addEventListener('click', () => {
        const ids = chosen();
        if (ids.length) remove({ids}, ids.length === 1 ? 'this event' : `these ${ids.length} events`);
    });
    root.querySelector('[data-delete-latest]').addEventListener('click', () => {
        const latest = Number(root.querySelector('[data-latest]').value);
        remove({latest}, `the newest ${latest} events (all types, whatever the filters show)`);
    });

    // ---- Recently Deleted ----
    const recentStatus = recentDialog.querySelector('[data-recent-status]');
    const recentList = recentDialog.querySelector('[data-recent-list]');
    const CHANNEL = {web: 'Events', game: 'In game', mcp: 'MCP'};
    let recentRequest = 0;
    let gameUndoPending = false;
    const showRecent = async () => {
        if (gameUndoPending || live) return;
        const request = ++recentRequest;
        recentList.replaceChildren();
        status(recentStatus, 'Loading…');
        try {
            const items = (await api.json(url.edit('/event-edits'), {signal})).items ?? [];
            if (signal.aborted || request !== recentRequest) return;
            status(recentStatus, items.length ? '' : 'Nothing was deleted in the last 30 days.');
            recentList.replaceChildren(...items.map(item => {
                const button = item.restored_at ? h('span', {class: 'synth-pill is-ok', text: 'Undone'})
                    : h('button', {type: 'button', class: 'btn-sm', text: 'Undo'});
                if (!item.restored_at) {
                    button.addEventListener('click', async () => {
                        button.disabled = true;
                        if (item.channel === 'game') {
                            gameUndoPending = true;
                            ++recentRequest;
                            recentList.replaceChildren();
                            status(recentStatus, 'Restoring events…');
                        }
                        const restored = await undo(item.id);
                        if (item.channel === 'game') gameUndoPending = false;
                        if (signal.aborted || suspended || !recentDialog.open) return;
                        if (restored) return showRecent();
                        if (item.channel !== 'game') {
                            button.disabled = false;
                            return;
                        }
                        status(recentStatus, 'Undo could not be confirmed. Reopen Recently Deleted to check the current list.', 'error');
                    });
                }
                return h('li', {},
                    h('div', {class: 'roleplay-recent-head'},
                        h('strong', {text: `${item.event_count} event${item.event_count === 1 ? '' : 's'}`}),
                        h('span', {class: 'synth-muted'}, h('time', {class: 'control-time', datetime: String(item.created_at ?? ''), title: String(item.created_at ?? ''), text: formatLocalTime(item.created_at)}), item.channel ? ' · ' + (CHANNEL[item.channel] ?? item.channel) : ''),
                        button),
                    h('ul', {class: 'roleplay-recent-preview'}, ...(item.preview ?? []).map(event =>
                        h('li', {}, h('span', {class: 'activity-tag', text: event.type ?? ''}), ' ', event.text ?? ''))));
            }));
        } catch (error) {
            if (!signal.aborted && request === recentRequest && error?.name !== 'AbortError') status(recentStatus, error.message || 'Deletes could not be read.', 'error');
        }
    };
    root.querySelector('[data-recent]').addEventListener('click', () => {
        if (live) return;
        recentDialog.showModal();
        showRecent();
    });
    recentDialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => recentDialog.close()));
    recentDialog.addEventListener('click', event => { if (event.target === recentDialog) recentDialog.close(); });

    // A cached page can return with different events and preferences. Never restore its edit selection.
    window.addEventListener('pagehide', event => {
        if (!event.persisted) return;
        suspended = true;
        if (live) setLive(false);
        ++generation;
        ++recentRequest;
        retireRows();
        recentDialog.close();
    }, {signal});
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        suspended = false;
        holdUndo(Boolean(flight));
        hiddenTypes = null;
        if (!flight) load();
    }, {signal});

    // The save comes first: another save than the one playing now has no rows here, so nothing else is read.
    (async () => {
        try {
            saves = await window.SynthRoleplaySaves(ctx, saveSelect);
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        if (signal.aborted) return;
        if (saves?.blocked) {
            status(line, saves.blocked);
            return;
        }
        loadTypes();
        load();
    })();
});
