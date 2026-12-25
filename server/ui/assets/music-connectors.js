/**
 * Music Connectors (templates/music-connectors.twig): one fixed preset per music service from
 * /api/v1/edit/music-connector. The preset in use (MUSIC_CONNECTOR_ID) opens first, then the first preset in service
 * order; ?record= opens another. Save PATCHes the changed preset; Test posts the saved preset to
 * /api/v1/music/connector-test with X-Synth-Request and X-CSRF-Token headers and plays the returned WAV.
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

    // Block sidebar preset switching while a Save or audition request is in flight.
    list.addEventListener('click', event => {
        if (!pending) return;
        if (event.target.closest('a.conn-link')) event.preventDefault();
    });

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
        list.classList.toggle('is-pending', pending);
        for (const link of list.querySelectorAll('a.conn-link')) {
            if (pending) link.setAttribute('aria-disabled', 'true');
            else link.removeAttribute('aria-disabled');
        }
    };

    // Setup / Test tabs with keyboard navigation.
    const tabs = [...form.querySelectorAll('[role=tab]')];
    const selectTab = (tab, focus = false) => {
        tabs.forEach(other => {
            const selected = other === tab;
            other.setAttribute('aria-selected', String(selected));
            other.tabIndex = selected ? 0 : -1;
            root.querySelector('#' + other.getAttribute('aria-controls')).hidden = !selected;
        });
        if (focus) tab.focus();
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selectTab(tab));
        tab.addEventListener('keydown', event => {
            const next = {ArrowRight: (index + 1) % tabs.length, ArrowLeft: (index - 1 + tabs.length) % tabs.length,
                Home: 0, End: tabs.length - 1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            selectTab(tabs[next], true);
        });
    });

    const paintCardMeta = (card, row, activeId) => {
        const pills = card.querySelector('[data-card-pills]');
        const badges = [];
        if (row.id === activeId) badges.push(h('span', {class: 'synth-pill is-ok', text: 'Active'}));
        if (row.key_status === 'Global key linked') badges.push(h('span', {class: 'conn-badge', text: 'API key'}));
        pills.replaceChildren(...badges);
        pills.hidden = badges.length === 0;
    };

    const paintItemDetails = item => {
        form.querySelector('[data-key]').textContent = 'Global default · ' + (KEYS[item.driver] || item.driver)
            + (item.key_status ? ' · ' + item.key_status : '');
        const title = form.querySelector('[data-music-title]');
        title.textContent = NAMES[item.driver] || item.service;
        title.dataset.musicIcon = item.driver || '';
        const manageLink = root.querySelector('#music-key-help a');
        if (manageLink && item.id) {
            manageLink.href = url.ui('/configuration', {tab: 'keys', from: 'musiccfg', from_record: String(item.id)});
        }
        form.querySelector('[data-preview-voice]').hidden = item.conversion !== 'eleven';
    };

    (async () => {
        try {
            const [rows, active] = await Promise.all([
                api.json(base + '?limit=50', {signal}).catch(error => {
                    if (error?.code === 'unknown_entity') return {items: []};
                    throw error;
                }),
                api.json(url.edit('/config/MUSIC_CONNECTOR_ID'), {signal}).then(answer => Number(answer.item?.value) || 0, () => 0),
            ]);
            // One fixed preset per service: the one in use first, then the lowest ID.
            const presets = new Map();
            for (const row of [...rows.items].sort((a, b) => (b.id === active) - (a.id === active) || a.id - b.id)) {
                if (!presets.has(row.driver)) presets.set(row.driver, row);
            }
            const services = ORDER.filter(driver => presets.has(driver));
            const requested = Number(new URLSearchParams(location.search).get('record'));
            const activeRow = rows.items.find(row => row.id === active) || null;
            const current = rows.items.find(row => row.id === requested) || activeRow || presets.get(services[0]) || null;
            const cards = new Map();
            list.replaceChildren(...services.map(driver => {
                const row = presets.get(driver);
                const on = row.id === current?.id;
                const name = h('a', {class: 'conn-link conn-name', href: url.ui('/configuration', {tab: 'musiccfg', record: String(row.id)}),
                    text: NAMES[driver] || row.service, 'data-music-icon': driver, 'aria-current': on ? 'page' : false});
                const pills = h('div', {class: 'conn-pills', 'data-card-pills': ''});
                const card = h('div', {class: 'conn-card cp-card' + (on ? ' active' : ''), 'data-preset-id': String(row.id)},
                    h('div', {class: 'conn-head'}, name),
                    pills);
                card.addEventListener('click', event => {
                    if (pending || event.target.closest('a, button')) return;
                    name.click();
                });
                paintCardMeta(card, row, active);
                cards.set(row.id, card);
                return h('li', {}, card);
            }));
            if (!services.length) list.replaceWith(h('p', {class: 'cp-note', role: 'alert', text: 'No music presets found. Run the server database migrations to add them.'}));
            if (!current) return;
            let item = (await api.json(base + '/' + current.id, {signal})).item;
            for (const key of ['label', 'driver', 'url', 'style', 'conversion', 'duration']) {
                if (item[key] !== null && fields[key]) fields[key].value = item[key];
            }
            serviceFields(item.driver, item.model);
            paintItemDetails(item);
            if (cards.has(item.id)) paintCardMeta(cards.get(item.id), item, active);
            form.hidden = false;
            form.addEventListener('input', event => {
                if (event.target === fields.style) fields.style.setCustomValidity('');
                if (event.target.matches('[data-no-dirty]')) return;
                dirty = true;
                status(saveStatus, '');
                refresh();
            });
            refresh();
            // Switch to Setup before reportValidity so hidden controls never raise focusability errors.
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (pending || !dirty) return;
                fields.style.setCustomValidity(fields.style.value.trim() ? '' : 'Enter a musical style.');
                if (!form.checkValidity()) {
                    selectTab(tabs[0]);
                    form.reportValidity();
                    return;
                }
                pending = true;
                refresh();
                status(saveStatus, 'Saving…');
                const values = {model: fields.model.value, style: fields.style.value.trim(), conversion: fields.conversion.value,
                    url: fields.url.disabled ? null : fields.url.value.trim().replace(/\/+$/, ''),
                    duration: fields.duration.disabled ? null : fields.duration.valueAsNumber};
                try {
                    const answer = await api.json(base + '/' + item.id, {method: 'PATCH', body: values, purpose: api.EDIT, signal});
                    item = answer.item || {...item, ...values};
                    for (const key of ['label', 'driver', 'url', 'style', 'conversion', 'duration']) {
                        if (item[key] !== null && fields[key]) fields[key].value = item[key];
                    }
                    serviceFields(item.driver, item.model);
                    paintItemDetails(item);
                    if (cards.has(item.id)) paintCardMeta(cards.get(item.id), item, active);
                    dirty = false;
                    pending = false;
                    status(saveStatus, 'Saved.');
                    refresh();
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
                audio.removeAttribute('src');
                audio.load();
                if (audioUrl) {
                    URL.revokeObjectURL(audioUrl);
                    audioUrl = '';
                }
                status(saveStatus, 'Generating a sample with the saved preset…');
                try {
                    const response = await fetch(url.root('/music/connector-test'), {method: 'POST', cache: 'no-store', credentials: 'same-origin', signal,
                        headers: {'Content-Type': 'application/json', 'X-Synth-Request': 'music-test', 'X-CSRF-Token': data.csrf},
                        body: JSON.stringify({connector_id: item.id, voice_id: voice, csrf_token: data.csrf})});
                    if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/wav')) {
                        let detail = '';
                        try { detail = (await response.json())?.error || ''; } catch { /* non-JSON body */ }
                        throw new Error(detail || 'Sample unavailable. Check global keys, the saved options, voice ID, cooldown and daily limit.');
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
        if (audioUrl) {
            URL.revokeObjectURL(audioUrl);
            audioUrl = '';
        }
        unguard();
    };
});
