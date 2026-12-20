/**
 * Inspect stored rows. The server resolves the current playthrough on every read. Add, Extend, Suppress and Restore
 * require an explicit action with X-Synth-Request: edit-api.
 */
SynthUi.page('worldknowledge-play', ctx => {
    'use strict';
    const {root, data, h, api, signal, url, status} = ctx;
    const get = key => root.querySelector('[data-' + key + ']');
    const records = get('records'), line = get('status'), filters = get('filters');
    const next = get('next'), prev = get('prev'), refresh = get('refresh'), scope = get('scope');
    const limit = 25, adder = root.querySelector('[data-add-rumor]');
    let offset = 0, lastScope = '', playthrough = '', loadKey = '', writable = false;
    let applied = {};
    // Keep the last submitted location and lifetime available for another rumor on this load.
    const options = () => adder && JSON.stringify([adder.elements.where.value, adder.elements.days.value]);
    let savedOptions = options();
    const hasDraft = () => Boolean(adder?.elements.text.value) || options() !== savedOptions;
    const releaseGuard = ctx.guard(() => hasDraft() || records.inert);
    // Link to the owning editor, including when a setting has moved to Common.
    function settings(values) {
        const names = {INFINIUM: 'World Knowledge', GAMEPLAY: 'Gameplay learning', RUMOR_SCANNER: 'Daily scan',
            RUMOR_JUDGE: 'Rumor judge', RUMOR_SCAN_MAX_CHARS: 'Characters per scan', RUMOR_SCAN_MAX_PER_DAY: 'Rumors per day',
            GROUP_DEATHS_MIN: 'Deaths per group', GROUP_DEATHS_WINDOW_HOURS: 'Grouping window (hours)',
            RUMOR_RETIRE_AFTER_DAYS: 'Delete after expiry (days, 0 keeps)'};
        for (const [key, value] of Object.entries(values)) {
            const label = names[key] || key.replace('RUMOR_LIFETIME_', '').toLowerCase() + ' lifetime (days)';
            const href = url.ui('/configuration?tab=settings') + '#setting-global-WORLDKNOWLEDGE_' + key;
            if (typeof value === 'boolean') {
                get('switches').append(h('a', {href, text: label + ' · ' + (value ? 'On' : 'Off')}));
            } else {
                get('settings').append(h('dt', {text: label}), h('dd', {}, h('a', {href, text: String(value)})));
            }
        }
    }
    const ticks = value => 'Day ' + (Math.floor(value / 10000000) + 1) + ' · ' + String(value) + ' ticks';
    const entry = item => {
        const fields = h('dl');
        const field = (name, value) => fields.append(h('dt', {class: 'synth-muted', text: name}), h('dd', {text: value}));
        let title, note, controls;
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
                    : (item.expired ? 'No longer told' : 'Expiry · ' + ticks(item.expires_gamets).split(' · ')[0]));
            if (item.suppressed) note = 'Suppressed · ' + note;
            if (data.view === 'rumors') {
                const reached = item.spread.filter(step => step.reached).length;
                note += ' · ' + reached + ' of ' + item.spread.length + ' spread steps reached';
            }
            field('Subject', item.subject_name + ' · ' + item.subject_tag);
            field('Initial audience', item.audience.join(', '));
            if (item.severity) field('Severity', item.severity + ' · score ' + item.score
                + (item.expires_gamets === null ? '' : ' · expiry ' + ticks(item.expires_gamets)));
            if (item.renewed_gamets !== null) field('Renewed', ticks(item.renewed_gamets));
            if (item.judge) field('Rumor judge', item.judge === 'none' ? 'Would not spread: witnesses only' : 'Would spread');
            if (!item.spread.length) field('Spread', item.source === 'manual' ? 'Never spreads' : 'Witnesses only');
            for (const step of item.spread) {
                const label = item.suppressed ? 'Suppressed' : item.judge === 'none' ? 'Blocked by judge' : step.reached ? 'Reached'
                    : step.expired_before_spread ? 'Expired before spreading' : 'Scheduled';
                field(label, ticks(step.after) + ' · ' + step.tags.join(', '));
            }
            if (writable && item.revision && Number.isSafeInteger(item.fact_id)) {
                const action = item.suppressed ? 'restore' : 'suppress';
                const button = h('button', {type: 'button', text: item.suppressed ? 'Restore' : 'Suppress'});
                button.addEventListener('click', () => {
                    write(button, '/worldknowledge/rumor/' + item.fact_id + '/' + action, {revision: item.revision},
                        item.suppressed ? (item.expired ? 'Restored, still expired.' : 'Rumor restored.') : 'Rumor suppressed.');
                });
                controls = h('div', {class: 'synth-toolbar'}, button);
            }
            if (controls && !item.expired && !item.suppressed) {
                const days = h('input', {type: 'number', min: 1, max: 365, value: 7, required: true, 'aria-label': 'Game days'});
                const form = h('form', {class: 'synth-toolbar', 'data-extend': true}, days, h('button', {type: 'submit', text: 'Extend'}));
                form.addEventListener('submit', event => {
                    event.preventDefault();
                    write(form, '/worldknowledge/rumor/' + item.fact_id + '/extend', {days: Number(days.value)}, 'Rumor extended.');
                });
                controls.append(form);
            }
        }
        const details = h('details', {}, h('summary', {}, h('strong', {text: title}), note,
            h('small', {class: 'synth-muted', text: ticks(item.gamets)})), fields);
        if (controls) details.append(controls);
        return details;
    };
    // Pager requests keep the last submitted filters, even while the next search is being typed.
    async function load(start, notice = '') {
        const opener = document.activeElement;
        filters.inert = true;
        next.disabled = prev.disabled = refresh.disabled = true;
        writable = false;
        if (adder) adder.querySelector('button').disabled = true;
        records.replaceChildren();
        get('switches')?.replaceChildren();
        get('settings')?.replaceChildren();
        scope.textContent = '';
        status(line, 'Reading playthrough…');
        try {
            const query = new URLSearchParams({view: data.view, limit, offset: start, ...applied});
            const result = await api.json(url.root('/control/worldknowledge-play?' + query), {signal});
            if (result.settings) settings(result.settings);
            if (!result.scope) {
                status(line, notice + 'One active playthrough with a game clock is required. Load a save and refresh.');
                return;
            }
            playthrough = result.scope.playthrough;
            const {variant, ticks: now} = result.scope;
            loadKey = result.scope.load_key;
            const current = JSON.stringify([playthrough, variant, loadKey]);
            if (start && lastScope !== current) {
                status(line, notice + 'The active playthrough changed. Refresh to start again.');
                return;
            }
            if (adder && lastScope && lastScope !== current) {
                if (hasDraft() && !window.confirm('The loaded game changed. Discard the previous rumor draft?')) {
                    status(line, 'Draft kept. Copy it or return to the original load before refreshing.');
                    return;
                }
                adder.reset();
                savedOptions = options();
            }
            lastScope = current;
            if (result.counts) {
                const {facts, people, rumors, last_scan: scanned} = result.counts;
                get('switches').append(h('small', {class: 'synth-muted', text: scanned == null
                    ? 'No scanned day recorded' : 'Last scanned · ' + ticks(scanned).split(' · ')[0]}));
                get('switches').prepend(h('strong', {text: facts + ' facts · ' + people + ' acquaintances · ' + rumors + ' rumors'}));
            }
            writable = result.settings?.GAMEPLAY === true && Boolean(loadKey);
            offset = start;
            scope.textContent = playthrough + ' · ' + variant + ' · ' + ticks(now);
            records.replaceChildren(...result.items.map(entry));
            if (adder) adder.querySelector('button').disabled = !writable;
            prev.disabled = !offset;
            next.disabled = !result.has_more;
            const count = result.items.length;
            status(line, notice + (count ? 'Records ' + (offset + 1) + '–' + (offset + count) + ' of ' + result.total
                : offset ? 'No more records. Return to newer entries.' : 'No matching records at the loaded game time.'));
        } catch (error) {
            writable = false;
            if (error?.name !== 'AbortError') status(line, notice + 'Playthrough records could not be read. Try refreshing.', 'error');
        } finally {
            filters.inert = false;
            refresh.disabled = false;
            if (!signal.aborted && document.activeElement === document.body && filters.contains(opener)) {
                (opener.disabled ? refresh : opener).focus();
            }
        }
    }
    // One click-only write, then the current page is read again; resolves whether it was stored.
    async function write(form, path, body, done) {
        if (!writable || filters.inert || !root.contains(form)) return false;
        filters.inert = records.inert = true;
        if (adder) adder.inert = true;
        try {
            const reply = await api.json(url.edit(path), {method: 'POST', body: {...body, playthrough, load_key: loadKey}, purpose: api.EDIT, signal});
            if (reply.ok !== true || !Number.isSafeInteger(reply.fact_id)
                || (body.revision && (path !== '/worldknowledge/rumor/' + reply.fact_id + '/' + (reply.suppressed ? 'suppress' : 'restore')
                    || typeof reply.suppressed !== 'boolean'))) {
                throw new Error('The edit could not be confirmed.');
            }
            if (form === adder) {
                savedOptions = options();
                adder.elements.text.value = '';
            }
            await load(form === adder ? 0 : offset, done + ' ');
            return true;
        } catch (error) {
            // An interrupted response may have committed. Keep drafts, but require a fresh read before retrying.
            writable = false;
            if (adder) adder.querySelector('button').disabled = true;
            records.querySelectorAll('button').forEach(button => { button.disabled = true; });
            if (error?.name !== 'AbortError') status(line, error.message + ' Refresh to check the saved state.', 'error');
            return false;
        } finally {
            filters.inert = records.inert = false;
            if (adder) adder.inert = false;
            if (!signal.aborted && document.activeElement === document.body) refresh.focus();
        }
    }
    adder?.addEventListener('submit', event => {
        event.preventDefault();
        const fields = adder.elements;
        write(adder, '/worldknowledge/rumor', {where: fields.where.value.trim(), text: fields.text.value.trim(),
            lifetime_days: Number(fields.days.value)}, 'Rumor added.');
    });
    filters.addEventListener('submit', event => {
        event.preventDefault();
        applied = Object.fromEntries(new FormData(filters));
        load(0);
    });
    refresh.addEventListener('click', () => load(0));
    prev.addEventListener('click', () => load(offset - limit));
    next.addEventListener('click', () => load(offset + limit));
    load(0);
    return releaseGuard;
});
