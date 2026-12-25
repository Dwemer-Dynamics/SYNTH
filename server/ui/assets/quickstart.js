/**
 * Quickstart keeps drafts on this page and writes only on Save Setup or an explicit Skip Setup.
 */
SynthUi.page('quickstart', ctx => {
    'use strict';
    const {root, api, signal, url} = ctx;
    const find = selector => root.querySelector(selector);
    const csrf = root.dataset.csrf || '';
    const homeUrl = root.dataset.home || url.ui('/', {section: 'home'});

    const scheduling = find('[data-scheduling]');
    const key = find('#qs-key');
    const model = find('#qs-model');
    const speech = find('[data-speech]');
    const routerKey = find('#qs-router');
    const routerUse = find('[data-router-use]');
    const buttons = [...root.querySelectorAll('[data-provider]')];
    const context = find('#qs-context');
    const sizes = [...root.querySelectorAll('[name="qs-size"]')];

    let selected = buttons[0];
    let source = null;
    let routerSource = null;
    let busy = false;
    let selection = 0;
    let plan = null;
    let planned = 0;
    let loaded = {};
    let strictJson = null;
    let sizeTouched = false;
    let dialogueStatus = '';
    let cancelMic = null;

    const provider = () => selected.dataset.provider;
    const name = () => selected.querySelector('strong').textContent;
    const size = () => sizes.find(input => input.checked)?.value || 'recommended';
    const sizeNames = {recommended: 'Recommended', reduced: 'Reduced', simple: 'Simple', custom: 'Custom'};

    const clearSecrets = () => {
        key.value = '';
        routerKey.value = '';
    };
    const onVisibility = () => { if (document.hidden) cancelMic?.(); };
    const onPageHide = () => { cancelMic?.(); clearSecrets(); };
    document.addEventListener('visibilitychange', onVisibility, {signal});
    window.addEventListener('pagehide', onPageHide, {signal});

    // Only explicit model/test requests and the final save send a key.
    async function send(action) {
        const body = {action, provider: provider(), csrf_token: csrf};
        if (['models', 'test', 'apply'].includes(action)) {
            body.model = find('[data-custom]').hidden ? '' : model.value.trim();
            body.source = source;
            body.speech = speech.checked;
        }
        if (['plan', 'apply'].includes(action)) {
            body.size = size();
            body.single_model = scheduling.checked;
        }
        if (action === 'apply') {
            body.revision = plan?.revision;
            body.strict_json = strictJson === model.value.trim();
            body.keep = [...root.querySelectorAll('[data-keep-group]:checked')].map(input => input.dataset.keepGroup);
            if (provider() === 'local') body.context = context.value;
            body.routerSource = routerSource;
            body.routerUse = !find('[data-router]').hidden && routerUse.checked;
            if (body.routerUse && routerSource === 'missing' && routerKey.value.trim()) {
                body.routerSecret = routerKey.value.trim();
            }
        }
        if (source === 'missing' && key.value.trim() && ['test', 'models', 'apply'].includes(action)) {
            body.secret = key.value.trim();
        }
        return api.json(url.root('/setup/quickstart'), {method: 'POST', purpose: api.EDIT, signal, body});
    }

    // A saved key does not prove the selected model can answer. Only a dialogue test does that.
    function updateChecks(test = dialogueStatus) {
        dialogueStatus = test;
        const ai = find('[data-ai]');
        const needsKey = source === 'missing' && !key.value.trim();
        const needsModel = !find('[data-custom]').hidden && !model.value.trim();
        ai.textContent = test || (!source ? 'Checking AI…' : needsKey ? 'AI key needed' : needsModel ? 'Choose a model'
            : source === 'local' ? 'Local model selected' : source === 'missing' ? 'AI key entered' : 'AI key found');
        ai.classList.toggle('qs-online', test ? test === 'Dialogue tested' : Boolean(source) && !needsKey && !needsModel);
        for (const [selector, service, label] of [['[data-voice]', 'tts', 'Voices'], ['[data-listen]', 'stt', 'Speech recognition']]) {
            const check = find(selector);
            const state = find('[data-' + service + ']').textContent;
            check.hidden = !speech.checked;
            check.textContent = label + ' ' + state.toLowerCase();
            check.classList.toggle('qs-online', state === 'Online');
        }
    }

    function showScheduling() {
        find('[data-local-idle]').hidden = !scheduling.checked;
        find('[data-local-pause]').hidden = scheduling.checked;
    }

    // Presets without a dedicated decision model use Small by default.
    function showRouter() {
        const note = find('[data-router-note]');
        find('[data-router]').hidden = !routerSource || (provider() === 'nanogpt' && !find('[data-single]').checked);
        find('[data-router-entry]').hidden = !routerUse.checked || routerSource !== 'missing';
        note.classList.toggle('qs-connected', routerUse.checked && routerSource !== 'missing');
        note.textContent = !routerUse.checked
            ? 'Small background handles decisions. PipVision and the reply backup stay off.'
            : routerSource === 'distro'
                ? 'Uses your DwemerDistro OpenRouter key for decisions, PipVision and the reply backup only.'
                : routerSource === 'saved'
                    ? 'Uses your saved SYNTH OpenRouter key for decisions, PipVision and the reply backup only.'
                    : 'Saved for SYNTH and used for decisions, PipVision and the reply backup only.';
    }

    // Manual choices bypass the provider preset and keep the single-model flow.
    function showModels() {
        const custom = provider() === 'local' || find('[data-single]').checked;
        scheduling.checked = custom;
        showScheduling();
        find('[data-custom]').hidden = !custom;
        find('[data-details]').hidden = custom;
        updateChecks('');
        root.querySelectorAll('[data-defaults]').forEach(list => {
            list.hidden = custom || list.dataset.defaults !== provider();
        });
        find('[data-test-result]').textContent = '';
        showRouter();
    }

    scheduling.addEventListener('change', () => { showScheduling(); refreshPlan(); });
    find('[data-single]').addEventListener('change', () => { showModels(); refreshPlan(); });

    // The context window caps the prompt size on a local model. Under 8K nothing fits.
    const allowedSizes = {
        under8k: [],
        '8k': ['simple'],
        '16k': ['simple', 'reduced'],
        '32k': sizes.map(input => input.value),
        '64k': sizes.map(input => input.value),
    };
    function showSizes() {
        const local = provider() === 'local';
        const allowed = local ? (allowedSizes[context.value] || sizes.map(input => input.value)) : null;
        for (const input of sizes) {
            input.disabled = busy || (allowed !== null && !allowed.includes(input.value));
        }
        const active = sizes.find(input => input.checked);
        if (active && active.disabled) {
            const simple = sizes.find(input => input.value === 'simple');
            if (simple) simple.checked = true;
        }
        const simpleNote = find('[data-size-name="simple"]').nextElementSibling;
        simpleNote.dataset.tokens ??= simpleNote.textContent;
        simpleNote.textContent = local ? simpleNote.dataset.tokens + ' · best for local models' : simpleNote.dataset.tokens;
        find('[data-size-warn]').hidden = !local || size() === 'simple';
        find('[data-simple-list]').hidden = size() !== 'simple';
        const note = find('[data-context-note]');
        note.classList.toggle('qs-warn', context.value === 'under8k');
        if (context.value === 'under8k') {
            note.textContent = 'Reload the model with at least 8K context in LM Studio.';
        } else if (context.value === '8k') {
            note.textContent = 'At 8K only Simple fits.';
        }
    }
    sizes.forEach(input => input.addEventListener('change', () => {
        sizeTouched = true;
        showSizes();
        refreshPlan();
    }));
    context.addEventListener('change', showSizes);

    // Prefill the context window from LM Studio's loaded copy of the chosen model.
    function detectContext() {
        const info = loaded[model.value.trim()];
        find('[data-thinking]').hidden = !info?.reasoning;
        if (!info || !Number.isFinite(info.context)) return;
        const k = info.context / 1024;
        context.value = k < 8 ? 'under8k' : k < 16 ? '8k' : k < 32 ? '16k' : k < 64 ? '32k' : '64k';
        find('[data-context-note]').textContent = 'Detected ' + Math.round(k) + 'K from LM Studio.';
        showSizes();
    }

    const shown = value => value === true ? 'On' : value === false ? 'Off' : Array.isArray(value) ? value.length + ' items' : String(value);

    // Shows the active preset, any Global values the user set themselves, and overrides Quickstart leaves alone.
    async function refreshPlan() {
        const id = ++planned;
        plan = null;
        try {
            const data = await send('plan');
            if (id !== planned) return;
            plan = data;
        } catch (error) {
            if (error?.name === 'AbortError' || id !== planned) return;
            plan = null;
            find('[data-error]').textContent = error.message;
            return;
        }
        find('[data-size-current]').textContent = plan.current !== size()
            ? '· Currently saved: ' + (sizeNames[plan.current] ?? plan.current)
            : '';
        if (!sizeTouched && provider() !== 'local' && sizeNames[plan.current] && plan.current !== 'custom' && plan.current !== size()) {
            const match = sizes.find(input => input.value === plan.current);
            if (match) {
                match.checked = true;
                showSizes();
                return refreshPlan();
            }
        }
        const conflicts = find('[data-conflicts]');
        conflicts.replaceChildren(...(plan.conflicts || []).map(group => {
            const box = document.createElement('fieldset');
            box.className = 'qs-choice';
            const legend = document.createElement('legend');
            legend.textContent = group.label;
            const detail = document.createElement('p');
            detail.textContent = group.changes
                .map(change => (change.label || change.key) + ': yours ' + shown(change.yours) + ', preset ' + shown(change.preset))
                .join(' · ');
            const options = ['Keep my value', 'Use preset'].map((text, index) => {
                const label = document.createElement('label');
                const input = document.createElement('input');
                Object.assign(input, {type: 'radio', name: 'qs-keep-' + group.group, checked: index === 0});
                if (index === 0) input.dataset.keepGroup = group.group;
                label.append(input, ' ' + text);
                return label;
            });
            box.append(legend, detail, ...options);
            return box;
        }));
        if ((plan.conflicts || []).length) {
            const intro = document.createElement('p');
            intro.textContent = 'You changed these settings yourself. Choose what Save does with each.';
            conflicts.prepend(intro);
        }
        const {profiles = 0, npcs = 0} = plan.overrides || {};
        find('[data-overrides]').textContent = profiles || npcs
            ? [profiles && profiles + (profiles === 1 ? ' profile' : ' profiles'), npcs && npcs + (npcs === 1 ? ' NPC' : ' NPCs')]
                .filter(Boolean).join(' and ') + ' set their own value for some of these settings. Quickstart leaves them unchanged.'
            : '';
        find('[data-review]').hidden = !(plan.conflicts || []).length && !profiles && !npcs;
    }

    // Switching providers clears private input and invalidates any earlier key lookup.
    function choose(button) {
        const id = ++selection;
        selected = button;
        buttons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        clearSecrets();
        model.value = '';
        routerUse.checked = false;
        loaded = {};
        strictJson = null;
        context.value = '';
        find('#qs-models').replaceChildren();
        find('[data-error]').textContent = '';
        find('[data-test-result]').textContent = '';
        source = null;
        routerSource = null;
        const router = provider() === 'openrouter';
        const local = provider() === 'local';
        find('[data-heading]').textContent = 'Connect ' + name();
        find('[data-cloud]').hidden = local;
        find('[data-local]').hidden = !local;
        find('[data-override]').hidden = router || local;
        find('[data-single]').checked = false;
        find('[data-details]').open = false;
        showModels();
        find('[data-context]').hidden = find('[data-bundle]').hidden = !local;
        find('[data-thinking]').hidden = true;
        find('[data-context-note]').textContent = 'Load models to detect it, or choose the context length your model is loaded with in LM Studio.';
        find('[data-context-note]').classList.remove('qs-warn');
        if (local) {
            const simple = sizes.find(input => input.value === 'simple');
            if (simple) simple.checked = true;
            sizeTouched = false;
        }
        showSizes();
        refreshPlan();
        find('[data-entry]').hidden = true;
        showRouter();
        const note = find('[data-key-note]');
        if (local) {
            source = 'local';
            updateChecks();
        } else {
            key.placeholder = 'Paste your ' + name() + ' key';
            note.textContent = 'Checking DwemerDistro…';
            note.classList.remove('qs-connected');
        }
        send('status').then(data => {
            if (selection !== id) return;
            // A found OpenRouter key fills empty slots by default for cloud providers; local requires explicit opt-in.
            routerSource = data.router;
            routerUse.checked = !local && Boolean(routerSource) && routerSource !== 'missing';
            showRouter();
            if (local) return;
            source = data.source;
            updateChecks();
            find('[data-entry]').hidden = source !== 'missing';
            note.classList.toggle('qs-connected', source !== 'missing');
            note.textContent = source === 'distro' ? 'Using your DwemerDistro API key'
                : source === 'saved' ? 'Using your saved SYNTH key'
                : 'No matching key in DwemerDistro. Add one there and reload, or save a key here for SYNTH only.';
        }).catch(error => {
            if (error?.name === 'AbortError' || selection !== id || local) return;
            updateChecks('AI check failed');
            note.textContent = error.message || 'Could not check DwemerDistro. Reload to retry.';
        });
    }

    buttons.forEach(button => button.addEventListener('click', () => {
        if (selected !== button) choose(button);
    }));
    routerUse.addEventListener('change', () => {
        find('[data-error]').textContent = '';
        showRouter();
        if (routerUse.checked && routerSource === 'missing') routerKey.focus();
    });
    routerKey.addEventListener('input', () => { find('[data-error]').textContent = ''; });
    for (const input of [key, model]) {
        input.addEventListener('input', () => {
            find('[data-test-result]').textContent = '';
            find('[data-error]').textContent = '';
            updateChecks('');
            if (input === key) find('#qs-models').replaceChildren();
            else detectContext();
        });
    }

    // Keep a test or save bound to the provider shown when it began.
    async function run(action) {
        if (busy) return;
        const statusEl = find(action === 'skip' || action === 'apply' ? '[data-error]' : '[data-test-result]');
        if (action !== 'skip') {
            if (!source) {
                find('[data-test-result]').textContent = 'Wait for the key check or reload Quickstart.';
                return;
            }
            if (source === 'missing' && !key.value.trim()) {
                key.focus();
                find('[data-test-result]').textContent = 'Enter an API key.';
                return;
            }
            if (action !== 'models' && !find('[data-custom]').hidden && !model.value.trim()) {
                model.focus();
                find('[data-test-result]').textContent = 'Enter a model.';
                return;
            }
            if (action === 'apply' && provider() === 'local' && ['', 'under8k'].includes(context.value)) {
                context.focus();
                statusEl.textContent = context.value
                    ? 'Reload the model with at least 8K context in LM Studio.'
                    : 'Choose the context window your model is loaded with.';
                return;
            }
            if (action === 'apply' && !find('[data-router]').hidden && routerUse.checked && routerSource === 'missing' && !routerKey.value.trim()) {
                routerKey.focus();
                statusEl.textContent = 'Enter an OpenRouter key or clear "Use OpenRouter As Backup".';
                return;
            }
            if (action === 'apply' && !plan) {
                statusEl.textContent = 'Wait for the settings check or reload Quickstart.';
                return;
            }
        }
        cancelMic?.();
        busy = true;
        const controls = root.querySelectorAll('button, input, select');
        controls.forEach(control => { control.disabled = true; });
        statusEl.textContent = {
            test: 'Waiting for a reply…',
            models: 'Loading models…',
            apply: 'Saving settings…',
            skip: 'Opening Home…',
        }[action];
        try {
            const data = await send(action);
            statusEl.textContent = '';
            if (action === 'skip') {
                window.location.assign(homeUrl);
                return;
            }
            if (action === 'models') {
                const list = Array.isArray(data.models) ? data.models : [];
                find('#qs-models').replaceChildren(...list.map(id => new Option(id, id)));
                if (list.length === 1) model.value = list[0];
                loaded = data.loaded || {};
                if (provider() === 'local' && !loaded[model.value.trim()] && !context.value) {
                    find('[data-context-note]').textContent = 'Could not detect the context window. Choose the one your model is loaded with in LM Studio.';
                }
                detectContext();
                updateChecks('');
                statusEl.textContent = list.length ? 'Models loaded. Choose one in the field above.' : 'No models listed. Enter an ID manually.';
                return;
            }
            if (action === 'test') {
                updateChecks('Dialogue tested');
                statusEl.textContent = 'The model returned a valid dialogue sample.';
                if ('strict_json' in data) {
                    strictJson = data.strict_json ? model.value.trim() : null;
                    statusEl.textContent += data.strict_json ? ' Strict JSON: supported.' : ' Strict JSON: not supported.';
                }
                return;
            }
            // action === 'apply'
            clearSecrets();
            const slots = list => list
                .map(slot => ({decisions: 'decisions', vision: 'PipVision', backup: 'the reply backup'})[slot] || slot)
                .join(', ')
                .replace(/, (?=[^,]*$)/, ' and ');
            const m = data.models || {};
            const lines = [
                'Provider: ' + name(),
                'Models: Standard ' + m.standard + (m.powerful && m.powerful !== m.standard ? ', Powerful ' + m.powerful : '')
                    + ', small background ' + m.small + ', large background ' + m.large,
                'Prompt size: ' + (sizeNames[data.size] || data.size) + (data.prompt_size === 'custom' ? ' (your kept values make it Custom)' : ''),
                'Single Model Mode ' + (data.single_model ? 'on' : 'off'),
                (data.openrouter || []).length
                    ? 'OpenRouter handles ' + slots(data.openrouter)
                    : data.dedicated_decisions ? 'Decisions use the dedicated model' : 'Decisions use Small background',
                (data.off || []).length
                    ? 'Off: ' + slots(data.off) + (provider() === 'openrouter' ? ''
                        : '. Tick "Use OpenRouter As Backup" and save Quickstart again to turn ' + (data.off.length > 1 ? 'them' : 'it') + ' on')
                    : null,
            ].filter(Boolean);
            if ((data.paused || []).length) lines.push('Local performance settings: ' + data.paused.join(', '));
            if ((data.kept || []).length) lines.push('Kept your values: ' + data.kept.join(', '));
            find('[data-summary]').replaceChildren(...lines.map(line => Object.assign(document.createElement('li'), {textContent: line})));
            find('[data-setup]').hidden = true;
            const skipBtn = find('[data-skip]');
            if (skipBtn) skipBtn.hidden = true;
            find('[data-done]').hidden = false;
            find('[data-done] h2').focus();
        } catch (error) {
            if (error?.name === 'AbortError') return;
            if (action === 'test') updateChecks('Dialogue test failed');
            statusEl.textContent = error.message || 'Check your connection and saved settings.';
            if (action === 'apply') refreshPlan();
        } finally {
            busy = false;
            controls.forEach(control => { control.disabled = false; });
            showSizes();
        }
    }

    find('[data-models]').addEventListener('click', () => run('models'));
    find('[data-test]').addEventListener('click', () => run('test'));
    find('[data-save]').addEventListener('click', () => run('apply'));
    find('[data-skip]')?.addEventListener('click', () => run('skip'));
    speech.addEventListener('change', () => {
        updateChecks();
        find('[data-audio]').hidden = !speech.checked;
        find('[data-keep]').hidden = speech.checked;
    });

    // Snappy local browser microphone amplitude check. No recording leaves the device.
    const micBtn = find('[data-mic]');
    const micResult = find('[data-mic-result]');
    micBtn.addEventListener('click', async () => {
        cancelMic?.();
        micBtn.disabled = true;
        let stream;
        let audioCtx;
        let timer;
        let finished = false;
        const finish = message => {
            if (finished) return;
            finished = true;
            clearInterval(timer);
            stream?.getTracks().forEach(track => track.stop());
            audioCtx?.close().catch(() => {});
            micResult.textContent = message;
            micBtn.disabled = busy;
            cancelMic = null;
        };
        cancelMic = () => finish('');
        micResult.textContent = 'Allow microphone access to check input…';
        try {
            stream = await navigator.mediaDevices.getUserMedia({audio: true});
            if (finished || document.hidden || busy || find('[data-setup]').hidden) {
                stream.getTracks().forEach(track => track.stop());
                finish('');
                return;
            }
            audioCtx = new AudioContext();
            const analyser = audioCtx.createAnalyser();
            audioCtx.createMediaStreamSource(stream).connect(analyser);
            const samples = new Uint8Array(analyser.fftSize);
            const end = performance.now() + 3000;
            micResult.textContent = 'Speak now. Checking input for 3 seconds…';
            timer = setInterval(() => {
                if (finished || !stream.active) {
                    finish('');
                    return;
                }
                analyser.getByteTimeDomainData(samples);
                if (samples.some(value => Math.abs(value - 128) > 5)) {
                    finish('Microphone signal detected. No audio was sent.');
                } else if (performance.now() >= end) {
                    finish('No microphone signal detected. Check your input device.');
                }
            }, 60);
        } catch {
            finish('Check microphone permission and your input device.');
        }
    });

    // Initialize default provider (OpenRouter) and probe recommended speech services.
    choose(selected);
    send('speech').then(data => {
        for (const service of ['tts', 'stt']) {
            const badge = find('[data-' + service + ']');
            badge.textContent = data[service] ? 'Online' : 'Unavailable';
            badge.classList.toggle('qs-online', Boolean(data[service]));
        }
        if (data.tts && data.stt) find('[data-service-note]').hidden = true;
    }).catch(error => {
        if (error?.name === 'AbortError') return;
        find('[data-tts]').textContent = 'Unknown';
        find('[data-stt]').textContent = 'Unknown';
        find('[data-service-note]').textContent = 'Could not check speech services. Check DwemerDistro.';
    }).finally(() => updateChecks());

    return () => {
        cancelMic?.();
        clearSecrets();
    };
});
