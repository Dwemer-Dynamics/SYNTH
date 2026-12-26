/**
 * The connector pages (templates/connectors.twig) for the LLM, TTS, STT and ITT tabs, chevo's connectors.js,
 * connector-presets.js and connector-workbench.js in SYNTH form. Everything comes from the edit API of the page's entity
 * (data-entity):
 *   GET   /edit/<entity>/_schema       the columns, and which a client may write;
 *   GET   /edit/<entity>/_setup        the drivers with their provider fields and key rule, and the keys by reference;
 *   GET   /edit/<entity>?limit=500     the saved connectors;
 *   GET   /edit/<entity>/<id>/readiness  configured, incomplete or disabled, from stored data (no provider is called);
 *   POST, PATCH, DELETE /edit/<entity>[/<id>]  the record (only changed columns are sent);
 *   PUT   /edit/<entity>/<id>/key      the key the connector names (a reference, never a key).
 * LLM and ITT list the saved connectors; LLM adds Import (the legacy one-connector CSV files), Export, Clone and Delete.
 * TTS and STT list one fixed entry per service (SERVICES): a service opens its saved connector (the one in use first,
 * then the lowest ID) or, when it has none, a new draft for that service. Other saved connectors still open by their
 * ?record= link. Driver fields that are not columns are kept in the record's metadata, beside any metadata the editor
 * does not show. Nothing is written until Save or Create. Only Test reaches a provider, and only when pressed: it opens
 * the kind's test page (TEST_PAGES; the classic popup tools) in a dialog.
 */
