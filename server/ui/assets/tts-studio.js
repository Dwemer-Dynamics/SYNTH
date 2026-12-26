/**
 * TTS Studio (templates/tts-studio.twig), chevo's tts-studio.js and tts-studio-providers.js in SYNTH form. The open tab
 * is data-studio-tab:
 *   samples    the Voice Library from POST /voice/samples.php (metadata only), the chosen voice's facts, Play sample
 *              (POST /tts/voice-sample-audio), Replace Sample and Audition;
 *   <provider> the saved connectors whose driver is data-driver (GET /edit/tts-connector) and Audition through them,
 *              and voice cloning: GET /tts/cloning/<tab> (local samples, cached clones, no provider call) and
 *              POST /tts/cloning/<tab>/<check|speakers|sync|resync|delete|forget>, one voice per request; the batch
 *              sends voices one by one (Cartesia 2 s and Inworld 3 s apart) and stops at a rate limit;
 *   fallbacks  each TTS connector's default_male_voice_id and default_female_voice_id metadata, saved with PATCH /edit/tts-connector/{id}.
 * Both the samples and provider tabs upload samples (multipart POST /tts/voice-samples/upload) into data/voices.
 * Reading the page contacts no provider. Play sample reads the stored file; Audition is one provider call
 * each (POST /voice/preview.php), only when pressed, one at a time; cloning calls the provider only from its buttons.
 * The voice and cloning routes take the session token data-csrf; cloning and upload also send X-Synth-Request: edit-api.
 */
