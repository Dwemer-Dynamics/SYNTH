// Collapsible Narrator Diary panel on Playthrough > Diaries and embedded in-game browser view (#narrator/<pt>/<sess>).
(() => {
    'use strict';
    const panel = document.getElementById('narrator-diary');
    if (!panel) return;
    const container = panel.closest('[data-requested-diary]');
    if (!container) return;

    const pageRoot = container.closest('.synth-page-root');
    const apiRoot = container.dataset.apiRoot || pageRoot?.dataset.apiRoot || '/api/v1';
    const ui = Object.fromEntries([...panel.querySelectorAll('[data-nd]')].map(node => [node.dataset.nd, node]));
    const controls = panel.querySelectorAll('select, button, input');

    // Parse embedded in-game browser hash: #narrator/<playthrough_id>/<session_id>.
    let embedded = false;
    let scope = null;
    if (location.hash.startsWith('#narrator/')) {
        const parts = location.hash.slice('#narrator/'.length).split('/');
        if (parts.length === 2 && parts[0] && parts[1]) {
            try {
                const playthroughId = decodeURIComponent(parts[0]);
                const sessionId = decodeURIComponent(parts[1]);
                if (playthroughId && sessionId) {
                    embedded = true;
                    scope = { playthrough_id: playthroughId, session_id: sessionId };
                    container.dataset.playthroughId = scope.playthrough_id;
                    container.dataset.sessionId = scope.session_id;
                }
            } catch {
                embedded = false;
                scope = null;
            }
        }
    } else if (container.dataset.playthroughId && container.dataset.sessionId) {
        scope = {
            playthrough_id: container.dataset.playthroughId,
            session_id: container.dataset.sessionId,
        };
    }

    let page = null;
    let offset = 0;
    let fingerprint = null;
    let serial = 0;

    const playback = window.SynthDiaryAudio
        ? window.SynthDiaryAudio.create(apiRoot, (message, code) => {
            if (code === 'no_loaded_game') clear();
            ui.status.textContent = message;
        })
        : {toggle() {}, stop() {}};

    function clear() {
        playback.stop();
        page = null;
        ui.entries.replaceChildren();
        ui.entries.className = '';
        ui.author.replaceChildren();
        ui.enabled.parentElement.hidden = true;
        ui.preview.hidden = true;
        ui.older.hidden = true;
        ui.newer.hidden = true;
    }

    function dismiss() {
        fingerprint = null;
        ui.sources.textContent = '';
        ui.destination.textContent = '';
        ui.review.hidden = true;
    }

    function playButton(entry) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'rd-play';
        button.dataset.ndPlay = entry.entry_id;
        button.dataset.ndAuthor = entry.definition_id;
        button.setAttribute('aria-pressed', 'false');
        button.title = 'Read this entry aloud using the narrator’s voice service';
        button.textContent = 'Play';
        return button;
    }

    function render(book) {
        page = book;
        if (book.playthrough_id && book.session_id) {
            scope = {playthrough_id: book.playthrough_id, session_id: book.session_id};
            container.dataset.playthroughId = book.playthrough_id;
            container.dataset.sessionId = book.session_id;
        }
        const authors = book.authors && typeof book.authors === 'object' ? book.authors : {};
        for (const [id, name] of Object.entries(authors)) {
            const label = name + (id === book.active ? ' (active)' : '');
            ui.author.add(new Option(label, id, false, id === book.author));
        }
        const isActive = Boolean(book.active && book.active === book.author);
        ui.enabled.parentElement.hidden = !isActive;
        ui.enabled.checked = book.enabled === true;
        ui.preview.hidden = !isActive || book.enabled !== true;
        ui.newer.hidden = offset <= 0;
        ui.older.hidden = book.more !== true;
        ui.status.textContent = !book.active
            ? 'Select a private narrator in game to write an entry.'
            : !isActive
                ? 'Only the active narrator can write a new entry.'
                : book.enabled !== true
                    ? 'Allow diary requests to write entries manually. Nothing is sent automatically.'
                    : book.entries.length ? '' : 'No entries yet. Preview the Wasteland events before sending them.';
        ui.entries.className = book.entries.length ? 'rd-list' : '';

        for (const entry of book.entries) {
            const article = document.createElement('article');
            article.className = 'rd-day';
            article.dataset.entryId = entry.entry_id;

            const title = document.createElement('h3');
            title.textContent = [entry.author_name, entry.game_date, entry.game_time].filter(Boolean).join(' · ');

            const wrap = document.createElement('div');
            wrap.className = 'rd-entry';

            const meta = document.createElement('div');
            meta.className = 'rd-meta';
            meta.append(playButton(entry));

            const body = document.createElement('div');
            body.className = 'rd-text';
            for (const para of String(entry.text ?? '').split(/\n\s*\n/).map(s => s.trim()).filter(Boolean)) {
                const p = document.createElement('p');
                p.textContent = para;
                body.append(p);
            }
            if (!body.childElementCount) {
                const p = document.createElement('p');
                p.textContent = String(entry.text ?? '');
                body.append(p);
            }

            wrap.append(meta, body);
            article.append(title, wrap);
            ui.entries.append(article);
        }
    }

    async function run(action, values = {}, start = 0) {
        const request = ++serial;
        playback.stop();
        dismiss();
        if (action === 'book') clear();

        controls.forEach(control => { control.disabled = true; });
        ui.status.textContent = action === 'request' ? 'Writing diary entry…' : 'Loading…';

        const payload = scope ? {...scope, ...values} : {...values};
        try {
            const response = await fetch(apiRoot + '/narrator-diary/' + action, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Synth-Request': 'narrator-diary',
                },
                body: JSON.stringify(payload),
            });
            const answer = await response.json().catch(() => ({}));
            if (request !== serial) return;
            if (!response.ok) {
                if (action === 'settings' || answer.code === 'no_loaded_game' || answer.code === 'stale_author') {
                    clear();
                }
                ui.status.textContent = answer.error || 'Refresh the diary and try again.';
                return;
            }
            if (action === 'preview') {
                fingerprint = answer.source_fingerprint;
                ui.review.hidden = false;
                ui.sources.textContent = [answer.instructions, ...(answer.lines ?? [])].join('\n\n');
                ui.destination.textContent = 'Send these Wasteland events and narrator details to '
                    + [answer.connector_label, answer.connector_host].filter(Boolean).join(' · ') + ' for one entry?';
                ui.status.textContent = '';
                ui.review.querySelector('summary')?.focus();
            } else {
                clear();
                offset = start;
                render(answer);
            }
        } catch {
            if (request === serial) {
                if (action === 'settings') clear();
                ui.status.textContent = 'Could not read the narrator diary. Try Refresh.';
            }
        } finally {
            if (request === serial) {
                controls.forEach(control => { control.disabled = false; });
                ui.author.disabled = !page?.author;
            }
        }
    }

    function read(start) {
        run('book', {definition_id: ui.author.value, offset: start}, start);
    }

    ui.entries.addEventListener('click', event => {
        const button = event.target.closest('[data-nd-play]');
        if (!button || !scope) return;
        playback.toggle(button, {
            author_kind: 'narrator',
            definition_id: button.dataset.ndAuthor,
            entry_id: button.dataset.ndPlay,
            playthrough_id: scope.playthrough_id,
            session_id: scope.session_id,
        });
    });

    ui.author.onchange = () => read(0);
    ui.newer.onclick = () => read(Math.max(0, offset - 10));
    ui.older.onclick = () => read(offset + 10);
    ui.refresh.onclick = () => run('book');
    ui.enabled.onchange = () => {
        if (!page?.author) return;
        run('settings', {
            definition_id: page.author,
            revision: page.revision,
            enabled: ui.enabled.checked,
        });
    };
    ui.preview.onclick = () => {
        if (!page?.author) return;
        run('preview', {definition_id: page.author});
    };
    ui.cancel.onclick = () => {
        dismiss();
        ui.preview.focus();
    };
    ui.write.onclick = () => {
        if (!page?.author || !fingerprint) return;
        run('request', {
            definition_id: page.author,
            consent: true,
            source_fingerprint: fingerprint,
        });
    };
    panel.ontoggle = () => {
        if (panel.open) {
            run('book');
        } else {
            ++serial;
            clear();
            dismiss();
        }
    };

    if (embedded) {
        container.classList.add('nd-embedded');
        container.hidden = false;
        const loading = pageRoot?.querySelector('[data-rd-loading]');
        if (loading) loading.hidden = true;
        panel.open = true;
        panel.scrollIntoView();
    }
})();