SynthUi.page('connectors', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard, data} = ctx;
    const base = url.edit('/' + data.entity);
    const kind = data.kind;
    const tab = data.tab;
    const llm = tab === 'llm';
    const servicesMode = tab === 'ttscfg' || tab === 'sttcfg';
    const editor = root.querySelector('[data-cw-editor]');
    const panel = root.querySelector('.connector-list-panel');
    const list = root.querySelector('[data-cw-list]');
    const serviceList = root.querySelector('[data-cw-services]');
    const filter = root.querySelector('[data-cw-filter]');
    const sideStatus = root.querySelector('[data-cw-side-status]');
    const listFoot = root.querySelector('[data-cw-foot]');
    const importFile = root.querySelector('[data-cw-import-file]');

    // Spreadsheets run a cell that starts like a formula, so exports prefix one apostrophe (also before an
    // existing one, but not before a plain number) and imports remove one from each data cell.
    const csvFormula = /^(?:'|[\t\r\n]|[\s\uFEFF]*[=+@-])/;
    const csvNumber = /^-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?$/;
    const csvCell = value => {
        let text = String(typeof value === 'object' && value !== null ? JSON.stringify(value) : (value ?? ''));
        if (csvFormula.test(text) && !csvNumber.test(text)) text = "'" + text;
        return '"' + text.replaceAll('"', '""') + '"';
    };
    const csvUnprefix = value => value.startsWith("'") ? value.slice(1) : value;

    // Narrow screens fold the list into a picker so the editor is reached without scrolling past every connector.
    const picker = h('button', {type: 'button', class: 'cw-list-toggle', 'aria-expanded': 'true'},
        h('span', {class: 'cw-list-toggle-label', text: servicesMode ? 'Services' : 'Connectors'}),
        h('span', {class: 'cw-list-toggle-current', text: servicesMode ? 'Choose a service' : 'Choose a connector'}),
        h('span', {class: 'cw-list-toggle-icon', 'aria-hidden': 'true', text: '▾'}));
    panel.prepend(picker);
    const fold = open => {
        picker.setAttribute('aria-expanded', String(open));
        panel.toggleAttribute('data-cw-collapsed', !open);
    };
    picker.addEventListener('click', () => fold(picker.getAttribute('aria-expanded') !== 'true'));
    root.querySelector('[data-cw-search]')?.addEventListener('submit', event => {
        event.preventDefault();
        (list.querySelector('a') || filter).focus();
    });

    // Columns the workbench draws itself, or never writes (the key binding has its own route).
    const OWN = ['id', 'label', 'driver', 'url', 'model', 'metadata', 'api_key_id', 'local_api_key_id', 'provider', 'service'];
    // Driver fields the URL column already holds, and metadata the editor keeps but never shows.
    const URL_FIELDS = ['endpoint', 'url', 'URL'];
    // OpenRouter reasoning metadata values (mirrors OpenRouterJsonDriver::REASONING_EFFORTS / REASONING_MODES).
    const REASONING_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'];
    const REASONING_MODES = ['standard', 'pro'];
    const REASONING_TIPS = {
        enabled: 'On turns reasoning on with the model defaults (medium effort). Off turns it off.',
        effort: 'How hard the model thinks. Not every model offers every level. Ignored when Reasoning Max Tokens is set.',
        max_tokens: 'Caps the reasoning tokens directly. Best on Anthropic, Gemini and Qwen thinking models; on effort-only models OpenRouter turns it into an effort level. Wins over Effort.',
        exclude: 'Hide runs and bills the reasoning but leaves its text out of the reply. SYNTH never uses that text, so hiding only saves traffic. Default follows Reasoning Model Fix.',
        mode: 'pro sends supported models to their deeper multi-pass -pro variant. Slower and dearer.',
    };
    const HIDDEN_META = ['_title'];
    // The test page of each tab, below /ui. STT and ITT test the active connector of their kind, so they take no id.
    const TEST_PAGES = {llm: ['/core/tests/llmtest.php', true], ttscfg: ['/tests/tts-test.php', true],
        sttcfg: ['/tests/stt-test.php', false], ittcfg: ['/tests/itt-test.php', false]};
    const TEST_LEADS = {llm: 'Run test sends one request to the saved connector. Provider charges may apply.',
        ttscfg: 'Run test speaks a line through the saved connector. Provider charges may apply.',
        sttcfg: 'Run test transcribes a sample through the speech input connector in use. Provider charges may apply.',
        ittcfg: 'Run test describes a sample image through the vision connector in use. Provider charges may apply.'};

    // ---- Services: chevo's catalog, limited to the drivers this server runs, and which entry a saved driver/URL is.
    const STUDIO_URL = 'http://127.0.0.1:1234/v1/chat/completions';
    const SERVICES = {
        llm: [
            {id: 'dwemerdistro', icon: 'assets/llm/dwemerdistro.webp', name: 'DwemerDistro LLM Studio', local: true, driver: 'openaijson', url: STUDIO_URL},
            {id: 'openrouter', icon: 'assets/llm/openrouter.jpg', name: 'OpenRouter', driver: 'openrouterjson', url: 'https://openrouter.ai/api/v1/chat/completions'},
            {id: 'openai', icon: 'assets/llm/openai.jpg', name: 'OpenAI', driver: 'openaijson', url: 'https://api.openai.com/v1/chat/completions'},
            {id: 'groq', icon: 'assets/llm/groq.jpg', name: 'Groq', driver: 'openaijson', url: 'https://api.groq.com/openai/v1/chat/completions'},
            {id: 'google', icon: 'assets/llm/google.jpg', name: 'Google Gemini', driver: 'google_openaijson', url: 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'},
            {id: 'koboldcpp', icon: 'assets/llm/koboldcpp.jpg', name: 'KoboldCpp', local: true, driver: 'koboldcppjson', url: 'http://127.0.0.1:5001/v1/chat/completions'},
            {id: 'llamacpp', mono: 'Ll', name: 'llama.cpp', local: true, driver: 'openaijson', url: 'http://127.0.0.1:8080/v1/chat/completions'},
            {id: 'nanogpt', icon: 'assets/llm/nanogpt.jpg', name: 'Nano-GPT', driver: 'openaijson', url: 'https://api.nano-gpt.com/api/v1/chat/completions'},
            {id: 'ploofy', icon: 'assets/llm/ploofy.png', name: 'Ploofy', driver: 'openaijson', url: 'https://ploofy.ai/llm/v1/chat/completions'},
            {id: 'custom', icon: 'assets/llm/custom.jpg', name: 'Custom'},
        ],
        ttscfg: [
            {id: 'pockettts', driver: 'pockettts', name: 'PocketTTS', local: true, icon: 'assets/connector-icons/pockettts.png'},
            {id: 'chatterbox', driver: 'chatterbox', name: 'Chatterbox', local: true, icon: 'assets/connector-icons/chatterbox.png'},
            {id: 'xtts-fastapi', driver: 'xtts-fastapi', name: 'XTTS', local: true, icon: 'assets/connector-icons/xtts.png'},
            {id: 'higgs', driver: 'higgs', name: 'Higgs TTS 3', local: true, mono: 'Hg'},
            {id: 'omnivoice', driver: 'omnivoice', name: 'OmniVoice', local: true, icon: 'assets/connector-icons/omnivoice.png'},
            {id: 'cartesia', driver: 'cartesia', name: 'Cartesia', icon: 'assets/connector-icons/cartesia.png'},
            {id: 'inworld', driver: 'inworld', name: 'Inworld', icon: 'assets/connector-icons/inworld.png'},
        ],
        sttcfg: [
            {id: 'deepgram', driver: 'deepgram', name: 'Deepgram', icon: 'assets/connector-icons/deepgram.png'},
            {id: 'parakeet', driver: 'parakeet', name: 'Parakeet', local: true, icon: 'assets/connector-icons/nvidia.png'},
            {id: 'whisper', driver: 'whisper', name: 'OpenAI Whisper', icon: 'assets/llm/openai.jpg'},
            {id: 'localwhisper', driver: 'localwhisper', name: 'Local Whisper', local: true, icon: 'assets/llm/openai.jpg'},
            {id: 'inworld', driver: 'inworld', name: 'Inworld', icon: 'assets/connector-icons/inworld.png'},
        ],
        ittcfg: [
            {id: 'openrouter', driver: 'openrouter', url: 'https://openrouter.ai/api/v1/chat/completions', name: 'OpenRouter', icon: 'assets/llm/openrouter.jpg'},
            {id: 'local', driver: 'custom', url: STUDIO_URL, name: 'DwemerDistro LLM Studio', local: true, icon: 'assets/llm/dwemerdistro.webp'},
            {id: 'openai', driver: 'openai', url: 'https://api.openai.com/v1/chat/completions', name: 'OpenAI', icon: 'assets/llm/openai.jpg'},
            {id: 'nanogpt', driver: 'openai', url: 'https://api.nano-gpt.com/api/v1/chat/completions', name: 'Nano-GPT', icon: 'assets/llm/nanogpt.jpg'},
            {id: 'custom', driver: 'custom', url: '', name: 'Custom', icon: 'assets/llm/custom.jpg'},
            {id: 'llamacpp', driver: 'llamacpp', name: 'llama.cpp', local: true, mono: 'Ll'},
            {id: 'google', driver: 'google_openai', url: 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', name: 'Google Gemini', icon: 'assets/llm/google.jpg'},
        ],
    }[tab] || [];
    const LLM_HOSTS = [['openai.com', 'openai'], ['openrouter.ai', 'openrouter'], ['groq.com', 'groq'], ['generativelanguage.googleapis.com', 'google'],
        ['127.0.0.1:5001', 'koboldcpp'], ['localhost:5001', 'koboldcpp'], ['127.0.0.1:8080', 'llamacpp'], ['localhost:8080', 'llamacpp'],
        ['nano-gpt.com', 'nanogpt'], ['ploofy.ai', 'ploofy'], ['127.0.0.1:1234', 'dwemerdistro'], ['localhost:1234', 'dwemerdistro']];
    const detect = (driver, address) => {
        const lower = String(address || '').trim().toLowerCase();
        if (llm) {
            if (!lower) return {openrouterjson: 'openrouter', koboldcppjson: 'koboldcpp', google_openaijson: 'google'}[driver] || 'custom';
            return LLM_HOSTS.find(([needle]) => lower.includes(needle))?.[1] || 'custom';
        }
        if (tab === 'ittcfg') {
            if (driver === 'openai') return lower.includes('nano-gpt.com') ? 'nanogpt' : 'openai';
            if (driver === 'custom') return /\/\/(127\.0\.0\.1|localhost):1234\//.test(lower) ? 'local' : 'custom';
            if (driver === 'google_openai') return 'google';
        }
        return driver;
    };
    // TTS and STT: the other drivers this server runs, after chevo's services, each on a neutral letter tile.
    let extraServices = [];
    const serviceById = id => [...SERVICES, ...extraServices].find(service => service.id === id) || null;
    const serviceOf = record => serviceById(detect(record.driver, record.url));

    // Service art: SYNTH's own provider image (ui/images/core/icons), or initials on a neutral tile. Local services carry a
    // small house mark in the corner.
    const art = service => {
        const tile = service?.icon ? h('img', {src: url.ui('/' + service.icon), alt: '', width: '56', height: '56', decoding: 'async'})
            : h('span', {class: 'cw-mono' + (service?.neutral ? ' is-neutral' : ''), 'aria-hidden': 'true', text: service?.mono || '?'});
        return service?.local ? [tile, h('span', {class: 'cw-local-mark', 'aria-hidden': 'true'})] : [tile];
    };
    const listIcon = service => h('span', {class: 'conn-badge cw-list-icon', role: 'img', 'data-icon': service?.id || '',
        title: service ? service.name + (service.local ? ' · local service' : '') : 'Unknown service',
        'aria-label': 'Service: ' + (service?.name || 'unknown')}, ...art(service));

    const testDialog = root.querySelector('#cw-test');
    const testFrame = testDialog.querySelector('iframe');
    testDialog.querySelector('.synth-modal-head, .modal-header')?.classList.add('synth-dialog-head');
    if (!testDialog.querySelector('.synth-dialog-foot')) {
        const footClose = h('button', {type: 'button', text: 'Close'});
        footClose.addEventListener('click', () => testDialog.close());
        testDialog.append(h('div', {class: 'synth-dialog-foot'}, footClose));
    }
    testDialog.querySelector('[data-close]').addEventListener('click', () => testDialog.close());
    testDialog.addEventListener('close', () => { testFrame.src = 'about:blank'; });

    let schema = null;
    let setup = null;
    let records = [];
    let readiness = new Map();
    let inUse = new Set();
    let current = null;
    let dirty = false;
    let busy = false;
    const unguard = guard(() => dirty || busy);

    const fields = () => schema.fields.filter(field => !OWN.includes(field.name) && !field.server_set && !field.write_only
        && (field.writable_on_create || field.writable_on_update));
    const columnNames = () => new Set(schema.fields.map(field => field.name));
    const driverOf = name => setup.drivers.find(driver => driver.name === name) || null;
    const typeOf = field => [].concat(field.type)[0];
    const metadataOf = record => (record.metadata && typeof record.metadata === 'object' && !Array.isArray(record.metadata) ? record.metadata : {});
    // Old seeds stored a field's description object ({type, description, …}) as its value; that is no value at all.
    const storedValue = value => (value && typeof value === 'object' && !Array.isArray(value) && ('type' in value || 'description' in value) ? null : value);
    const keyOf = record => record.api_key_id ? 'shared:' + record.api_key_id : (record.local_api_key_id ? 'local:' + record.local_api_key_id : '');
    const failText = error => (error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message);
    const recordUrl = id => url.ui('/configuration', {tab, record: String(id)});
    const setRecordParam = id => {
        const address = new URL(window.location.href);
        address.searchParams.delete('new');
        if (id) address.searchParams.set('record', String(id)); else address.searchParams.delete('record');
        window.history.replaceState(null, '', address);
    };
    // chevo's field captions: Title Case words, with the acronyms spelled out.
    const fieldLabel = name => ({API_KEY: 'API Key', URL: 'URL', url: 'URL', MODEL_ID: 'Model ID', model_id: 'Model ID', voiceid: 'Voice ID',
        voice_id: 'Voice ID', LANG: 'Language', MODEL: 'Model', FORMFIELD: 'Form Field', AI_PROMPT: 'AI Prompt', AI_VISION_PROMPT: 'AI Vision Prompt',
        PROVIDER: 'Provider', ENFORCE_JSON: 'Enforce JSON', PREFILL_JSON: 'Prefill JSON', json_schema: 'JSON Schema'})[name]
        || name.replace(/([a-z])([A-Z])/g, '$1 $2').replace(/[_-]+/g, ' ').trim().toLowerCase().replace(/\b\w/g, letter => letter.toUpperCase());
    // Driver help without the classic page's placeholder links ("Click [HOST PC IP] …") and help-link pointers.
    const cleanHelp = text => String(text || '').replace(/\s+/g, ' ').split(/(?<=[.!?])\s+/)
        .filter(sentence => !/\[(host pc ip|wsl ip)\]|help link|help\/doc link|click here/i.test(sentence)).join(' ').trim();

    // ---- List

    const isPrimary = record => servicesMode && primaries().get(serviceOf(record)?.id)?.id === record.id;
    // The saved connector each service opens: the one in use first, then the lowest ID.
    const primaries = () => {
        const chosen = new Map();
        for (const record of [...records].sort((a, b) => Number(inUse.has(b.id)) - Number(inUse.has(a.id)) || a.id - b.id)) {
            const service = serviceOf(record);
            if (service && driverOf(service.driver) && !chosen.has(service.id)) chosen.set(service.id, record);
        }
        return chosen;
    };
    const currentServiceId = () => current ? (current.service || (current.saved && isPrimary(current.record) ? serviceOf(current.record)?.id : null)) : null;

    const renderServices = () => {
        const chosen = primaries();
        const active = currentServiceId();
        serviceList.replaceChildren(...[...SERVICES.filter(service => driverOf(service.driver)), ...extraServices].map(service => {
            const record = chosen.get(service.id);
            const link = h('a', {class: 'conn-link conn-name', href: record ? recordUrl(record.id) : url.ui('/configuration', {tab, new: '1', preset: service.id}),
                text: service.name, 'aria-current': active === service.id ? 'page' : false});
            link.addEventListener('click', event => {
                event.preventDefault();
                if (record) select(record); else startDraft({label: service.name, driver: service.driver, url: service.url || null, metadata: {}}, false, service.id);
            });
            return h('li', {}, h('div', {class: 'conn-card cp-card' + (active === service.id ? ' active' : ''), 'data-cp-service': service.id},
                h('div', {class: 'conn-head'}, listIcon(service), link)));
        }));
        serviceList.removeAttribute('aria-busy');
    };

    const renderList = () => {
        if (servicesMode) { renderServices(); return; }
        const focused = list.contains(document.activeElement) ? document.activeElement.closest('[data-id]')?.dataset.id : null;
        const needle = filter.value.trim().toLowerCase();
        const shown = records.filter(record => !needle || [record.label, record.driver, record.model, record.url]
            .some(value => String(value ?? '').toLowerCase().includes(needle)));
        list.replaceChildren(...shown.map(record => {
            const active = current?.saved && current.record.id === record.id;
            const name = record.label || kind + ' connector ' + record.id;
            const link = h('a', {class: 'conn-link ' + (llm ? 'title' : 'conn-name'), href: recordUrl(record.id), text: name, 'aria-current': active ? 'page' : false});
            link.addEventListener('click', event => { event.preventDefault(); select(record); });
            const sub = llm ? (record.model && record.model !== record.label ? record.model : '')
                : [record.model || metadataOf(record).model, record.url].filter(Boolean).join(' · ');
            return h('div', {class: (llm ? 'conn-li' : 'conn-card') + (active ? ' active' : ''), 'data-id': String(record.id)},
                h('div', {class: llm ? 'head' : 'conn-head'}, link, listIcon(serviceOf(record))),
                sub ? h('div', {class: llm ? 'sub' : 'conn-sub', text: sub}) : null);
        }));
        if (!shown.length) list.replaceChildren(h('p', {class: 'connector-list-status', text: records.length ? 'No connector matches the search.' : 'No ' + kind + ' connectors yet. Choose New to add one.'}));
        list.removeAttribute('aria-busy');
        if (!llm) listFoot.replaceChildren(h('p', {text: records.length + ' connector' + (records.length === 1 ? '' : 's')}));
        if (focused) list.querySelector('[data-id="' + focused + '"] a')?.focus({preventScroll: true});
    };

    // Readiness of every listed connector, four requests at a time; the editor shows the open connector's.
    const loadReadiness = async ids => {
        const target = readiness;
        const queue = [...ids];
        const worker = async () => {
            while (queue.length && target === readiness) {
                const id = queue.shift();
                try {
                    const answer = await api.json(base + '/' + id + '/readiness', {signal});
                    if (target !== readiness) return;
                    readiness.set(id, {...answer.connector.readiness, key: answer.connector.key});
                } catch (error) {
                    if (error?.name === 'AbortError' || target !== readiness) return;
                    readiness.set(id, {status: 'unknown', message: error.message});
                }
                if (current?.saved && current.record.id === id) editor.querySelector('[data-cw-ready]')?.replaceWith(readinessBox(id));
            }
        };
        await Promise.all([worker(), worker(), worker(), worker()]);
    };

    const loadRecords = async (checkReadiness = true) => {
        const page = await api.json(base + '?limit=500', {signal});
        records = (page.items || []).sort((a, b) => String(a.label ?? '').localeCompare(String(b.label ?? '')) || a.id - b.id);
        if (sideStatus) status(sideStatus, page.total > records.length ? 'Showing the first ' + records.length + ' of ' + page.total + ' connectors.' : '');
        readiness = new Map();
        renderList();
        if (checkReadiness) loadReadiness(records.map(record => record.id));
    };

    // The connector in use, which a service opens first: TTS the default profile's voice, STT and
    // ITT the global setting.
    const loadInUse = async () => {
        try {
            if (tab === 'ttscfg') {
                const page = await api.json(url.edit('/profile') + '?limit=500', {signal});
                inUse = new Set((page.items || []).filter(profile => profile.id === 1).map(profile => profile.tts_connector_id).filter(Boolean));
            } else if (tab === 'sttcfg' || tab === 'ittcfg') {
                const answer = await api.json(url.edit('/config/' + (tab === 'sttcfg' ? 'GLOBAL_STT_CONNECTOR_ID' : 'GLOBAL_ITT_CONNECTOR_ID')), {signal});
                inUse = new Set([Number(answer.item?.value)].filter(id => Number.isSafeInteger(id) && id > 0));
            }
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
            inUse = new Set();
        }
    };

    // ---- Editor

    // One field block for a column or a driver field; `read` turns its value back into what the API stores.
    const control = (name, type, value, options = {}) => {
        const id = 'cw-field-' + name;
        let input;
        if (options.values?.length) {
            input = h('select', {id}, (options.nullable ? [h('option', {value: '', text: options.blank || 'Default'})] : []),
                options.values.map(choice => h('option', {value: String(choice), text: String(choice), selected: String(choice) === String(value ?? '')})));
        } else if (type === 'boolean') {
            input = h('input', {id, type: 'checkbox', checked: value === true || value === 1 || value === '1' || value === 'true'});
        } else if (type === 'integer' || type === 'number') {
            input = h('input', {id, type: 'number', step: type === 'integer' ? '1' : 'any', value: value ?? '', placeholder: options.placeholder ?? ''});
        } else if (type === 'longstring') {
            input = h('textarea', {id, rows: '3', spellcheck: 'false', placeholder: options.placeholder ?? ''});
            input.value = typeof value === 'string' ? value : '';
        } else {
            input = h('input', {id, type: type === 'url' ? 'url' : 'text', value: typeof value === 'object' && value !== null ? JSON.stringify(value) : (value ?? ''),
                placeholder: options.placeholder ?? '', autocomplete: 'off', spellcheck: 'false'});
        }
        input.addEventListener('input', () => { dirty = true; });
        input.addEventListener('change', () => { dirty = true; });
        const read = () => {
            if (input.type === 'checkbox') return options.intBoolean ? (input.checked ? 1 : 0) : input.checked;
            const text = input.value.trim();
            if (text === '') return options.nullable === false ? '' : null;
            if (type === 'integer') return Number.isSafeInteger(Number(text)) ? Number(text) : text;
            if (type === 'number') return Number.isFinite(Number(text)) ? (options.decimal ? text : Number(text)) : text;
            return text;
        };
        const help = options.help ? h('div', {class: 'field-help', text: options.help}) : null;
        const wrap = input.type === 'checkbox'
            ? h('label', {class: 'label-with-toggle', for: id}, h('span', {class: 'tip-label', text: options.label || fieldLabel(name)}), input)
            : h('div', {class: 'field-block cw-field' + (options.wide || type === 'longstring' ? ' wide' : '')},
                h('label', {for: id, text: options.label || fieldLabel(name)}), input, help);
        return {wrap, input, read};
    };

    const keyListed = ref => setup.badges.some(badge => badge.id === ref);
    // API Key: Global default (the provider's global key) or one named key, as chevo's key source select.
    const keyPicker = (driver, service, selected) => {
        const id = 'cw-key';
        const group = (store, label) => {
            const badges = setup.badges.filter(badge => badge.store === store);
            return badges.length ? h('optgroup', {label}, badges.map(badge => h('option', {value: badge.id, selected: badge.id === selected,
                text: (badge.configured ? '🟢 ' : '🔴 ') + badge.label + (badge.configured ? '' : ' — No key')}))) : null;
        };
        const select = h('select', {id, class: 'cw-key-source'}, h('option', {value: '', text: 'Global default', selected: selected === ''}),
            selected && !keyListed(selected) ? h('option', {value: selected, text: 'Saved key (unavailable)', selected: true, disabled: true}) : null,
            group('shared', 'Global keys'), group('local', 'SYNTH-only keys'));
        const keyless = service?.local || driver?.api_key === 'optional';
        const name = service?.name || driver?.label || 'This service';
        const note = keyless ? name + ' runs locally and needs no API key. Choose a key only if your server asks for one.'
            : driver?.api_key === 'unless_local' ? 'Uses the matching Global key when available; a local model server needs none.'
                : 'Uses the matching Global key when available.';
        const keyQuery = {tab: 'keys', from: tab};
        if (current?.saved && current?.record?.id) keyQuery.from_record = String(current.record.id);
        const keyHash = selected.startsWith('local:') ? '#key-record-' + selected.slice(6) : '';
        const wrap = h('div', {class: 'field-block cw-field cw-key-block', id: 'api_key_row'}, h('label', {for: id, text: 'API Key'}),
            h('div', {class: 'cw-key-row', 'data-mode': 'global'}, select),
            h('div', {class: keyless ? 'cw-key-keyless' : 'api-key-notice', text: note}),
            h('div', {class: 'key-return'}, h('a', {href: url.ui('/configuration', keyQuery) + keyHash, text: 'Manage API Keys'})));
        return {select, wrap};
    };

    const readinessBox = id => {
        const state = readiness.get(id);
        const box = h('p', {class: 'orm-note connector-readiness', 'data-cw-ready': true, role: 'status'});
        if (!id) box.textContent = 'Not saved yet. Readiness is checked after Create.';
        else if (!state) box.textContent = 'Checking the saved configuration…';
        else box.textContent = 'Saved configuration: ' + state.message;
        return box;
    };

    // Draws the editor for a saved record or a draft ({record, saved: false, service}).
    const draw = draft => {
        current = draft;
        dirty = !draft.saved && draft.dirty === true;
        let record = draft.record;
        let recovery = null;
        let edits = 0;
        let submitted = null;
        const metadata = metadataOf(record);
        const columns = columnNames();
        const preset = servicesMode && (draft.service || (draft.saved && isPrimary(record))) ? serviceById(draft.service || serviceOf(record)?.id) : null;
        const driverSelect = h('select', {id: 'cw-driver'}, h('option', {value: '', text: llm ? 'Select driver' : 'Choose a service'}),
            setup.drivers.map(driver => h('option', {value: driver.name, text: driver.label, selected: driver.name === record.driver})));
        const label = control('label', 'string', record.label, {label: 'Name', nullable: false,
            help: llm ? null : {ttscfg: 'This label appears in profile and player connector pickers.', sttcfg: 'This label appears in Settings when you choose the connector speech input uses.',
                ittcfg: 'This label appears in Settings and profile vision pickers.'}[tab]});
        const urlField = control('url', 'url', record.url, {label: 'URL', help: {ttscfg: 'Used for providers that expose a local or remote HTTP endpoint.',
            sttcfg: 'Address of your STT server.', ittcfg: 'Chat-completions URL of the service.'}[tab]});
        const model = llm || tab === 'ittcfg' ? control('model', 'string', llm ? record.model : (metadata.model ?? record.model), {label: 'Model'}) : null;
        const metaModel = tab === 'ittcfg' && !columns.has('model');
        const providerColumn = llm && columns.has('provider') ? control('provider', 'string', record.provider, {label: 'Provider', placeholder: 'Optional'}) : null;
        // Driver fields: the main ones join the Setup grid, prompts and default-profile options go under Advanced.
        const providerBox = h('div', {class: 'cw-provider-fields'});
        const providerExtra = h('div', {class: 'cw-grid cw-provider-extra'});
        const isExtra = field => (llm ? field.name !== 'PROVIDER'
            : field.type === 'longstring' || /PROMPT|voicelogic|PARALINGUISTIC|^detail$/i.test(field.name));
        const keyBox = h('div');
        const serviceLabel = h('div', {class: 'cw-service-label', id: 'cw-service-label'});
        const tiles = h('div', {class: 'service-icons', role: 'group', 'aria-labelledby': 'cw-service-label'});
        let driverFields = [];
        // Rebuilding the picker must never turn a missing key into a request to use the provider default.
        let key = null;
        let selectedKey = keyOf(record);
        const urlBlock = urlField.wrap;
        const driverBlock = h('div', {class: 'field-block cw-field'}, h('label', {for: 'cw-driver', text: 'Driver'}), driverSelect);
        // Collapsible OpenRouter-only Reasoning section (stored under metadata.reasoning).
        const initialReasoning = metadata.reasoning && typeof metadata.reasoning === 'object' && !Array.isArray(metadata.reasoning) ? metadata.reasoning : {};
        const makeReasoningSelect = (key, labelText, options) => {
            const currentVal = initialReasoning[key];
            const valStr = currentVal === undefined || currentVal === null ? '' : String(currentVal);
            const sel = h('select', {id: 'cw-reasoning-' + key, 'data-reasoning': key},
                h('option', {value: '', text: 'Default', selected: valStr === ''}),
                ...options.map(([optVal, optLabel]) => h('option', {value: optVal, text: optLabel, selected: valStr === optVal})));
            sel.addEventListener('change', () => { dirty = true; });
            return {
                key,
                input: sel,
                wrap: h('div', {class: 'field-block cw-field'},
                    h('label', {for: sel.id, title: REASONING_TIPS[key], text: labelText}),
                    sel),
            };
        };
        const reasoningMaxTokensInput = h('input', {
            type: 'number',
            class: 'inline-num',
            id: 'cw-reasoning-max_tokens',
            'data-reasoning': 'max_tokens',
            min: '1',
            step: '1',
            placeholder: 'Default',
            value: initialReasoning.max_tokens === undefined || initialReasoning.max_tokens === null ? '' : String(initialReasoning.max_tokens),
        });
        reasoningMaxTokensInput.addEventListener('input', () => { dirty = true; });
        const reasoningControls = llm ? [
            makeReasoningSelect('enabled', 'Reasoning', [['true', 'On'], ['false', 'Off']]),
            makeReasoningSelect('effort', 'Effort', REASONING_EFFORTS.map(effort => [effort, effort])),
            {
                key: 'max_tokens',
                input: reasoningMaxTokensInput,
                wrap: h('div', {class: 'field-block cw-field'},
                    h('label', {for: reasoningMaxTokensInput.id, title: REASONING_TIPS.max_tokens, text: 'Reasoning Max Tokens'}),
                    reasoningMaxTokensInput),
            },
            makeReasoningSelect('exclude', 'Reasoning Text', [['true', 'Hide from the Reply'], ['false', 'Keep in the Reply']]),
            makeReasoningSelect('mode', 'Mode', REASONING_MODES.map(mode => [mode, mode])),
        ] : [];
        const reasoningSection = llm ? h('details', {class: 'collapsible cw-reasoning', id: 'reasoning_box', hidden: true},
            h('summary', {class: 'collapsible-header'}, 'Reasoning (OpenRouter)'),
            h('div', {class: 'collapsible-content'},
                h('p', {class: 'field-help', text: 'Saved in metadata.reasoning. Default leaves the setting out, so the model uses its own. Reasoning tokens count toward Max Tokens on most models.'}),
                h('div', {class: 'cw-grid cw-grid-compact'}, ...reasoningControls.map(entry => entry.wrap)))) : null;
        const drawDriver = () => {
            const driver = driverOf(driverSelect.value);
            const service = serviceById(detect(driverSelect.value, urlField.input.value));
            urlField.input.placeholder = driver?.url.default ?? service?.url ?? '';
            urlBlock.hidden = llm ? !!driverSelect.value && service?.id !== 'custom' : (driver ? !driver.url.editable && !urlField.input.value : false);
            driverBlock.hidden = llm && !!driverSelect.value && service?.id !== 'custom';
            const shown = (driver?.fields ?? []).filter(field => !columns.has(field.name.toLowerCase()) && !URL_FIELDS.includes(field.name)
                && !(metaModel && field.name === 'model') && !HIDDEN_META.includes(field.name) && !(llm && ['temperature'].includes(field.name)));
            driverFields = shown.map(field => ({field, ...control('meta-' + field.name,
                field.type === 'boolean' ? 'boolean' : (['integer', 'number', 'longstring', 'url'].includes(field.type) ? field.type : 'string'),
                storedValue(metadata[field.name]) ?? (draft.saved ? null : storedValue(field.default) ?? null),
                {label: fieldLabel(field.name), help: cleanHelp(field.description), values: field.values, nullable: true,
                    placeholder: typeof field.default === 'string' || typeof field.default === 'number' ? String(field.default) : ''})}));
            providerBox.replaceChildren(h('div', {class: 'inline-two'}, driverFields.filter(entry => !isExtra(entry.field)).map(entry => entry.wrap)));
            providerExtra.replaceChildren(...driverFields.filter(entry => isExtra(entry.field)).map(entry => entry.wrap));
            key = keyPicker(driver, service, selectedKey);
            key.select.addEventListener('change', () => { selectedKey = key.select.value; dirty = true; });
            keyBox.replaceChildren(key.wrap);
            serviceLabel.textContent = 'Service: ' + (service && driverSelect.value ? service.name : 'none selected');
            [...tiles.children].forEach(tile => {
                const on = !!driverSelect.value && tile.dataset.service === service?.id;
                tile.classList.toggle('active', on);
                tile.setAttribute('aria-pressed', String(on));
            });
            if (reasoningSection) {
                reasoningSection.hidden = driverSelect.value !== 'openrouterjson' && service?.id !== 'openrouter';
            }
        };
        // The service tiles fill the driver and endpoint of the chosen service; Custom keeps them for you to set.
        for (const service of SERVICES.filter(entry => !entry.driver || driverOf(entry.driver))) {
            const tile = h('button', {type: 'button', class: 'service-icon', 'data-service': service.id, 'aria-pressed': 'false',
                'aria-label': service.name, title: service.name + (service.local ? ' · local service' : '')}, ...art(service));
            tile.addEventListener('click', () => {
                if (service.driver) driverSelect.value = service.driver;
                if (service.url !== undefined) urlField.input.value = service.url;
                dirty = true;
                edits++;
                drawDriver();
                save.disabled = false;
                if (draft.saved) { state.textContent = 'Unsaved changes.'; state.dataset.state = 'dirty'; }
            });
            tiles.append(tile);
        }
        driverSelect.addEventListener('change', () => { dirty = true; drawDriver(); });
        urlField.input.addEventListener('input', drawDriver);
        drawDriver();
        // TTS: the default voices an NPC without a usable voice speaks with (metadata default_male_voice_id / default_female_voice_id).
        const fallbacks = tab === 'ttscfg' ? [['default_male_voice_id', 'Default Male Voice'], ['default_female_voice_id', 'Default Female Voice']]
            .map(([name, caption]) => ({field: {name}, ...control('meta-' + name, 'string', storedValue(metadata[name]), {label: caption, nullable: true})})) : [];
        const advanced = fields().map(field => ({field,
            ...control(field.name, typeOf(field), record[field.name], {nullable: field.nullable, decimal: field.db_type === 'decimal',
                label: field.name === 'voice_field' ? 'Voice Field' : null,
                help: field.name === 'voice_field' ? 'The NPC voice value this connector sends. Blank uses voiceid.' : null,
                intBoolean: typeOf(field) === 'integer' && /^(enforce_json|prefill_json|json_schema|reasoning_model)$/.test(field.name)})}));

        const save = h('button', {type: 'button', class: 'btn-save', text: draft.saved ? 'Save' : 'Create'});
        const cancel = draft.saved ? null : h('button', {type: 'button', text: 'Cancel'});
        cancel?.addEventListener('click', () => {
            if (dirty && !window.confirm('Discard the new connector?')) return;
            dirty = false;
            setRecordParam(null);
            showEmpty();
        });
        const exportButton = llm && draft.saved ? h('button', {type: 'button', text: 'Export CSV'}) : null;
        const cloneButton = llm && draft.saved ? h('button', {type: 'button', text: 'Clone'}) : null;
        const remove = llm && draft.saved ? h('button', {type: 'button', class: 'danger', text: 'Delete'}) : null;
        const testButton = draft.saved ? h('button', {type: 'button', text: 'Run test'}) : null;
        // STT: the browser's own speech recognition page (ui/addons/pmstt), as on the classic page.
        const browserStt = tab === 'sttcfg' && draft.saved ? h('button', {type: 'button', text: 'Google Free STT'}) : null;
        browserStt?.addEventListener('click', () => {
            testFrame.src = url.ui('/addons/pmstt/index.html', {cb: Date.now()});
            testDialog.showModal();
        });
        const formStatus = h('p', {class: 'connector-save-status', role: 'status'});
        const state = h('span', {class: 'cw-draft', 'data-state': dirty || !draft.saved ? 'dirty' : 'clean',
            text: draft.saved ? (dirty ? 'Unsaved changes.' : 'No unsaved changes.') : 'New connector: nothing is saved until you choose Create.'});

        // A failed refresh leaves the button in read-only mode. Never infer a created id from a label.
        const checkSave = async (confirmed = false) => {
            const {id, message, revision, key: sentKey, uncertainRecord} = recovery;
            save.textContent = 'Check status';
            dirty = true;
            state.textContent = 'Check the saved connector.';
            try {
                await loadRecords(confirmed);
            } catch {
                status(formStatus, message + ' Could not refresh the list. Check status again.', 'error');
                return;
            }
            const matches = records.filter(item => item.id === id);
            if (!id || matches.length !== 1 || !Object.hasOwn(matches[0], 'api_key_id') || !Object.hasOwn(matches[0], 'local_api_key_id')) {
                status(formStatus, message + ' Review the connector list before starting another draft. Nothing was retried.', 'error');
                return;
            }
            const fresh = matches[0];
            if (edits !== revision || uncertainRecord || sentKey !== keyOf(fresh)) {
                // Keep the live controls, but compare the next explicit Save against the stored record.
                submitted = uncertainRecord ? null : recovery.values;
                record = draft.record = fresh;
                draft.saved = true;
                cancel?.remove();
                save.textContent = 'Save';
                recovery = null;
                state.textContent = 'Unsaved changes.';
                status(formStatus, message + (sentKey !== keyOf(fresh) ? ' The stored key differs from the submitted selection.' : '')
                    + ' Draft retained. Review before saving again.', 'error');
                renderList();
                return;
            }
            draw({record: fresh, saved: true});
            toast((preset?.name || fresh.label || 'Connector') + ' saved.');
        };

        save.addEventListener('click', async () => {
            if (busy || current !== draft) return;
            const layout = root.querySelector('.connector-layout');
            const restore = document.activeElement === save;
            busy = layout.inert = save.disabled = true;
            try {
                if (recovery) await checkSave(); else await submit();
            } finally {
                busy = layout.inert = save.disabled = false;
                if (restore && document.activeElement === document.body && !signal.aborted) {
                    (save.isConnected ? save : editor.querySelector('h2'))?.focus();
                }
            }
        });

        const submit = async () => {
            const values = {label: label.read(), driver: driverSelect.value || null, url: urlField.read()};
            if (model && !metaModel) values.model = model.read();
            if (providerColumn) values.provider = providerColumn.read();
            advanced.forEach(entry => { values[entry.field.name] = entry.read(); });
            const metaEntries = [...driverFields, ...fallbacks];
            const openRouterActive = llm && (driverSelect.value === 'openrouterjson' || detect(driverSelect.value, urlField.input.value) === 'openrouter');
            if (metaEntries.length || metaModel || openRouterActive || (!draft.saved && Object.keys(metadata).length)) {
                const next = {...metadata};
                metaEntries.forEach(entry => { const value = entry.read(); if (value === null) delete next[entry.field.name]; else next[entry.field.name] = value; });
                if (metaModel) { const value = model.read(); if (value === null) delete next.model; else next.model = value; }
                if (openRouterActive && reasoningControls.length) {
                    const nextReasoning = {};
                    for (const entry of reasoningControls) {
                        const raw = entry.input.value.trim();
                        if (raw === '') continue;
                        if (entry.key === 'max_tokens') {
                            const tokens = Number(raw);
                            if (!Number.isInteger(tokens) || tokens < 1) {
                                status(formStatus, 'Reasoning Max Tokens must be a whole number of at least 1.', 'error');
                                return;
                            }
                            nextReasoning.max_tokens = tokens;
                        } else if (entry.key === 'enabled' || entry.key === 'exclude') {
                            nextReasoning[entry.key] = raw === 'true';
                        } else {
                            nextReasoning[entry.key] = raw;
                        }
                    }
                    if (Object.keys(nextReasoning).length) next.reasoning = nextReasoning;
                    else delete next.reasoning;
                }
                values.metadata = next;
            }
            if (!values.label) { status(formStatus, 'Give the connector a name.', 'error'); return; }
            if (!values.driver) { status(formStatus, 'Choose a service.', 'error'); return; }
            const changed = draft.saved ? Object.fromEntries(Object.entries(values).filter(([name, value]) =>
                JSON.stringify(value) !== JSON.stringify(submitted ? submitted[name] : name === 'metadata' ? metadataOf(record) : record[name] ?? null)
                && !(value === null && record[name] === undefined))) : values;
            const keyToSave = selectedKey;
            if (!draft.saved && keyToSave && !keyListed(keyToSave)) {
                status(formStatus, 'The copied key is unavailable. Choose a key or Global default before creating the connector.', 'error');
                return;
            }
            const keyChanged = keyToSave !== (draft.saved ? keyOf(record) : '');
            status(formStatus, 'Saving…');
            const revision = edits;
            let id = draft.saved ? record.id : null;
            const writeRecord = !draft.saved || Object.keys(changed).length > 0;
            let writingKey = false;
            let uncertainRecord = false;
            let confirmed = false;
            let message = '';
            try {
                if (writeRecord) {
                    const reply = await api.json(id ? base + '/' + id : base,
                        {method: id ? 'PATCH' : 'POST', body: changed, purpose: api.EDIT, signal});
                    const savedId = reply.item?.id;
                    if (reply.ok !== true || !Number.isSafeInteger(savedId) || savedId < 1
                        || (id ? savedId !== id : records.some(item => item.id === savedId))) throw new Error('Invalid connector response.');
                    id = savedId;
                    setRecordParam(id);
                    message = 'Connector saved. ';
                }
                if (keyChanged) {
                    writingKey = true;
                    const reply = await api.json(base + '/' + id + '/key',
                        {method: 'PUT', body: {key: keyToSave || null}, purpose: api.EDIT, signal});
                    if (reply.ok !== true || reply.id !== id || reply.key !== (keyToSave || null)) throw new Error('Invalid key response.');
                    message += 'Key selection saved.';
                }
                confirmed = true;
            } catch (error) {
                if (signal.aborted) return;
                if (writingKey) message += error.unknown === false ? 'Key change refused.' : 'Key change unconfirmed.';
                else if (error.unknown === false) { status(formStatus, error.message, 'error'); return; }
                else {
                    uncertainRecord = true;
                    message = id ? 'Connector change unconfirmed.' : 'Creation unconfirmed. Do not create a duplicate.';
                }
            }
            recovery = {id, message, revision, key: keyToSave, uncertainRecord, values};
            await checkSave(confirmed);
        };
        exportButton?.addEventListener('click', () => {
            const names = ['id', ...schema.fields.filter(field => field.writable_on_create && !field.generated && !field.write_only && !field.server_set).map(field => field.name)];
            const text = names.map(csvCell).join(',') + '\r\n' + names.map(name => csvCell(record[name])).join(',') + '\r\n';
            const link = h('a', {href: URL.createObjectURL(new Blob([text], {type: 'text/csv'})), download: (record.label || kind + '-connector').replace(/[^\w.-]+/g, '_') + '.csv'});
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        });
        testButton?.addEventListener('click', () => {
            if (dirty && !window.confirm('The test uses the saved connector, not the unsaved changes. Test anyway?')) return;
            const [path, byId] = TEST_PAGES[tab];
            testFrame.src = url.ui(path, byId ? {connector_id: record.id} : {});
            testDialog.showModal();
        });
        cloneButton?.addEventListener('click', () => {
            const copy = {...record, label: (record.label || kind + ' connector') + ' (copy)'};
            delete copy.id;
            startDraft(copy, true);
        });
        remove?.addEventListener('click', async () => {
            if (busy || !window.confirm('Delete the ' + kind + ' connector ' + (record.label || record.id) + '? Profiles that use it lose it.')) return;
            busy = true;
            try {
                await api.json(base + '/' + record.id, {method: 'DELETE', purpose: api.EDIT, signal});
                dirty = false;
                toast((record.label || 'Connector') + ' deleted.');
                await reload(null);
            } catch (error) {
                if (error?.name !== 'AbortError') status(formStatus, failText(error), 'error');
            } finally {
                busy = false;
            }
        });

        const title = preset ? preset.name : draft.saved ? record.label || kind + ' connector ' + record.id : 'New ' + kind + ' Connector';
        picker.querySelector('.cw-list-toggle-current').textContent = title;
        fold(false);
        const heading = h('h2', {class: 'cw-title', id: 'cw-title', text: title, tabindex: '-1'});
        const head = h('div', {class: 'cw-head'}, h('div', {class: 'cw-title-box'}, heading),
            exportButton ? h('div', {class: 'cw-actions', role: 'group', 'aria-label': 'Saved connector actions'}, exportButton, cloneButton, remove) : null);
        // A saved connector the service list does not open keeps its own Name, with a note on where it stands.
        const service = serviceOf(record);
        const owner = servicesMode && draft.saved && !preset ? primaries().get(service?.id) : null;
        const banner = servicesMode && draft.saved && !preset ? h('div', {class: 'notice cp-banner', role: 'note'},
            owner ? ['Additional ' + service.name + ' connector. It is kept as saved. The ' + service.name + ' service opens “',
                h('a', {href: recordUrl(owner.id), text: owner.label || String(owner.id)}), '”.']
                : 'This connector\'s service is not in the Services list. It is kept as saved.') : null;
        banner?.querySelector('a')?.addEventListener('click', event => { event.preventDefault(); select(owner); });

        const setupPanel = h('div', {class: 'cw-panel', id: 'cw-panel-setup', role: 'tabpanel', 'aria-labelledby': 'cw-tab-setup'});
        const testPanel = h('div', {class: 'cw-panel cw-test', id: 'cw-panel-test', tabindex: '0', role: 'tabpanel', 'aria-labelledby': 'cw-tab-test'},
            h('p', {class: 'cw-test-lead', text: draft.saved ? TEST_LEADS[tab] : 'Create this connector before testing it.'}),
            draft.saved ? h('div', {class: 'btn-row cw-test-actions'}, testButton, browserStt) : null,
            draft.saved ? readinessBox(record.id) : null);
        const tabs = h('div', {class: 'cw-tabs', role: 'tablist', 'aria-label': kind + ' connector sections'});
        const panels = [setupPanel, testPanel];
        // Switch panels in place so edits survive keyboard and pointer navigation.
        const activate = index => panels.forEach((item, j) => {
            item.hidden = j !== index;
            tabs.children[j].tabIndex = j === index ? 0 : -1;
            tabs.children[j].setAttribute('aria-selected', String(j === index));
        });
        panels.forEach((item, j) => {
            const button = h('button', {type: 'button', role: 'tab', class: 'cw-tab', id: item.getAttribute('aria-labelledby'),
                'aria-controls': item.id, text: j ? 'Test' : 'Setup'});
            button.addEventListener('click', () => activate(j));
            button.addEventListener('keydown', event => {
                const next = {Home: 0, End: 1, ArrowLeft: 1 - j, ArrowRight: 1 - j}[event.key];
                if (next === undefined) return;
                event.preventDefault();
                activate(next);
                tabs.children[next].focus();
            });
            tabs.append(button);
        });
        activate(0);

        // Setup: Name and Service, the field grid, the API key, then one Advanced (chevo's LLM Setup order for every kind).
        const serviceBlock = h('div', {class: 'cw-field cw-service', hidden: servicesMode}, serviceLabel, h('div', {class: 'service-picker cw-svc-tiles'}, tiles));
        if (preset) label.wrap.classList.add('cp-name-hidden');
        const identity = h('div', {class: 'cw-llm-identity'}, label.wrap, serviceBlock);
        const grid = h('div', {class: 'cw-grid'});
        const advancedBody = h('div', {class: 'collapsible-content cw-advanced-body'});
        let advancedCount = '';
        if (llm) {
            // Keep the schema controls authoritative, including blank and out-of-slider values.
            const controls = new Map(advanced.map(entry => [entry.field.name, entry.wrap]));
            const ranges = {temperature: [0, 2, 1], presence_penalty: [-2, 2, 0], frequency_penalty: [-2, 2, 0],
                repetition_penalty: [0, 2, 1], top_p: [0, 1, 0], top_k: [0, 100, 0], min_p: [0, 1, 0], top_a: [0, 1, 0]};
            for (const {field, wrap, input} of advanced) {
                if (!Object.hasOwn(ranges, field.name) || input.type !== 'number') continue;
                const [min, max, fallback] = ranges[field.name];
                const caption = fieldLabel(field.name);
                const slider = h('input', {type: 'range', min, max, step: field.name === 'top_k' ? 1 : 0.01,
                    value: input.value || fallback, 'aria-label': caption + ' slider'});
                input.classList.add('inline-num');
                input.placeholder = String(fallback);
                slider.addEventListener('input', () => {
                    input.value = slider.value;
                    input.dispatchEvent(new Event('input', {bubbles: true}));
                });
                input.addEventListener('input', () => { slider.value = input.value || fallback; });
                controls.set(field.name, h('div', {class: 'cw-field'}, h('label', {for: input.id, text: caption}), h('div', {class: 'cw-range'}, slider, input)));
            }
            grid.append(model.wrap, providerColumn?.wrap, providerBox, controls.get('max_tokens'), controls.get('temperature'), urlBlock, driverBlock);
            controls.delete('max_tokens');
            controls.delete('temperature');
            const flags = ['reasoning_model', 'enforce_json', 'json_schema', 'prefill_json'].filter(name => controls.has(name));
            if (flags.length) advancedBody.append(h('div', {class: 'cw-flags', role: 'group', 'aria-label': 'Response handling'}, flags.map(name => controls.get(name))));
            flags.forEach(name => controls.delete(name));
            const rest = [...controls.values()];
            if (rest.length) advancedBody.append(h('div', {class: 'cw-grid cw-grid-compact'}, ...rest));
            advancedCount = 'Provider Defaults';
            setupPanel.append(h('div', {class: 'cw-llm'}, identity, grid, keyBox));
        } else {
            grid.append(urlBlock, ...(model ? [model.wrap] : []), providerBox);
            const stack = h('div', {class: 'cw-llm cw-stack'}, identity, grid, keyBox);
            if (fallbacks.length) {
                stack.append(h('section', {class: 'meta-group cw-default-voices', 'aria-labelledby': 'tts-default-voices-title'},
                    h('h3', {id: 'tts-default-voices-title', text: 'NPC Fallback Voices'}),
                    h('p', {class: 'field-help', text: 'Used when there is no assigned or compatible voice. Male is the default when gender is unknown.'}),
                    h('div', {class: 'inline-two'}, fallbacks.map(entry => entry.wrap))));
            }
            setupPanel.append(stack);
            if (advanced.length) advancedBody.append(h('div', {class: 'cw-grid'}, advanced.map(entry => entry.wrap)));
            advancedCount = advanced.map(entry => entry.field.name === 'voice_field' ? 'Voice Field' : fieldLabel(entry.field.name)).join(', ');
        }
        if (banner) setupPanel.prepend(banner);
        advancedBody.append(providerExtra);
        setupPanel.append(h('details', {class: 'collapsible cw-advanced'},
            h('summary', {class: 'collapsible-header'}, 'Advanced', h('span', {class: 'cw-advanced-count', text: advancedCount})), advancedBody));
        if (reasoningSection) setupPanel.append(reasoningSection);
        const restoreFocus = root.contains(document.activeElement);
        // As in chevo, Save waits for a change; Create is always available.
        save.disabled = draft.saved && !dirty;
        const markChanged = () => {
            edits++;
            if (dirty && !recovery) save.disabled = false;
            if (dirty && draft.saved) { state.textContent = 'Unsaved changes.'; state.dataset.state = 'dirty'; }
        };
        setupPanel.addEventListener('input', markChanged);
        setupPanel.addEventListener('change', markChanged);
        const body = h('div', {}, head, tabs, setupPanel, testPanel,
            h('div', {class: 'cw-foot'}, h('div', {class: 'cw-foot-text'}, state, formStatus), h('div', {class: 'cw-foot-buttons'}, cancel, save)));
        editor.replaceChildren(llm ? h('div', {class: 'form-container wide-centered'}, body) : body);
        if (restoreFocus) heading.focus();
        renderList();
    };

    const select = record => {
        if (busy || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        setRecordParam(record.id);
        draw({record, saved: true});
    };
    const startDraft = (record, marked = false, service = null) => {
        if (busy || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        const address = new URL(window.location.href);
        address.searchParams.delete('record');
        address.searchParams.set('new', '1');
        if (service) address.searchParams.set('preset', service); else address.searchParams.delete('preset');
        window.history.replaceState(null, '', address);
        draw({record, saved: false, dirty: marked, service});
    };

    const reload = async id => {
        await loadRecords();
        const record = records.find(candidate => candidate.id === id);
        setRecordParam(record ? record.id : null);
        if (record) draw({record, saved: true}); else showEmpty();
    };
    const showEmpty = (unavailable = false) => {
        current = null;
        picker.querySelector('.cw-list-toggle-current').textContent = servicesMode ? 'Choose a service' : 'Choose a connector';
        fold(true);
        const box = h('div', {class: llm ? 'connector-placeholder' : 'placeholder'},
            h('strong', {text: unavailable ? 'Requested connector unavailable' : 'No connector selected'}),
            h(llm ? 'div' : 'p', {text: servicesMode ? 'Choose a service on the left to set it up or change it.' : 'Choose a connector on the left, or New to add one.'}));
        editor.replaceChildren(llm ? h('div', {class: 'form-container wide-centered'}, box) : box);
        dirty = false;
        renderList();
    };

    // ---- New and Import

    root.querySelector('[data-cw-new]')?.addEventListener('click', () => startDraft({label: '', driver: '', url: null, metadata: {}}));
    root.querySelector('[data-cw-import]')?.addEventListener('click', () => importFile.click());

    // The legacy export: a header and one connector row per file; quoted cells, doubled quotes. Ids and key columns are
    // never imported, so a file from another machine cannot point at a key here.
    const parseCsv = text => {
        const rows = [];
        let row = [], value = '', quoted = false;
        text = text.replace(/^﻿/, '');
        for (let i = 0; i <= text.length; i++) {
            const c = i === text.length ? '\n' : text[i];
            if (quoted) {
                if (i === text.length) throw new Error('a quoted value is not closed');
                if (c === '"' && text[i + 1] === '"') { value += '"'; i++; } else if (c === '"') quoted = false; else value += c;
            } else if (c === ',' || c === '\n' || c === '\r') {
                row.push(value); value = '';
                if (c !== ',') { if (row.some(cell => cell.trim() !== '')) rows.push(row); row = []; if (c === '\r' && text[i + 1] === '\n') i++; }
            } else if (c === '"' && value === '') quoted = true;
            else value += c;
        }
        return rows;
    };
    const decodeCsv = text => {
        const rows = parseCsv(text);
        if (rows.length !== 2 || rows[0].length !== rows[1].length) throw new Error('expected a header and one connector row');
        const writable = new Map(schema.fields.filter(field => field.writable_on_create && !field.generated && !field.write_only && !field.server_set).map(field => [field.name, field]));
        const values = {};
        rows[0].forEach((header, index) => {
            const name = header.trim().toLowerCase();
            if (['id', 'api_key_id', 'local_api_key_id'].includes(name)) return;
            const field = writable.get(name);
            if (!field) throw new Error('unsupported column ' + name);
            const raw = csvUnprefix(rows[1][index]);
            const type = typeOf(field);
            if (raw.trim() === '') { if (field.nullable) values[name] = null; return; }
            if (field.db_type === 'json') { try { values[name] = JSON.parse(raw); } catch { throw new Error('invalid JSON in ' + name); } return; }
            if (type === 'integer') {
                const word = {true: 1, false: 0, yes: 1, no: 0, on: 1, off: 0}[raw.trim().toLowerCase()];
                values[name] = word ?? Number(raw);
                if (!Number.isSafeInteger(values[name])) throw new Error('invalid whole number in ' + name);
                return;
            }
            if (type === 'number' && !Number.isFinite(Number(raw))) throw new Error('invalid number in ' + name);
            values[name] = type === 'boolean' ? ['true', '1', 'yes'].includes(raw.trim().toLowerCase()) : raw;
        });
        if (!values.label) values.label = 'Imported ' + kind + ' connector';
        return values;
    };
    importFile?.addEventListener('change', async () => {
        const files = [...importFile.files];
        importFile.value = '';
        if (!files.length || busy || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        busy = true;
        const created = [];
        const failed = [];
        try {
            for (const file of files) {
                try {
                    if (file.size > 262144) throw new Error('the file is larger than 256 KB');
                    const item = (await api.json(base, {method: 'POST', body: decodeCsv(await file.text()), purpose: api.EDIT, signal})).item;
                    created.push(item.id);
                } catch (error) {
                    if (error?.name === 'AbortError') return;
                    failed.push(file.name + ': ' + (error.message || 'refused'));
                }
            }
        } finally {
            busy = false;
        }
        if (created.length) await reload(created[0]);
        status(sideStatus, 'Imported ' + created.length + ' of ' + files.length + ' file(s).' + (failed.length ? ' Not imported: ' + failed.join('; ') + '.' : '')
            + (created.length ? ' Choose an API key for each imported connector.' : ''), failed.length ? 'error' : 'status');
    });

    filter?.addEventListener('input', renderList);

    // ---- Start: ?record= opens that connector, ?new=1 a new draft (&preset= a service's); STT and ITT open the
    // connector in use when the address names none.

    (async () => {
        try {
            [schema, setup] = await Promise.all([
                api.json(base + '/_schema', {signal}).then(answer => answer.entity),
                api.json(base + '/_setup', {signal}),
                loadInUse(),
            ]);
            if (servicesMode) {
                const known = new Set(SERVICES.map(service => service.driver));
                extraServices = setup.drivers.filter(driver => !known.has(driver.name) && !driver.disables).map(driver => {
                    const name = driver.label.replace(/\s*\(.*\)\s*$/, '').replace(/['’]s\b/, '')
                        .replace(/\s+(text-to-speech|speech-to-text|tts|stt)\b.*$/i, '').trim() || driver.name;
                    return {id: driver.name, driver: driver.name, name, mono: name.charAt(0).toUpperCase(), neutral: true};
                });
            }
            await loadRecords();
            const params = new URLSearchParams(window.location.search);
            const ids = params.getAll('record');
            if (params.get('new') === '1') {
                const service = serviceById(params.get('preset') || '');
                if (servicesMode && !(service && driverOf(service.driver))) return showEmpty();
                return draw({record: service ? {label: service.name, driver: service.driver, url: service.url || null, metadata: {}} : {label: '', driver: '', url: null, metadata: {}},
                    saved: false, service: servicesMode ? service.id : null});
            }
            if (!ids.length) {
                const using = (tab === 'sttcfg' || tab === 'ittcfg') ? records.find(record => inUse.has(record.id))
                    || (tab === 'sttcfg' ? [...records].sort((a, b) => a.id - b.id)[0] : null) : null;
                if (using) { setRecordParam(using.id); return draw({record: using, saved: true}); }
                return showEmpty();
            }
            const wanted = Number(ids[0]);
            const matches = ids.length === 1 && /^[1-9]\d*$/.test(ids[0]) && Number.isSafeInteger(wanted)
                ? records.filter(candidate => candidate.id === wanted) : [];
            if (matches.length === 1) draw({record: matches[0], saved: true}); else showEmpty(true);
        } catch (error) {
            if (error?.name === 'AbortError') return;
            editor.replaceChildren(h('p', {class: 'synth-callout is-error', role: 'alert', text: 'The connectors could not be loaded: ' + error.message}));
            list?.removeAttribute('aria-busy');
            serviceList?.removeAttribute('aria-busy');
        }
    })();

    return () => unguard();
});
