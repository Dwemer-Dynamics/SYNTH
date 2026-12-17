/**
 * Global Settings (templates/settings.twig): the declared general settings grouped by category. Reads
 * GET /api/v1/edit/config/_schema (types, options, global-only) and GET /api/v1/edit/config (values), plus the LLM
 * connectors for the connector choices. Every change is a draft until Save All, which sends one
 * PATCH /api/v1/edit/config/{key} {value} per changed setting ({purpose: SynthUi.api.EDIT}); the server validates each
 * (ConfigManager::setEditable). A refused setting keeps its draft and says why. Categories switch in place, so drafts
 * survive; leaving the page with drafts asks first (SynthUi.guard).
 *
 * The layout below is the classic page's (ui/global_settings.php $gsSections) regrouped into chevo's categories.
 * A setting the server does not declare is left out.
 *
 * Also here (R13b, from the classic page): presets (GET/POST ui/api/global_settings_presets.php with its session token;
 * Save New and Overwrite store the values shown, Apply writes the preset and reloads), Test Global Connectors (the plan
 * and one test per connector from ui/api/profile_connector_tests.php?scope=global, only when pressed) and a Browse picker
 * beside each filter list (GET ui/api/filter_candidates.php?field=), which adds the chosen values to the draft.
 */
SynthUi.page('settings', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const labels = JSON.parse(root.dataset.labels || '{}');
    labels.BGL_MAP_REVEAL_ALL = 'Reveal all map locations';
    const contextOptions = JSON.parse(root.dataset.contextOptions || '{}');
    const CONTEXT = 'PROMPT_CONTEXT_OPTIONS';

    // Assistant preferences share the page draft, but save under one revision outside generic config and presets.
    const assistantUrl = url.root('/assistant/settings');
    const headers = {'X-Synth-CSRF': root.dataset.csrf};
    let revision;
    const assistantFields = [
        ['enabled', 'Show assistant on the dashboard', 'boolean'],
        ['in_game', 'Allow in-game assistant', 'boolean', 'Preference only. Game access requires separate support.'],
        ['name', 'Assistant name', 'string', 'Required, up to 40 characters.'],
        ['brain', 'Who answers', 'engine', 'A SYNTH connector may use a remote provider.'],
        ['connector_id', 'SYNTH chat model', 'llm', 'Automatic uses the large background model, then the default.'],
        ['tts_connector_id', 'In-game speech connector', 'tts'],
        ['voice', 'In-game voice ID', 'string', 'Leave blank for the connector default. Up to 128 characters.'],
    ];
    const assistantKey = field => 'assistant.' + field;
    const assistantData = answer => {
        const data = answer?.settings;
        if (answer?.ok !== true || typeof answer.revision !== 'string' || !/^[a-f0-9]{64}$/.test(answer.revision) || !assistantFields.every(([field, , type]) => {
            const value = data?.[field];
            if (type === 'engine') return ['local', 'distro'].includes(value);
            if (type === 'llm' || type === 'tts') return Array.isArray(answer.choices?.[type])
                && answer.choices[type].every(item => Number.isInteger(item?.id) && item.id > 0
                    && typeof item.label === 'string' && typeof item.disabled === 'boolean')
                && (value === null || (Number.isInteger(value) && value > 0));
            return typeof value === type;
        })) throw Object.assign(new Error('Assistant settings could not be confirmed.'), {unknown: true});
        return answer;
    };

    // [category, [[card title, note, [setting or [setting, {min, max, values}]]]]]
    const LAYOUT = {
        'prompt-rechat': [
            ['Prompt & Rechat', 'The roleplay rules every NPC follows and how NPCs answer one another.', ['PROMPT_HEAD', 'EMOTEMOODS',
                'COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'PROMPT_HEAD_MARKDOWN_ENABLED',
                ['RECHAT_MODE', {values: ['tight', 'conversational', 'group', 'random']}], 'ENFORCE_STRICT_RECHAT_RESPONSE']],
        ],
        'global-connectors': [
            ['Assistant', 'Saving preferences does not authorize a provider request, start chat or grant edit access.',
                assistantFields.map(([field]) => assistantKey(field))],
            ['Global Connectors', 'The language models behind background tasks. Dialogue models are chosen per profile.', [
                'JEV_ACTIONS_ENABLED', 'CORE_CONNECTOR_DECISION', ['JEV_ACTION_TIMEOUT_MS', {min: 50, max: 750}], 'JEV_ACTION_MIN_CONFIDENCE',
                'TWO_STEP_ACTIONS_ENABLED', 'CORE_CONNECTOR_TWO_STEP', ['TWO_STEP_ACTION_TIMEOUT_MS', {min: 500, max: 10000}],
                'CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_DIARY', 'CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM',
                'SCENE_CLASSIFIER_ENABLED', 'CORE_CONNECTOR_SCENECLASSIFIER', 'CORE_CONNECTOR_PROFILES', 'CORE_CONNECTOR_DIRECTOR',
                'RELATIONSHIP_SYSTEM_ENABLED', 'RELLLM_CONNECTOR', 'NEVER_CLEAR_RELATIONSHIP_DATA',
                'WORLDKNOWLEDGE_CUSTOM', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM']],
        ],
        'ai-memory': [
            ['Memory', 'Long-term memory search and summaries.', ['FEATURES@MEMORY_EMBEDDING@ENABLED', 'FEATURES@MEMORY_EMBEDDING@TXTAI_URL',
                'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC', 'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL']],
            ['Profiles & biographies', 'Locking edited NPC profiles and filling in empty ones from play.', ['AUTO_LOCK_PROFILE',
                'AUTOFILL_CUSTOM_PROFILES', ['AUTOFILL_CUSTOM_PROFILES_TRIGGER', {min: 10, max: 100}], 'BIOGRAPHY_AUTOFILL_ENABLED',
                ['BIOGRAPHY_AUTOFILL_MIN_LINES', {min: 10, max: 100}], 'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY']],
        ],
        'context-knowledge': [
            ['Context', 'What NPCs are told about their surroundings on every turn.', ['GROUND_ITEMS_DESCRIPTIONS_ONLY',
                'INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'HIDE_AMBIENT_COMBAT', 'POWER_AWARENESS_ENABLED', 'CONDITION_CONTEXT_ENABLED', 'NPC_PERCEPTION_ENABLED', 'PROMPT_TIMESTAMP']],
            ['Context Selections', 'The sections of the system prompt. Unticked sections are left out for every NPC.', [CONTEXT]],
        ],
        'lore': [
            ['World Knowledge', 'Commonwealth lore NPCs may know, matched to the conversation.', ['WORLDKNOWLEDGE_INFINIUM',
                ['WORLDKNOWLEDGE_AMOUNT', {values: ['1', '2', '3']}], ['WORLDKNOWLEDGE_RESULT_LIMIT', {values: ['1', '2', '3', '4', '5']}],
                'LOCATION_WORLDKNOWLEDGE', 'RACE_WORLDKNOWLEDGE', 'FACTION_WORLDKNOWLEDGE', 'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK',
                ['WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS', {min: 250, max: 3000}]]],
        ],
        'world': [
            ['Filters & Blacklists', 'Places, items and event types NPCs never hear about. One value per comma.', ['LOCATION_BLACKLIST',
                'ITEM_BLACKLIST', 'SHORTER_NEARBY_ITEM_LIST', 'EVENT_TYPE_FILTER']],
            ['Background Life', 'NPCs that live their own day while you are elsewhere. The roster is on the Background Life page.', [
                'BGL_ENABLED', 'BGL_MAP_REVEAL_ALL', 'BGL_AUTO_ENROLL', ['BGL_AUTO_ENROLL_MIN_LINES', {min: 3, max: 200}], ['BGL_ROSTER_MAX', {min: 1, max: 50}],
                ['BGL_TRACK_MINUTES', {min: 1, max: 60}], 'BGL_LIFE_ENABLED', 'BGL_LIFE_LETTERS',
                ['BGL_LIFE_PERIOD_HOURS', {min: 2, max: 72}], ['BGL_LIFE_NPCS_PER_RUN', {min: 1, max: 10}],
                ['BGL_LIFE_CALLS_PER_HOUR', {min: 1, max: 120}], 'BGL_LIFE_CONNECTOR', ['BGL_LETTER_TRAVEL_HOURS', {min: 0, max: 72}],
                'BGL_LETTER_ROUTES', 'BGL_ENCOUNTERS', 'BGL_CONVERSATIONS', ['BGL_CONVERSATIONS_PER_DAY', {min: 1, max: 10}], 'BGL_DRIVE', 'BGL_ECONOMY',
                ['BGL_CAPS_MAX', {min: 100, max: 20000}], ['BGL_TRADES_PER_DAY', {min: 1, max: 10}],
                ['BGL_TRADE_MAX_CAPS', {min: 10, max: 2000}]]],
        ],
    };
    const BUCKETS = {enabled_sections: 'Top-level sections', enabled_character_subsections: 'Character', enabled_appearance_subsections:
        'Appearance & state', enabled_general_subsections: 'General instructions', enabled_nearby_actor_subsections: 'Nearby actor details'};

    const PICKERS = ['LOCATION_BLACKLIST', 'ITEM_BLACKLIST', 'EVENT_TYPE_FILTER'];

    // ---- Filter pickers: recent values from the event log, added to the comma list as a draft.
    const pickDialog = $('[data-pick-dialog]');
    const pickList = pickDialog.querySelector('[data-pick-list]');
    const pickStatus = pickDialog.querySelector('[data-pick-status]');
    const pickFilter = pickDialog.querySelector('[data-pick-filter]');
    let picking = null;
    let pickerRequest = 0;
    const listOf = text => String(text ?? '').split(',').map(value => value.trim()).filter(Boolean);
    const pickButton = (key, made) => {
        const button = h('button', {type: 'button', class: 'btn-sm', text: 'Browse', title: 'Pick from values seen in your playthrough'});
        button.addEventListener('click', async () => {
            const request = ++pickerRequest;
            picking = made;
            pickFilter.value = '';
            pickList.replaceChildren();
            pickDialog.querySelector('[data-pick-title]').textContent = labels[key] || key;
            pickDialog.querySelector('[data-pick-note]').textContent = '';
            status(pickStatus, 'Loading values…');
            pickDialog.showModal();
            try {
                const answer = await api.json(url.ui('/api/filter_candidates.php', {field: key}), {signal});
                if (request !== pickerRequest || !pickDialog.open) return;
                const have = new Set(listOf(made.read()).map(value => value.toLowerCase()));
                const items = Array.isArray(answer.data) ? answer.data.filter(item => typeof item?.value === 'string') : [];
                pickDialog.querySelector('[data-pick-note]').textContent = answer.meta?.description || '';
                status(pickStatus, items.length ? '' : 'No values were found in the recent event log.');
                pickList.replaceChildren(...items.map(item => h('label', {class: 'st-pick-item', title: item.sample || ''},
                    h('input', {type: 'checkbox', value: item.value, checked: have.has(item.value.toLowerCase()), disabled: have.has(item.value.toLowerCase())}),
                    h('span', {text: item.value}), h('span', {class: 'synth-muted', text: item.count ? ' (' + item.count + ')' : ''}))));
                filterPicker();
            } catch (error) {
                if (request !== pickerRequest || !pickDialog.open) return;
                if (error?.name !== 'AbortError') status(pickStatus, error.message || 'The values could not be read.', 'error');
            }
        });
        return button;
    };
    const filterPicker = () => {
        const needle = pickFilter.value.trim().toLowerCase();
        for (const item of pickList.children) item.hidden = needle !== '' && !item.textContent.toLowerCase().includes(needle);
    };
    pickFilter.addEventListener('input', filterPicker);
    pickDialog.querySelector('[data-close]').addEventListener('click', () => pickDialog.close());
    pickDialog.querySelector('[data-pick-form]').addEventListener('submit', event => {
        event.preventDefault();
        const chosen = [...pickList.querySelectorAll('input:checked:not(:disabled)')].map(box => box.value);
        if (picking && chosen.length) {
            picking.write([...listOf(picking.read()), ...chosen].join(', '));
            refresh();
        }
        pickDialog.close();
    });

    // ---- Test Global Connectors (SynthUi.connectorTests, lib/connector-tests.js), only when pressed.
    const globalDialog = $('[data-global-dialog]');
    let testing = false;
    globalDialog.querySelector('[data-close]').addEventListener('click', () => globalDialog.close());
    $('[data-global-test]').addEventListener('click', async () => {
        globalDialog.showModal();
        if (testing) return;
        testing = true;
        const line = globalDialog.querySelector('[data-global-status]');
        try {
            await SynthUi.connectorTests.run({endpoint: url.ui('/api/profile_connector_tests.php'), scope: 'global',
                rows: globalDialog.querySelector('[data-global-rows]'), line, signal});
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The test could not run.', 'error');
        } finally {
            testing = false;
        }
    });

    const allTabs = [...root.querySelectorAll('[data-tabs] [role="tab"]')];
    const panelsBox = $('[data-panels]');
    const saveAll = $('[data-save-all]');
    const discard = $('[data-discard]');
    const statusLine = $('[data-status]');
    let tabs = [];
    const rows = [];
    let busy = false;

    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const dirtyRows = () => rows.filter(row => !same(row.read(), row.saved));
    let updatePreview;
    const refresh = () => {
        const dirty = dirtyRows();
        saveAll.disabled = busy || dirty.length === 0;
        discard.disabled = busy || dirty.length === 0;
        saveAll.textContent = dirty.length ? `Save All (${dirty.length})` : 'Save All';
        for (const tab of tabs) {
            const count = dirty.filter(row => row.category === tab.dataset.tab).length;
            const badge = tab.querySelector('[data-count]');
            badge.hidden = count === 0;
            badge.textContent = count ? ' ' + count : '';
        }
        for (const row of rows) row.node.classList.toggle('is-dirty', !same(row.read(), row.saved));
        updatePreview?.();
    };
    const release = guard(() => dirtyRows().length > 0);

    const activate = (key, focus = false, hash = '') => {
        if (!tabs.length) return;
        const known = tabs.some(tab => tab.dataset.tab === key) ? key :
            tabs.find(tab => tab.dataset.tab === 'prompt-rechat')?.dataset.tab || tabs[0].dataset.tab;
        for (const tab of tabs) {
            const on = tab.dataset.tab === known;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
            if (on && focus) tab.focus();
        }
        for (const panel of panelsBox.children) panel.hidden = panel.dataset.category !== known;
        if (known === 'context-knowledge') updatePreview?.();
        const address = new URL(window.location.href);
        address.searchParams.set('settings_tab', known);
        if (hash || address.hash.startsWith('#setting-global-')) address.hash = hash;
        history.replaceState(history.state, '', address);
    };
    // Index only rendered editors. Never include saved values, drafts or connector choices.
    const catalog = [];
    const searchOpen = $('[data-search-open]');
    const dialog = $('[data-search]');
    const field = dialog.querySelector('input');
    const list = dialog.querySelector('[role=listbox]');
    let matches = [];
    let active = -1;

    const reveal = item => {
        activate(item.category, false, '#' + item.id);
        const control = item.node.querySelector('input:enabled, select:enabled, textarea:enabled');
        control.focus({preventScroll: true});
        control.scrollIntoView({block: 'center'});
    };
    const followBookmark = () => {
        const item = catalog.find(entry => '#' + entry.id === location.hash);
        if (item) reveal(item);
        else activate(new URLSearchParams(location.search).get('settings_tab'));
    };
    const highlight = index => {
        if (!matches.length) return;
        list.children[active]?.setAttribute('aria-selected', 'false');
        active = (index + matches.length) % matches.length;
        const option = list.children[active];
        option.setAttribute('aria-selected', 'true');
        field.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({block: 'nearest'});
    };
    const findSettings = () => {
        const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
        matches = catalog.filter(item => terms.every(term => item.text.includes(term)));
        field.removeAttribute('aria-activedescendant');
        active = -1;
        list.replaceChildren(...matches.map((item, index) => {
            const address = new URL(location.href);
            address.searchParams.set('settings_tab', item.category);
            address.hash = item.id;
            return h('a', {id: 'st-result-' + index, href: address.href, role: 'option', tabindex: -1, 'data-index': index},
                h('strong', {text: item.label}), h('span', {class: 'synth-muted', text: item.where}));
        }));
        dialog.querySelector('[role=status]').textContent = matches.length
            ? matches.length + ' found. Use ↑ and ↓ to choose, Enter to open.' : 'No matching settings.';
        highlight(0);
    };
    const openSearch = () => {
        field.value = '';
        dialog.showModal();
        findSettings();
    };
    searchOpen.addEventListener('click', openSearch);
    document.addEventListener('keydown', event => {
        if (!(event.ctrlKey || event.metaKey) || event.key.toLowerCase() !== 'k' || event.altKey || event.shiftKey ||
            searchOpen.disabled || document.querySelector('dialog[open]')) return;
        event.preventDefault();
        openSearch();
    }, {signal});
    field.addEventListener('input', findSettings);
    field.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            dialog.close();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
        } else if (event.key === 'Enter' && matches[active]) {
            event.preventDefault();
            dialog.close();
            reveal(matches[active]);
        }
    });
    list.addEventListener('click', event => {
        const option = event.target.closest('[role=option]');
        if (!option || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        dialog.close();
        reveal(matches[Number(option.dataset.index)]);
    });

    // One control for a declared setting. Returns {control, read, write}; read() gives the value Save All sends.
    const controlFor = (definition, extra, id, connectors) => {
        const type = String(definition.type || 'string');
        const disabled = definition.readonly === true;
        if (type === 'boolean') {
            const box = h('input', {type: 'checkbox', id, disabled});
            return {control: h('label', {class: 'st-switch'}, box, h('span', {text: 'On'})), read: () => box.checked,
                write: value => { box.checked = value === true || value === 'true' || value === 1 || value === '1'; }};
        }
        if (definition.choices) {
            const select = h('select', {id}, ...definition.choices.map(({id: value, label, disabled}) =>
                h('option', {value: String(value), text: label + (disabled ? ' (disabled)' : ''), disabled})));
            return {control: select, read: () => type === 'engine' ? select.value : (select.value ? Number(select.value) : null),
                write: value => {
                    const text = String(value ?? '');
                    if (![...select.options].some(option => option.value === text)) {
                        select.append(h('option', {value: text, text: '#' + text + ' (missing)', disabled: true}));
                    }
                    select.value = text;
                }};
        }
        const values = extra.values || (Array.isArray(definition.options) ? definition.options.map(String) : null);
        if (type.startsWith('foreign:') || values) {
            const choices = type.startsWith('foreign:')
                ? [['0', '— None —'], ...connectors.map(item => [String(item.id), item.label || item.model || 'LLM #' + item.id])]
                : values.map(value => [value, value]);
            const select = h('select', {id, disabled}, ...choices.map(([value, text]) => h('option', {value, text})));
            const numeric = type.startsWith('foreign:') || type === 'integer';
            return {control: select, read: () => (numeric ? Number(select.value) : select.value), write: value => {
                const text = value === null || value === undefined || value === '' ? (numeric ? '0' : '') : String(value);
                if (![...select.options].some(option => option.value === text)) select.append(h('option', {value: text, text: text + ' (not listed)'}));
                select.value = text;
            }};
        }
        if (type === 'integer' || type === 'number') {
            const input = h('input', {type: 'number', id, disabled, step: type === 'integer' ? '1' : 'any', min: extra.min, max: extra.max, inputmode: 'decimal'});
            // The server checks the type only; the classic page's ranges are checked here, before anything is sent.
            const check = () => (input.checkValidity() ? '' : input.validationMessage || 'Enter a number in the allowed range.');
            return {control: input, check, read: () => (input.value.trim() === '' ? '' : Number(input.value)), write: value => { input.value = value ?? ''; }};
        }
        const long = type === 'longstring';
        const input = long ? h('textarea', {id, disabled, rows: 4, spellcheck: 'true'}) : h('input', {type: type === 'url' ? 'url' : 'text', id, disabled});
        return {control: input, read: () => input.value, write: value => { input.value = value === null || value === undefined ? '' : String(value); }};
    };

    // Context Selections: one tick per prompt section. The value is the JSON text the classic page stores; the
    // server reads it through synthNormalizePromptContextOptions().
    const contextControl = (id, disabled) => {
        const catalog = contextOptions.catalog || {};
        const defaults = contextOptions.defaults || {};
        const boxes = {};
        const groups = Object.entries(catalog).map(([bucket, options]) => h('fieldset', {class: 'st-context-group'},
            h('legend', {text: BUCKETS[bucket] || bucket}),
            ...Object.entries(options).map(([option, meta]) => {
                const box = h('input', {type: 'checkbox', 'data-bucket': bucket, value: option, disabled});
                (boxes[bucket] ||= []).push(box);
                return h('label', {class: 'st-context-option', title: meta.description || ''}, box, h('code', {text: meta.label || option}),
                    h('span', {class: 'st-help', text: meta.description || ''}));
            })));
        const read = () => JSON.stringify(Object.fromEntries(Object.keys(catalog).map(bucket =>
            [bucket, (boxes[bucket] || []).filter(box => box.checked).map(box => box.value)])));
        const write = value => {
            let stored = {};
            try { stored = typeof value === 'string' && value.trim() ? JSON.parse(value) : (value && typeof value === 'object' ? value : {}); } catch { stored = {}; }
            for (const [bucket, list] of Object.entries(boxes)) {
                const on = Array.isArray(stored[bucket]) ? stored[bucket].map(String) : (defaults[bucket] || []);
                for (const box of list) box.checked = on.includes(box.value);
            }
        };
        return {control: h('div', {class: 'st-context', id}, ...groups), read, write, wide: true};
    };

    const render = (definitions, values, connectors) => {
        const byKey = Object.fromEntries(definitions.map(definition => [definition.key, definition]));
        const valueOf = Object.fromEntries(values.map(item => [item.key, item]));
        for (const [category, cards] of Object.entries(LAYOUT)) {
            const tab = allTabs.find(item => item.dataset.tab === category);
            const panel = h('div', {class: 'st-panel', id: 'st-panel-' + category, role: 'tabpanel', 'aria-labelledby': tab.id, 'data-category': category, hidden: true});
            for (const [title, note, keys] of cards) {
                const list = h('div', {class: 'st-rows'});
                for (const entry of keys) {
                    const [key, extra] = Array.isArray(entry) ? entry : [entry, {}];
                    const definition = byKey[key];
                    if (!definition) continue;
                    const id = 'setting-global-' + key.replace(/[^A-Za-z0-9_-]/g, '-');
                    const made = key === CONTEXT ? contextControl(id, definition.readonly === true) : controlFor(definition, extra, id, connectors);
                    if (PICKERS.includes(key)) made.control = h('div', {class: 'st-pick-field'}, made.control, pickButton(key, made));
                    const scope = definition.global_only ? 'Global only' : 'Profiles can override';
                    const node = h('div', {class: 'st-row' + (made.wide || definition.type === 'longstring' ? ' is-wide' : ''), 'data-key': key},
                        h('div', {class: 'st-row-head'},
                            h('label', {for: id, class: 'st-label', text: labels[key] || key}),
                            h('span', {class: 'st-tag' + (definition.global_only ? ' is-global' : ''), text: scope,
                                title: definition.global_only ? 'Profile and NPC overrides do not apply to this setting.'
                                    : 'A profile or an NPC may replace this value; clearing its override inherits it again.'})),
                        made.control,
                        definition.description ? h('p', {class: 'st-help', text: definition.description.replace(/<[^>]*>/g, ' ')}) : '',
                        h('p', {class: 'st-row-error', role: 'alert', hidden: true}));
                    made.write(valueOf[key]?.value ?? definition.default);
                    const row = {key, field: definition.assistantField, category, node, read: made.read, write: made.write, check: made.check || (() => ''), saved: made.read()};
                    rows.push(row);
                    if (!definition.readonly && node.querySelector('input:enabled, select:enabled, textarea:enabled')) {
                        const label = labels[key] || key;
                        const where = tab.firstChild.textContent + ' › ' + title;
                        const text = [label, key, where, node.querySelector('.st-help')?.textContent].join(' ').toLowerCase();
                        catalog.push({id, category, node, label, where, text});
                    }
                    list.append(node);
                }
                if (list.children.length) panel.append(h('section', {class: 'synth-card st-card'}, h('h2', {text: title}), h('p', {class: 'synth-muted st-note', text: note}), list));
            }
            if (category === 'context-knowledge') {
                updatePreview = SynthUi.settingsPreview(panel, rows, contextOptions.catalog || {}, BUCKETS);
            }
            tab.hidden = !panel.children.length;
            if (!tab.hidden) panelsBox.append(panel);
        }
        panelsBox.addEventListener('input', refresh);
        panelsBox.addEventListener('change', refresh);
        tabs = allTabs.filter(tab => !tab.hidden);
        if (!tabs.length) status(statusLine, 'No settings are available.', 'error');
        tabs.forEach((tab, index) => {
            tab.addEventListener('click', () => activate(tab.dataset.tab));
            tab.addEventListener('keydown', event => {
                const step = {ArrowRight: 1, ArrowLeft: -1}[event.key];
                if (!step) return;
                event.preventDefault();
                activate(tabs[(index + step + tabs.length) % tabs.length].dataset.tab, true);
            });
        });
        searchOpen.disabled = !catalog.length;
        followBookmark();
        window.addEventListener('hashchange', followBookmark, {signal});
        refresh();
    };

    saveAll.addEventListener('click', async () => {
        const dirty = dirtyRows();
        if (busy || !dirty.length) return;
        const invalid = dirty.filter(row => {
            const problem = row.check();
            const error = row.node.querySelector('.st-row-error');
            error.textContent = problem;
            error.hidden = problem === '';
            return problem !== '';
        });
        if (invalid.length) {
            status(statusLine, 'Nothing was saved. Fix the marked setting' + (invalid.length === 1 ? '' : 's') + ' first.', 'error');
            activate(invalid[0].category);
            invalid[0].node.scrollIntoView({block: 'center'});
            return;
        }
        // Keep the validated batch stable while earlier requests are in flight.
        const submitted = new Map(dirty.map(row => [row, row.read()]));
        busy = true;
        refresh();
        status(statusLine, `Saving ${dirty.length} setting${dirty.length === 1 ? '' : 's'}…`);
        let failed = 0;
        const assistant = dirty.filter(row => row.field);
        if (assistant.length) {
            const changes = Object.fromEntries(assistant.map(row => [row.field, submitted.get(row)]));
            try {
                const answer = assistantData(await api.json(assistantUrl, {method: 'PATCH', headers, purpose: api.EDIT,
                    body: {revision, changes}, signal}));
                revision = answer.revision;
                if ('enabled' in changes) {
                    refreshHelp();
                    if (!signal.aborted) helpChannel?.postMessage('refresh');
                }
                for (const row of assistant) {
                    row.saved = answer.settings[row.field];
                    if (same(row.read(), changes[row.field])) row.write(row.saved);
                    row.node.querySelector('.st-row-error').hidden = true;
                }
            } catch (problem) {
                if (problem?.name === 'AbortError') return;
                failed += assistant.length;
                for (const row of assistant) {
                    const error = row.node.querySelector('.st-row-error');
                    error.textContent = problem.unknown ? 'Save unconfirmed. Copy your drafts and reload to check.' : problem.message;
                    error.hidden = false;
                }
            }
        }
        for (const row of dirty) {
            if (row.field) continue;
            const error = row.node.querySelector('.st-row-error');
            const value = submitted.get(row);
            try {
                const answer = await api.json(url.edit('/config/' + encodeURIComponent(row.key)), {method: 'PATCH', body: {value}, purpose: api.EDIT, signal});
                row.saved = answer.item?.value ?? value;
                if (same(row.read(), value)) {
                    row.write(row.saved);
                    row.saved = row.read();
                }
                error.hidden = true;
            } catch (problem) {
                if (problem?.name === 'AbortError') return;
                failed += 1;
                error.textContent = problem.unknown ? 'The server did not confirm this change. Reload to see whether it was saved.' : problem.message;
                error.hidden = false;
            }
        }
        busy = false;
        refresh();
        if (failed) {
            status(statusLine, `${failed} setting${failed === 1 ? ' was' : 's were'} unconfirmed. Each one says why.`, 'error');
            const first = rows.find(row => !row.node.querySelector('.st-row-error').hidden);
            if (first) { activate(first.category); first.node.scrollIntoView({block: 'center'}); }
        } else {
            status(statusLine, '');
            toast(assistant.length ? 'Preferences saved.' : 'Settings saved. Dialogue uses them from its next request.');
        }
    });
    discard.addEventListener('click', () => {
        for (const row of dirtyRows()) { row.write(row.saved); row.node.querySelector('.st-row-error').hidden = true; }
        status(statusLine, '');
        refresh();
    });

    (async () => {
        let schema, values, connectors, assistant;
        try {
            [schema, values, connectors, assistant] = await Promise.all([
                api.json(url.edit('/config/_schema'), {signal}),
                api.json(url.edit('/config'), {signal}),
                api.json(url.edit('/llm-connector') + '?limit=500&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                }),
                api.json(assistantUrl, {headers, signal}).then(assistantData).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return null;
                }),
            ]);
        } catch (error) {
            if (error?.name !== 'AbortError') status(statusLine, error.message || 'The settings could not be read.', 'error');
            return;
        }
        status(statusLine, '');
        const definitions = Array.isArray(schema.entity?.settings) ? schema.entity.settings : [];
        if (assistant) {
            revision = assistant.revision;
            for (const [field, label, type, description] of assistantFields) {
                const key = assistantKey(field);
                labels[key] = label;
                const choices = type === 'engine' ? [{id: 'distro', label: 'DwemerDistro Launcher'}, {id: 'local', label: 'SYNTH model'}]
                    : ['llm', 'tts'].includes(type) ? [{id: '', label: type === 'tts' ? 'Same as NPC voices' : 'Automatic'},
                        ...assistant.choices[type]] : null;
                definitions.push({key, type, description, global_only: true, assistantField: field, choices, default: assistant.settings[field]});
            }
        } else {
            status(statusLine, 'Assistant settings unavailable. Reload to retry.', 'error');
        }
        render(definitions, Array.isArray(values.items) ? values.items : [],
            Array.isArray(connectors.items) ? connectors.items : []);
        loadPresets();
    })();

    // ---- Presets
    const presetBar = $('[data-presets]');
    const presetSelect = presetBar.querySelector('[data-preset]');
    const presetNote = presetBar.querySelector('[data-preset-note]');
    const presetButtons = {apply: presetBar.querySelector('[data-preset-apply]'), save: presetBar.querySelector('[data-preset-save]'),
        overwrite: presetBar.querySelector('[data-preset-overwrite]')};
    const presetState = {presets: [], token: '', ids: []};
    const presetEndpoint = presetBar.dataset.endpoint;
    const chosenPreset = () => presetState.presets.find(preset => preset.id === presetSelect.value) || null;
    const syncPresetButtons = () => {
        const preset = chosenPreset();
        presetButtons.apply.disabled = !preset;
        presetButtons.save.disabled = !presetState.token;
        presetButtons.overwrite.disabled = !preset || preset.built_in;
        presetNote.textContent = preset?.description || 'Presets hold the global switches, limits and context selections. Prompts, connectors and profiles stay as they are.';
    };
    const showPresets = (presets, keep) => {
        presetState.presets = Array.isArray(presets) ? presets : [];
        presetSelect.replaceChildren(h('option', {value: '', text: presetState.presets.length ? 'Choose a preset…' : 'No presets yet'}),
            ...presetState.presets.map(preset => h('option', {value: preset.id, text: preset.name + (preset.built_in ? ' (built in)' : '')})));
        presetSelect.value = presetState.presets.some(preset => preset.id === keep) ? keep : '';
        presetSelect.disabled = false;
        syncPresetButtons();
    };
    // Other tabs can invalidate visibility. Only the guarded GET can grant it.
    let helpVersion = 0;
    const showHelp = (answer, version) => {
        if (version === helpVersion && !signal.aborted && answer.ok === true && answer.menu_help_authorized === true) {
            document.dispatchEvent(new Event('synth:menu-help'));
        }
    };
    const refreshHelp = async () => {
        const version = ++helpVersion;
        document.dispatchEvent(new Event('synth:menu-help-off'));
        try {
            showHelp(await api.json(presetEndpoint, {signal}), version);
        } catch { /* Optional help stays off. Keep the preset selection and drafts. */ }
    };
    let helpChannel;
    try {
        helpChannel = new BroadcastChannel('synth-menu-help:' + presetEndpoint);
        helpChannel.onmessage = refreshHelp;
        signal.addEventListener('abort', () => helpChannel.close(), {once: true});
    } catch { /* This tab can still refresh after its own saves. */ }
    const loadPresets = async () => {
        const version = helpVersion;
        try {
            const answer = await api.json(presetEndpoint, {signal});
            presetState.token = String(answer.csrf_token || '');
            presetState.ids = Array.isArray(answer.setting_ids) ? answer.setting_ids : [];
            showPresets(answer.presets, '');
            showHelp(answer, version);
        } catch (error) {
            if (error?.name !== 'AbortError') { presetSelect.replaceChildren(h('option', {value: '', text: 'Presets unavailable'})); presetNote.textContent = error.message || 'The presets could not be read.'; }
        }
    };
    presetSelect.addEventListener('change', syncPresetButtons);
    // The values shown (drafts included), in the shape the classic page sent.
    const snapshot = () => {
        const byKey = new Map(rows.map(row => [row.key, row]));
        const settings = {};
        for (const id of presetState.ids) {
            const row = byKey.get(id);
            if (!row || row.field) continue;
            const value = row.read();
            settings[id] = typeof value === 'boolean' ? value : String(value ?? '');
        }
        let context = {};
        try { context = JSON.parse(byKey.get(CONTEXT)?.read() || '{}'); } catch { context = {}; }
        return {settings, prompt_context_options: context};
    };
    const presetPost = body => api.json(presetEndpoint, {method: 'POST', body: {...body, csrf_token: presetState.token}, purpose: api.EDIT, signal});
    presetButtons.apply.addEventListener('click', async () => {
        const preset = chosenPreset();
        if (!preset) return;
        const drafts = dirtyRows().length ? ' Your unsaved changes are discarded.' : '';
        if (!window.confirm(`Apply "${preset.name}" to your global settings and reload the page?${drafts}`)) return;
        try {
            const answer = await presetPost({action: 'apply', preset_id: preset.id});
            release();
            toast(`Applied "${preset.name}" (${Number(answer.settings_updated) || 0} settings). Reloading…`);
            window.location.reload();
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The preset could not be applied.', {kind: 'error'});
        }
    });
    presetButtons.save.addEventListener('click', async () => {
        const name = (window.prompt('Name the new preset. It stores the values shown here, unsaved changes included; nothing is applied.') || '').trim();
        if (!name) return;
        try {
            const answer = await presetPost({action: 'save', name, ...snapshot()});
            showPresets(answer.presets, answer.preset?.id);
            toast(`Saved "${answer.preset?.name || name}". Active settings are unchanged.`);
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The preset could not be saved.', {kind: 'error'});
        }
    });
    presetButtons.overwrite.addEventListener('click', async () => {
        const preset = chosenPreset();
        if (!preset || preset.built_in) return;
        if (!window.confirm(`Replace "${preset.name}" with the values shown here? Active settings are unchanged.`)) return;
        try {
            const answer = await presetPost({action: 'overwrite', preset_id: preset.id, name: preset.name, ...snapshot()});
            showPresets(answer.presets, preset.id);
            toast(`Updated "${preset.name}".`);
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The preset could not be saved.', {kind: 'error'});
        }
    });

    return release;
});
