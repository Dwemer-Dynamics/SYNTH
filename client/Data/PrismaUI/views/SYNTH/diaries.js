'use strict';

// The host owns the receipt and cursors. Keep only the current page in the DOM.
function createDiaryReader(byId, read, back, options) {
    const panel = byId('synth-diaries-panel');
    const authors = byId('diaries-authors');
    const book = byId('diaries-book');
    const title = byId('diaries-book-title');
    const list = byId('diaries-list');
    const status = byId('diaries-status');
    const newer = byId('diaries-newer');
    const older = byId('diaries-older');
    const labels = {player: 'My Diary', narrator: 'Narrator Diary'};
    // Older menu scripts cannot forward the failed ticket. Keep their latest-entry fallback.
    const exact = options?.exactRetry ? byId('diaries-exact') : null;
    let role, ticket, timer, failed, lastDirection = 'latest';

    function state(id) {
        clearTimeout(timer);
        ticket = failed = 0;
        if (exact) exact.hidden = true;
        const loading = id === 'loading-indicator';
        byId('diaries-refresh').disabled = loading;
        // Keep focus on the author while the ticket blocks another read.
        for (const row of authors.querySelectorAll('button')) row.setAttribute('aria-disabled', String(loading));
        list.setAttribute('aria-busy', String(loading));
        if (status) status.textContent = '';
        list.replaceChildren();
        book.scrollTop = 0;
        newer.hidden = older.hidden = true;
        for (const name of ['loading-indicator', 'empty-message', 'error-message']) {
            byId(name).hidden = name !== id;
        }
    }

    function clear() {
        window.synthDropdown?.close(false);
        state();
        panel.hidden = true;
        authors.replaceChildren();
        title.textContent = role = '';
    }

    function request(direction = 'latest', retryOf) {
        if (panel.hidden || ticket) return;
        state('loading-indicator');
        lastDirection = direction;
        // A failed latest read retries itself; a failed page step offers the latest entry instead.
        byId('diaries-retry').textContent = direction === 'latest' ? 'Retry' : 'Load Latest Entry';
        if (!authors.contains(document.activeElement)) book.focus();
        timer = setTimeout(() => state('error-message'), 20000);
        const id = read(role, direction, retryOf);
        if (!panel.hidden) ticket = id;
    }

    function open(books) {
        clear();
        panel.hidden = false;
        for (const key of books) {
            const li = document.createElement('li');
            const button = document.createElement('button');
            button.className = 'diaries-author';
            const name = document.createElement('span');
            name.className = 'diaries-author-name';
            name.textContent = labels[key];
            const meta = document.createElement('span');
            meta.className = 'diaries-author-meta';
            meta.textContent = 'This playthrough';
            button.append(name, meta);
            button.onclick = () => {
                if (ticket || panel.hidden) return;
                role = key;
                title.textContent = labels[key];
                for (const row of authors.querySelectorAll('button')) {
                    row.classList.toggle('is-selected', row === button);
                    row.setAttribute('aria-pressed', String(row === button));
                }
                request();
            };
            li.append(button);
            authors.append(li);
        }
        authors.querySelector('button').click();
    }

    function receive(data) {
        if (panel.hidden || !ticket || data.request !== ticket || data.role !== role) return;
        if (data.status === 'error' && data.retryable === true && exact) {
            state('error-message');
            failed = data.request;
            // A failed latest read already has Retry; only a page step needs the exact retry too.
            exact.hidden = lastDirection === 'latest';
            return;
        }
        if (data.status === 'empty') return state('empty-message');
        if (data.status !== 'ready' || typeof data.older !== 'boolean' || typeof data.newer !== 'boolean' ||
            !['topic', 'reason', 'date', 'content'].every(k => typeof data[k] === 'string') ||
            !data.content || !data.topic) return state('error-message');
        state();
        if (data.date) {
            const day = document.createElement('h4');
            day.className = 'diary-day';
            day.textContent = data.date;
            list.append(day);
        }
        const entry = document.createElement('article');
        entry.className = 'diary-entry';
        const header = document.createElement('div');
        header.className = 'entry-header';
        const topic = document.createElement('span');
        topic.className = 'entry-speaker';
        topic.textContent = data.topic;
        const reason = document.createElement('span');
        reason.className = 'entry-timestamp';
        reason.textContent = {manual: 'On Request', sleep: 'After Sleeping', wait: 'After Waiting'}[data.reason] || '';
        header.append(topic, reason);
        const text = document.createElement('div');
        text.className = 'entry-text';
        text.textContent = data.content;
        entry.append(header, text);
        list.append(entry);
        newer.hidden = !data.newer;
        older.hidden = !data.older;
        if (status) status.textContent = labels[role] + ', ' + data.topic;
    }

    byId('diaries-close').onclick = () => {
        if (panel.hidden) return;
        clear();
        back();
    };
    byId('diaries-refresh').onclick = byId('diaries-retry').onclick = () => request();
    if (exact) exact.onclick = () => {
        if (failed) request('retry', failed);
    };
    older.onclick = () => request('older');
    newer.onclick = () => request('newer');

    function key(event) {
        if (event.repeat && ['Enter', ' '].includes(event.key)) {
            event.preventDefault();
        } else if (authors.contains(event.target) && ['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
            event.preventDefault();
            const buttons = [...authors.querySelectorAll('button')];
            const last = buttons.length - 1;
            const index = buttons.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? last :
                index + (event.key === 'ArrowDown' ? 1 : -1);
            buttons[Math.max(0, Math.min(last, next))].focus();
        } else if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (!event.repeat) byId('diaries-close').click();
        } else if (event.key === 'Tab') {
            const nodes = [...panel.querySelectorAll('button,[tabindex]')].filter(node => !node.disabled && node.offsetWidth);
            const i = nodes.indexOf(document.activeElement);
            event.preventDefault();
            nodes[(i + (event.shiftKey ? -1 : 1) + nodes.length) % nodes.length]?.focus();
        }
    }
    return {open, clear, receive, key, active: () => !panel.hidden};
}
