// The host owns actor slots and the revision cursor for each opening.
function createLifeReader(byId, send, menu, close, dashboard) {
    'use strict';
    const panel = byId('life-panel'), body = byId('life-body'), list = byId('life-list');
    const roster = byId('life-roster'), history = byId('life-history'), actor = byId('life-actor');
    const refresh = byId('life-refresh'), retry = byId('life-retry'), older = byId('life-older');
    const status = byId('life-status'), back = byId('life-back');
    const summary = byId('life-summary').querySelector('span'), server = byId('life-server');
    let pending = 0, slot = 0, page = 0, selectedForm = '', restoreRow = false;

    const target = byId('home-target'), tabs = roster.parentElement, content = byId('life-content');
    let displayed, home, fromWheel, profile;

    function clear() {
        window.synthDropdown?.close(false);
        displayed = home = undefined;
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
        pending = slot = page = 0;
        restoreRow = false;
        older.textContent = 'Load More';
    }

    // Keep only same-roster refreshes and confirmed earlier pages visible during a read.
    function read(direction) {
        if (panel.hidden || (home && !home.read)) return;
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
            for (const state of list.querySelectorAll('.life-state')) {
                state.nextElementSibling.removeAttribute('aria-describedby');
                state.remove();
            }
        }
        list.inert = keepRoster;
        byId('life-columns').hidden = !keepRoster;
        history.disabled = !slot;
        actor.hidden = actor.labels[0].hidden = !slot;
        for (const tab of [roster, history]) {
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
            ' · Up to 100 entries' : home ? 'Enrolled NPCs' : '';
        if (!append) status.textContent = 'Loading...';
        if (!home) {
            server.textContent = 'Open On Server';
            server.title = slot ? "Close this page and open the server's History" :
                "Close this page and open the server's Background Life page";
        }
        // Posting can synchronously clear the reader on disconnect.
        const ticket = send(direction, slot, displayed?.roster);
        if (!panel.hidden) pending = ticket;
    }

    function latest() { read(slot ? 'latest' : 'roster'); }

    function selectActor(index) {
        actor.selectedIndex = index;
        selectedForm = actor.value;
        slot = index + 1;
        history.disabled = false;
        if (document.activeElement !== actor) history.focus();
        latest();
    }

    roster.onclick = () => {
        if (!slot) return;
        slot = 0;
        actor.replaceChildren();
        roster.focus();
        latest();
    };
    back.onclick = () => {
        if (panel.hidden) return;
        const wasHome = !!home, wasWheel = fromWheel, owned = !home || home.read;
        clear();
        menu(wasHome, wasWheel);
        if (owned) send('back');
    };
    server.onclick = event => {
        if (!event.isTrusted || !document.hasFocus() || panel.hidden || server.hidden) return;
        if (home) {
            // A second pointer click may land where the launcher used to be.
            const first = home.click;
            if (document.activeElement !== server || event.detail > 1 ||
                (event.detail && first.detail && event.timeStamp - first.timeStamp < 800 &&
                    Math.hypot(event.clientX - first.clientX, event.clientY - first.clientY) < 12)) return;
            dashboard('browserHome');
        } else dashboard(slot ? 'serverLifeHistory' : 'serverLife');
    };
    byId('life-close').onclick = close;
    refresh.onclick = retry.onclick = latest;
    older.onclick = () => {
        if (!pending && !older.hidden) read('older');
    };

    // These reasons describe enrollment at the time it happened, not current NPC behavior.
    const reasons = new Map([
        ['manual', 'Added Manually'],
        ['companion', 'Added As Companion'],
        ['met', 'Added After Chatting']
    ]);

    function renderRoster(rows, binding) {
        displayed = binding;
        if (home) summary.textContent = 'Background Life · ' + rows.length + (rows.length === 1 ? ' NPC' : ' NPCs');
        history.onclick = () => {
            if (displayed === binding && !slot && !pending && actor.selectedIndex >= 0) selectActor(actor.selectedIndex);
        };
        actor.onchange = () => {
            if (displayed === binding && slot && actor.selectedIndex >= 0) selectActor(actor.selectedIndex);
        };
        list.replaceChildren();
        actor.replaceChildren();
        history.disabled = !rows.length;
        status.textContent = rows.length ? '' : 'No NPCs enrolled yet.';
        byId('life-columns').hidden = !rows.length;
        // Names alone, as in CHIM 4; the form ID tells apart NPCs that share a name.
        const shared = name => rows.filter(other => other.name === name).length > 1;
        for (const [index, row] of rows.entries()) {
            actor.add(new Option(shared(row.name) ? row.name + ' · ' + row.form : row.name, row.form));
            if (row.form === selectedForm) actor.selectedIndex = index;
            const line = document.createElement('div'), name = document.createElement('strong');
            const form = document.createElement('span'), button = document.createElement('button');
            name.textContent = row.name;
            if (row.membership === 'enrolled' && (row.enrollmentReason === null || reasons.has(row.enrollmentReason))) {
                const membership = document.createElement('small');
                const reason = reasons.get(row.enrollmentReason);
                membership.textContent = reason || 'Enrolled';
                name.append(membership);
            }
            form.textContent = row.form;
            button.textContent = 'History';
            button.setAttribute('aria-label', 'History for ' + actor.options[index].text);
            button.onclick = () => {
                if (displayed === binding && !pending && list.contains(button)) selectActor(index);
            };
            line.append(name, form);
            if (row.membership === 'enrolled' && typeof row.snapshot?.inCombat === 'boolean') {
                const state = document.createElement('span');
                state.className = 'life-state';
                state.id = 'life-state-' + index;
                state.textContent = row.snapshot.inCombat ? 'In Combat' : 'Not In Combat';
                state.title = 'At the last snapshot';
                button.setAttribute('aria-describedby', state.id);
                line.append(state);
            }
            line.append(button);
            list.append(line);
        }
    }

    // CHIM 4 entry labels; other server kinds read with a capital first letter.
    const kinds = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move',
        conversation: 'Conversation', meeting: 'Meeting', inception: 'Start'};

    function appendEntry(row) {
        const item = document.createElement('article'), kind = document.createElement('span');
        const date = document.createElement('time'), title = document.createElement('strong');
        const text = document.createElement('p');
        kind.textContent = kinds[row.kind] || row.kind.charAt(0).toUpperCase() + row.kind.slice(1);
        date.textContent = row.date || 'Unknown time';
        title.textContent = row.title;
        text.textContent = row.text;
        item.append(kind, date, title, text);
        list.append(item);
    }

    function receive(data) {
        if (panel.hidden || !pending || pending !== data.request || slot !== data.slot) return;
        const ticket = pending;
        pending = 0;
        list.inert = false;
        older.hidden = true;
        older.disabled = false;
        older.textContent = 'Load More';
        // An accepted page consumes the native cursor. Never infer identity from matching text.
        const size = Array.isArray(data.rows) ? data.rows.length : -1;
        const invalid = slot ? data.pageIndex !== page || page > 9 || size > 10 ||
            (page > 0 && !size) || (data.more && (page === 9 || size !== 10)) : size > 200;
        // The wheel hint belongs only to this successful, complete roster ticket.
        const invalidWheel = fromWheel && !slot && (data.ok !== true || data.more !== false ||
            data.roster !== data.opening + '/' + ticket);
        const invalidRoster = (home || fromWheel) && !slot && (data.pageIndex !== 0 || data.more ||
            (size > 0 && (typeof data.roster !== 'string' || !data.roster)));
        if (!data.ok || size < 0 || invalid || invalidRoster || invalidWheel) {
            if (fromWheel) restoreRow = false;
            list.replaceChildren();
            byId('life-columns').hidden = true;
            if (!slot) actor.replaceChildren();
            status.textContent = 'Could not load Background Life. Load the save again, then press Refresh.';
            retry.hidden = false;
            return;
        }
        if (!slot) {
            renderRoster(data.rows, {roster: data.roster});
            if (restoreRow && document.activeElement === roster && actor.value === selectedForm)
                list.children[actor.selectedIndex]?.querySelector('button').focus();
            if (fromWheel && Number.isInteger(data.wheelSlot) && data.wheelSlot > 0 && data.wheelSlot <= size) {
                const index = data.wheelSlot - 1, line = list.children[index];
                line.classList.add('wheel-match');
                target.textContent = 'Selected NPC · ' + actor.options[index].text;
                target.hidden = false;
                // Keep explicit History return focus and never pull focus back from other controls.
                if (!restoreRow || actor.value !== selectedForm) {
                    actor.selectedIndex = index;
                    if ([roster, refresh].includes(document.activeElement)) {
                        line.querySelector('button').focus({preventScroll: true});
                        line.scrollIntoView({block: 'nearest'});
                    }
                }
            } else if (fromWheel && (!restoreRow || actor.value !== selectedForm)) {
                // Without a match, require a deliberate row choice instead of defaulting to row one.
                actor.selectedIndex = -1;
                history.disabled = true;
            }
            restoreRow = false;
            return;
        }
        data.rows.forEach(appendEntry);
        page++;
        const count = list.childElementCount;
        status.textContent = count ? count + (count === 1 ? ' entry' : ' entries') + ', newest first' :
            (actor.options[actor.selectedIndex]?.text || 'This NPC') + ' has no Background Life entries yet.';
        older.hidden = !data.more;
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
            if (!event.repeat) {
                restoreRow = !!slot;
                (slot ? roster : back).click();
            }
        } else if ((event.target === roster || event.target === history) &&
            ['ArrowLeft', 'ArrowRight'].includes(event.key)) {
            event.preventDefault();
            (slot ? roster : history).click();
        } else if (event.key === 'Tab') {
            event.preventDefault();
            const items = [...panel.querySelectorAll('button, select, [tabindex]')].filter(item =>
                item.tabIndex >= 0 && !item.disabled && !item.closest('[hidden], [inert]'));
            const index = items.indexOf(document.activeElement);
            items[(index + items.length + (event.shiftKey ? -1 : 1)) % items.length].focus();
        } else if (event.repeat && ['Enter', ' '].includes(event.key)) event.preventDefault();
    }

    // Both presentations use one native cursor. Home may have only the external grant.
    function open(granted, context, wheelEntry = false, openProfile) {
        clear();
        home = context;
        fromWheel = wheelEntry;
        if (fromWheel && !home && openProfile) {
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
        byId('life-title').textContent = home ? 'Server Home' : 'Background Life';
        const closeBtn = byId('life-close');
        closeBtn.textContent = '×';
        closeBtn.setAttribute('aria-label', home ? 'Close Server Home' : 'Close Background Life');
        closeBtn.title = 'Close (Esc)';
        back.textContent = home || fromWheel ? 'Back' : 'Menu';
        tabs.hidden = refresh.hidden = content.hidden = !!home && !home.read;
        if (home) {
            panel.classList.add('home');
            target.hidden = false;
            target.textContent = 'Target · ' + home.name;
            server.textContent = 'Open Full Dashboard In Browser';
            server.title = 'Close this menu and open Server Home in your browser';
            back.focus();
            if (!home.read) {
                summary.textContent = 'Background Life unavailable. Reopen the menu to try again.';
                return;
            }
        }
        latest();
        if (!context) roster.focus();
    }

    // Drop local observations if focus is lost before native retirement.
    window.addEventListener('blur', () => { if (home || fromWheel) back.click(); });
    return {open, clear, receive, key, active: () => !panel.hidden};
}
