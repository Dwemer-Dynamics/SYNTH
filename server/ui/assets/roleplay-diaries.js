/**
 * SYNTH Diaries (templates/roleplay-diaries.twig): a shelf of every NPC with diary entries (GET /api/v1/roleplay/diaries)
 * and the open NPC's book (GET …/diaries?npc=Name), one entry per page, oldest first. The open NPC and page live in the
 * address (?npc=, &entry=); the old diary_book.php link's ?person= opens the same book.
 * R13d (formerly ui/diarylog.php): Edit and Delete of the open entry (PATCH/DELETE /api/v1/roleplay/diaries/{rowid}), Delete
 * all (POST …/diaries/delete-all, typed words) and Export (GET /api/v1/roleplay/diaries.csv[?npc=]); writes send the session
 * token and X-Synth-Request: edit-api.
 */
SynthUi.page('roleplay-diaries', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const csrf = root.dataset.csrf || '';
    const line = root.querySelector('[data-status]');
    const layout = root.querySelector('[data-layout]');
    const shelf = root.querySelector('[data-shelf]');
    const title = root.querySelector('[data-book-title]');
    const bookStatus = root.querySelector('[data-book-status]');
    const page = root.querySelector('[data-page]');
    const index = root.querySelector('[data-index]');
    const previous = root.querySelector('[data-previous]');
    const next = root.querySelector('[data-next]');
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const params = new URLSearchParams(window.location.search);

    let authors = [];
    let book = null;
    let at = 0;
    let reading = 0;
    // A Fallout "YYYY-MM-DD HH:MM" as "23 October 2287, 14:05"; entries without a game time show their real date.
    const dateOf = entry => {
        const m = /^(\d{1,4})-(\d{2})-(\d{2}) (\d{2}:\d{2})$/.exec(String(entry.date ?? ''));
        if (m) return `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${Number(m[1])}, ${m[4]}`;
        return Number(entry.localts) > 0 ? new Date(Number(entry.localts) * 1000).toISOString().slice(0, 10) + ' (real time)' : '';
    };
    const remember = () => history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'diaries', npc: book?.npc ?? '', entry: book ? at + 1 : ''}));

    const show = position => {
        if (!book?.entries.length) return;
        at = Math.max(0, Math.min(position, book.entries.length - 1));
        const entry = book.entries[at];
        root.querySelector('[data-date]').textContent = [dateOf(entry), entry.location].filter(Boolean).join(' · ');
        root.querySelector('[data-topic]').textContent = entry.topic || '';
        root.querySelector('[data-text]').replaceChildren(...String(entry.text ?? '').split(/\n{2,}/).map(part => h('p', {text: part})));
        root.querySelector('[data-position]').textContent = `Entry ${at + 1} of ${book.entries.length}`;
        index.value = String(at);
        root.querySelector('[data-export]').href = url.root('/roleplay/diaries.csv?' + new URLSearchParams({npc: book.npc}));
        previous.disabled = at === 0;
        next.disabled = at === book.entries.length - 1;
        page.hidden = false;
        remember();
    };
    previous.addEventListener('click', () => show(at - 1));
    next.addEventListener('click', () => show(at + 1));
    index.addEventListener('change', () => show(Number(index.value)));
    root.addEventListener('keydown', event => {
        if (event.target.closest('input, select, textarea') || !book) return;
        if (event.key === 'ArrowLeft') show(at - 1);
        if (event.key === 'ArrowRight') show(at + 1);
    });
    root.querySelector('[data-print]').addEventListener('click', () => window.print());

    const drawShelf = () => shelf.replaceChildren(...authors.map(author => {
        const button = h('button', {type: 'button', class: 'diary-spine', 'aria-current': book?.npc === author.name ? 'true' : null},
            h('span', {text: author.name}), h('small', {text: author.entries + (author.entries === 1 ? ' entry' : ' entries')}));
        button.addEventListener('click', () => open(author.name, null, true));
        return h('li', {}, button);
    }));

    const open = async (npc, entry, focus = false) => {
        const sequence = ++reading;
        book = {npc, entries: []};
        drawShelf();
        title.textContent = 'The diary of ' + npc;
        page.hidden = true;
        index.replaceChildren();
        status(bookStatus, 'Opening the diary…');
        try {
            const data = await api.json(url.root('/roleplay/diaries?' + new URLSearchParams({npc})), {signal});
            if (sequence !== reading) return;
            book = {npc: data.npc ?? npc, entries: Array.isArray(data.entries) ? data.entries : []};
            index.replaceChildren(...book.entries.map((item, n) => h('option', {value: String(n), text: `${n + 1}. ${dateOf(item)}${item.topic ? ' · ' + item.topic : ''}`})));
            status(bookStatus, !book.entries.length ? npc + ' has not written anything yet.'
                : data.truncated ? 'Only the newest ' + book.entries.length + ' entries are shown.' : '');
            show(Number.isInteger(entry) ? entry : book.entries.length - 1);
            if (focus) title.focus();
        } catch (error) {
            if (error?.name !== 'AbortError' && sequence === reading) status(bookStatus, error.message || 'The diary could not be read.', 'error');
        }
    };

    // ---- R13d: edit, delete, delete all ----
    const editor = root.querySelector('[data-editor]');
    const editorForm = root.querySelector('[data-editor-form]');
    const write = (path, method, body) => api.json(url.root('/roleplay/diaries/' + path), {method, purpose: api.EDIT, signal, body: {...body, csrf_token: csrf}});
    const reopen = async () => {
        const npc = book?.npc;
        const keep = at;
        authors = ((await api.json(url.root('/roleplay/diaries'), {signal})).authors ?? []).filter(item => typeof item?.name === 'string' && item.name);
        const known = authors.find(author => author.name === npc);
        if (known) open(known.name, Math.min(keep, known.entries - 1));
        else if (authors.length) open(authors[0].name, null);
        else window.location.reload();
    };
    root.querySelector('[data-edit]').addEventListener('click', () => {
        const entry = book?.entries[at];
        if (!entry) return;
        editorForm.elements.topic.value = entry.topic || '';
        editorForm.elements.text.value = entry.text || '';
        status(root.querySelector('[data-editor-status]'), '');
        editor.showModal();
    });
    editorForm.addEventListener('submit', async event => {
        if (event.submitter?.value !== 'save') return;
        event.preventDefault();
        const entry = book?.entries[at];
        if (!entry) return;
        try {
            await write(String(entry.rowid), 'PATCH', {topic: editorForm.elements.topic.value, text: editorForm.elements.text.value});
            editor.close();
            toast('Entry saved.');
            await reopen();
        } catch (error) {
            if (error?.name !== 'AbortError') status(root.querySelector('[data-editor-status]'), error.message || 'The entry could not be saved.', 'error');
        }
    });
    root.querySelector('[data-delete]').addEventListener('click', async () => {
        const entry = book?.entries[at];
        if (!entry || !window.confirm('Delete this diary entry? This cannot be undone.')) return;
        try {
            await write(String(entry.rowid), 'DELETE', {});
            toast('Entry deleted.');
            await reopen();
        } catch (error) {
            if (error?.name !== 'AbortError') status(bookStatus, error.message || 'The entry could not be deleted.', 'error');
        }
    });
    root.querySelector('[data-delete-all]').addEventListener('click', async () => {
        const words = 'DELETE ALL DIARIES';
        const typed = window.prompt(`This deletes every diary entry, sent letter and journal note, and cannot be undone. Export first to keep a copy.

Type ${words} to continue.`);
        if (typed === null) return;
        if (typed.trim() !== words) { toast('Nothing was deleted: the words did not match.', {kind: 'error'}); return; }
        try {
            const result = await write('delete-all', 'POST', {confirm: words});
            toast(`Deleted ${result.deleted} entries.`);
            window.location.reload();
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The diaries could not be deleted.', {kind: 'error'});
        }
    });

    (async () => {
        try {
            authors = ((await api.json(url.root('/roleplay/diaries'), {signal})).authors ?? []).filter(item => typeof item?.name === 'string' && item.name);
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Diaries could not be read.', 'error');
            return;
        }
        if (!authors.length) {
            status(line, 'No diaries yet. NPCs write them as you travel the Commonwealth together, when diaries are on for them.');
            return;
        }
        status(line, '');
        line.hidden = true;
        layout.hidden = false;
        const asked = (params.get('npc') ?? params.get('person') ?? '').trim();
        const known = authors.find(author => author.name.toLowerCase() === asked.toLowerCase());
        const entry = /^[1-9][0-9]{0,5}$/.test(params.get('entry') ?? '') ? Number(params.get('entry')) - 1 : null;
        open(known ? known.name : authors[0].name, known ? entry : null);
    })();
    return () => { reading++; };
});
