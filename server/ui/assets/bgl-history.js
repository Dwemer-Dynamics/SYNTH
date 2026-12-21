SynthUi.page('bglhistory', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const form = $('[data-filters]');
    const fields = form.elements;
    const line = $('[data-status]');
    const params = new URLSearchParams(location.search);
    const pt = params.get('playthrough') || 'current';
    const npc = params.get('npc') || '';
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
    const kinds = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move',
        conversation: 'Conversation', meeting: 'Meeting', work: 'Work', rest: 'Rest'};
    const page = (playthrough, filters = {}) => url.ui('/', {section: 'roleplay', tab: 'bglhistory', playthrough, ...filters});
    const query = (params.get('q') || '').slice(0, 128);
    const kind = Object.hasOwn(kinds, params.get('kind')) ? params.get('kind') : '';

    const load = async () => {
        if (!/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/.test(pt) || (npc && !/^0x[0-9A-F]{8}$/.test(npc))) {
            throw new Error('Invalid selection');
        }
        const body = await api.json(url.root('/edit/bgl/' + encodeURIComponent(pt) + '/history' +
            (npc ? '?npc=' + encodeURIComponent(npc) : '')), {signal});
        const chosen = body.playthrough_id;
        if (!chosen) return status(line, 'No playthrough has NPCs yet.');
        fields.playthrough.replaceChildren(...body.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + (row.playthrough_id === body.loaded_playthrough_id ? ' · loaded' : '')})));
        fields.playthrough.value = chosen;
        fields.npc.append(...body.roster.map(row => h('option', {value: row.form_id, text: row.name + ' · ' + row.form_id})));
        fields.npc.value = npc;
        fields.kind.append(...Object.entries(kinds).map(([value, text]) => h('option', {value, text})));
        fields.kind.value = kind;
        fields.q.value = query;
        $('[data-clear]').href = page(chosen);
        $('[data-clear]').hidden = !(npc || kind || query);
        $('[data-map]').href = url.ui('/', {section: 'roleplay', tab: 'bglmap', playthrough: chosen, npc});
        $('[data-roster]').href = url.ui('/', {section: 'roleplay', tab: 'bgl', playthrough: chosen, npc});
        fields.playthrough.addEventListener('change', () => location.assign(page(fields.playthrough.value)));
        form.addEventListener('submit', event => {
            event.preventDefault();
            location.assign(page(chosen, {npc: fields.npc.value, kind: fields.kind.value, q: fields.q.value.trim()}));
        });
        form.hidden = false;

        // Type and search narrow this NPC's loaded window, never older rows outside it.
        const needle = query.trim().toLocaleLowerCase();
        const shown = body.entries.filter(entry => (!kind || entry.kind === kind) &&
            (!needle || [entry.text, entry.title, entry.name, entry.reason].some(value =>
                typeof value === 'string' && value.toLocaleLowerCase().includes(needle))));
        const count = body.entries.length;
        const selected = body.roster.find(row => row.form_id === npc);
        if (selected) root.querySelector('h1').textContent = 'History of ' + selected.name;
        status(line, !count ? 'Nothing written yet.' : !shown.length ? 'No loaded entry matches these filters.' :
            (kind || needle ? shown.length + ' of ' : '') + count + (count === 1 ? ' entry' : ' newest entries') +
            (kind || needle ? (shown.length === 1 ? ' matches' : ' match') + ' the filters.' : '.'));
        $('tbody').replaceChildren(...shown.map(entry => {
            const meta = [entry.title, entry.status, entry.place].filter(Boolean).join(' · ');
            return h('tr', {},
                h('td', {class: 'control-nowrap'}, entry.date || '—', h('br'), h('small', {class: 'synth-muted'}, h('time', {class: 'control-time', datetime: String(entry.created_at ?? ''), title: String(entry.created_at ?? ''), text: formatLocalTime(entry.created_at)}))),
                h('td', {}, h('a', {href: page(chosen, {npc: entry.form_id, kind, q: query}), text: entry.name})),
                h('td', {}, h('strong', {text: kinds[entry.kind]}), meta && h('span', {class: 'synth-muted', text: ' · ' + meta}),
                    h('p', {text: entry.text}),
                    entry.reason && !entry.text.includes(entry.reason) && h('p', {text: 'Reason: ' + entry.reason}),
                    !!entry.lines?.length && h('details', {}, h('summary', {text: 'Show conversation (' + entry.lines.length + ' lines)'}),
                        h('ul', {}, entry.lines.map(row => h('li', {}, h('strong', {text: row.speaker + ': '}), row.text))))));
        }));
        $('[data-region]').hidden = !shown.length;
    };

    load().catch(error => {
        if (error?.name === 'AbortError') return;
        status(line, 'History could not be read for this selection. ', 'error');
        line.append(h('a', {href: page('current'), text: 'Open current history'}));
    });
});
