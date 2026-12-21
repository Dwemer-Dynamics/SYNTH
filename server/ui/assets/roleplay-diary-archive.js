/**
 * Diary Archive (templates/roleplay-diary-archive.twig, R13d; formerly ui/diaries.php): GET /api/v1/roleplay/diary-archive
 * with the author, role, playthrough, search and page filters, which live in the address. Each entry opens in place.
 * Read-only.
 */
SynthUi.page('roleplay-diary-archive', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const list = root.querySelector('[data-entries]');
    const pager = root.querySelector('[data-pager]');
    const clear = root.querySelector('[data-clear]');
    const ROLES = {npc: 'NPC', player: 'Player', narrator: 'Narrator'};
    const KEYS = ['author', 'role', 'save', 'search'];
    const params = new URLSearchParams(window.location.search);
    const view = Object.fromEntries(KEYS.map(key => [key, params.get(key) ?? '']));
    view.page = /^[1-9][0-9]{0,4}$/.test(params.get('page') ?? '') ? Number(params.get('page')) : 1;
    let filled = false;
    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        const text = String(value).trim();
        if (!text) return '';
        const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
        const date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
    const when = value => { const t = Date.parse(value); return Number.isNaN(t) ? 'Date unavailable' : formatLocalTime(value); };
    // Consistent "Diaries" naming on the header action link.
    root.querySelectorAll('a[href*="tab=diaries"]').forEach(link => {
        if (link.textContent.trim().toLowerCase() === 'diary books') link.textContent = 'Diaries';
    });

    const load = async () => {
        const query = Object.fromEntries(Object.entries(view).filter(([key, value]) => value !== '' && !(key === 'page' && value === 1)).map(([key, value]) => [key, String(value)]));
        history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'diaryarchive', ...query}));
        clear.hidden = KEYS.every(key => view[key] === '');
        clear.href = url.ui('/', {section: 'roleplay', tab: 'diaryarchive'});
        status(line, 'Loading diaries…');
        try {
            const data = await api.json(url.root('/roleplay/diary-archive' + (Object.keys(query).length ? '?' + new URLSearchParams(query) : '')), {signal});
            if (!filled) {
                form.elements.author.append(...data.authors.map(author => h('option', {value: author.author_key, text: author.author + ' · ' + (ROLES[author.role] ?? author.role)})));
                form.elements.save.append(...data.saves.map(save => h('option', {value: save.save_key, text: (save.player_name || 'Sole Survivor') + ' · ' + when(save.written_at) + ' · ' + String(save.save_key).slice(0, 4)})));
                KEYS.forEach(key => { form.elements[key].value = view[key]; });
                filled = true;
            }
            view.page = data.filters.page;
            status(line, data.total === 0 ? (KEYS.some(key => view[key] !== '') ? 'No matching entries. Try another author, playthrough or search.'
                : 'No diaries written yet. In game, point at an NPC, open SYNTH Control and choose Write Diary.') : data.total + (data.total === 1 ? ' entry' : ' entries') + ', newest first.');
            list.replaceChildren(...data.entries.map((entry, index) => h('details', {class: 'synth-card diary-archive-entry', open: index === 0},
                h('summary', {}, h('strong', {text: entry.topic || 'Untitled'}), h('span', {class: 'synth-muted'}, ' · ' + entry.author + ' · ' + (ROLES[entry.role] ?? entry.role) + ' · ', h('time', {class: 'control-time', datetime: String(entry.written_at ?? ''), title: String(entry.written_at ?? ''), text: when(entry.written_at)}))),
                entry.location ? h('p', {class: 'synth-muted', text: entry.location}) : null,
                h('div', {class: 'diary-text'}, ...String(entry.content ?? '').split(/\n{2,}/).map(part => h('p', {text: part}))),
                h('p', {class: 'synth-muted', title: 'Save ' + String(entry.save_key ?? ''), text: 'Save ' + String(entry.save_key ?? '').slice(0, 4)}))));
            pager.hidden = data.pages <= 1;
            root.querySelector('[data-range]').textContent = 'Page ' + view.page + ' of ' + data.pages;
            root.querySelector('[data-previous]').disabled = view.page <= 1;
            root.querySelector('[data-next]').disabled = view.page >= data.pages;
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Diaries could not be loaded.', 'error');
        }
    };
    form.addEventListener('submit', event => {
        event.preventDefault();
        KEYS.forEach(key => { view[key] = form.elements[key].value.trim(); });
        view.page = 1;
        load();
    });
    root.querySelector('[data-previous]').addEventListener('click', () => { view.page = Math.max(1, view.page - 1); load(); });
    root.querySelector('[data-next]').addEventListener('click', () => { view.page += 1; load(); });
    load();
});
