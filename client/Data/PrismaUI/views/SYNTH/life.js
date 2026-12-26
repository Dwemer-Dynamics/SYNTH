// The host owns actor slots and the revision cursor for each opening. act posts one row action and returns its ticket;
// readMap asks for the Map tab's places and NPC points and returns its ticket; buildMapTiles starts terrain tile extraction.
function createLifeReader(byId, send, menu, close, dashboard, act, readMap, buildMapTiles) {
    'use strict';
    function readPref(key, fallback = null) {
        try {
            const value = window.localStorage.getItem(key);
            return value === null ? fallback : value;
        } catch {
            return fallback;
        }
    }
    function writePref(key, value) {
        try {
            window.localStorage.setItem(key, String(value));
        } catch {
            // Storage unavailable or denied; preference is not persisted.
        }
    }
    const panel = byId('life-panel'), body = byId('life-body'), list = byId('life-list');
    const roster = byId('life-roster'), history = byId('life-history'), actor = byId('life-actor');
    const refresh = byId('life-refresh'), retry = byId('life-retry'), older = byId('life-older');
    const status = byId('life-status'), back = byId('life-back'), truncatedNotice = byId('life-truncated');
    const summary = byId('life-summary').querySelector('span'), server = byId('life-server');
    const SILHOUETTE = '<svg viewBox="0 0 44 44"><path d="M22 7a9 9 0 1 1 0 18 9 9 0 1 1 0-18z M5 44q1-16 17-16t17 16z"/></svg>';
    const HISTORY_LIMIT = 200;
    let pending = 0, slot = 0, page = 0, selectedForm = '', restoreRow = false;

    const target = byId('home-target'), tabs = roster.parentElement, content = byId('life-content');
    const bar = byId('life-bar'), targetLine = byId('life-target'), enrol = byId('life-enrol');
    const writeStatus = byId('life-write-status');
    let displayed, fromWheel, profile;
    // The roster as shown, the menu's NPC, the one pending row action, an open Remove question and per-NPC Run notes.
    let shown = [], wheelIndex = -1, targetName = '', targetKnown = false, targetEnrolled = false, writing = null;
    // proven: the server answered that the menu's NPC is enrolled, for hosts that cannot mark its row.
    let confirming = '', refocus = null, proven = false;
    const notes = new Map();
    // The Map tab (CHIM 4's Background Life map): shown instead of the roster or History, with its own pending read. A pin
    // or list entry opens its NPC's roster row (mapRow) or History.
    const mapTab = byId('life-map-tab'), mapPanel = byId('life-map'), mapStatus = byId('life-map-status');
    // readSlot: the slot of the last native read, which the server button opens on the dashboard.
    let onMap = false, mapPending = 0, mapRow = '', lifeGranted = false, readSlot = 0, mapPollTimer = 0;
    let restoreSavedTab = false;
    function stopMapPoll() {
        if (mapPollTimer) {
            clearTimeout(mapPollTimer);
            mapPollTimer = 0;
        }
    }
    const mapView = window.SynthLifeMap && mapTab && mapPanel ? window.SynthLifeMap.create(byId('life-map-view'), {
        onOpen: form => {
            if (!onMap || pending) return;
            mapRow = form;
            showRoster();
        },
        onHistory: form => {
            const index = shown.findIndex(row => row.form === form);
            if (!onMap || pending || index < 0 || !displayed || index >= actor.length) return;
            selectActor(index, true);
        },
        onBuildTiles: () => {
            if (!onMap || panel.hidden || pending || writing) return;
            if (typeof buildMapTiles === 'function') buildMapTiles();
            else showMap();
            stopMapPoll();
            mapPollTimer = setTimeout(() => {
                mapPollTimer = 0;
                if (onMap && !panel.hidden && !mapPending && !pending && !writing) showMap();
            }, 3000);
        }
    }) : null;

    function clear() {
        window.synthDropdown?.close(false);
        displayed = undefined;
        fromWheel = false;
        profile?.remove();
        profile = undefined;
        target.textContent = '';
        target.hidden = true;
        panel.classList.remove('home');
        panel.hidden = true;
        server.hidden = true;
        list.replaceChildren();
        actor.replaceChildren();
        summary.textContent = status.textContent = selectedForm = '';
        if (truncatedNotice) truncatedNotice.hidden = true;
        bar.hidden = true;
        writeStatus.textContent = targetName = confirming = '';
        shown = [];
        wheelIndex = -1;
        targetKnown = targetEnrolled = false;
        writing = refocus = null;
        proven = false;
        notes.clear();
        pending = slot = page = 0;
        restoreRow = false;
        restoreSavedTab = false;
        older.textContent = 'Load More';
        leaveMap();
        mapRow = '';
        mapView?.clear();
        if (mapTab) mapTab.hidden = mapTab.disabled = true;
    }

    // Puts the roster or History panel back in place of the map; a map answer still on its way is dropped.
    function leaveMap() {
        stopMapPoll();
        onMap = false;
        mapPending = 0;
        if (!mapPanel) return;
        mapPanel.hidden = true;
        content.hidden = false;
        mapStatus.textContent = '';
    }

    // The Map tab: the roster rows already read, with the server's places and NPC points read again each time it opens
    // or Refresh is pressed there.
    function showMap(persist = false) {
        if (!mapView || panel.hidden || pending || !displayed || writing) return;
        if (persist) writePref('synth_life_tab', 'map');
        window.synthDropdown?.close(false);
        if (!onMap) {
            onMap = true;
            mapRow = '';
            slot = 0;
            confirming = '';
            content.hidden = true;
            mapPanel.hidden = false;
            // The dashboard button opens what the last native read showed, so it stays only after a roster read.
            server.hidden = !lifeGranted || readSlot !== 0;
            server.title = "Close this page and open the server's Background Life page";
            for (const tab of [roster, mapTab, history]) {
                const active = tab === mapTab;
                tab.setAttribute('aria-selected', String(active));
                tab.tabIndex = active ? 0 : -1;
            }
            history.disabled = !shown.length || actor.selectedIndex < 0;
            // As in CHIM 4, the map has no summary line; the list beside it counts the NPCs not drawn.
            summary.textContent = '';
            mapView.show();
        }
        mapStatus.textContent = 'Loading map...';
        const ticket = readMap();
        if (onMap && !panel.hidden) mapPending = ticket || 0;
        if (!mapPending) mapStatus.textContent = 'Could not load the map. Press Refresh to try again.';
    }

    // Back to the roster from the map, reading it again; a row the map opened is marked and focused.
    function showRoster() {
        leaveMap();
        server.hidden = !lifeGranted;
        slot = 0;
        actor.replaceChildren();
        roster.focus();
        latest();
    }

    // Draws the map from one answer, against the roster rows shown. Only the answer to the pending read counts.
    function receiveMap(data) {
        if (!onMap || panel.hidden || !mapPending || data.request !== mapPending) return;
        mapPending = 0;
        const valid = data.ok === true && Array.isArray(data.maps) && Array.isArray(data.places) && Array.isArray(data.npcs);
        if (!valid) {
            mapStatus.textContent = 'Could not load the map. Load the save again, then press Refresh.';
            return;
        }
        mapStatus.textContent = data.maps.length ? '' : 'No map yet. The server has no maps for this game.';
        mapView.set(data, shown.map(row => ({id: row.form, name: row.name, state: ['travel', 'stay', 'own'].includes(row.state) ? row.state : 'own',
            doing: typeof row.doing === 'string' ? row.doing : '', place: row.place || null, seen: row.seen || null})));
        // While a background tile build is running, poll periodically so newly built tiles appear live on the map.
        stopMapPoll();
        if (onMap && !panel.hidden && mapView.state().buildRunning) {
            mapPollTimer = setTimeout(() => {
                mapPollTimer = 0;
                if (onMap && !panel.hidden && !mapPending && !pending && !writing) showMap();
            }, 3000);
        }
    }

    // Live mapTilesState updates from native: updates the map toolbar progress/status and reloads index.js when ready grows.
    function receiveMapTiles(data) {
        if (!mapView || !data || typeof data.running !== 'boolean') return;
        mapView.setBuildProgress(data);
        if (!onMap || panel.hidden) return;
        if (!data.running) {
            stopMapPoll();
        } else if (!mapPollTimer) {
            mapPollTimer = setTimeout(() => {
                mapPollTimer = 0;
                if (onMap && !panel.hidden && !mapPending && !pending && !writing && mapView.state().buildRunning) showMap();
            }, 5000);
        }
    }

    // Keep only same-roster refreshes and confirmed earlier pages visible during a read.
    function read(direction) {
        if (panel.hidden) return;
        if (onMap) {
            leaveMap();
            server.hidden = !lifeGranted;
        }
        if (fromWheel) {
            target.hidden = true;
            target.textContent = '';
            list.querySelector('.wheel-match')?.classList.remove('wheel-match');
            if (!slot && !restoreRow) selectedForm = '';
        }
        if (!slot) displayed = undefined;
        const append = direction === 'older';
        const keepRoster = !slot && actor.length > 0;
        if (!append && !keepRoster) {
            list.replaceChildren();
            body.scrollTop = 0;
        }
        if (!append) page = 0;
        // Discard observations immediately while the previous roster is inert.
        if (keepRoster) {
            for (const state of list.querySelectorAll('.life-state')) state.remove();
        }
        list.inert = keepRoster;
        confirming = '';
        bar.hidden = !!slot;
        if (truncatedNotice && slot) truncatedNotice.hidden = true;
        byId('life-columns').hidden = !keepRoster;
        history.disabled = !slot;
        actor.hidden = actor.labels[0].hidden = !slot;
        if (mapTab) mapTab.disabled = true;
        for (const tab of [roster, mapTab, history].filter(Boolean)) {
            const active = tab === (slot ? history : roster);
            tab.setAttribute('aria-selected', String(active));
            tab.tabIndex = active ? 0 : -1;
            if (active) byId('life-content').setAttribute('aria-labelledby', tab.id);
        }
        if (retry === document.activeElement) refresh.focus();
        if (older === document.activeElement) body.focus({preventScroll: true});
        retry.hidden = true;
        older.hidden = !append;
        older.disabled = append;
        // Load More shows the wait itself, so the entry count above stays.
        if (append) older.textContent = 'Loading...';
        summary.textContent = slot ? 'Recent history · ' + (actor.options[actor.selectedIndex]?.text || 'This NPC') +
            ' · Up to ' + HISTORY_LIMIT + ' entries' : '';
        if (!append) status.textContent = 'Loading...';
        renderTarget();
        server.textContent = 'Open On Server';
        server.title = slot ? "Close this page and open the server's History" :
            "Close this page and open the server's Background Life page";
        // Posting can synchronously clear the reader on disconnect.
        readSlot = slot;
        const ticket = send(direction, slot, displayed?.roster);
        if (!panel.hidden) pending = ticket;
    }

    function latest() { read(slot ? 'latest' : 'roster'); }

    function selectActor(index, persist = false) {
        if (persist) writePref('synth_life_tab', 'history');
        actor.selectedIndex = index;
        selectedForm = actor.value;
        slot = index + 1;
        history.disabled = false;
        if (document.activeElement !== actor) history.focus();
        latest();
    }

    function goToRoster(persist = false) {
        if (persist) writePref('synth_life_tab', 'roster');
        if (onMap) {
            showRoster();
            return;
        }
        if (!slot) return;
        slot = 0;
        actor.replaceChildren();
        roster.focus();
        latest();
    }

    roster.onclick = () => goToRoster(true);
    back.onclick = () => {
        if (panel.hidden) return;
        const wasWheel = fromWheel;
        clear();
        menu(wasWheel);
        send('back');
    };
    server.onclick = event => {
        if (!event.isTrusted || !document.hasFocus() || panel.hidden || server.hidden) return;
        dashboard(slot ? 'serverLifeHistory' : 'serverLife');
    };
    byId('life-close').onclick = close;
    enrol.onclick = () => {
        if (!enrol.hidden && !enrol.disabled && !slot) startWrite('enrol', 0, null);
    };
    refresh.onclick = () => onMap ? showMap() : latest();
    retry.onclick = latest;
    if (mapTab) mapTab.onclick = () => {
        if (!onMap) showMap(true);
    };
    older.onclick = () => {
        if (!pending && !older.hidden) read('older');
    };

    // These reasons describe enrollment at the time it happened, not current NPC behavior.
    const reasons = new Map([
        ['manual', 'Added Manually'],
        ['companion', 'Added As Companion'],
        ['met', 'Added After Chatting']
    ]);
    const states = {travel: 'Travelling', stay: 'Staying', own: 'Own Routine'};

    // CHIM 4's words for each row action outcome. An unclear answer never claims a refusal.
    const outcomes = {
        run: {queued: 'Queued. Runs at the next update.', already_pending: 'Already queued. Runs at the next update.',
            not_on_roster: 'No longer on the Background Life roster.',
            life_disabled: 'Background Life inner life is off on the server.',
            no_game_time: 'The server has no game time for this save yet. Play a little first.',
            refused: 'The server refused the request.'},
        remove: {removed: 'Saved. Reading the roster again...', not_on_roster: 'No longer on the Background Life roster.',
            refused: 'The server refused the change.'},
        enrol: {enrolled: 'Saved. Reading the roster again...', already_enrolled: 'Already on the roster. Reading the roster again...',
            full: 'The roster is full. Remove an NPC or raise Background Life: Roster Size.',
            unknown_npc: "The server doesn't know this NPC yet. Talk to them once, then try again.",
            refused: 'The server refused the change.'}
    };
    const reread = ['queued', 'already_pending', 'not_on_roster', 'removed', 'enrolled', 'already_enrolled'];

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    // The menu's NPC: on the roster, or Enrol once a roster read has shown it is not.
    function renderTarget() {
        targetLine.textContent = '';
        enrol.hidden = true;
        if (!targetName) {
            targetLine.textContent = 'To enrol an NPC, look at them, then open this page.';
            return;
        }
        targetLine.append(fromWheel ? 'Selected NPC: ' : 'Target: ', element('strong', '', targetName));
        if (!targetKnown) return;
        if (targetEnrolled) {
            targetLine.append(' (on the roster)');
            return;
        }
        enrol.hidden = false;
        enrol.disabled = !!writing || !!pending;
        enrol.textContent = 'Enrol ' + targetName;
    }

    function focusRow(form, selector) {
        const line = [...list.children].find(item => item.dataset.form === form);
        const button = line?.querySelector(selector);
        if (button && !button.disabled) button.focus({preventScroll: true});
        else line?.querySelector('.life-open')?.focus({preventScroll: true});
    }

    // Remove asks once, inside the row; Cancel or Escape puts the buttons back.
    function askRemove(cell, row, index) {
        confirming = row.form;
        cell.replaceChildren();
        cell.classList.add('is-confirming');
        const yes = element('button', 'life-danger', 'Remove'), no = element('button', '', 'Cancel');
        yes.onclick = () => startWrite('remove', index + 1, row);
        no.onclick = () => {
            confirming = '';
            drawRows();
            focusRow(row.form, '.life-remove');
        };
        cell.append(element('span', 'life-confirm', 'Remove ' + row.name + '?'), yes, no);
        no.focus();
    }

    function startWrite(kind, index, row) {
        if (panel.hidden || writing || pending || (kind !== 'enrol' && !displayed)) return;
        const ticket = act(kind, index, displayed?.roster);
        if (panel.hidden || !ticket) return;
        writing = {ticket, kind, form: row?.form || '', name: row?.name || targetName};
        confirming = '';
        if (kind === 'run') notes.delete(row.form);
        writeStatus.textContent = kind === 'enrol' ? 'Enrolling ' + targetName + '...' :
            kind === 'remove' ? 'Removing ' + row.name + '...' : '';
        drawRows();
        renderTarget();
        if (row) focusRow(row.form, kind === 'run' ? '.life-run' : '.life-remove');
    }

    // Accept only the answer to the pending action, then read the roster again when it changed.
    function receiveWrite(data) {
        if (panel.hidden || !writing || data.request !== writing.ticket || data.act !== writing.kind) return;
        const done = writing;
        writing = null;
        const message = outcomes[done.kind][data.outcome] || (data.outcome === 'not_sent' ? 'Not sent. Refresh and try again.' :
            'No clear answer from the server. Refresh to see whether it ' + (done.kind === 'run' ? 'was queued.' : 'changed.'));
        const hadFocus = list.contains(document.activeElement);
        if (done.kind === 'run') {
            notes.set(done.form, {message, refused: !['queued', 'already_pending'].includes(data.outcome)});
            writeStatus.textContent = '';
        } else writeStatus.textContent = message;
        // The server proved the NPC is enrolled even when the host could not mark its row.
        if (data.outcome === 'already_enrolled' || data.outcome === 'enrolled') proven = targetEnrolled = true;
        else if (data.outcome === 'removed') proven = false;
        renderTarget();
        // The History tab keeps its entries; the roster note shows when the player returns.
        if (slot) return;
        drawRows();
        refocus = hadFocus || done.kind === 'enrol' ? {form: done.form, selector: done.kind === 'run' ? '.life-run' : '.life-open'} : null;
        if (refocus) focusRow(refocus.form, refocus.selector);
        if (reread.includes(data.outcome)) read('roster');
        else refocus = null;
    }

    function renderRoster(rows, binding) {
        displayed = binding;
        if (mapTab) mapTab.disabled = false;
        shown = rows;
        history.onclick = () => {
            if (displayed === binding && !slot && !pending && actor.selectedIndex >= 0) selectActor(actor.selectedIndex, true);
        };
        actor.onchange = () => {
            if (displayed === binding && slot && actor.selectedIndex >= 0) selectActor(actor.selectedIndex, true);
        };
        actor.replaceChildren();
        history.disabled = !rows.length;
        status.textContent = rows.length ? '' : 'No NPCs yet. Look at an NPC, then press Enrol.';
        byId('life-columns').hidden = !rows.length;
        // Names alone, as in CHIM 4; the form ID tells apart NPCs that share a name.
        const shared = name => rows.filter(other => other.name === name).length > 1;
        for (const [index, row] of rows.entries()) {
            actor.add(new Option(shared(row.name) ? row.name + ' · ' + row.form : row.name, row.form));
            if (row.form === selectedForm) actor.selectedIndex = index;
        }
        drawRows();
    }

    function portraitSrcOf(row) {
        if (typeof row.portrait === 'string' && /^(https?:\/\/|data:image\/)/.test(row.portrait)) return row.portrait;
        if (typeof row.portraitUrl === 'string' && /^(https?:\/\/|data:image\/)/.test(row.portraitUrl)) return row.portraitUrl;
        if (typeof row.portrait_base64 === 'string' && row.portrait_base64.length > 0 && row.portrait_base64.length <= 65536) {
            return 'data:image/jpeg;base64,' + row.portrait_base64;
        }
        return '';
    }

    function liveNow(row) {
        if (row.found === false) return 'Not found in this game';
        if (typeof row.now === 'string' && row.now.trim()) return row.now.trim();
        if (typeof row.currentCell === 'string' && row.currentCell.trim()) return 'Now indoors: ' + row.currentCell.trim();
        if (typeof row.currentWorld === 'string' && row.currentWorld.trim()) return 'Now in ' + row.currentWorld.trim();
        return '';
    }

    // One line per NPC with CHIM 4's columns: NPC (with portrait), Routine, State, Last Seen, Last Run and the row's actions.
    function drawRows() {
        const binding = displayed;
        list.replaceChildren();
        for (const [index, row] of shown.entries()) {
            const line = element('div', index === wheelIndex ? 'wheel-match' : row.form === mapRow ? 'map-match' : '');
            line.dataset.form = row.form;
            const nameCell = element('div', 'life-name');
            const frame = element('span', 'list-portrait');
            frame.setAttribute('aria-hidden', 'true');
            frame.innerHTML = SILHOUETTE;
            const pSrc = portraitSrcOf(row);
            if (pSrc) {
                const img = document.createElement('img');
                img.alt = '';
                img.loading = 'lazy';
                img.onerror = () => img.remove();
                img.src = pSrc;
                frame.append(img);
            }
            const name = element('strong', '', row.name);
            if (row.membership === 'enrolled' && (row.enrollmentReason === null || reasons.has(row.enrollmentReason)))
                name.append(element('small', '', reasons.get(row.enrollmentReason) || 'Enrolled'));
            nameCell.append(frame, name);
            const columns = typeof row.state === 'string';
            const routine = element('span', 'life-cell', columns && row.routine ? row.routine : '—');
            const state = element('span', 'life-cell');
            if (columns) {
                state.append(element('span', 'life-badge life-' + row.state, states[row.state]));
                if (row.doing) state.append(element('small', '', row.doing));
            } else state.textContent = '—';
            if (row.membership === 'enrolled' && row.snapshot?.inCombat === true) {
                const combat = element('small', 'life-state', 'In Combat');
                combat.title = 'At the last snapshot';
                state.append(combat);
            }
            const seen = element('span', 'life-cell');
            if (!columns) seen.textContent = '—';
            else if (row.seen === null) seen.textContent = 'No position yet';
            else {
                seen.append(element('span', '', row.place || 'Unknown place'),
                    element('small', '', (row.seen.date || 'Unknown time') + (row.seen.near ? ' · near the player' : '')));
            }
            const nowText = liveNow(row);
            if (nowText) seen.append(element('small', 'life-now', nowText));
            const run = element('span', 'life-cell');
            if (!columns) run.textContent = '—';
            else if (row.lastRun === null) run.textContent = 'Never';
            else {
                run.append(element('span', '', row.lastRun.status !== 'done' ? 'Failed' : row.lastRun.manual ? 'Done (manual)' : 'Done'),
                    element('small', '', row.lastRun.date || 'Unknown time'));
            }
            const actions = element('span', 'life-actions');
            const buttons = element('span', 'life-action-buttons');
            const open = element('button', 'life-open', 'History');
            open.setAttribute('aria-label', 'History for ' + (actor.options[index]?.text || row.name));
            open.title = 'Show what ' + row.name + ' thought, wrote and did';
            open.onclick = () => {
                if (displayed === binding && !pending && list.contains(open)) selectActor(index, true);
            };
            if (confirming === row.form) {
                line.append(nameCell, routine, state, seen, run, actions);
                list.append(line);
                askRemove(actions, row, index);
                continue;
            }
            const sending = writing?.kind === 'run' && writing.form === row.form;
            const runNow = element('button', 'life-run', sending ? 'Queuing...' : row.runPending ? 'Queued' : 'Run');
            runNow.disabled = !!writing || row.runPending === true;
            runNow.title = row.runPending ? 'A run is already queued. Runs at the next update.' :
                'Queue a Background Life run for ' + row.name + ' now';
            runNow.onclick = () => startWrite('run', index + 1, row);
            const remove = element('button', 'life-remove', 'Remove');
            remove.disabled = !!writing;
            remove.title = 'Take ' + row.name + ' off the Background Life roster';
            remove.onclick = () => {
                if (!writing && !pending && displayed === binding) askRemove(actions, row, index);
            };
            buttons.append(runNow, open, remove);
            actions.append(buttons);
            const note = notes.get(row.form);
            if (note) {
                const text = element('small', 'life-note' + (note.refused ? ' is-refused' : ''), note.message);
                text.setAttribute('role', 'status');
                actions.append(text);
            }
            line.append(nameCell, routine, state, seen, run, actions);
            list.append(line);
        }
    }

    // CHIM 4 entry labels; other server kinds read with a capital first letter.
    const kinds = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move',
        conversation: 'Conversation', meeting: 'Meeting', encounter: 'Encounter', inception: 'Start'};

    function appendEntry(row) {
        const item = document.createElement('article'), kind = document.createElement('span');
        const date = document.createElement('time'), title = document.createElement('strong');
        const text = document.createElement('p');
        kind.textContent = kinds[row.kind] || row.kind.charAt(0).toUpperCase() + row.kind.slice(1);
        date.textContent = row.date || 'Unknown time';
        title.textContent = row.title;
        text.textContent = row.text;
        item.append(kind, date, title, text);
        if (typeof row.note === 'string' && row.note.trim()) {
            item.append(element('small', 'life-entry-note', row.note.trim()));
        }
        list.append(item);
    }

    function receive(data) {
        if (panel.hidden || !pending || pending !== data.request || slot !== data.slot) return;
        const ticket = pending;
        pending = 0;
        list.inert = false;
        if (mapTab) mapTab.disabled = !displayed;
        older.hidden = true;
        older.disabled = false;
        older.textContent = 'Load More';
        // An accepted page consumes the native cursor. Never infer identity from matching text.
        // Support up to 50 entries per page and up to 200 total entries (CHIM 4 parity).
        const size = Array.isArray(data.rows) ? data.rows.length : -1;
        const existingCount = slot ? list.childElementCount : 0;
        const invalid = slot ? data.pageIndex !== page || size > 50 || existingCount + size > HISTORY_LIMIT ||
            (page > 0 && !size) || (data.more && (existingCount + size >= HISTORY_LIMIT || !size)) : size > 200;
        // The wheel hint belongs only to this successful, complete roster ticket.
        const invalidWheel = fromWheel && !slot && (data.ok !== true || data.more !== false ||
            data.roster !== data.opening + '/' + ticket);
        const invalidRoster = fromWheel && !slot && (data.pageIndex !== 0 || data.more ||
            (size > 0 && (typeof data.roster !== 'string' || !data.roster)));
        if (!data.ok || size < 0 || invalid || invalidRoster || invalidWheel) {
            if (fromWheel) restoreRow = false;
            if (!slot) {
                shown = [];
                targetKnown = false;
                renderTarget();
            }
            list.replaceChildren();
            byId('life-columns').hidden = true;
            if (!slot) actor.replaceChildren();
            status.textContent = 'Could not load Background Life. Load the save again, then press Refresh.';
            retry.hidden = false;
            return;
        }
        if (!slot) {
            // The host marks the menu's NPC only when its roster row is proven, so a missing mark offers Enrol.
            const matched = Number.isInteger(data.wheelSlot) && data.wheelSlot > 0 && data.wheelSlot <= size;
            wheelIndex = fromWheel && matched ? data.wheelSlot - 1 : -1;
            targetKnown = true;
            targetEnrolled = matched || proven;
            if (truncatedNotice) truncatedNotice.hidden = !(data.truncated === true || size >= 200);
            renderRoster(data.rows, {roster: data.roster});
            renderTarget();
            // Keep the player's place after a row action reread; a removed row falls back to the next one or the tab.
            if (refocus && (!document.activeElement || document.activeElement === document.body || !panel.contains(document.activeElement))) {
                const line = [...list.children].find(item => item.dataset.form === refocus.form);
                if (line) focusRow(refocus.form, refocus.selector);
                else (list.querySelector('.life-open') || (enrol.hidden ? roster : enrol)).focus({preventScroll: true});
            }
            refocus = null;
            // The row a map pin opened: marked until the map opens again, its History button focused once.
            const fromMap = mapRow ? [...list.children].find(item => item.dataset.form === mapRow) : null;
            if (fromMap && document.activeElement === roster) {
                fromMap.querySelector('.life-open')?.focus({preventScroll: true});
                fromMap.scrollIntoView({block: 'nearest'});
            }
            if (restoreRow && document.activeElement === roster && actor.value === selectedForm)
                list.children[actor.selectedIndex]?.querySelector('.life-open').focus();
            if (fromWheel && matched) {
                const index = data.wheelSlot - 1, line = list.children[index];
                // Keep explicit History return focus and never pull focus back from other controls.
                if (!restoreRow || actor.value !== selectedForm) {
                    actor.selectedIndex = index;
                    if ([roster, refresh].includes(document.activeElement)) {
                        line.querySelector('.life-open').focus({preventScroll: true});
                        line.scrollIntoView({block: 'nearest'});
                    }
                }
            } else if (fromWheel && (!restoreRow || actor.value !== selectedForm)) {
                // Without a match, require a deliberate row choice instead of defaulting to row one.
                actor.selectedIndex = -1;
                history.disabled = true;
            }
            restoreRow = false;
            if (restoreSavedTab) {
                restoreSavedTab = false;
                const savedTab = readPref('synth_life_tab', 'roster');
                if (savedTab === 'map' && mapView && mapTab && !mapTab.hidden && !mapTab.disabled) {
                    showMap(false);
                    return;
                }
                if (savedTab === 'history' && !history.disabled && actor.selectedIndex >= 0) {
                    selectActor(actor.selectedIndex, false);
                    return;
                }
            }
            return;
        }
        data.rows.forEach(appendEntry);
        page++;
        const count = list.childElementCount;
        status.textContent = count >= HISTORY_LIMIT
            ? 'Showing the newest ' + HISTORY_LIMIT + '. Press Open On Server for more.'
            : count ? count + (count === 1 ? ' entry' : ' entries') + ', newest first' :
                (actor.options[actor.selectedIndex]?.text || 'This NPC') + ' has no Background Life entries yet.';
        older.hidden = !data.more || count >= HISTORY_LIMIT;
        if (!older.hidden && document.activeElement === body) older.focus({preventScroll: true});
    }

    // Reflow after a scale change can move a focused row or Load more outside the scrollport.
    if (window.ResizeObserver) new ResizeObserver(() => {
        const focused = document.activeElement;
        if (body.contains(focused) && focused !== body) focused.scrollIntoView({block: 'nearest'});
    }).observe(list);

    function key(event) {
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (confirming && !event.repeat) {
                const form = confirming;
                confirming = '';
                drawRows();
                focusRow(form, '.life-remove');
            } else if (!event.repeat) {
                restoreRow = !!slot;
                if (slot || onMap) goToRoster(false);
                else back.click();
            }
        } else if ([roster, history, mapTab].includes(event.target) && event.target &&
            ['ArrowLeft', 'ArrowRight'].includes(event.key)) {
            event.preventDefault();
            // Roster, Map and History in order, skipping a tab that is hidden or disabled.
            const order = [roster, mapTab, history].filter(tab => tab && !tab.hidden && !tab.disabled);
            const at = order.indexOf(slot ? history : onMap ? mapTab : roster);
            const next = order[(at + order.length + (event.key === 'ArrowLeft' ? -1 : 1)) % order.length];
            if (next && next !== order[at]) {
                next.click();
                if (next !== history) next.focus();
            }
        } else if (event.key === 'Tab') {
            event.preventDefault();
            const items = [...panel.querySelectorAll('button, select, [tabindex]')].filter(item =>
                item.tabIndex >= 0 && !item.disabled && !item.closest('[hidden], [inert]'));
            const index = items.indexOf(document.activeElement);
            items[(index + items.length + (event.shiftKey ? -1 : 1)) % items.length].focus();
        } else if (event.repeat && ['Enter', ' '].includes(event.key)) event.preventDefault();
    }

    function open(granted, wheelEntry = false, openProfile, npcName = '') {
        clear();
        restoreSavedTab = true;
        fromWheel = wheelEntry;
        targetName = typeof npcName === 'string' ? npcName : '';
        if (fromWheel && openProfile) {
            const button = document.createElement('button');
            button.id = 'life-profile';
            button.textContent = 'Wheel NPC Profile';
            button.title = 'Manage Background Life for the original wheel NPC, regardless of the History selection.';
            button.onclick = event => {
                if (!event.isTrusted || !document.hasFocus() || panel.hidden || profile !== button) return;
                back.click();
                openProfile();
            };
            profile = button;
            refresh.before(button);
        }
        panel.hidden = false;
        server.hidden = !granted;
        lifeGranted = !!granted;
        if (mapTab) mapTab.hidden = !mapView;
        byId('life-title').textContent = 'Background Life';
        const closeBtn = byId('life-close');
        closeBtn.textContent = '×';
        closeBtn.setAttribute('aria-label', 'Close Background Life');
        closeBtn.title = 'Close (Esc)';
        back.textContent = fromWheel ? 'Back' : 'Menu';
        tabs.hidden = refresh.hidden = content.hidden = false;
        latest();
        roster.focus();
    }

    // Drop local observations if focus is lost before native retirement.
    window.addEventListener('blur', () => { if (fromWheel) back.click(); });
    return {open, clear, receive, receiveWrite, receiveMap, receiveMapTiles, key, active: () => !panel.hidden};
}
