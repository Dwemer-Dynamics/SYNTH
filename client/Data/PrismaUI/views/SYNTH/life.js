// The host owns identity and cursors. Each opening presents only its latest requested page.
function createLifeReader(byId, send, menu, close) {
    'use strict';
    const panel = byId('life-panel'), body = byId('life-body'), list = byId('life-list');
    const back = byId('life-back'), refresh = byId('life-refresh'), retry = byId('life-retry');
    const newer = byId('life-newer'), older = byId('life-older'), status = byId('life-status');
    const actor = byId('life-actor');
    let pending = 0, slot = 0, restore = 0;

    function clear() {
        panel.hidden = true;
        list.replaceChildren();
        actor.textContent = status.textContent = '';
        pending = slot = restore = 0;
    }

    function read(direction) {
        list.replaceChildren();
        retry.hidden = newer.hidden = older.hidden = true;
        status.textContent = 'Loading…';
        back.textContent = slot ? 'Roster' : 'Menu';
        body.scrollTop = 0;
        back.focus();
        pending = send(direction, slot);
    }

    function latest() { read(slot ? 'latest' : 'roster'); }

    back.onclick = () => {
        if (slot) {
            restore = slot;
            slot = 0;
            actor.textContent = '';
            latest();
        } else {
            clear();
            menu();
            send('back');
        }
    };
    byId('life-close').onclick = close;
    refresh.onclick = retry.onclick = latest;
    newer.onclick = () => read('newer');
    older.onclick = () => read('older');

    function receive(data) {
        if (panel.hidden || !pending || pending !== data.request || slot !== data.slot) return;
        pending = 0;
        if (!data.ok) {
            status.textContent = 'Could not load Background Life. Refresh the roster if enrollment changed.';
            retry.hidden = false;
            retry.focus();
            return;
        }
        status.textContent = slot ? (data.rows.length ? 'Recent history · Page ' + (data.pageIndex + 1) +
            ' · Up to 100 entries' : 'No history yet.') : (data.rows.length ? 'Enrolled NPCs' : 'No NPCs enrolled.');
        for (const [index, row] of data.rows.entries()) {
            if (!slot) {
                const button = document.createElement('button');
                button.textContent = row.name + ' · ' + row.form;
                button.onclick = () => {
                    if (!list.contains(button)) return;
                    actor.textContent = button.textContent;
                    slot = index + 1;
                    latest();
                };
                list.append(button);
            } else {
                const item = document.createElement('article');
                const title = document.createElement('strong'), text = document.createElement('p');
                title.textContent = [row.date, row.kind, row.title].filter(Boolean).join(' · ');
                text.textContent = row.text;
                item.append(title, text);
                list.append(item);
            }
        }
        newer.hidden = !slot || !data.pageIndex;
        older.hidden = !slot || !data.more;
        (slot ? body : list.children[restore - 1] || list.firstElementChild || back).focus();
        restore = 0;
    }

    function key(event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            if (!event.repeat) back.click();
        } else if (event.key === 'Tab') {
            event.preventDefault();
            const items = [...panel.querySelectorAll('button, [tabindex]')].filter(item => !item.hidden);
            const index = items.indexOf(document.activeElement);
            items[(index + items.length + (event.shiftKey ? -1 : 1)) % items.length].focus();
        } else if (event.repeat && ['Enter', ' '].includes(event.key)) event.preventDefault();
    }

    return {open() { clear(); panel.hidden = false; latest(); }, clear, receive, key, active: () => !panel.hidden};
}
