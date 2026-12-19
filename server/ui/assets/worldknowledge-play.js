/**
 * Inspect stored rows. The server resolves the current playthrough on every read. The only writes are the rumors view's
 * Add rumor form (POST /edit/worldknowledge/rumor) and a told fact's Extend (POST /edit/worldknowledge/rumor/{id}/extend),
 * both on a click, with X-Synth-Request: edit-api.
 */
SynthUi.page('worldknowledge-play', ctx => {
    'use strict';
    const {root, data, h, api, signal, url, status} = ctx;
    const get = key => root.querySelector('[data-' + key + ']');
    const records = get('records'), line = get('status'), find = get('find');
    const next = get('next'), prev = get('prev'), refresh = get('refresh'), scope = get('scope');
    const limit = 25, adder = root.querySelector('[data-add-rumor]');
    let offset = 0, lastScope = '';
    const ticks = value => 'Day ' + (Math.floor(value / 10000000) + 1) + ' · ' + String(value) + ' ticks';
    const entry = item => {
        const fields = h('dl');
        const field = (name, value) => fields.append(h('dt', {class: 'synth-muted', text: name}), h('dd', {text: value}));
        let title, note;
        if (data.view === 'world') {
            title = item.quest_name || item.quest_form_id;
            note = (item.kind === 'stage' ? 'Stage ' + item.stage : item.kind) + (item.failed ? ' · Failed' : '');
            field('Quest', item.quest_plugin + ' · ' + item.quest_form_id);
            field('Recorded by', item.source);
        } else if (data.view === 'people') {
            title = item.reader_tag + ' → ' + item.subject_name;
            note = item.level + ' · ' + item.rule.replaceAll('_', ' ');
            field('Reader tag', item.reader_tag);
            field('Subject tag', item.subject_tag);
        } else {
            title = item.fact_text;
            note = (item.source === 'manual' ? 'Hand-written rumor'
                : {crime: 'Witnessed crime', death: 'Death', downed: 'Downed', party: 'Party change', rumor: 'Rumor of the day', happening: 'Happening'}[item.rule] || item.rule)
                + (item.severity ? ' · ' + item.severity[0].toUpperCase() + item.severity.slice(1) : '') + ' · '
                + (item.expires_gamets === null ? (item.expired ? 'Outside the 10-day window' : 'Within the 10-day window')
                    : (item.expired ? 'No longer told' : 'Told until ' + ticks(item.expires_gamets).split(' · ')[0]));
            if (data.view === 'rumors') {
                const reached = item.spread.filter(step => step.reached).length;
                note += ' · ' + reached + ' of ' + item.spread.length + ' spread steps reached';
            }
            field('Subject', item.subject_name + ' · ' + item.subject_tag);
            field('Initial audience', item.audience.join(', '));
            if (item.severity) field('Severity', item.severity + ' · score ' + item.score
                + (item.expires_gamets === null ? '' : ' · told until ' + ticks(item.expires_gamets)));
            if (item.renewed_gamets !== null) field('Renewed', ticks(item.renewed_gamets));
            if (item.judge) field('Rumor judge', item.judge === 'none' ? 'Would not spread: witnesses only' : 'Would spread');
            if (!item.spread.length) field('Spread', item.source === 'manual' ? 'Never spreads' : 'Witnesses only');
            for (const step of item.spread) {
                field(step.reached ? 'Reached' : 'Scheduled', ticks(step.after) + ' · ' + step.tags.join(', '));
            }
            if (!item.expired) {
                const days = h('input', {type: 'number', min: 1, max: 365, value: 7, required: true, 'aria-label': 'Game days'});
                const form = h('form', {class: 'synth-toolbar', 'data-extend': true}, days, h('button', {type: 'submit', text: 'Extend'}));
                form.addEventListener('submit', event => {
                    event.preventDefault();
                    write(form, '/worldknowledge/rumor/' + item.fact_id + '/extend', {days: Number(days.value)}, 'Rumor extended.');
                });
                return h('details', {}, h('summary', {}, h('strong', {text: title}), note,
                    h('small', {class: 'synth-muted', text: ticks(item.gamets)})), fields, form);
            }
        }
        return h('details', {}, h('summary', {}, h('strong', {text: title}), note,
            h('small', {class: 'synth-muted', text: ticks(item.gamets)})), fields);
    };
    function filter() {
        const query = find.value.trim().toLowerCase();
        let visible = 0;
        for (const row of records.children) {
            row.hidden = !row.textContent.toLowerCase().includes(query);
            if (!row.hidden) visible++;
        }
        const count = records.childElementCount;
        status(line, count ? 'Records ' + (offset + 1) + '–' + (offset + count) + (query ? ' · ' + visible + ' matching' : '')
            : 'No records in this view at the loaded game time.');
    }
    async function load(start) {
        const opener = document.activeElement;
        next.disabled = prev.disabled = refresh.disabled = find.disabled = true;
        records.replaceChildren();
        scope.textContent = find.value = '';
        status(line, 'Reading playthrough…');
        try {
            const query = new URLSearchParams({view: data.view, limit, offset: start});
            const result = await api.json(url.root('/control/worldknowledge-play?' + query), {signal});
            if (!result.scope) {
                status(line, 'One active playthrough with a game clock is required. Load a save and refresh.');
                return;
            }
            const {playthrough, variant, ticks: now} = result.scope;
            const current = JSON.stringify([playthrough, variant]);
            if (start && lastScope !== current) {
                status(line, 'The active playthrough changed. Refresh to start again.');
                return;
            }
            lastScope = current;
            offset = start;
            scope.textContent = playthrough + ' · ' + variant + ' · ' + ticks(now);
            records.replaceChildren(...result.items.map(entry));
            prev.disabled = !offset;
            next.disabled = !result.has_more;
            find.disabled = !result.items.length;
            filter();
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, 'Playthrough records could not be read. Try refreshing.', 'error');
        } finally {
            refresh.disabled = false;
            if (!signal.aborted && document.activeElement === document.body && [refresh, prev, next].includes(opener)) {
                (opener.disabled ? refresh : opener).focus();
            }
        }
    }
    // One click-only write, then the current page is read again; resolves whether it was stored.
    async function write(form, path, body, done) {
        const buttons = [...form.querySelectorAll('button')];
        buttons.forEach(button => { button.disabled = true; });
        try {
            await api.json(url.edit(path), {method: 'POST', body, purpose: api.EDIT, signal});
            await load(offset);
            status(line, done);
            return true;
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message, 'error');
            return false;
        } finally {
            buttons.forEach(button => { button.disabled = false; });
        }
    }
    adder?.addEventListener('submit', event => {
        event.preventDefault();
        const fields = adder.elements;
        write(adder, '/worldknowledge/rumor', {where: fields.where.value.trim(), text: fields.text.value.trim(),
            lifetime_days: Number(fields.days.value)}, 'Rumor added.').then(stored => {
            if (stored) fields.text.value = '';
        });
    });
    find.addEventListener('input', filter);
    refresh.addEventListener('click', () => load(0));
    prev.addEventListener('click', () => load(offset - limit));
    next.addEventListener('click', () => load(offset + limit));
    load(0);
});
