'use strict';

// The Diaries view contract; native sends and checks the same number (MenuBridgeCodec::diary_contract).
window.synthDiariesVersion = 2;

// Diaries view: the NPCs who wrote on this load on the left with portraits and entry counts, the chosen diary book
// on the right, up to ten entries a page, newest first. My Diary sits in the header and the Narrator Diary heads the list.
// The host owns the receipt, actors and portraits; the page names a book, a listed row and an offset only.
// Web -> native: read(role, diarist, offset) with role 'diarists' | 'player' | 'narrator' | 'npc'.
// Native -> web: receive({contract, request, role, diarist, offset, status: 'ready' | 'empty' | 'error', diarists?, keep?, entries?,
// more?}); keep is the new row of the NPC read last, or 0
// and portrait({contract, request, row, jpeg_base64}) for a row of the list that request returned.
function createDiaryReader(byId, read, back, playAudio, stopAudio, openNarratorDiary, exitMenu) {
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
    const panel = byId('synth-diaries-panel');
    const authors = byId('diaries-authors');
    const column = panel.querySelector('.diaries-authors');
    const book = byId('diaries-book');
    const title = byId('diaries-book-title');
    const list = byId('diaries-list');
    const status = byId('diaries-status');
    const newer = byId('diaries-newer');
    const older = byId('diaries-older');
    const mine = byId('player-diary');
    const minePortrait = byId('player-diary-portrait');
    const narratorButton = byId('narrator-diary');
    const backButton = byId('diaries-back');
    const empty = byId('empty-message').querySelector('p');
    const reasons = {
        manual: 'On Request', requested: 'On Request',
        sleep: 'After Sleeping', after_sleep: 'After Sleeping',
        wait: 'After Waiting', after_wait: 'After Waiting',
        background_life: 'Background Life'
    };
    const silhouette = '<svg viewBox="0 0 44 44"><path d="M22 7a9 9 0 1 1 0 18 9 9 0 1 1 0-18z M5 44q1-16 17-16t17 16z"/></svg>';
    let playerPortraitSrc = '';
    // The books this opening may read, the listed diarists and the list read that numbered them.
    let grants = {}, diarists = [], listRequest = 0;
    // The book shown or asked for, the offset its shown page starts at, the pending read and the last one asked for.
    let chosen = null, shown = 0, ticket = 0, timer, last = null, pendingSavedRole = '';
    // Active entry playback controls (#712); cleared on Stop, book switch, page turn, refresh or close.
    let audioButton = null, audioStatus = null, audioEntry = 0, audioRequest = 0;

    function clearAudio(message = '', sendStop = false) {
        const wasPlaying = !!audioButton || audioEntry !== 0;
        if (audioButton) audioButton.textContent = 'Play';
        if (audioStatus) audioStatus.textContent = message || '';
        if (!message) audioStatus = null;
        audioButton = null;
        audioEntry = 0;
        audioRequest = 0;
        if (sendStop && wasPlaying && typeof stopAudio === 'function') stopAudio();
    }

    function show(id) {
        for (const name of ['loading-indicator', 'empty-message', 'error-message']) byId(name).hidden = name !== id;
        // Retry is the one way to try again on the error.
        byId('diaries-refresh').hidden = id === 'error-message';
    }

    function settle(id) {
        clearTimeout(timer);
        ticket = 0;
        busy(false);
        show(id);
    }

    // Keep focus on the row while the ticket blocks another read.
    function busy(on) {
        byId('diaries-refresh').disabled = on;
        for (const row of panel.querySelectorAll('.diaries-author, #player-diary, #narrator-diary')) row.setAttribute('aria-disabled', String(on));
        list.setAttribute('aria-busy', String(on));
    }

    function request(role, diarist = 0, offset = 0) {
        if (panel.hidden || ticket) return;
        clearAudio('', true);
        last = {role, diarist, offset};
        clearTimeout(timer);
        busy(true);
        if (role !== 'diarists') {
            list.replaceChildren();
            newer.hidden = older.hidden = true;
            if (status) status.textContent = '';
        }
        show('loading-indicator');
        if (!authors.contains(document.activeElement) && document.activeElement !== mine && document.activeElement !== narratorButton) book.focus();
        timer = setTimeout(() => settle('error-message'), 20000);
        const id = read(role, diarist, offset);
        if (!panel.hidden) ticket = id;
    }

    function clear() {
        clearAudio('', true);
        window.synthDropdown?.close(false);
        settle();
        panel.hidden = true;
        authors.replaceChildren();
        list.replaceChildren();
        title.textContent = '';
        diarists = [];
        listRequest = 0;
        chosen = last = null;
        pendingSavedRole = '';
        shown = 0;
        if (minePortrait) {
            minePortrait.hidden = true;
            minePortrait.removeAttribute('src');
        }
        if (narratorButton) narratorButton.setAttribute('aria-pressed', 'false');
    }

    function updatePlayerPortraitButton() {
        if (!minePortrait) return;
        if (!playerPortraitSrc) {
            minePortrait.hidden = true;
            minePortrait.removeAttribute('src');
            return;
        }
        minePortrait.onload = () => { minePortrait.hidden = false; };
        minePortrait.onerror = () => { minePortrait.hidden = true; };
        minePortrait.src = playerPortraitSrc;
    }

    function label(target) {
        if (target.role === 'player') return 'My Diary';
        if (target.role === 'narrator') return 'Narrator Diary';
        const author = diarists[target.diarist - 1];
        return author ? author.name + "'s Diary" : '';
    }

    // Marks the chosen book in the list and header, then reads its page.
    function renderBookHeading(target) {
        const text = label(target);
        title.replaceChildren();
        if (target.role === 'player') {
            const frame = document.createElement('span');
            frame.className = 'list-portrait diary-player-portrait';
            frame.setAttribute('aria-hidden', 'true');
            frame.innerHTML = silhouette;
            if (playerPortraitSrc) {
                const img = new Image();
                img.alt = '';
                img.src = playerPortraitSrc;
                img.onerror = () => img.remove();
                frame.append(img);
            }
            title.append(frame, document.createTextNode(' ' + text));
            return;
        }
        title.textContent = text;
    }

    function choose(target, offset = 0, persist = false) {
        if (ticket || panel.hidden) return;
        if (persist && ['player', 'narrator', 'npc'].includes(target.role)) {
            writePref('synth_diaries_role', target.role);
        }
        chosen = target;
        shown = offset;
        renderBookHeading(target);
        for (const row of authors.querySelectorAll('.diaries-author')) {
            const on = row.dataset.role === target.role && Number(row.dataset.diarist) === target.diarist;
            row.classList.toggle('is-selected', on);
            row.setAttribute('aria-pressed', String(on));
        }
        mine.setAttribute('aria-pressed', String(target.role === 'player'));
        if (narratorButton) narratorButton.setAttribute('aria-pressed', String(target.role === 'narrator'));
        request(target.role, target.diarist, offset);
    }

    function author(role, diarist, name, meta, date) {
        const li = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'diaries-author';
        button.dataset.role = role;
        button.dataset.diarist = String(diarist);
        button.setAttribute('aria-pressed', 'false');
        // Every row keeps the rounded frame; the silhouette shows until a portrait loads.
        const frame = document.createElement('span');
        frame.className = 'list-portrait';
        frame.setAttribute('aria-hidden', 'true');
        frame.innerHTML = silhouette;
        const text = document.createElement('span');
        text.className = 'diaries-author-name';
        text.textContent = name;
        const line = document.createElement('span');
        line.className = 'diaries-author-meta';
        line.textContent = meta;
        // The date gets its own line so it never splits mid-date.
        if (date) {
            const latest = document.createElement('span');
            latest.className = 'diaries-author-date';
            latest.textContent = date;
            line.append(latest);
        }
        button.append(frame, text, line);
        button.onclick = () => choose({role, diarist}, 0, true);
        li.append(button);
        authors.append(li);
    }

    // Header holds Narrator Diary and My Diary; left sidebar lists NPC diarists only.
    function renderAuthors() {
        authors.replaceChildren();
        diarists.forEach((row, index) => author('npc', index + 1, row.name,
            row.entries + (row.entries === 1 ? ' entry' : ' entries'), row.latest));
        column.hidden = !authors.childElementCount;
    }

    function open(books) {
        clear();
        grants = books;
        panel.hidden = false;
        mine.hidden = !books.player;
        if (narratorButton) narratorButton.hidden = !(books.narratorWeb || books.narrator);
        updatePlayerPortraitButton();
        renderAuthors();
        const savedRole = readPref('synth_diaries_role', '');
        if (books.npc) {
            pendingSavedRole = savedRole;
            request('diarists');
        } else if (savedRole === 'player' && books.player) {
            choose({role: 'player', diarist: 0});
        } else if (savedRole === 'narrator' && books.narrator) {
            choose({role: 'narrator', diarist: 0});
        } else {
            choose(books.narrator ? {role: 'narrator', diarist: 0} : {role: 'player', diarist: 0});
        }
    }

    const validDiarists = rows => Array.isArray(rows) && rows.length <= 200 && rows.every((row, index) =>
        row && row.row === index + 1 && typeof row.name === 'string' && row.name && Number.isInteger(row.entries) &&
        row.entries > 0 && typeof row.latest === 'string');
    const validEntries = rows => Array.isArray(rows) && rows.length <= 10 && rows.every(row => row &&
        ['date', 'time', 'reason', 'topic', 'content'].every(key => typeof row[key] === 'string') && row.topic && row.content);

    function renderBook(data) {
        list.replaceChildren();
        let day = null;
        for (const row of data.entries) {
            // A heading starts each date; entries of one day stay under it.
            if (row.date && row.date !== day) {
                day = row.date;
                const heading = document.createElement('h4');
                heading.className = 'diary-day';
                heading.textContent = row.date;
                list.append(heading);
            }
            const entry = document.createElement('article');
            entry.className = 'diary-entry';
            const header = document.createElement('div');
            header.className = 'entry-header';
            const topic = document.createElement('span');
            topic.className = 'entry-speaker';
            topic.textContent = row.topic;
            const when = document.createElement('span');
            when.className = 'entry-timestamp';
            when.textContent = [reasons[row.reason], row.time].filter(Boolean).join(' · ');
            header.append(topic, when);
            if (typeof playAudio === 'function' && (chosen?.role === 'npc' || chosen?.role === 'narrator') &&
                Number.isSafeInteger(row.id) && row.id > 0) {
                const entryStatus = document.createElement('span');
                entryStatus.setAttribute('role', 'status');
                const play = document.createElement('button');
                play.type = 'button';
                play.className = 'btn-retry';
                play.textContent = 'Play';
                play.title = "Read this entry aloud using the author's voice service";
                play.onclick = () => {
                    if (ticket || panel.hidden) return;
                    const stopping = audioButton === play;
                    clearAudio('', true);
                    if (stopping) return;
                    audioButton = play;
                    audioStatus = entryStatus;
                    audioEntry = row.id;
                    play.textContent = 'Stop';
                    entryStatus.textContent = 'Preparing audio...';
                    audioRequest = playAudio(row.id) || 0;
                };
                header.append(entryStatus, play);
            }
            const text = document.createElement('div');
            text.className = 'entry-text';
            text.textContent = row.content;
            entry.append(header, text);
            list.append(entry);
        }
        newer.hidden = data.offset === 0;
        older.hidden = !data.more;
        book.scrollTop = 0;
        if (status) status.textContent = title.textContent + ', entries ' + (data.offset + 1) + ' to ' + (data.offset + data.entries.length);
    }

    function receive(data) {
        if (panel.hidden || !ticket || data.request !== ticket || data.contract !== window.synthDiariesVersion || !last ||
            data.role !== last.role || data.diarist !== last.diarist || data.offset !== last.offset) return;
        if (data.status === 'error') return settle('error-message');
        if (data.role === 'diarists') {
            const rows = data.status === 'empty' ? [] : data.diarists;
            if (!validDiarists(rows)) return settle('error-message');
            // A Refresh keeps the NPC read before when native still lists it; otherwise the most recent writer.
            const keep = chosen?.role === 'npc' && Number.isInteger(data.keep) && data.keep <= rows.length ? data.keep : 0;
            const savedRole = pendingSavedRole;
            pendingSavedRole = '';
            diarists = rows;
            listRequest = data.request;
            renderAuthors();
            settle();
            if (chosen && chosen.role !== 'npc') return choose(chosen, shown);
            if (keep) return choose({role: 'npc', diarist: keep}, shown);
            if (savedRole === 'player' && grants.player) return choose({role: 'player', diarist: 0});
            if (savedRole === 'narrator' && grants.narrator) return choose({role: 'narrator', diarist: 0});
            if (diarists.length) return choose({role: 'npc', diarist: 1});
            if (grants.narrator) return choose({role: 'narrator', diarist: 0});
            if (grants.player) return choose({role: 'player', diarist: 0});
            chosen = null;
            title.textContent = '';
            list.replaceChildren();
            newer.hidden = older.hidden = true;
            empty.textContent = "No diaries yet. Use Write Diary on an NPC's wheel.";
            return show('empty-message');
        }
        if (data.status === 'empty') {
            shown = 0;
            empty.textContent = 'No entries in this diary yet.';
            return settle('empty-message');
        }
        if (data.status !== 'ready' || typeof data.more !== 'boolean' || !validEntries(data.entries) || !data.entries.length) {
            return settle('error-message');
        }
        if (chosen?.role === 'player' && typeof data.portrait === 'string' && data.portrait.length > 0 && data.portrait.length <= 32768) {
            playerPortraitSrc = data.portrait.startsWith('data:image/') ? data.portrait : 'data:image/jpeg;base64,' + data.portrait;
            updatePlayerPortraitButton();
            renderBookHeading(chosen);
        }
        settle();
        shown = data.offset;
        renderBook(data);
    }

    // Native reads each listed row's portrait once; keep the silhouette until the picture decodes.
    function portrait(data) {
        if (panel.hidden || data.contract !== window.synthDiariesVersion) return;
        const bytes = data.jpeg_base64;
        if (typeof bytes !== 'string' || !bytes.length || bytes.length > 32768 || bytes.length % 4 ||
            !/^[A-Za-z0-9+/]+={0,2}$/.test(bytes)) return;
        if (data.role === 'player' || data.row === 0) {
            playerPortraitSrc = 'data:image/jpeg;base64,' + bytes;
            updatePlayerPortraitButton();
            if (chosen?.role === 'player') renderBookHeading(chosen);
            return;
        }
        if (!listRequest || data.request !== listRequest ||
            !Number.isInteger(data.row) || data.row < 1 || data.row > diarists.length) return;
        const frame = authors.querySelector('.diaries-author[data-role="npc"][data-diarist="' + data.row + '"] .list-portrait');
        if (!frame || frame.querySelector('img')) return;
        const img = new Image();
        img.alt = '';
        const owner = listRequest;
        img.onload = img.onerror = event => {
            img.onload = img.onerror = null;
            if (event.type !== 'load' || owner !== listRequest || !frame.isConnected || !img.naturalWidth ||
                img.naturalWidth > 128 || img.naturalHeight > 192) return img.removeAttribute('src');
            frame.append(img);
        };
        img.src = 'data:image/jpeg;base64,' + bytes;
    }

    function audioState(data) {
        if (panel.hidden || !data || data.contract !== window.synthDiariesVersion) return;
        if (audioRequest && data.request && data.request !== audioRequest) return;
        if (audioEntry && data.entry && data.entry !== audioEntry) return;
        if (data.status === 'loading') {
            if (audioStatus) audioStatus.textContent = data.message || 'Preparing audio...';
        } else if (data.status === 'playing') {
            if (audioStatus) audioStatus.textContent = data.message || 'Playing...';
        } else if (data.status === 'ready') {
            clearAudio('', false);
        } else if (data.status === 'busy' || data.status === 'error') {
            clearAudio(data.message || 'Could not play diary audio.', false);
        }
    }

    if (narratorButton) narratorButton.onclick = () => {
        if (panel.hidden) return;
        if (grants.narratorWeb && typeof openNarratorDiary === 'function') {
            clear();
            openNarratorDiary();
            return;
        }
        choose({role: 'narrator', diarist: 0}, 0, true);
    };
    if (backButton) backButton.onclick = () => {
        if (panel.hidden) return;
        clear();
        back();
    };
    byId('diaries-close').onclick = () => {
        if (panel.hidden) return;
        clear();
        if (typeof exitMenu === 'function') exitMenu();
        else back();
    };
    mine.onclick = () => choose({role: 'player', diarist: 0}, 0, true);
    // Refresh rereads the diarists first when NPC diaries are granted, keeping the chosen book and page.
    byId('diaries-refresh').onclick = () => {
        if (ticket || panel.hidden) return;
        if (grants.npc) request('diarists');
        else if (chosen) choose(chosen, shown);
    };
    byId('diaries-retry').onclick = () => {
        if (!last || ticket) return;
        if (last.role === 'diarists') request('diarists');
        else choose({role: last.role, diarist: last.diarist}, last.offset);
    };
    older.onclick = () => chosen && choose(chosen, shown + list.querySelectorAll('.diary-entry').length);
    newer.onclick = () => chosen && choose(chosen, Math.max(0, shown - 10));

    function key(event) {
        if (event.repeat && ['Enter', ' '].includes(event.key)) {
            event.preventDefault();
        } else if (authors.contains(event.target) && ['ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) {
            event.preventDefault();
            const buttons = [...authors.querySelectorAll('button')];
            const end = buttons.length - 1;
            const index = buttons.indexOf(document.activeElement);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? end :
                index + (event.key === 'ArrowDown' ? 1 : -1);
            buttons[Math.max(0, Math.min(end, next))].focus();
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
    return {open, clear, receive, portrait, audioState, key, active: () => !panel.hidden};
}