SynthUi.page('tts-studio', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard, data} = ctx;
    const tab = data.studioTab;
    const statusLine = root.querySelector('[data-status]');
    const player = root.querySelector('[data-player]');
    const audio = root.querySelector('[data-audio]');
    const nowPlaying = root.querySelector('[data-now-playing]');
    const DEFAULT_LINE = 'Patrolling the Commonwealth almost makes you wish for a Nuclear Winter.';
    const VOICE_ID = /^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/;
    let objectUrl = '';
    let speaking = false;
    let sampleOwner = null;
    let playingSample = false;
    let statusOwner = null;

    // Uploads, searches and playback share a line. Only its latest writer can retire a message.
    const report = (text, kind, owner = null) => {
        statusOwner = owner;
        status(statusLine, text, kind);
    };
    let samples = [];

    const quiet = error => error?.name === 'AbortError';
    const sizeText = bytes => (bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MiB' : Math.max(1, Math.round(bytes / 1024)) + ' KiB');

    // Posts JSON to a voice route and plays the WAV it answers. Errors keep the route's fixed text.
    const playFrom = async (path, body, label, button, owner = null) => {
        if (speaking) return;
        speaking = true;
        const current = () => !signal.aborted && (!owner || owner === sampleOwner);
        if (owner) sampleOwner = owner;
        if (button) button.disabled = true;
        const request = owner || {};
        report(label + '…', 'status', request);
        try {
            const response = await fetch(url.root(path), {
                method: 'POST', cache: 'no-store', credentials: 'same-origin', signal,
                headers: {'Content-Type': 'application/json', Accept: 'audio/wav, application/json'},
                body: JSON.stringify({...body, csrf_token: data.csrf}),
            });
            if (!response.ok) {
                const answer = await response.json().catch(() => ({}));
                throw new Error(typeof answer.error === 'string' ? answer.error : 'The server answered HTTP ' + response.status + '.');
            }
            const fallback = response.headers.get('X-Voice-Fallback') === '1';
            const blob = await response.blob();
            if (!current()) return;
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = URL.createObjectURL(blob);
            playingSample = !!owner;
            audio.src = objectUrl;
            player.hidden = false;
            nowPlaying.textContent = label + (fallback ? ' (no saved voice, so the connector\'s fallback voice spoke)' : '');
            if (statusOwner === request) report('', 'status', request);
            const playing = objectUrl;
            audio.play().catch(() => {
                if (current() && playing === objectUrl && statusOwner === request) report('Press play to listen.', 'status', request);
            });
        } catch (error) {
            if (current() && statusOwner === request && !quiet(error)) {
                report(error.message === 'Failed to fetch' ? 'The server could not be reached.' : error.message, 'error', request);
            }
        } finally {
            if (current()) {
                speaking = false;
                if (owner) owner.pending = false;
                if (button) button.disabled = false;
            }
        }
    };

    const readSamples = async () => {
        const answer = await api.json(url.root('/voice/samples.php'), {method: 'POST', body: {csrf_token: data.csrf}, signal});
        return answer.voice_samples;
    };

    const loadSamples = async () => {
        samples = (await readSamples() || []).sort((a, b) => String(a.voice_id).localeCompare(String(b.voice_id)));
    };

    const loadConnectors = async () => {
        const page = await api.json(url.edit('/tts-connector') + '?limit=500', {signal});
        return (page.items || []).sort((a, b) => String(a.label ?? '').localeCompare(String(b.label ?? '')) || a.id - b.id);
    };
    const connectorName = connector => (connector.label || 'TTS connector ' + connector.id);

    // The Audition form (the template's copy) in a slot. voiceOf() gives the chosen voice on the samples tab; on a provider
    // tab the voice is typed, with the library's voice IDs offered.
    const mountAudition = (slot, connectors, voiceOf) => {
        slot.replaceChildren(root.querySelector('[data-audition-template]').content.cloneNode(true));
        const select = slot.querySelector('[data-connector]');
        const voiceInput = slot.querySelector('[data-voice]');
        const text = slot.querySelector('[data-text]');
        const button = slot.querySelector('[data-audition]');
        text.value = DEFAULT_LINE;
        if (voiceOf) slot.querySelector('[data-voice-label]').hidden = true;
        slot.querySelector('[data-voice-ids]').replaceChildren(...samples.map(sample => h('option', {value: sample.voice_id})));
        const usable = connectors.filter(connector => connector.driver && connector.driver !== 'none');
        select.replaceChildren(...(usable.length
            ? usable.map(connector => h('option', {value: String(connector.id), text: connectorName(connector) + ' · ' + connector.driver}))
            : [h('option', {value: '', text: 'No TTS connector here yet'})]));
        let pending = false;
        const ready = () => {
            const voice = voiceOf ? voiceOf() : voiceInput.value.trim();
            button.disabled = pending || !select.value || !VOICE_ID.test(voice || '') || !text.value.trim();
        };
        [select, voiceInput, text].forEach(input => input.addEventListener('input', ready));
        button.addEventListener('click', async () => {
            const voice = voiceOf ? voiceOf() : voiceInput.value.trim();
            const connector = usable.find(item => String(item.id) === select.value);
            pending = true;
            await playFrom('/voice/preview.php', {connector_id: Number(select.value), voice_id: voice, text: text.value.trim()},
                'Audition: ' + voice + ' through ' + (connector ? connectorName(connector) : 'the connector'), button);
            pending = false;
            if (!signal.aborted) ready();
        });
        ready();
        return ready;
    };

    // Sends files to the upload route (replace: overwrite samples with the same voice ID). Answers the voice IDs stored
    // and lists what happened in `result`; refusals reach the status line.
    const uploadFiles = async (files, replace, result) => {
        const form = new FormData();
        form.append('csrf_token', data.csrf);
        form.append('replace', replace ? '1' : '0');
        files.forEach(file => form.append('file[]', file, file.name));
        report('Uploading…');
        try {
            const response = await fetch(url.root('/tts/voice-samples/upload'), {method: 'POST', body: form, cache: 'no-store',
                credentials: 'same-origin', signal, headers: {Accept: 'application/json', 'X-Synth-Request': api.EDIT}});
            const answer = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(typeof answer.error === 'string' ? answer.error : 'The server answered HTTP ' + response.status + '.');
            result?.replaceChildren(
                ...(answer.stored?.length ? [h('li', {text: 'Stored: ' + answer.stored.join(', ')})] : []),
                ...(answer.replaced?.length ? [h('li', {text: 'Replaced: ' + answer.replaced.join(', ')})] : []),
                ...(answer.errors || []).map(error => h('li', {class: 'is-error', text: error})));
            report(!result && answer.errors?.length ? answer.errors.join(' ') : '', !result && answer.errors?.length ? 'error' : 'status');
            return [...(answer.stored || []), ...(answer.replaced || [])];
        } catch (error) {
            if (!quiet(error)) report(error.message === 'Failed to fetch' ? 'The server could not be reached.' : error.message, 'error');
            return [];
        }
    };

    // The upload forms (the template's copy) in a slot: one sample under a typed voice ID, and several new voices named by
    // their files. Neither replaces a stored sample. onStored(voices, send) runs after an upload stored samples; send is
    // the "then send them" box, shown on a provider tab ('checked' or 'unchecked' at first).
    const mountUpload = (slot, onStored, sendDefault) => {
        if (!slot) return;
        slot.replaceChildren(root.querySelector('[data-upload-template]').content.cloneNode(true));
        const result = slot.querySelector('[data-upload-result]');
        const send = slot.querySelector('[data-upload-send]');
        if (sendDefault) {
            slot.querySelector('[data-upload-send-label]').hidden = false;
            send.checked = sendDefault === 'checked';
        }
        const singleId = slot.querySelector('[data-single-id]');
        const singleFile = slot.querySelector('[data-single-file]');
        const singleButton = slot.querySelector('[data-single-upload]');
        const singleReady = () => { singleButton.disabled = !singleFile.files.length || !VOICE_ID.test(singleId.value.trim()); };
        [singleId, singleFile].forEach(input => input.addEventListener('input', singleReady));
        singleFile.addEventListener('change', singleReady);
        slot.querySelector('[data-single-form]').addEventListener('submit', async event => {
            event.preventDefault();
            if (singleButton.disabled) return;
            singleButton.disabled = true;
            // The server names a sample by its file, so the file travels under the typed voice ID.
            const stored = await uploadFiles([new File([singleFile.files[0]], singleId.value.trim() + '.wav', {type: 'audio/wav'})], false, result);
            if (stored.length) { singleFile.value = ''; singleId.value = ''; await onStored(stored, sendDefault ? send.checked : false); }
            singleReady();
        });
        const files = slot.querySelector('[data-upload-files]');
        const button = slot.querySelector('[data-upload]');
        files.addEventListener('change', () => { button.disabled = !files.files.length; });
        slot.querySelector('[data-batch-form]').addEventListener('submit', async event => {
            event.preventDefault();
            if (button.disabled) return;
            button.disabled = true;
            const stored = await uploadFiles([...files.files], false, result);
            if (stored.length) { files.value = ''; await onStored(stored, sendDefault ? send.checked : false); }
            button.disabled = !files.files.length;
        });
    };

    // ---- Voice Samples

    const samplesTab = async () => {
        const grid = root.querySelector('[data-voices]');
        const filter = root.querySelector('[data-filter]');
        const count = root.querySelector('[data-count]');
        const reload = root.querySelector('[data-reload]');
        const title = root.querySelector('[data-detail-title]');
        const facts = root.querySelector('[data-facts]');
        const play = root.querySelector('[data-play-sample]');
        const copy = root.querySelector('[data-copy-id]');
        const empty = root.querySelector('[data-detail-empty]');
        const body = root.querySelector('[data-detail-body]');
        const validId = id => typeof id === 'string' && VOICE_ID.test(id) && !id.includes('..');
        const bookmark = () => {
            if (!location.hash.startsWith('#voice=')) return '';
            try {
                const id = decodeURIComponent(location.hash.slice(7));
                return validId(id) ? id : '';
            } catch { return ''; }
        };
        const remember = id => {
            if (!id && !location.hash.startsWith('#voice=')) return;
            const hash = id ? '#voice=' + encodeURIComponent(id) : '';
            try { history.replaceState(history.state, '', location.pathname + location.search + hash); }
            catch { /* Selection also works with history disabled. */ }
        };
        let selected = bookmark();
        let chosen = null;
        let revision = 0;
        let loaded = false;
        let refreshAudition = () => {};
        play.disabled = copy.disabled = true;

        const render = () => {
            if (!loaded) {
                grid.replaceChildren();
                return;
            }
            const needle = filter.value.trim().toLowerCase();
            const shown = samples.filter(sample => !needle || sample.voice_id.toLowerCase().includes(needle));
            const focused = grid.contains(document.activeElement) ? document.activeElement.querySelector('.tts-voice-id')?.textContent : null;
            grid.replaceChildren(...shown.map(sample => {
                const open = h('button', {type: 'button', class: 'tts-voice' + (chosen?.voice_id === sample.voice_id ? ' is-current' : ''),
                    'aria-pressed': chosen?.voice_id === sample.voice_id ? 'true' : 'false'},
                h('span', {class: 'tts-voice-id', text: sample.voice_id}),
                h('span', {class: 'synth-muted tts-voice-meta', text: [sample.duration_seconds != null ? sample.duration_seconds.toFixed(1) + ' s' : null,
                    sample.playable ? null : 'unreadable'].filter(Boolean).join(' · ')}));
                open.addEventListener('click', () => {
                    selected = sample.voice_id;
                    choose();
                    title.focus();
                });
                return h('li', {}, open);
            }));
            if (focused) {
                const index = shown.findIndex(row => row.voice_id === focused);
                grid.children[index]?.firstElementChild.focus({preventScroll: true});
            }
            count.textContent = samples.length ? (shown.length === samples.length ? samples.length + ' voices' : shown.length + ' of ' + samples.length + ' voices')
                : 'No voice samples yet. Export voices from the game, or upload one above.';
        };
        // Re-resolve even an unchanged ID after replacement. Retire only local sample playback.
        const choose = () => {
            if (sampleOwner?.pending) speaking = false;
            if (sampleOwner && statusOwner === sampleOwner) report('');
            if (playingSample) {
                playingSample = false;
                audio.pause();
                audio.removeAttribute('src');
                audio.load();
                URL.revokeObjectURL(objectUrl);
                objectUrl = '';
                nowPlaying.textContent = '';
                player.hidden = true;
            }
            sampleOwner = null;
            const matches = samples.filter(item => item.voice_id === selected);
            const sample = matches.length === 1 ? matches[0] : null;
            chosen = sample;
            play.disabled = !sample?.playable;
            copy.disabled = !sample;
            title.textContent = sample?.voice_id || 'No Voice Chosen';
            empty.hidden = !!sample;
            body.hidden = !sample;
            empty.textContent = selected && loaded && !sample
                ? (matches.length ? 'Multiple samples have this voice ID.' : 'This voice is no longer in the library.')
                : 'Choose a voice in the Voice Library to play, replace or audition it.';
            if (loaded) {
                selected = sample?.voice_id || '';
                remember(selected);
            }
            refreshAudition();
            render();
            if (!sample) {
                facts.replaceChildren();
                return;
            }
            const rows = [
                ['Voice ID', h('code', {text: sample.voice_id})],
                ['Length', sample.duration_seconds != null ? sample.duration_seconds.toFixed(1) + ' s' : '-'],
                ['Size', sizeText(sample.bytes)],
                ['Sample rate', sample.sample_rate ? sample.sample_rate + ' Hz' : '-'],
                ['Stored', String(sample.stored_at || '').slice(0, 10)],
                ['Source', sample.source || (sample.selection === 'curated_catalog' ? 'Curated catalog' : '-')],
                ['Transcript', sample.has_reference_text ? sample.reference_text : '-'],
            ];
            facts.replaceChildren(...rows.flatMap(([term, value]) => [h('dt', {text: term}), h('dd', {}, value)]));
        };

        play.addEventListener('click', () => {
            if (chosen?.playable) playFrom('/tts/voice-sample-audio', {voice_id: selected}, 'Sample: ' + selected, play, {pending: true});
        });
        copy.addEventListener('click', async () => {
            if (!chosen) return;
            const id = selected;
            try { await navigator.clipboard.writeText(id); toast('Copied ' + id + '.'); } catch { toast('Copy failed: select the voice ID instead.'); }
        });
        // Replace Sample: the chosen voice's stored sample, overwritten by the file sent under its voice ID.
        const replaceForm = root.querySelector('[data-replace-form]');
        const replaceFile = replaceForm.querySelector('[data-replace-file]');
        const replaceButton = replaceForm.querySelector('[data-replace-upload]');
        replaceFile.addEventListener('change', () => { replaceButton.disabled = !replaceFile.files.length; });
        replaceForm.addEventListener('submit', async event => {
            event.preventDefault();
            const id = chosen?.voice_id;
            if (!id || !replaceFile.files.length || !window.confirm('Replace the stored sample of ' + id + '? Its saved transcript is removed with it.')) return;
            replaceButton.disabled = true;
            const stored = await uploadFiles([new File([replaceFile.files[0]], id + '.wav', {type: 'audio/wav'})], true, null);
            replaceFile.value = '';
            if (stored.length) {
                toast('Replaced ' + id + '.');
                loaded = false;
                samples = [];
                choose();
                await refresh();
            }
        });
        filter.addEventListener('input', render);
        const refresh = async () => {
            const run = ++revision;
            reload.setAttribute('aria-disabled', 'true');
            grid.setAttribute('aria-busy', 'true');
            try {
                const rows = await readSamples();
                if (run !== revision || signal.aborted) return;
                if (!Array.isArray(rows) || rows.some(row => !validId(row?.voice_id)
                    || typeof row.playable !== 'boolean' || (row.duration_seconds != null && !Number.isFinite(row.duration_seconds)))) {
                    throw new Error('Invalid sample list.');
                }
                samples = rows.sort((a, b) => a.voice_id.localeCompare(b.voice_id));
                loaded = true;
                reload.textContent = 'Refresh Voice Library';
                choose();
            } catch (error) {
                if (run !== revision || signal.aborted) return;
                loaded = false;
                samples = [];
                choose();
                reload.textContent = 'Retry';
                count.textContent = 'Voice samples could not be read. Retry to reload the library.';
            } finally {
                if (run === revision) {
                    grid.removeAttribute('aria-busy');
                    reload.removeAttribute('aria-disabled');
                    reload.disabled = false;
                }
            }
        };
        window.addEventListener('hashchange', () => {
            selected = bookmark();
            if (loaded) choose();
        }, {signal});
        reload.addEventListener('click', () => {
            if (!reload.hasAttribute('aria-disabled')) refresh();
        });
        mountUpload(root.querySelector('[data-upload-slot]'), () => {
            // A stored replacement invalidates the old file before its metadata arrives.
            loaded = false;
            samples = [];
            choose();
            count.textContent = 'Loading voices…';
            return refresh();
        }, null);

        await refresh();
        try {
            refreshAudition = mountAudition(root.querySelector('[data-audition-slot]'), await loadConnectors(), () => chosen?.voice_id || '');
        } catch (error) {
            if (!quiet(error)) report('TTS connectors could not be read: ' + error.message, 'error');
        }
    };

    // ---- A provider tab

    const providerTab = async () => {
        const list = root.querySelector('[data-provider-connectors]');
        let connectors = [];
        try {
            connectors = (await loadConnectors()).filter(connector => connector.driver === data.driver);
        } catch (error) {
            if (!quiet(error)) report('TTS connectors could not be read: ' + error.message, 'error');
            return;
        }
        list.replaceChildren(...(connectors.length ? connectors.map(connector => h('li', {},
            h('a', {href: url.ui('/configuration', {tab: 'ttscfg', record: connector.id}), text: connectorName(connector)}),
            h('span', {class: 'synth-muted', text: [connector.url, connector.model].filter(Boolean).join(' · ')}))) : [
            h('li', {class: 'synth-muted', text: 'No ' + data.providerLabel + ' connector is saved. Add one under TTS.'})]));
        list.removeAttribute('aria-busy');
        try { await loadSamples(); } catch (error) { if (!quiet(error)) samples = []; }
        mountAudition(root.querySelector('[data-audition-slot]'), connectors, null);
        return cloningSection(connectors);
    };

    // ---- A provider tab's voice cloning

    const cloningSection = connectors => {
        const section = root.querySelector('[data-clone]');
        const cloud = tab === 'cartesia' || tab === 'inworld';
        const label = data.providerLabel;
        const pick = section.querySelector('[data-clone-connector]');
        const languagePick = section.querySelector('[data-clone-language]');
        const body = section.querySelector('[data-clone-voices]');
        const stateLine = section.querySelector('[data-clone-state]');
        const buttons = {check: section.querySelector('[data-clone-check]'), speakers: section.querySelector('[data-clone-speakers]'),
            batch: section.querySelector('[data-clone-batch]'), all: section.querySelector('[data-clone-all]'),
            cancel: section.querySelector('[data-clone-cancel]'), clear: section.querySelector('[data-clone-clear]')};
        const progress = section.querySelector('[data-clone-progress]');
        const bar = section.querySelector('[data-clone-bar]');
        const log = section.querySelector('[data-clone-log]');
        const delay = {cartesia: 2000, inworld: 3000}[tab] || 0;
        const view = {connectorId: null, language: '', local: [], state: null, speakers: null, remote: null};
        let busy = false;
        let stopped = false;

        const route = action => url.root('/tts/cloning/' + tab + (action ? '/' + action : ''));
        const post = (action, fields = {}) => api.json(route(action), {method: 'POST', purpose: api.EDIT, signal,
            body: {csrf_token: data.csrf, connector_id: view.connectorId, ...(languagePick ? {language: view.language} : {}), ...fields}});
        const say = (text, kind) => status(stateLine, text, kind);
        const setBusy = value => {
            busy = value;
            section.querySelectorAll('button').forEach(button => { if (button !== buttons.cancel) button.disabled = value || !view.connectorId; });
            pick.disabled = value;
            if (languagePick) languagePick.disabled = value;
        };

        // Where a voice stands at the provider: true (has it), false (lacks it) or null (not read yet).
        const speakerOf = voice => view.speakers?.find(item => item.voice === voice) || null;
        const cloneOf = voice => view.state?.clones?.[voice] || null;
        const onProvider = voice => (cloud ? (cloneOf(voice) ? true : (view.remote ? view.remote.has(voice) : false))
            : (view.speakers ? Boolean(speakerOf(voice)?.ready) : null));
        const missing = () => view.local.filter(voice => onProvider(voice) !== true);

        const render = () => {
            const voices = [...new Set([...view.local, ...(view.speakers || []).map(item => item.voice),
                ...Object.keys(view.state?.clones || {})])].sort((a, b) => a.localeCompare(b, undefined, {numeric: true, sensitivity: 'base'}));
            const local = new Set(view.local);
            body.replaceChildren(...(voices.length ? voices.map(voice => {
                const has = onProvider(voice);
                const speaker = speakerOf(voice);
                const clone = cloneOf(voice);
                const where = cloud
                    ? (clone ? 'Cloned · ' + clone.voice_id + (clone.managed ? ' · made by SYNTH' : '') : (has ? 'In the workspace, not cached' : 'Not cloned'))
                        + (clone?.managed && !view.state?.delete_available ? ' · Update the speech queue before deleting. Forget only unlinks locally.' : '')
                        + (view.remote && clone ? (view.remote.has(voice) ? ' · in the workspace' : ' · not in the workspace') : '')
                    : (has === null ? 'Not checked' : speaker ? (speaker.ready ? 'On the server' : speaker.status) : 'Missing');
                const action = (text, act, title, kind) => {
                    const button = h('button', {type: 'button', class: 'btn-sm' + (kind ? ' ' + kind : ''), text, title, disabled: busy});
                    button.addEventListener('click', () => act(button));
                    return button;
                };
                const actions = [];
                if (has !== false) {
                    actions.push(action('▶', button => playFrom('/voice/preview.php', {connector_id: view.connectorId, voice_id: voice, text: DEFAULT_LINE},
                        'Audition: ' + voice + ' through ' + label, button), 'Audition this voice through the connector'));
                }
                if (local.has(voice)) {
                    actions.push(has === true
                        ? action('Send again', () => run('resync', voice), cloud ? 'Clone again from the local sample and switch to the new ID' : 'Upload the local sample again')
                        : action(cloud ? 'Clone' : 'Send', () => run('sync', voice), cloud ? 'Clone this voice from the local sample' : 'Upload the local sample'));
                }
                if (cloud ? clone?.managed && view.state?.delete_available : speaker?.can_delete) {
                    actions.push(action('Delete', () => {
                        const id = cloud ? clone.voice_id : undefined;
                        const target = id ? voice + ' (' + id + ')' : voice;
                        if (confirm('Delete ' + target + ' from ' + label + '? The local sample is kept.')) run('delete', voice, id);
                    }, 'Remove the provider\'s copy; the local sample stays', 'btn-danger'));
                }
                if (clone) actions.push(action('Forget', () => run('forget', voice), 'Drop the saved clone ID; nothing is deleted at ' + label));
                return h('tr', {}, h('th', {scope: 'row'}, h('code', {text: voice})), h('td', {text: local.has(voice) ? 'Local sample' : 'No local sample'}),
                    h('td', {class: has === true ? 'tts-on' : has === false ? 'tts-off' : 'synth-muted', text: where}),
                    h('td', {}, h('div', {class: 'tts-row-actions'}, ...actions)));
            }) : [h('tr', {}, h('td', {colspan: 4, class: 'synth-muted', text: 'No voice samples yet. Upload some below.'}))]));
            buttons.batch.textContent = (cloud ? 'Clone' : 'Send') + ' missing voices'
                + (view.local.length && (cloud || view.speakers) ? ' (' + missing().length + ')' : '');
        };

        const load = async () => {
            const query = new URLSearchParams();
            if (view.connectorId) query.set('connector', String(view.connectorId));
            if (view.language) query.set('language', view.language);
            try {
                const answer = await api.json(route('') + (query.toString() ? '?' + query : ''), {signal});
                view.connectorId = answer.connector_id;
                view.local = answer.local || [];
                view.state = answer.state;
                view.speakers = answer.speakers;
                if (languagePick && answer.state?.language && !view.language) {
                    view.language = answer.state.language;
                    if (![...languagePick.options].some(option => option.value === view.language)) languagePick.append(h('option', {value: view.language, text: view.language}));
                    languagePick.value = view.language;
                }
                if (!answer.connector_id) say('No ' + label + ' connector is saved. Add one under TTS first.', 'error');
                else if (cloud && answer.state && !answer.state.configured) say('This connector has no ' + answer.state.missing.join(' or ') + ' yet. Set it under TTS and API Keys.', 'error');
                else if (!busy) say(cloud ? '' : 'Endpoint: ' + (answer.state?.endpoint || 'none'));
            } catch (error) {
                if (!quiet(error)) say('The voices could not be read: ' + error.message, 'error');
            }
            render();
            setBusy(busy);
        };

        // One action on one voice (forget without a voice: the whole cache), then the table again.
        const run = async (action, voice, expected_id) => {
            if (busy) return;
            setBusy(true);
            say(({delete: 'Deleting ', forget: 'Forgetting '}[action] ?? 'Sending ') + (voice || 'the voice cache') + '…');
            try {
                const answer = await post(action, voice ? {voice, expected_id} : {});
                if (answer.speakers) view.speakers = answer.speakers;
                say(answer.message || 'Done.');
                if (cloud) await load();
            } catch (error) {
                if (!quiet(error)) say(error.message, 'error');
            } finally {
                setBusy(false);
                render();
            }
        };

        // Sends voices one at a time, Cartesia and Inworld with a pause between them, and stops on Stop or a rate limit.
        const batch = async (voices, action) => {
            if (!voices.length) { say('Every local voice is already at ' + label + '.'); return; }
            if (cloud && !confirm('Clone ' + voices.length + ' voice(s) with ' + label + '? Each clone is a provider call that may be charged.')) return;
            setBusy(true);
            stopped = false;
            buttons.cancel.hidden = false;
            buttons.cancel.disabled = false;
            progress.hidden = false;
            bar.max = voices.length;
            bar.value = 0;
            log.replaceChildren();
            const note = (text, kind) => { log.append(h('li', {class: kind || '', text})); log.scrollTop = log.scrollHeight; };
            let done = 0;
            for (const voice of voices) {
                if (stopped) { note('Stopped.', 'is-warning'); break; }
                try {
                    const answer = await post(action, {voice, refresh: false});
                    done++;
                    note('✓ ' + voice + (answer.message ? ': ' + answer.message : ''), 'is-ok');
                } catch (error) {
                    if (quiet(error)) return;
                    note('✗ ' + voice + ': ' + error.message, 'is-error');
                    if (error.code === 'rate_limited') { note('Stopped at the rate limit. Wait a few minutes, then send the rest.', 'is-warning'); break; }
                }
                bar.value += 1;
                say('Sent ' + done + ' of ' + voices.length + '…');
                if (delay && !stopped) await new Promise(resolve => setTimeout(resolve, delay));
            }
            buttons.cancel.hidden = true;
            say('Sent ' + done + ' of ' + voices.length + ' voice(s).');
            try {
                if (!cloud) view.speakers = (await post('speakers')).speakers;
            } catch (error) {
                if (!quiet(error)) say('The speaker list could not be read again: ' + error.message, 'error');
            }
            setBusy(false);
            if (cloud) await load(); else render();
        };

        const badges = root.querySelectorAll('.tts-studio-tabs [aria-current] [data-provider-status], [data-check-status]');
        const showCheck = value => { badges.forEach(badge => { badge.textContent = value; }); };
        buttons.check.addEventListener('click', async () => {
            setBusy(true);
            showCheck(tab === 'cartesia' ? 'Guidance only' : 'Checking');
            say(tab === 'cartesia' ? 'Loading guidance…' : 'Checking ' + label + '…');
            try {
                const answer = await post('check');
                const result = Array.isArray(answer.remote) ? 'Workspace listed' : 'Guidance only';
                showCheck(answer.connected === false ? 'Not connected' : answer.connected === true ? 'Connected' : result);
                if (answer.remote) view.remote = new Set(answer.remote);
                if (languagePick && answer.libraries?.length) {
                    languagePick.replaceChildren(...answer.libraries.map(library => h('option', {value: library.id,
                        text: library.label + ' (' + library.id + ')' + (library.active ? ' · active' : '')})));
                    if (!answer.libraries.some(library => library.id === view.language)) languagePick.prepend(h('option', {value: view.language, text: view.language}));
                    languagePick.value = view.language;
                }
                say((answer.connected === false ? 'Not connected. ' : answer.connected === true ? 'Connected. ' : '') + (answer.mode ? 'Mode: ' + answer.mode + '. ' : '')
                    + (answer.detail || ''), answer.connected === false ? 'error' : undefined);
            } catch (error) {
                showCheck('Check failed');
                if (!quiet(error)) say(error.message, 'error');
            } finally {
                setBusy(false);
                render();
            }
        });
        buttons.speakers?.addEventListener('click', async () => {
            setBusy(true);
            say('Reading the speaker list…');
            try {
                view.speakers = (await post('speakers')).speakers;
                say(view.speakers.length + ' voice(s) on ' + label + '.');
            } catch (error) {
                if (!quiet(error)) say(error.message, 'error');
            } finally {
                setBusy(false);
                render();
            }
        });
        buttons.batch.addEventListener('click', async () => {
            if (!cloud && !view.speakers) {
                setBusy(true);
                try {
                    view.speakers = (await post('speakers')).speakers;
                } catch (error) {
                    if (!quiet(error)) say(error.message, 'error');
                    setBusy(false);
                    return;
                }
                setBusy(false);
            }
            batch(missing(), 'sync');
        });
        buttons.all?.addEventListener('click', () => {
            if (confirm('Upload all ' + view.local.length + ' local sample(s) to ' + label + ' again?')) batch(view.local, 'resync');
        });
        buttons.cancel.addEventListener('click', () => { stopped = true; buttons.cancel.disabled = true; });
        buttons.clear?.addEventListener('click', () => {
            if (confirm('Forget every saved ' + label + ' clone ID? Nothing is deleted at ' + label + '; voices are found or cloned again when used.')) run('forget', null);
        });
        pick.replaceChildren(...(connectors.length ? connectors.map(connector => h('option', {value: String(connector.id), text: connectorName(connector)}))
            : [h('option', {value: '', text: 'No ' + label + ' connector'})]));
        pick.addEventListener('change', () => { showCheck(tab === 'cartesia' ? 'Guidance only' : 'Not checked'); view.connectorId = Number(pick.value) || null; view.speakers = null; view.remote = null; load(); });
        languagePick?.addEventListener('change', () => { showCheck('Not checked'); view.language = languagePick.value; view.speakers = null; load(); });

        mountUpload(root.querySelector('[data-upload-slot]'), async (stored, send) => {
            await load();
            if (send && view.connectorId) await batch(stored, 'sync');
        }, cloud ? 'unchecked' : 'checked');

        load().then(() => { if (view.connectorId) pick.value = String(view.connectorId); });
        return guard(() => busy);
    };

    // ---- Fallback Voices

    const fallbacksTab = async () => {
        const body = root.querySelector('[data-fallbacks]');
        const dirty = new Set();
        const unguard = guard(() => dirty.size > 0);
        let connectors;
        try {
            connectors = await loadConnectors();
        } catch (error) {
            if (!quiet(error)) body.replaceChildren(h('p', {class: 'synth-muted', text: 'TTS connectors could not be read: ' + error.message}));
            return unguard;
        }
        const metadataOf = record => (record.metadata && typeof record.metadata === 'object' && !Array.isArray(record.metadata) ? record.metadata : {});
        const textOf = value => (typeof value === 'string' ? value : '');
        const fallbackCard = connector => {
            const metadata = metadataOf(connector);
            const field = (name, placeholder) => h('input', {type: 'text', maxlength: 128, autocomplete: 'off', spellcheck: 'false', placeholder,
                value: textOf(metadata[name]), 'aria-label': connectorName(connector) + ' ' + name.replaceAll('_', ' ')});
            // [metadata name, caption]. The race voices win over the two gender voices; blank ones do not apply.
            const genders = [['default_male_voice_id', 'Default Male Voice', 'Provider default'], ['default_female_voice_id', 'Default Female Voice', 'Provider default']];
            const races = [['fallback_child_male', 'Boy'], ['fallback_child_female', 'Girl'], ['fallback_ghoul_male', 'Ghoul, male'],
                ['fallback_ghoul_female', 'Ghoul, female'], ['fallback_supermutant', 'Super Mutant'], ['fallback_synth', 'Gen 1 or 2 synth'], ['fallback_robot', 'Robot']];
            const inputs = new Map([...genders, ...races].map(([name, , placeholder]) => [name, field(name, placeholder || 'By gender')]));
            const labelled = ([name, caption]) => h('label', {}, caption, inputs.get(name));
            const save = h('button', {type: 'button', class: 'btn-save', text: 'Save', disabled: true});
            const changed = () => [...inputs].some(([name, input]) => input.value.trim() !== textOf(metadata[name]));
            inputs.forEach(input => input.addEventListener('input', () => {
                save.disabled = !changed();
                if (changed()) dirty.add(connector.id); else dirty.delete(connector.id);
            }));
            save.addEventListener('click', async () => {
                const values = Object.fromEntries([...inputs].map(([name, input]) => [name, input.value.trim()]));
                if (Object.values(values).some(value => value !== '' && !VOICE_ID.test(value))) {
                    report('A voice ID has letters, digits, "_", "-" and "." only.', 'error');
                    return;
                }
                const next = {...metadata};
                Object.entries(values).forEach(([name, value]) => { if (value === '') delete next[name]; else next[name] = value; });
                save.disabled = true;
                try {
                    const answer = await api.json(url.edit('/tts-connector/' + connector.id), {method: 'PATCH', body: {metadata: next}, purpose: api.EDIT, signal});
                    Object.assign(connector, answer.item || {metadata: next});
                    dirty.delete(connector.id);
                    card.replaceWith(fallbackCard(connector));
                    toast('Saved the fallback voices of ' + connectorName(connector) + '.');
                } catch (error) {
                    if (quiet(error)) return;
                    save.disabled = false;
                    report(error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
                }
            });
            const card = h('section', {class: 'tts-fallback-card'},
                h('h3', {text: connectorName(connector)}), h('p', {class: 'synth-muted', text: connector.driver || '-'}),
                h('div', {class: 'tts-genders'}, genders.map(labelled)),
                h('details', {class: 'tts-races', open: races.some(([name]) => textOf(metadata[name]) !== '')}, h('summary', {text: 'By Race'}),
                    h('div', {class: 'tts-genders'}, races.map(labelled))), save);
            return card;
        };
        body.replaceChildren(...(connectors.length ? connectors.map(fallbackCard)
            : [h('p', {class: 'synth-muted', text: 'No TTS connector is saved yet. Add one under TTS.'})]));
        return unguard;
    };

    // A provider tab that no saved connector uses says so in the tab row; the others stay Not checked until Check.
    loadConnectors().then(connectors => {
        const drivers = new Set(connectors.map(connector => connector.driver));
        root.querySelectorAll('.tts-studio-tabs a[data-driver] [data-provider-status]').forEach(badge => {
            if (!drivers.has(badge.closest('a').dataset.driver)) badge.textContent = 'No Connector';
        });
    }).catch(() => {});

    let unguard = null;
    (async () => {
        if (tab === 'samples') await samplesTab();
        else if (tab === 'fallbacks') unguard = await fallbacksTab();
        else if (data.driver) unguard = await providerTab();
    })();

    return () => {
        if (objectUrl) URL.revokeObjectURL(objectUrl);
        if (typeof unguard === 'function') unguard();
    };
});
