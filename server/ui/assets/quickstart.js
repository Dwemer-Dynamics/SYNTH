/**
 * Quickstart (templates/quickstart.twig, R13d; formerly ui/quickstart.php and ui/local_llm_quickstart.php). Reads
 * GET /api/v1/setup/quickstart; Save and Continue posts every choice at once to POST /api/v1/setup/quickstart and then opens
 * Home. Key fields are write-only: they start blank and a blank field keeps the saved key. Check MiniMe posts
 * …/setup/minime-probe (also once on load); the Local Model's Test and Apply post …/setup/local-llm/test|save. Every POST
 * carries the session token and X-Synth-Request: edit-api.
 */
SynthUi.page('quickstart', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const csrf = root.dataset.csrf || '';
    const form = $('[data-form]');
    const post = (path, body = {}) => api.json(url.root('/setup/' + path), {method: 'POST', purpose: api.EDIT, signal, body: {...body, csrf_token: csrf}});
    const ENDPOINT = '/v1/chat/completions';
    let state = null;

    const fillSelect = (select, service, otherLabel) => {
        const recommended = service.choices.filter(choice => choice.recommended);
        const other = service.choices.filter(choice => !choice.recommended);
        const option = choice => h('option', {value: choice.value, text: choice.label + (choice.recommended ? ' (Recommended)' : '')});
        select.replaceChildren(...(recommended.length ? [h('optgroup', {label: 'Recommended'}, ...recommended.map(option))] : []),
            ...(other.length ? [h('optgroup', {label: otherLabel}, ...other.map(option))] : []));
        select.value = service.value;
    };
    const player2 = () => {
        const on = $('[data-player2]').checked;
        $('[data-openrouter]').hidden = on;
        $('[data-llm-default]').hidden = on;
        $('[data-llm-player2]').hidden = !on;
    };
    const deepgram = () => { $('[data-deepgram]').hidden = $('[data-stt]').value !== 'deepgram'; };

    const checkMiniMe = async () => {
        const line = $('[data-minime]');
        status(line, 'Checking MiniMe…');
        try {
            const result = await post('minime-probe');
            status(line, (result.ok ? 'MiniMe reachable' : 'MiniMe not reachable') + ` at ${result.url} (HTTP ${result.http_code || 0}, ${result.latency_ms} ms).`, result.ok ? 'ok' : 'error');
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
    let player2Saved = false;
    const normalize = value => {
        const text = String(value ?? '').trim();
        try { const parsed = new URL(text); if (parsed.hostname === 'localhost') parsed.hostname = '127.0.0.1'; return parsed.href; } catch { return text; }
    };
    const presetUrls = () => Object.values(catalog).flatMap(meta => Number(meta.port) > 0 ? hosts.map(host => `http://${host}:${meta.port}${ENDPOINT}`) : []);
    const presetFor = id => Number(catalog[id]?.port) > 0 ? `http://${hosts[0]}:${catalog[id].port}${ENDPOINT}` : '';
    const keyHint = () => {
        $('[data-local-key-help]').textContent = (hasKey ? 'A key is saved. Blank keeps it, as long as the endpoint stays the same.' : 'No key is saved. Most local servers need none.')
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
    local.scope.addEventListener('change', () => { $('[data-local-scope-warning]').hidden = local.scope.value !== 'all'; });
    const localSubmit = async action => {
        const endpoint = local.url.value.trim();
        if (!/^https?:\/\//i.test(endpoint)) { status(local.line, 'Enter a full endpoint URL starting with http:// or https://.', 'error'); local.url.focus(); return; }
        if (local.model.value.trim() === '') { status(local.line, 'Enter the model name your server has loaded.', 'error'); local.model.focus(); return; }
        const timeout = Math.min(120, Math.max(5, Number.parseInt(local.timeout.value, 10) || 30));
        local.timeout.value = String(timeout);
        local.test.disabled = local.apply.disabled = true;
        status(local.line, action === 'test' ? 'Testing your local server. This can take a while if the model still has to load…' : 'Applying the local model…');
        try {
            const result = await post('local-llm/' + action, {server_type: local.server.value, url: endpoint, model: local.model.value.trim(),
                api_key: local.key.disabled ? '' : local.key.value, clear_api_key: local.clear.checked, timeout, disable_streaming: local.stream.checked,
                scope: local.scope.value});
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
            local.test.disabled = false;
            local.apply.disabled = player2Saved;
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
        local.url.value = String(setup.url || '') || presetFor(local.server.value);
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

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = $('[data-save]');
        const line = $('[data-save-status]');
        button.disabled = true;
        status(line, 'Saving…');
        try {
            await post('quickstart', {openrouter_api_key: form.elements.openrouter_api_key.value.trim(), deepgram_api_key: form.elements.deepgram_api_key.value.trim(),
                player2_force_all_llm: $('[data-player2]').checked, tts: $('[data-tts]').value, stt: $('[data-stt]').value});
            status(line, 'Quickstart settings saved. Opening Home…', 'ok');
            window.location.href = url.ui('/', {section: 'home'});
        } catch (error) {
            button.disabled = false;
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
            const note = root.querySelector(`[data-saved="${slug}"]`);
            if (note) note.hidden = !saved;
            const input = form.elements[slug + '_api_key'];
            if (input) input.placeholder = saved ? 'Key saved: leave blank to keep' : 'Paste API key';
        });
        fillSelect($('[data-tts]'), state.tts, 'Other TTS services');
        fillSelect($('[data-stt]'), state.stt, 'Other STT services');
        $('[data-stt]').addEventListener('change', deepgram);
        deepgram();
        $('[data-player2]').checked = Boolean(state.player2_force_all_llm);
        player2Saved = Boolean(state.player2_force_all_llm);
        $('[data-player2]').addEventListener('change', player2);
        player2();
        $('[data-local-player2]').hidden = !player2Saved;
        local.apply.disabled = player2Saved;
        $('[data-general]').replaceChildren(...(state.general_connectors.length
            ? state.general_connectors.map(item => h('li', {}, h('strong', {text: item.name + ': '}), item.label))
            : [h('li', {class: 'synth-muted', text: 'No other connectors are set in Global Settings.'})]));
        fillLocal(state.local_llm || {});
        checkMiniMe();
    })();
});
