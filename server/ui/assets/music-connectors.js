/**
 * Music Connectors (templates/music-connectors.twig), chevo's music-connectors.js in SYNTH form: one fixed preset per
 * music service, listed like the STT services, from /api/v1/edit/music-connector. The preset in use (MUSIC_CONNECTOR_ID)
 * opens first, then the lowest ID; ?record= opens another. Save PATCHes the changed preset; Test posts the saved preset to
 * /api/v1/music/connector-test with the session token and plays the WAV it answers, without changing the music in use.
 */
SynthUi.page('music', ctx => {
    'use strict';
    const {root, h, api, status, guard, signal, url, data} = ctx;
    const form = root.querySelector('[data-music-editor]');
    const fields = form.elements;
    const models = JSON.parse(data.models || '{}');
    const list = root.querySelector('[data-music-services]');
    const saveStatus = root.querySelector('[data-music-status]');
    const errorBox = root.querySelector('[data-music-error]');
    const draft = form.querySelector('.cw-draft');
    const submit = form.querySelector('[type=submit]');
    const test = form.querySelector('[data-test]');
    const audio = form.querySelector('audio');
    const base = url.edit('/music-connector');
    const ORDER = ['eleven', 'suno', 'minimax', 'ace'];
    const NAMES = {eleven: 'ElevenLabs Music', suno: 'Suno', minimax: 'MiniMax Music', ace: 'ACE-Step'};
    const MONOS = {eleven: 'El', suno: 'Su', minimax: 'Mm', ace: 'AS'};
    const KEYS = {eleven: 'ElevenLabs', suno: 'SunoAPI.org', minimax: 'fal.ai', ace: 'ACE-Step'};
    let pending = false;
    let dirty = false;
    let audioUrl = '';
    const unguard = guard(() => dirty || pending);

    // The fields of the chosen service: its models, ACE-Step's origin, and the duration range it accepts.
    const serviceFields = (driver, model) => {
        const local = driver === 'ace';
        const choices = models[driver] || [model].filter(Boolean);
        fields.model.replaceChildren(...choices.map(id => h('option', {value: id, text: id === 'server-default' ? 'Server default' : id})));
        if (choices.includes(model)) fields.model.value = model;
        fields.model.disabled = choices.length === 1;
        fields.url.disabled = !local;
        form.querySelector('[data-origin]').hidden = !local;
        fields.duration.disabled = driver === 'minimax';
        fields.duration.closest('.field-block').hidden = fields.duration.disabled;
        fields.duration.max = driver === 'eleven' ? '120' : '180';
        form.querySelector('[data-duration]').textContent = '10–' + fields.duration.max + ' seconds';
    };
    const refresh = () => {
        form.querySelector('[data-conversion]').hidden = fields.conversion.value !== 'eleven';
        draft.dataset.state = dirty ? 'dirty' : 'clean';
        draft.textContent = dirty ? 'Unsaved changes.' : 'No unsaved changes.';
        test.disabled = pending || dirty;
        submit.disabled = pending || !dirty;
    };
    // Setup / Test tabs, as on the STT page.
    const tabs = [...form.querySelectorAll('[role=tab]')];
    tabs.forEach(tab => tab.addEventListener('click', () => tabs.forEach(other => {
        const selected = other === tab;
        other.setAttribute('aria-selected', String(selected));
        other.tabIndex = selected ? 0 : -1;
        root.querySelector('#' + other.getAttribute('aria-controls')).hidden = !selected;
    })));

    (async () => {
        try {
            const [rows, active] = await Promise.all([
                // Without the music-connector entity (no music connectors on this server) the list is empty, as in CHIM.
                api.json(base + '?limit=50', {signal}).catch(error => {
                    if (error?.code === 'unknown_entity') return {items: []};
                    throw error;
                }),
                api.json(url.edit('/config/MUSIC_CONNECTOR_ID'), {signal}).then(answer => Number(answer.item?.value) || 0, () => 0),
            ]);
            // A service's preset: the one in use first, then the lowest ID.
            const presets = new Map();
            for (const row of [...rows.items].sort((a, b) => (b.id === active) - (a.id === active) || a.id - b.id)) {
                if (!presets.has(row.driver)) presets.set(row.driver, row);
            }
            const services = ORDER.filter(driver => presets.has(driver));
            const requested = Number(new URLSearchParams(location.search).get('record'));
            const current = rows.items.find(row => row.id === requested) || presets.get(services[0]) || null;
            list.replaceChildren(...services.map(driver => {
                const row = presets.get(driver);
                const on = row.id === current?.id;
                const name = h('a', {class: 'conn-link conn-name', href: url.ui('/configuration', {tab: 'musiccfg', record: String(row.id)}),
                    text: NAMES[driver] || row.service, 'aria-current': on ? 'page' : false});
                return h('li', {}, h('div', {class: 'conn-card cp-card' + (on ? ' active' : '')},
                    h('div', {class: 'conn-head'},
                        h('span', {class: 'conn-badge cw-list-icon', role: 'img', 'aria-label': 'Service: ' + name.textContent},
                            h('span', {class: 'cw-mono', 'aria-hidden': 'true', text: MONOS[driver] || '?'})),
                        name)));
            }));
            if (!services.length) list.replaceWith(h('p', {class: 'cp-note', role: 'alert', text: 'No music presets found. Run the server database migrations to add them.'}));
            if (!current) return;
            const item = (await api.json(base + '/' + current.id, {signal})).item;
            for (const key of ['label', 'driver', 'url', 'style', 'conversion', 'duration']) {
                if (item[key] !== null && fields[key]) fields[key].value = item[key];
            }
            serviceFields(item.driver, item.model);
            form.querySelector('[data-key]').textContent = 'Global default · ' + (KEYS[item.driver] || item.driver) + (item.key_status ? ' · ' + item.key_status : '');
            form.querySelector('[data-music-title]').textContent = NAMES[item.driver] || item.service;
            form.querySelector('[data-preview-voice]').hidden = item.conversion !== 'eleven';
            form.hidden = false;
            form.addEventListener('input', event => {
                if (event.target.matches('[data-no-dirty]')) return;
                dirty = true;
                status(saveStatus, '');
                refresh();
            });
            refresh();
            // Keep the draft after a failed write.
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (pending || !dirty) return;
                pending = true;
                refresh();
                const values = {model: fields.model.value, style: fields.style.value.trim(), conversion: fields.conversion.value,
                    url: fields.url.disabled ? null : fields.url.value.trim().replace(/\/+$/, ''),
                    duration: fields.duration.disabled ? null : fields.duration.valueAsNumber};
                try {
                    await api.json(base + '/' + item.id, {method: 'PATCH', body: values, purpose: api.EDIT, signal});
                    dirty = false;
                    pending = false;
                    location.assign(url.ui('/configuration', {tab: 'musiccfg', record: String(item.id)}));
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    pending = false;
                    status(saveStatus, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
                    refresh();
                }
            });
            test.addEventListener('click', async () => {
                if (pending || dirty) return;
                const voice = item.conversion === 'eleven' ? root.querySelector('#music-voice').value.trim() : '';
                if (item.conversion === 'eleven' && !/^[A-Za-z0-9_-]{1,128}$/.test(voice)) {
                    status(saveStatus, 'Enter an authorised ElevenLabs voice ID to test conversion.', 'error');
                    return;
                }
                pending = true;
                refresh();
                audio.pause();
                audio.hidden = true;
                if (audioUrl) URL.revokeObjectURL(audioUrl);
                status(saveStatus, 'Generating a sample with the saved preset…');
                try {
                    const response = await fetch(url.root('/music/connector-test'), {method: 'POST', cache: 'no-store', credentials: 'same-origin', signal,
                        headers: {'Content-Type': 'application/json', 'X-Synth-Request': 'music-test'},
                        body: JSON.stringify({connector_id: item.id, voice_id: voice, csrf_token: data.csrf})});
                    if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/wav')) {
                        throw new Error('Sample unavailable. Check global keys, the saved options, voice ID, cooldown and daily limit.');
                    }
                    audioUrl = URL.createObjectURL(await response.blob());
                    audio.src = audioUrl;
                    audio.hidden = false;
                    status(saveStatus, 'Sample ready. Press play to listen.');
                } catch (error) {
                    if (error?.name !== 'AbortError') status(saveStatus, error.message, 'error');
                } finally {
                    pending = false;
                    refresh();
                }
            });
        } catch (error) {
            if (error?.name === 'AbortError') return;
            errorBox.textContent = 'The music connectors could not be loaded: ' + error.message;
            errorBox.hidden = false;
        } finally {
            list.removeAttribute('aria-busy');
        }
    })();

    return () => {
        if (audioUrl) URL.revokeObjectURL(audioUrl);
        unguard();
    };
});
