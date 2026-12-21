/**
 * Event Log (templates/roleplay-events.twig): one page of core_context_event from the read-only edit API
 * (GET /api/v1/edit/context-event), newest first, filtered by type and text. Filters and page live in the address.
 * Deletes go to POST /api/v1/edit/event-edits ({action: 'delete', ids} or {action: 'delete', latest}); the bar after a
 * delete and the Recently deleted dialog undo them ({action: 'undo', removal_id}) for 30 days. Delete all events sends
 * {action: 'delete_all', confirm} with the typed words; Hidden types saves {action: 'hidden_types', types}, and the list
 * leaves those types out (exclude[type][]) unless the type filter names one.
 */
SynthUi.page('roleplay-events', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const form = root.querySelector('[data-filters]');
    const typeSelect = root.querySelector('[data-type]');
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const pager = root.querySelector('[data-pager]');
    const selectAll = root.querySelector('[data-select-all]');
    const deleteSelected = root.querySelector('[data-delete-selected]');
    const undoBar = root.querySelector('[data-undo-bar]');
    const recentDialog = root.querySelector('[data-recent-dialog]');
    const hiddenDialog = root.querySelector('[data-hidden-dialog]');
    const hiddenButton = root.querySelector('[data-hidden-open]');
    let hiddenTypes = null;
    let typeNames = [];
    const LIMITS = [50, 100, 200];

    const params = new URLSearchParams(window.location.search);
    const text = name => (params.get(name) ?? '').trim().slice(0, 200);
    const whole = (name, fallback) => /^(0|[1-9][0-9]{0,8})$/.test(params.get(name) ?? '') ? Number(params.get(name)) : fallback;
    const state = {
        type: text('type').slice(0, 128),
        q: text('q'),
        limit: LIMITS.includes(whole('limit', 0)) ? whole('limit', 0) : 50,
        offset: whole('offset', 0),
    };
    const filtered = Boolean(state.type || state.q);
    const pageUrl = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'eventlog', ...state, limit: state.limit === 50 ? '' : state.limit, offset: '', ...changes});

    form.elements.q.value = state.q;
    const clear = root.querySelector('[data-clear]');
    clear.href = url.ui('/', {section: 'roleplay', tab: 'eventlog'});
    clear.hidden = !filtered;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        window.location.assign(pageUrl({type: String(data.get('type') ?? ''), q: String(data.get('q') ?? '').trim()}));
    });
    const limitSelect = root.querySelector('[data-limit]');
    limitSelect.value = String(state.limit);
    limitSelect.addEventListener('change', () => window.location.assign(pageUrl({limit: limitSelect.value === '50' ? '' : limitSelect.value})));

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
    };

    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        let date = null;
        if (value instanceof Date) date = value;
        else if (typeof value === 'number' && Number.isFinite(value)) date = new Date(value > 1e12 ? value : value * 1000);
        else {
            const text = String(value).trim();
            if (!text) return '';
            const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
            date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        }
        if (!date || Number.isNaN(date.getTime())) return String(value ?? '');
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
    const isoOfSeconds = seconds => Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toISOString() : '';
    const time = seconds => Number(seconds) > 0 ? formatLocalTime(isoOfSeconds(seconds)) : '';
    // Update static table headers from "Time (UTC)" -> "Time" and "ID" -> "Actions".
    root.querySelectorAll('.roleplay-events-table thead th').forEach(th => {
        if (th.textContent.trim() === 'Time (UTC)') th.textContent = 'Time';
        else if (th.textContent.trim() === 'ID') th.textContent = 'Actions';
    });
    // Upgrade read-only Recently Deleted and Hidden Types dialogs to shared .synth-dialog-* framing.
    const upgradeDialog = (dlg, isReadOnly) => {
        const head = dlg?.querySelector('.control-dialog-head');
        if (!head) return;
        head.classList.add('synth-dialog-head');
        const actionsBox = head.querySelector('.control-dialog-actions');
        const saveBtn = actionsBox?.querySelector('button[type="submit"]');
        const oldClose = actionsBox?.querySelector('[data-close]');
        actionsBox?.remove();
        const closeX = h('button', {type: 'button', class: 'synth-dialog-close', 'data-close': true, 'aria-label': 'Close', text: '×'});
        head.append(closeX);
        const footBtn = oldClose || h('button', {type: 'button', 'data-close': true, text: 'Close'});
        footBtn.textContent = isReadOnly ? 'Close' : 'Cancel';
        const host = dlg.querySelector('form') || dlg;
        host.append(h('div', {class: 'synth-dialog-foot'}, footBtn, saveBtn || null));
    };
    upgradeDialog(recentDialog, true);
    upgradeDialog(hiddenDialog, false);
    const openTypedConfirm = ({title, description, word, okLabel}) => new Promise(resolve => {
        const input = h('input', {type: 'text', name: 'confirm', autocomplete: 'off', spellcheck: 'false'});
        const okBtn = h('button', {type: 'submit', class: 'danger', disabled: true, text: okLabel});
        const cancelBtn = h('button', {type: 'button', text: 'Cancel'});
        const closeBtn = h('button', {type: 'button', class: 'synth-dialog-close', 'aria-label': 'Close', text: '×'});
        const confirmDialog = h('dialog', {class: 'roleplay-confirm-dialog', 'aria-labelledby': 'events-confirm-title'},
            h('form', {method: 'dialog'},
                h('div', {class: 'synth-dialog-head'},
                    h('h2', {id: 'events-confirm-title', class: 'synth-keep-case', text: title}), closeBtn),
                h('p', {text: description}),
                h('label', {class: 'roleplay-confirm-label synth-keep-case'}, h('span', {}, 'Type ', h('code', {text: word}), ' to confirm'), input),
                h('div', {class: 'synth-dialog-foot'}, cancelBtn, okBtn)));
        let settled = false;
        const finish = confirmed => {
            if (settled) return;
            settled = true;
            confirmDialog.close();
            confirmDialog.remove();
            resolve(confirmed);
        };
        input.addEventListener('input', () => { okBtn.disabled = input.value.trim() !== word; });
        cancelBtn.addEventListener('click', () => finish(false));
        closeBtn.addEventListener('click', () => finish(false));
        confirmDialog.addEventListener('cancel', event => { event.preventDefault(); finish(false); });
        confirmDialog.querySelector('form').addEventListener('submit', event => {
            event.preventDefault();
            if (input.value.trim() !== word) return;
            finish(true);
        });
        root.append(confirmDialog);
        confirmDialog.showModal();
        input.focus();
    });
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
        deleteSelected.textContent = count ? 'Delete selected (' + count + ')' : 'Delete selected';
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
        image.addEventListener('error', () => {
            if (src === fallback) image.remove();
            else image.src = src = fallback;
        });
        image.src = src;
        return h('span', {class: 'roleplay-person'}, image, h('span', {text: name}));
    });

    // A row action never reads or changes the checkbox selection.
    const record = id => {
        const cell = h('td', {class: 'control-nowrap', title: 'Event #' + id});
        if (!live) {
            const button = h('button', {type: 'button', class: 'btn-sm danger', text: 'Delete', 'aria-label': 'Delete event #' + id, title: 'Event #' + id});
            button.addEventListener('click', () => {
                if (rows.contains(button)) remove({ids: [Number(id)]}, 'event #' + id);
            });
            cell.append(button);
        } else {
            cell.append(h('span', {class: 'synth-muted', text: '—'}));
        }
        return cell;
    };

    const render = list => {
        rows.replaceChildren(...list.items.map(item => h('tr', {},
            h('td', {}, !live && validId(item.rowid) ? h('input', {type: 'checkbox', autocomplete: 'off', value: String(item.rowid), 'data-pick': true, 'aria-label': 'Select event ' + item.rowid}) : ''),
            h('td', {}, h('span', {class: 'roleplay-type', text: item.type ?? ''})),
            h('td', {class: 'roleplay-text', text: item.data ?? ''}),
            h('td', {class: 'roleplay-people'}, people(item)),
            h('td', {class: 'control-nowrap', text: gameDay(item.gamets)}),
            h('td', {class: 'control-nowrap'}, h('time', {class: 'control-time', datetime: isoOfSeconds(item.localts), title: isoOfSeconds(item.localts) || String(item.localts), text: time(item.localts)})),
            h('td', {text: item.location ?? ''}),
            record(item.rowid))));
        rows.querySelectorAll('input[data-pick]').forEach(box => box.addEventListener('change', refreshChoice));
        refreshChoice();
        region.hidden = list.items.length === 0;
        if (live) {
            const summary = list.items.length ? `Showing the newest ${list.items.length} of ${list.total} events.`
                : 'No events to show.';
            if (line.textContent !== summary) status(line, summary);
            updated.textContent = 'Updated ' + new Date().toLocaleTimeString();
            return;
        }
        const first = list.items.length ? state.offset + 1 : 0;
        status(line, list.items.length === 0
            ? (state.offset > 0 ? 'No events on this page.' : filtered ? 'No events match these filters.' : 'Nothing has been recorded yet. Events appear once you play with SYNTH running.')
            : `Showing ${first}–${state.offset + list.items.length} of ${list.total} ${filtered ? 'matching ' : ''}events.`
                + (!state.type && hiddenTypes.length ? ` ${hiddenTypes.length} hidden type${hiddenTypes.length === 1 ? '' : 's'} left out.` : ''));
        pager.hidden = list.total <= LIMITS[0] && state.offset === 0;
        const previous = pager.querySelector('[data-previous]');
        const next = pager.querySelector('[data-next]');
        previous.hidden = state.offset === 0;
        previous.href = pageUrl({offset: Math.max(0, state.offset - state.limit) || ''});
        next.hidden = state.offset + list.items.length >= list.total;
        next.href = pageUrl({offset: state.offset + state.limit});
        pager.querySelector('[data-range]').textContent = 'Page ' + (Math.floor(state.offset / state.limit) + 1) + ' of ' + Math.max(1, Math.ceil(list.total / state.limit));
    };

    const retry = h('button', {type: 'button', text: 'Retry', hidden: true});
    line.after(retry);
    const actions = root.querySelectorAll('[data-delete-latest], [data-delete-all], [data-hidden-open]');
    let generation = 0;
    let writing = false;
    let acknowledgement = '';

    let suspended = false;
    const retireRows = () => {
        toggle.disabled = !live;
        retry.hidden = region.hidden = pager.hidden = true;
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
        const limit = live ? 50 : state.limit;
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
                showHiddenCount();
            }
            const query = new URLSearchParams({limit: String(limit), offset: String(offset), order: '-rowid', portraits: '1'});
            if (state.type) query.set('filter[type]', state.type);
            else hiddenTypes.forEach(type => query.append('exclude[type][]', type));
            if (state.q) query.set('q', state.q);
            const list = await api.json(url.edit('/context-event?' + query), {signal: readSignal});
            if (!current()) return;
            if (list.ok !== true || list.entity !== 'context-event' || list.limit !== limit || list.offset !== offset
                || !Array.isArray(list.items) || !Number.isSafeInteger(list.total) || list.total < 0
                || list.items.length > limit || list.items.some(item => !validRow(item))
                || new Set(list.items.map(item => Number(item.rowid))).size !== list.items.length) throw new Error();
            if (offset && offset >= list.total && !list.items.length) {
                if (corrected) throw new Error();
                state.offset = Math.max(0, Math.ceil(list.total / state.limit) - 1) * state.limit;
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
                pauseLive(hiddenTypes === null ? 'Could not read hidden types. Resume to try again.' : 'Refresh failed. Resume to try again.');
                return;
            }
            const reason = hiddenTypes === null ? 'Hidden types could not be read. Events have not been loaded.'
                : 'Could not refresh the event list.';
            status(line, message + reason, 'error');
            retry.hidden = false;
        }
    };
    retry.addEventListener('click', () => { if (!live && !retry.hidden) load(); });

    // Monitoring is local to this visit. Keep the ordinary page and its Undo offer intact.
    const edits = root.querySelector('.roleplay-edit-bar');
    const toggle = h('button', {type: 'button', text: 'Auto refresh', disabled: true});
    const pause = h('button', {type: 'button', text: 'Pause', hidden: true});
    const badge = h('span', {class: 'synth-pill', hidden: true});
    const updated = h('span', {class: 'synth-muted'});
    const note = h('span', {class: 'synth-muted', hidden: true,
        text: 'Newest 50 every 5 seconds. You may miss events when more than 50 arrive. Stop to edit.'});
    edits.before(h('div', {class: 'synth-toolbar'}, toggle, badge, note, updated), pause);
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
        badge.textContent = 'Paused';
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
        pause.hidden = badge.hidden = note.hidden = !live;
        toggle.textContent = live ? 'Stop' : 'Auto refresh';
        pause.textContent = 'Pause';
        badge.textContent = 'Live';
        updated.textContent = '';
        hiddenTypes = null;
        retireRows();
    };
    const changed = () => form.elements.q.value.trim() !== state.q || typeSelect.value !== state.type;
    toggle.addEventListener('click', () => {
        if (toggle.disabled || writing || suspended || signal.aborted || document.hidden || recentDialog.open || hiddenDialog.open) return;
        if (!live && changed()) {
            status(line, 'Apply your filters before starting auto refresh.');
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
        if (!paused) return pauseLive('Updates paused. Resume to see the newest events.');
        paused = false;
        badge.textContent = 'Live';
        pause.textContent = 'Pause';
        status(line, 'Refreshing events…');
        poll();
    });
    const filtersChanged = () => {
        if (!live) return;
        pause.disabled = changed();
        pauseLive(pause.disabled ? 'Apply your filters to return to the event list.' : 'Updates paused. Resume when ready.');
    };
    form.addEventListener('input', filtersChanged);
    form.addEventListener('change', filtersChanged);
    form.addEventListener('submit', filtersChanged);
    document.addEventListener('visibilitychange', () => {
        if (live && document.hidden && !paused) pauseLive('Updates paused while away. Resume when ready.');
    }, {signal});
    document.addEventListener('click', event => {
        if (live && event.target.closest('a[href]') && !event.defaultPrevented) {
            pauseLive('Updates paused.');
        }
    }, {signal});
    window.addEventListener('popstate', () => {
        if (live) {
            suspended = true;
            setLive(false);
            window.location.reload();
        }
    }, {signal});
    signal.addEventListener('abort', cancelRead);

    // ---- Writes: delete (chosen rows or the newest N) and undo. ----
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
        if (!window.confirm(`Delete ${what}? You can undo this for 30 days from Recently deleted. Events linked to accepted diaries are kept. Memories and diaries stay unchanged.`)) return;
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

    // ---- Recently deleted ----
    const recentStatus = recentDialog.querySelector('[data-recent-status]');
    const recentList = recentDialog.querySelector('[data-recent-list]');
    let recentRequest = 0;
    let gameUndoPending = false;
    const showRecent = async () => {
        if (gameUndoPending || live) return;
        const request = ++recentRequest;
        recentList.replaceChildren();
        status(recentStatus, 'Loading deletes…');
        try {
            const items = (await api.json(url.edit('/event-edits'), {signal})).items ?? [];
            if (signal.aborted || request !== recentRequest) return;
            status(recentStatus, items.length ? '' : 'No recent deletes to show.');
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
                        status(recentStatus, 'Undo could not be confirmed. Reopen Recently deleted to check the current list.', 'error');
                    });
                }
                return h('li', {},
                    h('div', {class: 'roleplay-recent-head'},
                        h('strong', {text: `${item.event_count} event${item.event_count === 1 ? '' : 's'}`}),
                        h('span', {class: 'synth-muted'}, h('time', {class: 'control-time', datetime: String(item.created_at ?? ''), title: String(item.created_at ?? ''), text: formatLocalTime(item.created_at)}), item.channel ? ' · ' + item.channel : ''),
                        button),
                    h('ul', {class: 'roleplay-recent-preview'}, ...(item.preview ?? []).map(event =>
                        h('li', {}, h('span', {class: 'roleplay-type', text: event.type ?? ''}), ' ', event.text ?? ''))));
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

    // ---- Delete all events: typed words, checked again by the server; not undoable. ----
    root.querySelector('[data-delete-all]').addEventListener('click', async () => {
        if (writing || live || suspended || signal.aborted) return;
        const words = 'DELETE ALL EVENTS';
        const confirmed = await openTypedConfirm({
            title: 'Delete all events?',
            description: 'This deletes every Event Log line and cannot be undone. Memories and diaries already made from them stay.',
            word: words,
            okLabel: 'Delete All Events',
        });
        if (!confirmed) return;
        try {
            const result = await edit({action: 'delete_all', confirm: words});
            undoBar.hidden = true;
            toast(`Deleted ${result.deleted} events.`);
            await load('Delete all confirmed. ');
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The events could not be deleted.', {kind: 'error'});
        }
    });

    // ---- Hidden types, saved on the server ----
    const hiddenList = hiddenDialog.querySelector('[data-hidden-list]');
    const hiddenStatus = hiddenDialog.querySelector('[data-hidden-status]');
    const showHiddenCount = () => { hiddenButton.textContent = hiddenTypes.length ? `Hidden types (${hiddenTypes.length})` : 'Hidden types'; };
    hiddenButton.addEventListener('click', () => {
        if (live) return;
        const visible = Array.from(rows.querySelectorAll('.roleplay-type'), tag => tag.textContent).filter(Boolean);
        const names = [...new Set([...typeNames, ...hiddenTypes, ...visible])].sort();
        hiddenDialog.querySelector('[data-show-all]').hidden = !names.length;
        status(hiddenStatus, names.length ? '' : 'No event types are recorded yet.');
        hiddenList.replaceChildren(...names.map(name => h('label', {class: 'control-inline'},
            h('input', {type: 'checkbox', value: name, checked: hiddenTypes.includes(name)}), ' ', h('span', {class: 'roleplay-type', text: name}))));
        hiddenDialog.showModal();
    });
    hiddenDialog.querySelector('[data-show-all]').addEventListener('click', () => {
        hiddenList.querySelectorAll('input:checked').forEach(box => { box.checked = false; });
    });
    hiddenDialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => hiddenDialog.close()));
    hiddenDialog.querySelector('[data-hidden-form]').addEventListener('submit', async event => {
        event.preventDefault();
        if (writing || live || suspended || signal.aborted) return;
        const types = [...hiddenList.querySelectorAll('input:checked')].map(box => box.value);
        try {
            const saved = (await edit({action: 'hidden_types', types})).hidden_types;
            if (!Array.isArray(saved) || !saved.every(type => typeof type === 'string')) {
                hiddenTypes = null;
                hiddenDialog.close();
                await load('Hidden types update acknowledged. ');
                return;
            }
            hiddenTypes = saved;
            showHiddenCount();
            hiddenDialog.close();
            toast(hiddenTypes.length ? `${hiddenTypes.length} type${hiddenTypes.length === 1 ? ' is' : 's are'} hidden.` : 'Every type is shown.');
            await load('Hidden types saved. ');
        } catch (error) {
            if (error?.name !== 'AbortError') status(hiddenStatus, error.message || 'The hidden types could not be saved.', 'error');
        }
    });

    // A cached page can return with different events and preferences. Never restore its edit selection.
    window.addEventListener('pagehide', event => {
        if (!event.persisted) return;
        suspended = true;
        if (live) setLive(false);
        ++generation;
        ++recentRequest;
        retireRows();
        recentDialog.close();
        hiddenDialog.close();
    }, {signal});
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        suspended = false;
        holdUndo(Boolean(flight));
        hiddenTypes = null;
        if (!flight) load();
    }, {signal});

    loadTypes();
    load();
});
