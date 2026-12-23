/**
 * Request Logs (templates/control-request-logs.twig): one page of the log chosen in the Log select, newest first, from
 * the read-only edit API: language-model requests from /api/v1/edit/llm-request-log, speech, transcription and vision
 * requests from /api/v1/edit/media-request-log. Filtered by purpose (models only), status, text and request ID. The filters,
 * page and open record live in the address, so a reload or a shared link shows the same view. A row's Details dialog
 * reads that record afresh and explains it: outcome, timing, tokens and error first, then the recorded request or
 * result payload. Nothing is sent or replayed.
 */
SynthUi.page('request-logs', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const form = root.querySelector('[data-filters]');
    const purposeSelect = root.querySelector('[data-purpose]');
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const pager = root.querySelector('[data-pager]');
    const dialog = root.querySelector('[data-dialog]');
    const STATUSES = ['completed', 'failed', 'running', 'cancelled'];
    const LIMITS = [100, 200];
    const LOGS = {'': 'Language model', tts: 'Speech (TTS)', stt: 'Transcription (STT)', vision: 'Vision'};
    // The media log stores a driver's settings name; these are the names the voice, transcription and vision pages show.
    const DRIVERS = {
        '11labs': 'ElevenLabs', azure: 'Azure', cartesia: 'Cartesia', chatterbox: 'Chatterbox', custom: 'Custom', deepgram: 'Deepgram',
        gemini: 'Gemini', google_openai: 'Google OpenAI', inworld: 'Inworld', koboldcpp: 'KoboldCPP', kokoro: 'Kokoro', llamacpp: 'llama.cpp',
        localwhisper: 'Local Whisper', melotts: 'MeloTTS', mimic3: 'Mimic3', omnivoice: 'OmniVoice', openai: 'OpenAI', openrouter: 'OpenRouter',
        parakeet: 'Parakeet', 'piper-tts': 'Piper TTS', pockettts: 'PocketTTS', whisper: 'Whisper', 'xtts-fastapi': 'XTTS',
        xvasynth: 'xVASynth', zonos_gradio: 'Zonos',
    };
    const empty = root.querySelector('[data-empty]');

    const params = new URLSearchParams(window.location.search);
    const text = name => (params.get(name) ?? '').trim().slice(0, 200);
    const whole = (name, fallback) => /^(0|[1-9][0-9]{0,8})$/.test(params.get(name) ?? '') ? Number(params.get(name)) : fallback;
    const log = Object.hasOwn(LOGS, params.get('log') ?? '') ? (params.get('log') ?? '') : '';
    const state = {
        log,
        purpose: log ? '' : text('purpose'),
        status: STATUSES.includes(params.get('status')) ? params.get('status') : '',
        q: text('q'),
        request: text('request'),
        limit: LIMITS.includes(whole('limit', 0)) ? whole('limit', 0) : 100,
        offset: whole('offset', 0),
    };
    const recordPath = state.log ? '/media-request-log' : '/llm-request-log';
    const filtered = Boolean(state.purpose || state.status || state.q || state.request);
    const pageUrl = (changes = {}) => url.ui('/', {section: 'control', tab: 'requests', ...state, limit: state.limit, offset: '', ...changes});

    form.elements.log.value = state.log;
    form.elements.status.value = state.status;
    root.querySelector('[data-purpose-field]').hidden = Boolean(state.log);
    region.setAttribute('aria-label', LOGS[state.log] + ' request logs');
    if (state.log) {
        form.elements.q.placeholder = 'Model, driver, text or error';
        root.querySelector('[data-measure]').replaceWith(h('th', {scope: 'col', text: 'Duration'}));
    }
    // Another log opens at once, keeping the filters typed so far.
    form.elements.log.addEventListener('change', () => form.requestSubmit());
    form.elements.q.value = state.q;
    form.elements.request.value = state.request;
    const clear = root.querySelector('[data-clear]');
    clear.href = pageUrl({purpose: '', status: '', q: '', request: ''});
    clear.hidden = !filtered;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        window.location.assign(pageUrl({log: String(data.get('log') ?? ''), purpose: String(data.get('purpose') ?? ''), status: String(data.get('status') ?? ''),
            q: String(data.get('q') ?? '').trim(), request: String(data.get('request') ?? '').trim()}));
    });
    pager.querySelectorAll('[data-size]').forEach(link => {
        const limit = Number(link.dataset.size);
        link.href = pageUrl({limit});
        if (limit === state.limit) link.setAttribute('aria-current', 'true');
    });
    form.querySelector('[data-refresh]').href = pageUrl({offset: state.offset || ''});

    // The purpose list; a purpose named in the address stays selectable even when the log no longer holds it.
    const loadPurposes = async () => {
        let purposes = [];
        try {
            purposes = (await api.json(url.root('/control/request-log-purposes'), {signal})).purposes ?? [];
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        const cap = value => { const s = String(value ?? ''); return s ? s.charAt(0).toUpperCase() + s.slice(1).replace(/_/g, ' ') : s; };
        const names = purposes.filter(item => typeof item?.purpose === 'string').map(item => [item.purpose, cap(item.purpose)]);
        if (state.purpose && !names.some(([name]) => name === state.purpose)) names.unshift([state.purpose, cap(state.purpose)]);
        purposeSelect.append(...names.map(([value, label]) => h('option', {value, text: label})));
        purposeSelect.value = state.purpose;
    };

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
    const time = value => formatLocalTime(value);
    const STATUS_LABELS = {completed: 'Completed', failed: 'Failed', running: 'Running', cancelled: 'Cancelled'};
    const capitalised = value => { const s = String(value ?? ''); return s ? s.charAt(0).toUpperCase() + s.slice(1).replace(/_/g, ' ') : s; };
    const pill = value => h('span', {class: 'synth-pill' + (value === 'completed' ? ' is-ok' : value === 'failed' ? ' is-error' : value === 'running' ? ' is-warning' : ''), text: STATUS_LABELS[value] ?? capitalised(value ?? 'unknown')});
    const tokens = item => [item.prompt_tokens, item.completion_tokens, item.total_tokens].some(n => n !== null && n !== undefined)
        ? [item.prompt_tokens, item.completion_tokens, item.total_tokens].map(n => n ?? '-').join(' / ') : '';
    const duration = ms => (ms === null || ms === undefined ? '' : Number(ms) >= 1000 ? (Number(ms) / 1000).toFixed(1) + ' s' : Number(ms) + ' ms');
    const validId = id => /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));

    // ---- Details dialog: the record's own summary, then the request or result payload, read once per opening. ----
    let reading = 0;
    let record = null;
    let selectedId = null;
    let shown = params.get('payload') === 'result' ? 'result' : 'request';
    let opener = null;
    const mediaPayload = (item, kind) => kind === 'request'
        ? {created_at: item.created_at, kind: item.kind, input_text: item.input_text, details: item.details, correlation_id: item.correlation_id}
        : {created_at: item.created_at, status: item.status, output_text: item.output_text, duration_ms: item.duration_ms, error_message: item.error_message};
    const payloadOf = (item, kind) => state.log ? mediaPayload(item, kind) : kind === 'request'
        ? {call_kind: item.call_kind, purpose: item.purpose, correlation_id: item.correlation_id, replay_of_id: item.replay_of_id,
            request: item.request, request_body: item.request_body, request_truncated: item.request_truncated}
        : {status: item.status, http_status: item.http_status, response_content: item.response_content,
            response_truncated: item.response_truncated, usage: item.usage, error_class: item.error_class, error_message: item.error_message};
    // A plain reading of the outcome, so the reason a request failed or ran long is visible before the raw payload.
    const explain = item => {
        if (item.status === 'completed') return 'The model answered' + (item.http_status ? ' (HTTP ' + item.http_status + ')' : '') + (item.response_truncated ? '; the stored reply was shortened.' : '.');
        if (item.status === 'failed') return 'The request failed' + (item.error_class ? ' (' + item.error_class + ')' : '') + (item.http_status ? ' with HTTP ' + item.http_status : '') + '.';
        if (item.status === 'cancelled') return 'The request was cancelled before the model finished.';
        return 'The request has not reported an end yet.';
    };
    const explainMedia = item => {
        const http = item.details?.http_status;
        if (item.status === 'failed') return 'The request failed' + (item.details?.error_class ? ' (' + item.details.error_class + ')' : '') + (http ? ' with HTTP ' + http : '') + '.';
        return (item.details?.from_cache ? 'The line was already in the speech cache' : 'The service answered') + (http ? ' (HTTP ' + http + ')' : '') + '.';
    };
    const connector = item => (DRIVERS[item.driver] ?? item.driver) + (item.connector_id ? ' #' + item.connector_id : '');
    const summary = item => (state.log ? [
        ['Outcome', explainMedia(item)],
        ['Status', pill(item.status)],
        ['Time', h('time', {class: 'control-time', datetime: String(item.created_at ?? ''), title: String(item.created_at ?? ''), text: time(item.created_at)})],
        ['Connector / Model', [connector(item), item.model].filter(Boolean).join(' · ')],
        ['Type', LOGS[item.kind] ?? item.kind],
        ['Duration', duration(item.duration_ms) || '—'],
        ['Log ID', '#' + item.id],
        ['Request ID', item.correlation_id || '—'],
        ['Error', item.error_message || '—'],
    ] : [
        ['Outcome', explain(item)],
        ['Status', pill(item.status)],
        ['Time', h('time', {class: 'control-time', datetime: String(item.created_at ?? ''), title: String(item.created_at ?? ''), text: time(item.created_at) + (item.finished_at ? ' → ' + time(item.finished_at) : '')})],
        ['Driver / Model', [item.driver, item.model].filter(Boolean).join(' · ')],
        ['Purpose', item.purpose ? capitalised(item.purpose) : 'Not labelled'],
        ['Duration', duration(item.duration_ms) || '—'],
        ['Tokens', tokens(item) || '—'],
        ['Log ID', '#' + item.id],
        ['Request ID', item.correlation_id || '—'],
        ['Error', item.error_message || '—'],
    ]).map(([label, value]) => h('div', {}, h('dt', {text: label}), h('dd', {}, value)));
    const show = kind => {
        shown = kind;
        dialog.querySelectorAll('button[data-kind]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.kind === kind)));
        dialog.querySelector('[data-payload]').textContent = record ? JSON.stringify(payloadOf(record, kind), null, 2) : '';
    };
    const remember = id => history.replaceState(null, '', pageUrl({offset: state.offset || '', record: id || '', payload: id && shown === 'result' ? shown : ''}));
    const open = async (id, from) => {
        if (!validId(id)) return;
        opener = from ?? null;
        selectedId = id;
        record = null;
        const sequence = ++reading;
        dialog.querySelector('[data-dialog-title]').textContent = 'Request ' + Number(id);
        dialog.querySelector('[data-summary]').hidden = true;
        status(dialog.querySelector('[data-dialog-status]'), 'Loading the record…');
        show(shown);
        remember(id);
        if (!dialog.open) dialog.showModal();
        try {
            const item = (await api.json(url.edit(recordPath + '/' + Number(id)), {signal})).item;
            if (sequence !== reading) return;
            if (Number(item?.id) !== Number(id)) throw new Error('The returned record does not match this row.');
            record = item;
            const list = dialog.querySelector('[data-summary]');
            list.replaceChildren(...summary(item));
            list.hidden = false;
            status(dialog.querySelector('[data-dialog-status]'), '');
            show(shown);
        } catch (error) {
            if (error?.name === 'AbortError' || sequence !== reading) return;
            status(dialog.querySelector('[data-dialog-status]'), error.message || 'The record could not be read.', 'error');
        }
    };
    const close = () => {
        reading++;
        dialog.close();
        selectedId = null;
        remember(null);
        (opener?.isConnected ? opener : root).focus?.();
    };
    dialog.querySelectorAll('button[data-kind]').forEach(button => button.addEventListener('click', () => { show(button.dataset.kind); if (selectedId) remember(selectedId); }));
    dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', close));
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    dialog.addEventListener('click', event => { if (event.target === dialog) close(); });

    const view = (id, kind) => h('td', {}, validId(id) ? h('button', {
        type: 'button', class: 'record-view', 'data-open': id, 'data-view': kind,
        'aria-label': 'View ' + kind + ' payload for log ' + id, text: 'View',
    }) : '');
    const render = list => {
        rows.replaceChildren(...list.items.map(item => h('tr', {'data-record': item.id},
            h('td', {class: 'synth-mono', text: String(item.id)}),
            h('td', {}, h('time', {class: 'control-time', datetime: String(item.created_at ?? ''), title: String(item.created_at ?? '') + ' · Log #' + item.id, text: time(item.created_at)})),
            h('td', {}, h('div', {text: state.log ? connector(item) : item.driver}), h('div', {class: 'synth-mono synth-muted', text: item.model})),
            h('td', {}, pill(item.status)),
            h('td', {class: 'synth-mono', text: state.log ? Number(item.duration_ms) + ' ms' : tokens(item)}),
            view(item.id, 'request'),
            view(item.id, 'result'),
            h('td', {class: 'control-error', text: item.error_message ?? ''}))));
        rows.querySelectorAll('[data-open]').forEach(button => button.addEventListener('click', () => {
            shown = button.dataset.view;
            open(button.dataset.open, button);
        }));
        // As in CHIM 4, the Error column shows only when a row on the page has one.
        const failures = list.items.some(item => item.error_message);
        region.querySelectorAll('col:last-child, th:last-child, td:last-child').forEach(cell => { cell.hidden = !failures; });
        region.hidden = list.items.length === 0;
        const pages = Math.max(1, Math.ceil(list.total / state.limit));
        line.hidden = list.items.length === 0;
        status(line, `Showing ${list.items.length} of ${list.total} ${filtered ? 'matching ' : ''}${list.total === 1 ? 'record' : 'records'}.${pages > 1 ? ` Page ${Math.floor(state.offset / state.limit) + 1} / ${pages}.` : ''}`);
        empty.hidden = list.items.length !== 0;
        empty.textContent = state.offset > 0 ? 'No records on this page. Use Previous to return.'
            : filtered ? 'No request logs match these filters.' : state.log ? `No ${LOGS[state.log].toLowerCase()} logs yet.` : 'No language-model request logs yet.';
        const previous = pager.querySelector('[data-previous]');
        const next = pager.querySelector('[data-next]');
        previous.hidden = state.offset === 0;
        previous.href = pageUrl({offset: Math.max(0, state.offset - state.limit) || ''});
        next.hidden = state.offset + list.items.length >= list.total;
        next.href = pageUrl({offset: state.offset + state.limit});
    };

    const load = async () => {
        const query = new URLSearchParams({limit: String(state.limit), offset: String(state.offset), order: '-id'});
        if (state.log) query.set('filter[kind]', state.log);
        if (state.status) query.set('filter[status]', state.status);
        if (state.purpose) query.set('filter[purpose]', state.purpose);
        if (state.request) query.set('filter[correlation_id]', state.request);
        if (state.q) query.set('q', state.q);
        try {
            const list = await api.json(url.edit(recordPath + '?' + query), {signal});
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Request logs could not be read.');
            render(list);
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Request logs could not be read.', 'error');
        }
    };

    if (!state.log) loadPurposes();
    load().then(() => { if (validId(params.get('record'))) open(params.get('record')); });
    return () => { reading++; };
});
