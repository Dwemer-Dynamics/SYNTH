SynthUi.page('quickstart', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const csrf = root.dataset.csrf || '';
    const form = $('[data-form]');
    const post = (path, body = {}) => api.json(url.root('/setup/' + path), {method: 'POST', purpose: api.EDIT, signal, body: {...body, csrf_token: csrf}});
    const ENDPOINT = '/v1/chat/completions';
    let state = null;
    let savedSummary = false;

    const fillSelect = (select, service, otherLabel) => {
        const recommended = service.choices.filter(choice => choice.recommended);
        const other = service.choices.filter(choice => !choice.recommended);
        const option = choice => h('option', {value: choice.value, text: choice.label + (choice.recommended ? ' (Recommended)' : '')});
        select.replaceChildren(...(recommended.length ? [h('optgroup', {label: 'Recommended'}, ...recommended.map(option))] : []),
            ...(other.length ? [h('optgroup', {label: otherLabel}, ...other.map(option))] : []));
        if (!service.value) select.prepend(h('option', {value: '', text: 'Keep current setting'}));
        select.value = service.value;
    };
    const providers = root.querySelectorAll('[data-provider]');
    let provider = $('[data-provider="keep"]');
    const summarize = () => {
        $('[data-choice]').textContent = 'AI: ' + (provider.querySelector('strong')?.textContent || 'Current setup');
        for (const [kind, target] of [['tts', 'voice'], ['stt', 'listen']]) {
            const select = form.elements[kind];
            $('[data-' + target + ']').textContent = kind.toUpperCase() + ': ' + (select.selectedOptions[0]?.textContent || 'Current');
        }
    };
    const updateProvider = () => {
        const choice = provider.dataset.provider;
        $('[data-heading]').textContent = provider.querySelector('strong').textContent;
        summarize();
        $('[data-openrouter]').hidden = choice !== 'openrouter';
        $('[data-nanogpt]').hidden = choice !== 'nanogpt';
        $('[data-local]').hidden = choice !== 'local';
        $('[data-routing]').textContent = {
            keep: 'Keep the current connector settings.',
            openrouter: 'Only connectors using the OpenRouter preset will use this key.',
            nanogpt: 'Only connectors using the Nano-GPT preset will use this key.',
            local: 'Use Apply local model below to save routing immediately.',
        }[choice];
        routerSlots();
    };
    providers.forEach(button => button.addEventListener('click', () => {
        provider.setAttribute('aria-pressed', 'false');
        provider = button;
        provider.setAttribute('aria-pressed', 'true');
        updateProvider();
    }));
    $('[data-tts]').addEventListener('change', summarize);
    $('[data-stt]').addEventListener('change', summarize);
    const deepgram = () => { $('[data-deepgram]').hidden = $('[data-stt]').value !== 'deepgram'; };

    // "Use OpenRouter": offered only with a saved key or one being entered, and only while a slot is empty. Unticked by default.
    const routerSlots = () => {
        const input = form.elements.openrouter_api_key;
        const entering = !$('[data-openrouter]').hidden && !input.disabled && input.value.trim() !== '';
        const slots = state?.openrouter_slots || [];
        $('[data-router-slots]').hidden = !(state?.keys?.openrouter || entering) || !slots.some(item => item.state === 'empty');
        $('[data-router-slot-list]').replaceChildren(...slots.map(item => h('li', {}, h('strong', {text: item.name + ': '}),
            {empty: 'empty, OpenRouter fills it', kept: 'kept (' + item.label + ')', off: 'stays off (no OpenRouter PipVision driver)'}[item.state])));
    };
    const ROUTER_NAMES = {small: 'Small Tasks Model', two_step: 'Two-step actions', vision: 'PipVision'};
    const routerSummary = outcome => {
        const names = state => Object.entries(outcome).filter(([, value]) => value === state).map(([slot]) => ROUTER_NAMES[slot] || slot);
        const [filled, kept, off] = ['filled', 'kept', 'off'].map(names);
        return 'Saved. OpenRouter now handles: ' + (filled.join(', ') || 'nothing new') + '.'
            + (kept.length ? ' Kept your own: ' + kept.join(', ') + '.' : '') + (off.length ? ' Stays off: ' + off.join(', ') + '.' : '');
    };

    // Inspect amplitude only. Release the microphone on navigation, backgrounding or timeout.
    const mic = $('[data-mic]');
    const micStatus = $('[data-mic-status]');
    let cancelMic;
    mic.addEventListener('click', async () => {
        mic.disabled = true;
        let stream, context, timer, finished = false;
        const finish = message => {
            if (finished) return;
            finished = true;
            clearInterval(timer);
            stream?.getTracks().forEach(track => track.stop());
            context?.close().catch(() => {});
            micStatus.textContent = message;
            mic.disabled = false;
            cancelMic = null;
        };
        cancelMic = () => finish('Microphone check stopped.');
        micStatus.textContent = 'Allow microphone access to check input.';
        try {
            stream = await navigator.mediaDevices.getUserMedia({audio: true});
            if (finished) { stream.getTracks().forEach(track => track.stop()); return; }
            context = new AudioContext();
            const analyser = context.createAnalyser();
            context.createMediaStreamSource(stream).connect(analyser);
            const samples = new Uint8Array(analyser.fftSize);
            const end = performance.now() + 3000;
            micStatus.textContent = 'Speak now…';
            timer = setInterval(() => {
                analyser.getByteTimeDomainData(samples);
                if (samples.some(value => Math.abs(value - 128) > 5)) finish('Microphone input detected.');
                else if (performance.now() >= end) finish('No input detected. Check your browser microphone selection.');
            }, 75);
        } catch {
            finish('Microphone unavailable. Check browser permissions and use localhost or HTTPS.');
        }
    });
    document.addEventListener('visibilitychange', () => { if (document.hidden) cancelMic?.(); }, {signal});
    window.addEventListener('pagehide', () => {
        cancelMic?.();
        form.querySelectorAll('input[type="password"]').forEach(input => { input.value = ''; });
    }, {signal});
    signal.addEventListener('abort', () => cancelMic?.(), {once: true});

    const checkMiniMe = async () => {
        const line = $('[data-minime]');
        status(line, 'Checking MiniMe…');
        try {
            const result = await post('minime-probe');
            const message = result.compatible ? 'MiniMe v2 ready' : 'MiniMe v2 unavailable or incompatible';
            status(line, message + ' at ' + result.url + ' (' + result.latency_ms + ' ms).', result.compatible ? 'ok' : 'error');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The MiniMe check failed.', 'error');
        }
    };
    $('[data-minime-check]').addEventListener('click', checkMiniMe);

    // ---- Local model ----
    const local = {
        server: $('[data-local-server]'), model: $('[data-local-model]'), url: $('[data-local-url]'), key: $('[data-local-key]'),
        clear: $('[data-local-clear]'), scope: $('[data-local-scope]'), timeout: $('[data-local-timeout]'), stream: $('[data-local-stream]'),
        test: $('[data-local-test]'), apply: $('[data-local-apply]'), line: $('[data-local-status]'),
    };
    let catalog = {};
    let hosts = ['127.0.0.1'];
    let savedUrl = '';
    let hasKey = false;
    const normalize = value => {
        const text = String(value ?? '').trim();
        try { const parsed = new URL(text); if (parsed.hostname === 'localhost') parsed.hostname = '127.0.0.1'; return parsed.href; } catch { return text; }
    };
    const presetUrls = () => Object.values(catalog).flatMap(meta => Number(meta.port) > 0 ? hosts.map(host => `http://${host}:${meta.port}${ENDPOINT}`) : []);
    const presetFor = id => Number(catalog[id]?.port) > 0 ? `http://${hosts[0]}:${catalog[id].port}${ENDPOINT}` : '';
    const keyHint = () => {
        $('[data-local-key-help]').textContent = (hasKey ? 'A key is saved. Blank keeps it, as long as the endpoint stays the same.' : 'No usable key found for this endpoint. Most local servers need none.')
            + (hasKey && !local.clear.checked && local.key.value === '' && normalize(local.url.value) !== normalize(savedUrl)
                ? ' The endpoint changed: enter the key again, or tick Clear saved key if this server needs none.' : '');
        local.key.placeholder = hasKey ? 'Leave blank to keep the saved key' : 'Leave blank if your server needs no key';
    };
    local.server.addEventListener('change', () => {
        const next = presetFor(local.server.value);
        const label = catalog[local.server.value]?.label || local.server.value;
        const hint = $('[data-local-url-hint]');
        if (next === '') hint.textContent = 'No standard port for ' + label + '. Enter the endpoint yourself.';
        else if (local.url.value.trim() === '' || presetUrls().some(preset => normalize(preset) === normalize(local.url.value))) {
            local.url.value = next;
            hint.textContent = 'Endpoint set to the ' + label + ' default.';
        } else hint.textContent = 'Endpoint left as it is because it looks custom. Change it by hand if needed.';
        keyHint();
    });
    local.url.addEventListener('input', keyHint);
    local.key.addEventListener('input', keyHint);
    local.clear.addEventListener('change', () => { local.key.disabled = local.clear.checked; if (local.clear.checked) local.key.value = ''; keyHint(); });
    const updateLocalPause = () => {
        const note = $('[data-local-pause]');
        if (!note) return;
        note.textContent = $('[data-single-model]')?.checked
            ? 'Single Model Mode keeps Sentiment Relationships as saved; it runs when idle if enabled.'
            : 'Local setup pauses Sentiment Relationships.';
    };
    $('[data-single-model]').addEventListener('change', updateLocalPause);
    local.scope.addEventListener('change', () => { $('[data-local-scope-warning]').hidden = local.scope.value !== 'all'; });
    const localSubmit = async action => {
        const endpoint = local.url.value.trim();
        if (!/^https?:\/\//i.test(endpoint)) { status(local.line, 'Enter a full endpoint URL starting with http:// or https://.', 'error'); local.url.focus(); return; }
        if (local.model.value.trim() === '') { status(local.line, 'Enter the model name your server has loaded.', 'error'); local.model.focus(); return; }
        const timeout = Math.min(120, Math.max(5, Number.parseInt(local.timeout.value, 10) || 30));
        local.timeout.value = String(timeout);
        local.test.disabled = local.apply.disabled = $('[data-save]').disabled = true;
        status(local.line, action === 'test' ? 'Testing your local server. This can take a while if the model still has to load…' : 'Applying the local model…');
        try {
            const result = await post('local-llm/' + action, {server_type: local.server.value, url: endpoint, model: local.model.value.trim(),
                api_key: local.key.disabled ? '' : local.key.value, clear_api_key: local.clear.checked, timeout, disable_streaming: local.stream.checked,
                scope: local.scope.value, single_model: $('[data-single-model]').checked});
            if (action === 'save') {
                savedUrl = String(result.url || endpoint);
                hasKey = result.has_api_key === true;
                local.key.value = '';
                local.key.disabled = false;
                local.clear.checked = false;
                $('[data-local-chip]').textContent = 'Configured';
                $('[data-local-chip]').classList.add('is-on');
                keyHint();
            }
            status(local.line, (result.message || (action === 'test' ? 'The local server answered.' : 'Local model applied.'))
                + (Number(result.elapsed_ms) > 0 ? ` (${result.elapsed_ms} ms)` : ''), 'ok');
        } catch (error) {
            if (error?.name !== 'AbortError') status(local.line, error.message || 'The request failed.', 'error');
        } finally {
            local.test.disabled = local.apply.disabled = $('[data-save]').disabled = false;
        }
    };
    local.test.addEventListener('click', () => localSubmit('test'));
    local.apply.addEventListener('click', () => localSubmit('save'));

    const fillLocal = data => {
        const setup = data.setup || {};
        catalog = data.catalog || {};
        hosts = [...new Set([setup.host_ip, '127.0.0.1', setup.wsl_ip].filter(Boolean))];
        local.server.replaceChildren(...Object.entries(catalog).map(([id, meta]) => h('option', {value: id, text: meta.label || id})),
            ...(catalog.other ? [] : [h('option', {value: 'other', text: 'Other'})]));
        local.server.value = setup.server_type in catalog ? setup.server_type : (catalog.lm_studio ? 'lm_studio' : Object.keys(catalog)[0] || 'other');
        savedUrl = setup.connector_id ? String(setup.url || '') : '';
        local.url.value = savedUrl || (setup.connector_id ? '' : String(setup.url || '') || presetFor(local.server.value));
        if (setup.connector_id && !savedUrl) {
            $('[data-local-url-hint]').textContent = 'The saved address is unavailable. Enter a private endpoint without credentials.';
        }
        local.model.value = String(setup.model || '');
        local.timeout.value = String(Math.min(120, Math.max(5, Number(setup.timeout) || 30)));
        local.stream.checked = Boolean(setup.disable_streaming);
        local.scope.value = setup.scope === 'all' ? 'all' : 'conversations';
        $('[data-local-scope-warning]').hidden = local.scope.value !== 'all';
        hasKey = Boolean(setup.has_api_key);
        $('[data-local-host]').textContent = setup.host_ip ? ', probably ' + setup.host_ip : '';
        if (setup.connector_id) { $('[data-local-chip]').textContent = 'Configured'; $('[data-local-chip]').classList.add('is-on'); }
        keyHint();
    };

    // ---- Prompt size: plan reads, Apply writes the Global values the plan showed ----
    const SIZE_NAMES = {recommended: 'Recommended', reduced: 'Reduced', simple: 'Simple', custom: 'Custom'};
    const sizeButtons = root.querySelectorAll('[data-size]');
    const sizeApply = $('[data-size-apply]');
    const sizeLine = $('[data-size-status]');
    let sizePlan = null;
    let sizeChosen = false;
    let sizeRequest = 0;
    const showSizePlan = plan => {
        sizePlan = plan;
        sizeButtons.forEach(button => button.setAttribute('aria-pressed', String(sizeChosen && button.dataset.size === plan.size)));
        $('[data-size-current]').textContent = 'Current prompt size: ' + SIZE_NAMES[plan.current]
            + (plan.recorded && plan.recorded !== plan.current ? ` (Quickstart last applied ${SIZE_NAMES[plan.recorded] || plan.recorded}).` : '.');
        const list = $('[data-size-conflict-list]');
        list.replaceChildren(...plan.conflicts.map(item => h('li', {},
            h('strong', {text: item.label}),
            h('span', {text: `Yours: ${item.yours} · ${SIZE_NAMES[plan.size]}: ${item.preset}`}),
            ...[['keep', 'Keep my value'], ['use', 'Use preset']].map(([value, label]) => h('label', {class: 'qs-check'},
                h('input', {type: 'radio', name: 'size-keep-' + item.key, value, checked: value === 'keep', 'data-keep': item.key}), label)))));
        $('[data-size-conflicts]').hidden = !sizeChosen || plan.conflicts.length === 0;
        const {profiles, npcs} = plan.overrides;
        $('[data-size-overrides]').textContent = profiles || npcs
            ? `${profiles} profile${profiles === 1 ? '' : 's'} and ${npcs} NPC${npcs === 1 ? '' : 's'} override these settings. Quickstart counts them and leaves them as they are.`
            : '';
        sizeApply.disabled = !sizeChosen || (plan.changes.length === 0 && plan.recorded === plan.size);
        if (sizeChosen) {
            status(sizeLine, plan.changes.length ? 'Apply changes: ' + plan.changes.length + ' Global setting' + (plan.changes.length === 1 ? '' : 's') + '.'
                : plan.recorded === plan.size ? 'Already applied. Nothing to change.' : 'The settings already match. Apply records the size.');
        }
    };
    const planSize = async size => {
        const request = ++sizeRequest;
        sizeApply.disabled = true;
        try {
            const plan = await post('prompt-size/plan', {size});
            if (request === sizeRequest) showSizePlan(plan);
        } catch (error) {
            if (error?.name !== 'AbortError' && request === sizeRequest) status(sizeLine, error.message || 'The prompt size could not be read.', 'error');
        }
    };
    sizeButtons.forEach(button => button.addEventListener('click', () => {
        sizeChosen = true;
        sizeButtons.forEach(other => other.setAttribute('aria-pressed', String(other === button)));
        status(sizeLine, 'Checking your settings…');
        planSize(button.dataset.size);
    }));
    sizeApply.addEventListener('click', async () => {
        if (!sizePlan || sizeApply.disabled) return;
        const plan = sizePlan;
        const keep = [...root.querySelectorAll('[data-keep]:checked')].filter(input => input.value === 'keep').map(input => input.dataset.keep);
        sizeApply.disabled = true;
        status(sizeLine, 'Applying the prompt size…');
        try {
            const result = await post('prompt-size/apply', {size: plan.size, revision: plan.revision, keep});
            await planSize(plan.size);
            status(sizeLine, `${SIZE_NAMES[plan.size]} applied` + (result.kept.length ? `, keeping ${result.kept.length} of your own value${result.kept.length === 1 ? '' : 's'} (recorded as Custom).` : '.'), 'ok');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            await planSize(plan.size);
            status(sizeLine, error.message || 'The prompt size could not be applied.', 'error');
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = $('[data-save]');
        const line = $('[data-save-status]');
        if (button.disabled) return;
        const body = {};
        for (const kind of ['tts', 'stt']) {
            const value = form.elements[kind].value;
            if (value && value !== state[kind].value) body[kind] = value;
        }
        for (const slug of ['openrouter', 'nanogpt', 'deepgram']) {
            if ($('[data-' + slug + ']').hidden) continue;
            const input = form.elements[slug + '_api_key'];
            if (state.keys[slug] || (slug === 'deepgram' && input.disabled)) continue;
            const key = input.value.trim();
            if (key) body[input.name] = key;
            else if (slug !== 'deepgram') {
                status(line, 'Add the missing key or choose another service. Check API Keys for unavailable shared keys.', 'error');
                if (!input.disabled) input.focus();
                return;
            }
        }
        if ($('[data-single-model]').checked !== $('[data-single-model]').defaultChecked) {
            body.single_model = $('[data-single-model]').checked;
        }
        if (!$('[data-router-slots]').hidden && $('[data-use-openrouter]').checked) body.use_openrouter = true;
        if (savedSummary && Object.keys(body).length === 0) {
            window.location.href = url.ui('/', {section: 'home'}) + '#test-dialogue';
            return;
        }
        cancelMic?.();
        button.disabled = local.test.disabled = local.apply.disabled = true;
        status(line, 'Saving…');
        try {
            const result = await post('quickstart', body);
            // Keep edits made during the save. Reset only the submitted key fields.
            for (const slug of ['openrouter', 'nanogpt', 'deepgram']) {
                const input = form.elements[slug + '_api_key'];
                if (!body[input.name]) continue;
                input.value = '';
                state.keys[slug] = true;
                input.disabled = true;
                input.closest('label').hidden = true;
                $('[data-saved="' + slug + '"]').textContent = 'Shared key saved. Change it in API Keys.';
            }
            if (result.openrouter) {
                // Show which slots OpenRouter now handles before leaving; the button continues to Home.
                savedSummary = true;
                state.openrouter_slots = [];
                for (const kind of ['tts', 'stt']) {
                    if (body[kind]) state[kind].value = body[kind];
                }
                const single = $('[data-single-model]');
                if ('single_model' in body) single.defaultChecked = body.single_model;
                $('[data-router-slots]').hidden = true;
                button.textContent = single.checked === single.defaultChecked ? 'Continue →' : 'Save and Continue →';
                form.addEventListener('input', () => { button.textContent = 'Save and Continue →'; }, {once: true});
                button.disabled = local.test.disabled = local.apply.disabled = false;
                status(line, routerSummary(result.openrouter), 'ok');
                return;
            }
            window.location.href = url.ui('/', {section: 'home'}) + '#test-dialogue';
        } catch (error) {
            button.disabled = local.test.disabled = local.apply.disabled = false;
            if (error?.name !== 'AbortError') status(line, error.message || 'Quickstart could not save.', 'error');
        }
    });

    (async () => {
        const line = $('[data-status]');
        try {
            state = await api.json(url.root('/setup/quickstart'), {signal});
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Quickstart could not be read.', 'error');
            return;
        }
        line.hidden = true;
        form.hidden = false;
        if (state.key_store_message) { $('[data-key-store]').textContent = state.key_store_message; $('[data-key-store]').hidden = false; }
        Object.entries(state.keys || {}).forEach(([slug, saved]) => {
            const input = form.elements[slug + '_api_key'];
            const blocked = Boolean(state.key_store_message || state.unavailable_keys?.[slug]);
            input.disabled = saved || blocked;
            input.closest('label').hidden = input.disabled;
            $('[data-saved="' + slug + '"]').textContent = saved ? 'Shared key saved. Change it in API Keys.'
                : blocked ? 'Shared key unavailable. Restore access or repair the key in API Keys, then reload.'
                    : 'No shared key found. Enter one to save it for all DwemerDistro mods.';
        });
        fillSelect($('[data-tts]'), state.tts, 'Other TTS services');
        fillSelect($('[data-stt]'), state.stt, 'Other STT services');
        $('[data-stt]').addEventListener('change', deepgram);
        deepgram();
        $('[data-single-model]').defaultChecked = $('[data-single-model]').checked = state.single_model === true;
        updateLocalPause();
        form.elements.openrouter_api_key.addEventListener('input', routerSlots);
        updateProvider();
        local.apply.disabled = false;
        $('[data-general]').replaceChildren(...(state.general_connectors.length
            ? state.general_connectors.map(item => h('li', {}, h('strong', {text: item.name + ': '}), item.label))
            : [h('li', {class: 'synth-muted', text: 'No other connectors are set in Global Settings.'})]));
        fillLocal(state.local_llm || {});
        planSize('recommended');
        // Non-blocking initialization status note (graceful no-op if endpoint is absent).
        fetch(url.root('/init-status'), {cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}, signal})
            .then(res => (res.ok ? res.json().catch(() => null) : null))
            .then(info => {
                const note = $('[data-init-note]');
                if (!note || !info || typeof info !== 'object') return;
                if (info.needs_init === true) {
                    const steps = [['locations', 'Locations'], ['voices', 'Missing Voice Samples']]
                        .filter(([key]) => info[key]?.needs_sync === true)
                        .map(([, label]) => label);
                    const pending = steps.length ? steps.join(' and ') : 'Locations and Missing Voice Samples';
                    note.textContent = `Initialization pending: ${pending}. Load a save in Fallout 4 so SYNTH can finish initializing in the background.`;
                } else if (info.needs_init === false) {
                    note.textContent = 'Initialization complete: Locations and voice samples are up to date for this load order.';
                }
            })
            .catch(() => {});
    })();
});
