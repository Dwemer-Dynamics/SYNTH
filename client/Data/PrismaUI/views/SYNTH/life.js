// The host owns actor slots and the revision cursor for each opening.
function createLifeReader(byId, send, menu, close, dashboard) {
    'use strict';
    const panel = byId('life-panel'), body = byId('life-body'), list = byId('life-list');
    const roster = byId('life-roster'), history = byId('life-history'), actor = byId('life-actor');
    const refresh = byId('life-refresh'), retry = byId('life-retry'), older = byId('life-older');
    const status = byId('life-status'), back = byId('life-back');
    const summary = byId('life-summary').querySelector('span'), server = byId('life-server');
    let pending = 0, slot = 0, page = 0, selectedForm = '', restoreRow = false;

    let displayed;

    function clear() {
        displayed = undefined;
        panel.hidden = true;
        server.hidden = true;
        list.replaceChildren();
        actor.replaceChildren();
        summary.textContent = status.textContent = selectedForm = '';
        pending = slot = page = 0;
        restoreRow = false;
    }

    // Keep only same-roster refreshes and confirmed earlier pages visible during a read.
    function read(direction) {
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
        summary.textContent = slot ? 'Recent history · ' + actor.value + ' · Up to 100 entries' : 'Enrolled NPCs';
        status.textContent = 'Loading…';
        server.textContent = slot ? 'Open history on server' : 'Open on server';
        server.title = slot ? "Close this page and open the server's History" :
            "Close this page and open the server's Background Life page";
        pending = send(direction, slot, displayed?.roster);
    }

    function latest() { read(slot ? 'latest' : 'roster'); }

    function selectActor(index) {
        actor.selectedIndex = index;
        selectedForm = actor.value;
        slot = index + 1;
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
        clear();
        menu();
        send('back');
    };
    server.onclick = event => {
        if (event.isTrusted && document.hasFocus() && !panel.hidden && !server.hidden)
            dashboard(slot ? 'serverLifeHistory' : 'serverLife');
    };
    byId('life-close').onclick = close;
    refresh.onclick = retry.onclick = latest;
    older.onclick = () => {
        if (!pending && !older.hidden) read('older');
    };

    // These reasons describe enrollment at the time it happened, not current NPC behavior.
    const reasons = new Map([
        ['manual', 'Manual'],
        ['companion', 'Automatic · Companion observed'],
        ['met', 'Automatic · Chat threshold reached']
    ]);

    function renderRoster(rows, binding) {
        displayed = binding;
        history.onclick = () => {
            if (displayed === binding && !slot && !pending && actor.length) selectActor(actor.selectedIndex);
        };
        actor.onchange = () => {
            if (displayed === binding && slot && actor.selectedIndex >= 0) selectActor(actor.selectedIndex);
        };
        list.replaceChildren();
        actor.replaceChildren();
        history.disabled = !rows.length;
        status.textContent = rows.length ? '' : 'No NPCs enrolled.';
        byId('life-columns').hidden = !rows.length;
        for (const [index, row] of rows.entries()) {
            actor.add(new Option(row.name + ' · ' + row.form, row.form));
            if (row.form === selectedForm) actor.selectedIndex = index;
            const line = document.createElement('div'), name = document.createElement('strong');
            const form = document.createElement('span'), button = document.createElement('button');
            name.textContent = row.name;
            if (row.membership === 'enrolled' && (row.enrollmentReason === null || reasons.has(row.enrollmentReason))) {
                const membership = document.createElement('small');
                const reason = reasons.get(row.enrollmentReason);
                membership.textContent = reason ? 'Enrolled · ' + reason : 'Enrolled';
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
                state.textContent = 'Combat at snapshot: ' + (row.snapshot.inCombat ? 'Yes' : 'No');
                button.setAttribute('aria-describedby', state.id);
                line.append(state);
            }
            line.append(button);
            list.append(line);
        }
    }

    function appendEntry(row) {
        const item = document.createElement('article'), kind = document.createElement('span');
        const date = document.createElement('time'), title = document.createElement('strong');
        const text = document.createElement('p');
        kind.textContent = row.kind;
        date.textContent = row.date;
        title.textContent = row.title;
        text.textContent = row.text;
        item.append(kind, date, title, text);
        list.append(item);
    }

    function receive(data) {
        if (panel.hidden || !pending || pending !== data.request || slot !== data.slot) return;
        pending = 0;
        list.inert = false;
        older.hidden = true;
        older.disabled = false;
        // An accepted page consumes the native cursor. Never infer identity from matching text.
        const size = Array.isArray(data.rows) ? data.rows.length : -1;
        const invalid = slot ? data.pageIndex !== page || page > 9 || size > 10 ||
            (page > 0 && !size) || (data.more && (page === 9 || size !== 10)) : size > 200;
        if (!data.ok || size < 0 || invalid) {
            list.replaceChildren();
            byId('life-columns').hidden = true;
            if (!slot) actor.replaceChildren();
            status.textContent = 'Could not load Background Life. Refresh the roster if enrollment changed.';
            retry.hidden = false;
            return;
        }
        if (!slot) {
            renderRoster(data.rows, {roster: data.roster});
            if (restoreRow && document.activeElement === roster && actor.value === selectedForm)
                list.children[actor.selectedIndex]?.querySelector('button').focus();
            restoreRow = false;
            return;
        }
        data.rows.forEach(appendEntry);
        page++;
        const count = list.childElementCount;
        status.textContent = count ? count + (count === 1 ? ' entry' : ' entries') + ', newest first' : 'No history yet.';
        older.hidden = !data.more;
    }

    // Reflow after a scale change can move a focused row or Load more outside the scrollport.
    if (window.ResizeObserver) new ResizeObserver(() => {
        const focused = document.activeElement;
        if (body.contains(focused) && focused !== body) focused.scrollIntoView({block: 'nearest'});
    }).observe(list);

    function key(event) {
        if (event.key === 'Escape') {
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

    return {open(granted) { clear(); panel.hidden = false; server.hidden = !granted; latest(); roster.focus(); }, clear, receive, key, active: () => !panel.hidden};
}
