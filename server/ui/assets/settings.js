/**
 * Global Settings (templates/settings.twig): the declared general settings grouped by category. Reads
 * GET /api/v1/edit/config/_schema (types, options, global-only) and GET /api/v1/edit/config (values), plus the LLM
 * connectors for the connector choices. Common stars save separately. Every setting value is a draft until Save All, which sends one
 * PATCH /api/v1/edit/config/{key} {value, expected_revision} per changed setting ({purpose: SynthUi.api.EDIT}); the server validates each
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
// Reserve anchors against the entire layout before filtering unavailable or read-only keys.
const synthSettingsLayout = (() => {
    'use strict';
    const CONTEXT = 'PROMPT_CONTEXT_OPTIONS';

    const chances = new Map([
        ['RPG_COMMENTS_CHANCE', 'Shared event chance'],
        ['RPG_COMMENTS_COMPANION_CHANCE', 'After-fight comments'],
        ['RPG_COMMENTS_QUEST_CHANCE', 'Quest comments'],
    ]);

    // [category, [[card title, note, [setting or [setting, {min, max, values}]]]]]
    const LAYOUT = {
        'prompt-rechat': [
            ['Prompt', 'The roleplay rules every NPC follows.', ['PROMPT_HEAD', 'EMOTEMOODS',
                'COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'PROMPT_HEAD_MARKDOWN_ENABLED']],
            ['Rechat', 'How NPCs answer one another.', [
                ['RECHAT_MODE', {values: ['tight', 'conversational', 'group', 'random']}], 'ENFORCE_STRICT_RECHAT_RESPONSE']],
            ['Followers', 'The profile NPCs use while they travel with you.', ['FOLLOWER_PROFILE_ID']],
            ['Unprompted Speech', '0% turns a chance off. A specific chance can override a shared zero. Only enabled events qualify.', [...chances.keys(), 'RPG_COMMENTS_PARTY_CHANCE']],
        ],
        'global-connectors': [
            ['Single Model Mode', 'Share one generation at a time per endpoint and model. Unassigned text roles may use Standard and incur charges. Decisions keep their existing routes.', ['SINGLE_MODEL_MODE']],
            ['Decision Model', 'Enabled features use Small Background when the dedicated model is unavailable. Each call may incur charges.', [
                'DECISIONS_ENABLED', 'CORE_CONNECTOR_SMALL', 'CORE_CONNECTOR_DECISION', 'JEV_ACTIONS_ENABLED', ['JEV_ACTION_TIMEOUT_MS', {min: 50, max: 750}], 'JEV_ACTION_MIN_CONFIDENCE']],
            ['Two-Step Actions', 'Choose the model and time limit for two-step actions.', [
                'TWO_STEP_ACTIONS_ENABLED', 'CORE_CONNECTOR_TWO_STEP', ['TWO_STEP_ACTION_TIMEOUT_MS', {min: 500, max: 10000}]]],
            ['Background Tasks', 'Models for player text, diaries, memory and scene processing.', [
                'CORE_CONNECTOR_PLAYER', 'CORE_CONNECTOR_DIARY', 'CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM',
                'SCENE_CLASSIFIER_ENABLED', 'CORE_CONNECTOR_SCENECLASSIFIER', 'CORE_CONNECTOR_PROFILES', 'CORE_CONNECTOR_DIRECTOR']],
            ['Relationships', 'Manage relationship updates and retention.', [
                'RELATIONSHIP_SYSTEM_ENABLED', 'RELLLM_CONNECTOR', 'NEVER_CLEAR_RELATIONSHIP_DATA']],
            ['World Knowledge', 'Choose the model for custom world knowledge.', [
                'WORLDKNOWLEDGE_CUSTOM', 'CORE_CONNECTOR_WORLDKNOWLEDGE_CUSTOM']],
        ],
        'ai-memory': [
            ['Memory', 'Long-term memory search and summaries.', ['FEATURES@MEMORY_EMBEDDING@ENABLED', 'FEATURES@MEMORY_EMBEDDING@TXTAI_URL',
                'FEATURES@MEMORY_EMBEDDING@USE_TEXT2VEC', 'FEATURES@MEMORY_EMBEDDING@AUTO_CREATE_SUMMARY_INTERVAL']],
            ['Profiles & Biographies', 'Locking edited NPC profiles and filling in empty ones from play.', ['AUTO_LOCK_PROFILE',
                'AUTOFILL_CUSTOM_PROFILES', ['AUTOFILL_CUSTOM_PROFILES_TRIGGER', {min: 10, max: 100}], 'BIOGRAPHY_AUTOFILL_ENABLED',
                ['BIOGRAPHY_AUTOFILL_MIN_LINES', {min: 10, max: 100}], 'NPC_HYPNOSIS_ENABLED', 'NPC_MEETINGS_ENABLED', 'NPC_GO_TO_DISCOVERED', 'ACTION_USE_PIPVISION', 'CLEAN_CONTEXT_FOCUS_CHAT_HISTORY']],
        ],
        'context-knowledge': [
            ['Context', 'What NPCs are told about their surroundings on every turn.', ['GROUND_ITEMS_DESCRIPTIONS_ONLY',
                'INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'ITEM_AUTO_DESCRIPTIONS_ENABLED', ['ITEM_AUTO_DESCRIPTIONS_PER_HOUR', {min: 1, max: 120}],'HIDE_AMBIENT_COMBAT', 'POWER_AWARENESS_ENABLED', 'CONDITION_CONTEXT_ENABLED', 'NPC_PERCEPTION_ENABLED', 'PROMPT_TIMESTAMP',
                'NPC_DRUNK_ENABLED', ['NPC_DRUNK_DRINKS', {min: 1, max: 20}], ['NPC_DRUNK_WINDOW_HOURS', {min: 1, max: 24}], ['NPC_DRUNK_DURATION_HOURS', {min: 1, max: 24}], 'NPC_DRUNK_VOICE', 'NPC_DRUNK_STUMBLE']],
            ['Context Selections', 'The sections of the system prompt. Unticked sections are left out for every NPC.', [CONTEXT]],
        ],
        'lore': [
            ['World Knowledge', 'Commonwealth lore NPCs may know, matched to the conversation.', ['WORLDKNOWLEDGE_INFINIUM',
                ['WORLDKNOWLEDGE_AMOUNT', {values: ['1', '2', '3']}], ['WORLDKNOWLEDGE_RESULT_LIMIT', {values: ['1', '2', '3', '4', '5']}],
                'LOCATION_WORLDKNOWLEDGE', 'RACE_WORLDKNOWLEDGE', 'FACTION_WORLDKNOWLEDGE', 'WORLDKNOWLEDGE_EXTRACTOR_FALLBACK',
                ['WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS', {min: 250, max: 3000}]]],
            ['Dynamic Knowledge', 'Gameplay learning, daily scans and rumor judgment.', [
                'WORLDKNOWLEDGE_GAMEPLAY', 'WORLDKNOWLEDGE_RUMOR_SCANNER', 'WORLDKNOWLEDGE_RUMOR_JUDGE',
                ['WORLDKNOWLEDGE_RUMOR_SCAN_MAX_CHARS', {min: 1000, max: 20000}],
                ['WORLDKNOWLEDGE_RUMOR_SCAN_MAX_PER_DAY', {min: 1, max: 5}],
                ['WORLDKNOWLEDGE_GROUP_DEATHS_MIN', {min: 2, max: 50}],
                ['WORLDKNOWLEDGE_GROUP_DEATHS_WINDOW_HOURS', {min: 1, max: 168}]]],
            ['Rumor Lifetimes', 'How long rumors are told and retained, in game days.', [
                ['WORLDKNOWLEDGE_RUMOR_LIFETIME_MINOR', {min: 1, max: 365}],
                ['WORLDKNOWLEDGE_RUMOR_LIFETIME_NOTABLE', {min: 1, max: 365}],
                ['WORLDKNOWLEDGE_RUMOR_LIFETIME_MAJOR', {min: 1, max: 365}],
                ['WORLDKNOWLEDGE_RUMOR_LIFETIME_LEGENDARY', {min: 1, max: 365}],
                ['WORLDKNOWLEDGE_RUMOR_RETIRE_AFTER_DAYS', {min: 0, max: 365}]]],
        ],
        'world': [
            ['Filters & Blacklists', 'Places, items and event types NPCs never hear about. One value per comma.', ['LOCATION_BLACKLIST',
                'ITEM_BLACKLIST', 'SHORTER_NEARBY_ITEM_LIST', 'EVENT_TYPE_FILTER', 'WORLD_EVENTS_IGNORED']],
            ['Background Life', 'NPCs that live their own day while you are elsewhere. The roster is on the Background Life page.', [
                'BGL_ENABLED', 'BGL_MAP_REVEAL_ALL', 'BGL_AUTO_ENROLL', ['BGL_AUTO_ENROLL_MIN_LINES', {min: 3, max: 200}], ['BGL_ROSTER_MAX', {min: 1, max: 50}],
                ['BGL_TRACK_MINUTES', {min: 1, max: 60}]]],
            ['Activity & Letters', 'Background activity, letters and travel times.', ['BGL_LIFE_ENABLED', 'BGL_LIFE_LETTERS',
                ['BGL_LIFE_PERIOD_HOURS', {min: 2, max: 72}], ['BGL_LIFE_NPCS_PER_RUN', {min: 1, max: 10}],
                ['BGL_LIFE_CALLS_PER_HOUR', {min: 1, max: 120}], 'BGL_LIFE_CONNECTOR', ['BGL_LETTER_TRAVEL_HOURS', {min: 0, max: 72}],
                'BGL_LETTER_ROUTES']],
            ['Encounters & Trade', 'Conversations, encounters and trading limits.', ['BGL_ENCOUNTERS', 'BGL_CONVERSATIONS', ['BGL_CONVERSATIONS_PER_DAY', {min: 1, max: 10}], 'BGL_DRIVE', 'BGL_ECONOMY',
                ['BGL_CAPS_MAX', {min: 100, max: 20000}], ['BGL_TRADES_PER_DAY', {min: 1, max: 10}],
                ['BGL_TRADE_MAX_CAPS', {min: 10, max: 2000}], ['BGL_TRADE_BUDGET_CAPS', {min: 100, max: 20000}],
                ['BGL_SUSPEND_NET_CAPS', {min: 50, max: 20000}]]],
        ],
    };
    // Keep the original Memory and Lore URLs pointing to their cards in the combined categories.
    const merged = new Map([['ai-memory', 'context-knowledge'], ['lore', 'world']]);
    const destinations = new Map();
    const ids = new Set();
    for (const [tab, cards] of Object.entries(LAYOUT)) {
        const category = merged.get(tab) || tab;
        for (const [section, , entries] of cards) {
            for (const entry of entries) {
                const key = Array.isArray(entry) ? entry[0] : entry;
                const base = 'setting-global-' + key.replace(/[^A-Za-z0-9_-]/g, '-');
                let id = base;
                for (let n = 2; ids.has(id); n++) id = base + '-' + n;
                ids.add(id);
                const aliases = key === 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT' ? 'scene summaries (compact story)' : '';
                destinations.set(key, {key, category, section, id, aliases});
            }
        }
    }
    // Format display labels only. Keep raw keys intact when no label is available.
    const labelFor = (key, labels) => {
        if (key === 'BGL_MAP_REVEAL_ALL') return 'Reveal All Map Locations';
        const label = chances.get(key) || labels[key];
        return typeof label === 'string' && label && label !== key ? label.replace(/(^|[\s(/-])(?!ms\b)[a-z]/g, word => word.toUpperCase()) : key;
    };

    // Older templates supply no metadata. Keep the editor and the existing catalog link independent.
    const source = document.currentScript?.dataset.settingLabels;
    if (source) {
        let labels;
        try { labels = JSON.parse(source); } catch { labels = null; }
        if (labels && typeof labels === 'object' && !Array.isArray(labels)) {
            SynthUi.settingDestinations = [...destinations.values()]
                .filter(({key}) => Object.hasOwn(labels, key) && typeof labels[key] === 'string')
                .map(item => ({...item, label: labelFor(item.key, labels)}));
        }
    }
    return {LAYOUT, merged, CONTEXT, destinations, labelFor, chances};
})();

SynthUi.page('settings', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const labels = JSON.parse(root.dataset.labels || '{}');
    const {LAYOUT, merged, CONTEXT, destinations, labelFor, chances} = synthSettingsLayout;
    const contextOptions = JSON.parse(root.dataset.contextOptions || '{}');
    const MORE = new Set([
        'JEV_ACTION_TIMEOUT_MS', 'JEV_ACTION_MIN_CONFIDENCE', 'TWO_STEP_ACTION_TIMEOUT_MS',
        'WORLDKNOWLEDGE_EXTRACTOR_TIMEOUT_MS', 'BGL_AUTO_ENROLL_MIN_LINES', 'BGL_ROSTER_MAX', 'BGL_TRACK_MINUTES',
        'BGL_LIFE_PERIOD_HOURS', 'BGL_LIFE_NPCS_PER_RUN', 'BGL_LIFE_CALLS_PER_HOUR', 'BGL_LETTER_TRAVEL_HOURS',
        'BGL_CAPS_MAX', 'BGL_TRADES_PER_DAY', 'BGL_TRADE_MAX_CAPS', 'BGL_TRADE_BUDGET_CAPS', 'BGL_SUSPEND_NET_CAPS',
    ]);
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
    const styleDialogFrame = (dlg, closeHandler, readOnly = false) => {
        if (!dlg) return;
        dlg.querySelector('.st-dialog-head')?.classList.add('synth-dialog-head');
        const closeBtn = dlg.querySelector('.st-dialog-head [data-close]');
        if (closeBtn) {
            closeBtn.classList.add('synth-dialog-close');
            closeBtn.textContent = '×';
            closeBtn.setAttribute('aria-label', 'Close');
        }
        dlg.querySelector('.st-dialog-actions')?.classList.add('synth-dialog-foot');
        if (readOnly && !dlg.querySelector('.synth-dialog-foot')) {
            const footClose = h('button', {type: 'button', text: 'Close'});
            footClose.addEventListener('click', closeHandler);
            dlg.append(h('div', {class: 'synth-dialog-foot'}, footClose));
        }
    };
    styleDialogFrame(pickDialog, () => pickDialog.close());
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
    styleDialogFrame(globalDialog, () => globalDialog.close(), true);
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

    const allTabs = [...document.querySelectorAll('.synth-settings-nav [data-settings-section]')];
    const links = [...document.querySelectorAll('[data-settings-section]')];
    const panelsBox = $('[data-panels]');
    const saveAll = $('[data-save-all]');
    const discard = $('[data-discard]');
    const statusLine = $('[data-status]');
    let tabs = [];
    const rows = [];
    // Only the opening read and confirmed PATCHes advance the displayed settings baseline.
    const revisions = new Map();
    const validRevision = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
    const reloadHint = 'Copy any drafts, then reload Global Settings to get current versions.';
    let configVersioned = false;
    let busy = false;
    let favoritePending = false;

    // A lost reply can mean the write committed. Keep the lock and drafts until reload.
    const unknownWrite = () => {
        status(statusLine, 'The server did not confirm the change. Copy any drafts, then reload to check what was saved before trying again.', 'error');
    };

    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
    const dirtyRows = () => rows.filter(row => !same(row.read(), row.saved));
    let updatePreview;
    const disclosures = [];
    const refresh = () => {
        const dirty = dirtyRows();
        // Show the inherited destination without changing the stored zero or marking the selector dirty.
        const single = rows.find(row => row.key === 'SINGLE_MODEL_MODE')?.read() === true;
        for (const row of rows) {
            if (!['CORE_CONNECTOR_SUMMARY', 'CORE_CONNECTOR_MEDIUMTERM', 'CORE_CONNECTOR_PROFILES', 'CORE_CONNECTOR_DIRECTOR'].includes(row.key)) continue;
            const empty = row.node.querySelector('select option[value="0"]');
            if (empty) empty.textContent = single ? 'Use Standard if available' : '— None —';
        }
        const missingRevision = dirty.some(row => !revisions.has(row.key));
        if (importButton && exportButton && review) {
            importButton.disabled = busy || choosing || !portable.size;
            exportButton.disabled = busy || !portable.size;
        }
        if (transferStatus && (busy || !dirty.length && transferStatus.dataset.staged)) {
            status(transferStatus, '');
            delete transferStatus.dataset.staged;
        }
        saveAll.disabled = busy || missingRevision || dirty.length === 0;
        if (!busy && missingRevision) status(statusLine, reloadHint, 'error');
        else if (statusLine.textContent === reloadHint) status(statusLine, '');
        // A cleared, previously absent number still needs an explicit reset before preset capture.
        discard.disabled = busy || (dirty.length === 0 && !rows.some(row => row.unsetNumber === false && row.saved === ''));
        saveAll.textContent = dirty.length ? `Save All (${dirty.length})` : 'Save All';
        for (const tab of tabs) {
            const count = dirty.filter(row => row.category === tab.dataset.tab).length;
            const badge = tab.querySelector('[data-count]');
            badge.hidden = count === 0;
            badge.textContent = count ? ' ' + count : '';
        }
        for (const row of rows) row.node.classList.toggle('is-dirty', !same(row.read(), row.saved));
        for (const {details, summary, editors: group} of disclosures) {
            const editors = group.filter(row => row.category !== 'common');
            details.hidden = !editors.length;
            const changed = editors.filter(row => row.node.classList.contains('is-dirty')).length;
            const invalid = editors.some(row => row.node.querySelector(':invalid, .st-row-error:not([hidden])'));
            summary.textContent = 'More Settings (' + editors.length + ')' + (changed ? ' · ' + changed + ' unsaved' : '') +
                (invalid ? ' · Check settings' : '');
            if (invalid || changed) details.open = true;
        }
        updatePreview?.();
    };
    const release = guard(() => busy || dirtyRows().length > 0);

    const frame = root.closest('.synth-page-frame');
    // Track the card under the sticky jump bar, including after a search or tab change.
    const syncSection = () => {
        const panel = panelsBox.querySelector('.st-panel:not([hidden])');
        const jumps = panel?.querySelector('nav.st-jumps');
        if (!jumps) return;
        const cards = panel.querySelectorAll('.st-card');
        const bounds = frame.getBoundingClientRect();
        const line = Math.max(jumps.getBoundingClientRect().bottom + 16, bounds.top + bounds.height * .35);
        let index = 0;
        if (frame.scrollTop > 0) {
            for (let i = 1; i < cards.length; i++) {
                if (cards[i].getBoundingClientRect().top <= line) index = i;
            }
            if (frame.scrollTop + frame.clientHeight >= frame.scrollHeight - 1) index = cards.length - 1;
        }
        const active = jumps.querySelector('[aria-current]');
        const selected = jumps.children[index];
        if (active !== selected) {
            active?.removeAttribute('aria-current');
            selected.setAttribute('aria-current', 'location');
        }
        // Reveal the chip without moving the editor or stealing keyboard focus.
        if (jumps.scrollWidth > jumps.clientWidth) {
            const chip = selected.getBoundingClientRect();
            const bar = jumps.getBoundingClientRect();
            if (chip.left < bar.left || chip.right > bar.right) {
                jumps.scrollLeft += chip.left - bar.left + (chip.width - bar.width) / 2;
            }
        }
    };
    frame.addEventListener('scroll', syncSection, {signal, passive: true});
    window.addEventListener('resize', syncSection, {signal});

    const activate = (key, focus = false, hash = '') => {
        if (!tabs.length) return;
        const requested = merged.get(key) || key || 'common';
        const known = tabs.some(tab => tab.dataset.tab === requested) ? requested :
            tabs.find(tab => tab.dataset.tab === 'prompt-rechat')?.dataset.tab || tabs[0].dataset.tab;
        for (const link of links) {
            const on = link.dataset.settingsSection === known;
            link.classList.toggle('active', on);
            if (on) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        }
        const current = tabs.find(tab => tab.dataset.tab === known);
        current.closest('.tab-group').classList.add('active');
        if (focus) current.focus();
        current.scrollIntoView({block: 'nearest', inline: 'nearest'});
        if (known === 'common') current.closest('.tab-groups').scrollLeft = 0;
        for (const panel of panelsBox.children) panel.hidden = panel.dataset.category !== known;
        if (known === 'context-knowledge') updatePreview?.();
        if (merged.has(key)) panelsBox.querySelector('[data-legacy="' + key + '"]')?.scrollIntoView({block: 'center'});
        else if (!hash) frame.scrollTop = 0;
        syncSection();
        const address = new URL(window.location.href);
        address.searchParams.set('settings_tab', merged.has(key) && requested === known ? key : known);
        if (hash || address.hash === '#search-settings' || address.hash.startsWith('#setting-global-')) address.hash = hash;
        history.replaceState(history.state, '', address);
    };
    // Index only rendered editors. Never include saved values, drafts or connector choices.
    const catalog = [];
    const reveal = item => {
        activate(item.category, false, item.id ? '#' + item.id : '');
        const details = item.node.closest('.st-more');
        if (details) details.open = true;
        const control = item.node.querySelector('input:enabled, select:enabled, textarea:enabled');
        control.focus({preventScroll: true});
        control.scrollIntoView({block: 'center'});
    };
    const followBookmark = () => {
        const item = catalog.find(entry => '#' + entry.id === location.hash);
        if (item) reveal(item);
        else activate(new URLSearchParams(location.search).get('settings_tab'));
    };
    // The inline finder shares the editor catalog with the navigation dialog.
    const bindFinder = box => {
        const field = box.querySelector('input');
        const list = box.querySelector('[role=listbox]');
        let matches = [];
        let active = -1;
        const close = () => {
            field.value = '';
            field.setAttribute('aria-expanded', 'false');
            field.removeAttribute('aria-activedescendant');
            list.hidden = true;
            box.querySelector('[role=status]').textContent = '';
        };
        list.addEventListener('mousedown', event => event.preventDefault());
        box.addEventListener('focusout', event => {
            if (!box.contains(event.relatedTarget)) close();
        });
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
            if (!field.value.trim()) return close();
            field.setAttribute('aria-expanded', 'true');
            list.hidden = false;
            const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
            matches = catalog.filter(item => terms.every(term => item.text.includes(term)));
            field.removeAttribute('aria-activedescendant');
            active = -1;
            list.replaceChildren(...matches.map((item, index) => {
                const address = new URL(location.href);
                address.searchParams.set('settings_tab', item.category);
                address.hash = item.id;
                return h('a', {id: list.id + '-' + index, href: address.href, role: 'option', tabindex: -1, 'data-index': index},
                    h('strong', {text: item.label}), h('span', {class: 'synth-muted', text: item.where}));
            }));
            box.querySelector('[role=status]').textContent = matches.length
                ? matches.length + ' found. Use ↑ and ↓ to choose, Enter to open.' : 'No matching settings.';
            highlight(0);
        };
        field.addEventListener('input', findSettings);
        field.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (list.hidden) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                close();
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
            } else if (event.key === 'Enter' && matches[active]) {
                event.preventDefault();
                close();
                reveal(matches[active]);
            }
        });
        list.addEventListener('click', event => {
            const option = event.target.closest('[role=option]');
            if (!option || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
            event.preventDefault();
            close();
            reveal(matches[Number(option.dataset.index)]);
        });
    };
    bindFinder($('[data-find]'));
    // Only the physical general row is known. Never position a slider at a guessed fallback.
    // Keep a damaged baseline distinct from both zero and Inherit, including after Discard.
    const invalidSaved = {invalid: true};
    const validChance = item => item?.source === 'default' ? item.value === null && !Object.hasOwn(item, 'invalid_saved')
        : item?.source === 'global' && (!Object.hasOwn(item, 'invalid_saved') || item.invalid_saved === true)
            && Number.isInteger(item.value) && item.value >= 0 && item.value <= 100;
    const chanceControl = (key, id, label) => {
        const fallback = key === 'RPG_COMMENTS_CHANCE' ? 'Local configuration' : 'Shared chance';
        const number = h('input', {id, type: 'text', inputmode: 'numeric', style: 'width:5rem;min-height:30px;padding:4px;margin:0', 'aria-describedby': id + '-state'});
        const slider = h('input', {type: 'range', min: 0, max: 100, step: 1, 'aria-label': label, style: 'flex:1;min-width:5rem;height:22px'});
        const state = h('span', {id: id + '-state', class: 'st-help'});
        const inherit = h('button', {type: 'button', class: 'btn-sm', text: 'Inherit', 'aria-label': label + ' · Inherit from ' + fallback});
        const frequency = n => n === 0 ? 'Never' : n <= 3 ? 'Very rare' : n <= 15 ? 'Rare'
            : n <= 35 ? 'Sometimes' : n <= 70 ? 'Often' : n < 100 ? 'Very often' : 'Always';
        // Empty typing is an unfinished draft. Only Inherit requests deletion.
        let value;
        const read = () => value;
        const check = () => typeof value === 'string' ? 'Enter a whole percentage from 0 to 100 or choose Inherit.' : '';
        const paint = () => {
            slider.hidden = typeof value !== 'number';
            slider.disabled = slider.hidden;
            inherit.disabled = value === null;
            state.textContent = value === invalidSaved ? 'Invalid saved value. Enter a percentage or choose Inherit.'
                : value === null ? 'Inherited · ' + fallback : check() || frequency(value);
            if (!slider.hidden) {
                slider.value = number.value;
                slider.setAttribute('aria-valuetext', number.value + '%');
            }
        };
        const write = next => {
            value = next;
            number.value = next === invalidSaved ? '' : next ?? '';
            paint();
        };
        number.addEventListener('input', () => {
            const raw = number.value;
            value = /^(?:0|[1-9][0-9]?|100)$/.test(raw) ? Number(raw) : raw;
            paint();
        });
        slider.addEventListener('input', () => write(slider.valueAsNumber));
        inherit.addEventListener('click', () => { write(null); refresh(); number.focus(); });
        const ticks = [0, 5, 25, 50, 100].map(n => {
            const name = label + ' · ' + n + '%';
            const button = h('button', {type: 'button', class: 'st-chance-tick', text: frequency(n), title: name, 'aria-label': name});
            button.addEventListener('click', () => { write(n); refresh(); });
            return button;
        });
        const style = 'display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px';
        const control = h('div', {class: 'st-chance'}, h('div', {style: style + ';justify-content:flex-start'}, slider, number, '%'),
            h('div', {style}, state, inherit), h('div', {style}, ticks));
        return {control, read, write, check, wide: true};
    };

    // One control for a declared setting. Returns {control, read, write}; read() gives the value Save All sends.
    const controlFor = (definition, extra, id, connectors, profiles) => {
        const type = String(definition.type || 'string');
        const disabled = definition.readonly === true;
        if (type === 'boolean') {
            const box = h('input', {type: 'checkbox', id, disabled});
            return {control: h('label', {class: 'st-switch'}, box, h('span', {text: 'On'})), read: () => box.checked,
                write: value => { box.checked = value === true || value === 'true' || value === 1 || value === '1'; }};
        }
        const values = extra.values || (Array.isArray(definition.options) ? definition.options.map(String) : null);
        // A list setting: one tick per allowed value; read() gives the ticked values in the declared order.
        if (type === 'selectmultiple' && values) {
            const boxes = values.map(value => h('input', {type: 'checkbox', value, disabled}));
            const control = h('div', {id, class: 'st-context-group'},
                ...boxes.map(box => h('label', {class: 'st-context-option'}, box, h('code', {text: box.value}))));
            return {control, wide: true, read: () => boxes.filter(box => box.checked).map(box => box.value), write: value => {
                let list = value;
                try { list = typeof value === 'string' && value.trim() ? JSON.parse(value) : value; } catch { list = []; }
                const on = Array.isArray(list) ? list.map(String) : [];
                for (const box of boxes) box.checked = on.includes(box.value);
            }};
        }
        if (type.startsWith('foreign:') || values) {
            const choices = type.startsWith('foreign:core_profiles:')
                ? [['0', '— None —'], ...profiles.map(item => [String(item.id), item.label || 'Profile #' + item.id])]
                : type.startsWith('foreign:')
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
            const min = extra.min ?? definition.min ?? definition.minimum;
            const max = extra.max ?? definition.max ?? definition.maximum;
            const input = h('input', {type: 'number', id, disabled, step: type === 'integer' ? '1' : 'any', min, max, inputmode: 'decimal'});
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
            stored ??= {};
            for (const [bucket, list] of Object.entries(boxes)) {
                // An absent bucket inherits defaults. A present invalid selection must not enable nearby details.
                const value = stored[bucket];
                let on = Array.isArray(value) ? value : (defaults[bucket] || []);
                if ((bucket === 'enabled_sections' || bucket === 'enabled_nearby_actor_subsections')
                    && Object.hasOwn(stored, bucket)) {
                    on = value && typeof value === 'object' ? Object.values(value) : [];
                }
                for (const box of list) box.checked = on.includes(box.value);
            }
        };
        return {control: h('div', {class: 'st-context', id}, ...groups), read, write, wide: true};
    };

    const favoritesUrl = url.root('/settings/favorites');
    const favoriteSignal = () => AbortSignal.any ? AbortSignal.any([signal, AbortSignal.timeout(10000)]) : signal;
    const validFavorites = data => data?.ok === true && typeof data.revision === 'string' &&
        /^[a-f0-9]{64}$/.test(data.revision) && Array.isArray(data.favorites) && data.favorites.length <= 60 &&
        data.favorites.every(key => typeof key === 'string' && /^[A-Z][A-Z0-9_]*(?:@[A-Z][A-Z0-9_]*)*$/.test(key)) &&
        new Set(data.favorites).size === data.favorites.length && data.favorites.join(',').length <= 3840;

    // Move the original editors so search, validation and Save All follow the same drafts.
    const mountCommon = (common, saved, byKey) => {
        const list = h('div', {class: 'st-rows'});
        const empty = h('p', {class: 'st-note', text: 'No starred settings yet.'});
        common.querySelector('.st-note').textContent = 'Star a setting on any tab to add it here. Unstar it to put it back.';
        common.querySelector('.st-jumps').replaceWith(empty, list);
        const notice = h('p', {class: 'synth-status', role: 'status', hidden: true});
        panelsBox.before(notice);
        const homes = new Map();
        const place = () => {
            for (const [key, {row, marker, category, where, star}] of homes) {
                const on = saved.favorites.includes(key);
                if (!on && row.category === 'common') marker.after(row.node);
                row.category = on ? 'common' : category;
                row.where = on ? 'Common' : where;
                star.textContent = on ? '★' : '☆';
                star.title = on ? 'Remove from Common' : 'Add to Common';
                star.setAttribute('aria-pressed', String(on));
            }
            let index = 0;
            for (const key of saved.favorites) {
                const home = homes.get(key);
                if (!home) continue;
                const next = list.children[index++];
                if (next !== home.row.node) list.insertBefore(home.row.node, next || null);
            }
            empty.hidden = index > 0;
            refresh();
        };

        // A lost acknowledgement may have committed. Read once and never replay the click.
        const toggle = async (key, star) => {
            if (favoritePending || panelsBox.inert || star.disabled || signal.aborted) return;
            favoritePending = true;
            syncPresetButtons();
            notice.hidden = true;
            const favorite = !saved.favorites.includes(key);
            const expected = saved.revision;
            const next = favorite ? [...saved.favorites, key] : saved.favorites.filter(item => item !== key);
            const focused = document.activeElement === star;
            for (const home of homes.values()) home.star.disabled = true;
            let locked = false;
            try {
                const result = await api.json(favoritesUrl, {method: 'POST', purpose: api.EDIT, signal: favoriteSignal(),
                    body: {expected, key, favorite}});
                if (!validFavorites(result) || result.revision === expected || !same(result.favorites, next)) throw new Error();
                saved = result;
            } catch (error) {
                if (signal.aborted) return;
                let message = 'Common could not be updated. Reload Settings before trying again.';
                locked = true;
                if (error.status === 403) message = 'You do not have permission to change Common.';
                else if (error.status === 400) {
                    locked = false;
                    message = 'This change was refused. Check the setting and the 60-star limit.';
                } else if (error.status !== 404) {
                    const latest = await api.json(favoritesUrl, {signal: favoriteSignal()}).catch(() => null);
                    if (validFavorites(latest)) {
                        saved = latest;
                        locked = false;
                        message = 'Common was refreshed. Check your stars before trying again.';
                    }
                }
                notice.hidden = false;
                status(notice, message, 'error');
            }
            if (signal.aborted) return;
            place();
            favoritePending = false;
            syncPresetButtons();
            for (const home of homes.values()) home.star.disabled = locked;
            if (focused && document.activeElement === document.body) {
                if (!locked && star.getClientRects().length) star.focus();
                else tabs.find(tab => tab.hasAttribute('aria-current'))?.focus();
            }
        };
        for (const row of catalog) {
            // Optional comment rows are outside the server's favorites catalog.
            if (chances.has(row.key) || byKey[row.key].readonly !== false) continue;
            const marker = document.createComment('home');
            row.node.before(marker);
            const star = h('button', {type: 'button', class: 'btn-sm', 'data-favorite': '',
                'aria-label': 'Show ' + row.label + ' on the Common tab'});
            star.addEventListener('click', () => toggle(row.key, star));
            row.node.querySelector('.st-row-head').prepend(star);
            homes.set(row.key, {row, marker, category: row.category, where: row.where, star});
        }
        place();
    };

    // Only fixed choices, switches and bounded integers. Never infer portability from presets or schema alone.
    const portable = new Map();
    const switches = new Set([
        'COMPACT_NPC_CONTEXT_HISTORY', 'SHORT_TERM_MEMORY_IN_COMPACT_CHAT', 'PROMPT_HEAD_MARKDOWN_ENABLED',
        'ENFORCE_STRICT_RECHAT_RESPONSE', 'GROUND_ITEMS_DESCRIPTIONS_ONLY', 'INVENTORY_ITEMS_DESCRIPTIONS_ONLY',
        'HIDE_AMBIENT_COMBAT', 'PROMPT_TIMESTAMP', 'SHORTER_NEARBY_ITEM_LIST',
    ]);
    const accepts = (key, type, options, extra, definition = {}) => {
        if (switches.has(key) && type === 'boolean') return value => typeof value === 'boolean';
        if (['RECHAT_MODE', 'WORLDKNOWLEDGE_AMOUNT'].includes(key) && type === 'select' && Array.isArray(options)) {
            return value => extra.values.includes(value) && options.includes(value);
        }
        if (key === 'WORLDKNOWLEDGE_RESULT_LIMIT' && type === 'integer') {
            return value => Number.isInteger(value) && extra.values.includes(String(value));
        }
        if (key === 'BGL_LETTER_TRAVEL_HOURS' && type === 'integer') {
            const lo = extra.min ?? definition.min ?? definition.minimum;
            const hi = extra.max ?? definition.max ?? definition.maximum;
            return value => Number.isInteger(value) && (lo == null || value >= lo) && (hi == null || value <= hi);
        }
    };

    const exportButton = $('[data-export-globals]');
    const importButton = $('[data-import-globals]');
    const transferStatus = $('[data-transfer-status]');
    const review = $('[data-review-globals]');
    const envelope = {format: 'SYNTH-settings', version: 1, scope: 'globals'};
    let choosing = false;
    let pending = null;

    exportButton?.addEventListener('click', () => {
        if (busy || signal.aborted) return;
        const data = {};
        for (const [key, {row, valid}] of portable) {
            if (valid(row.saved)) data[key] = row.saved;
        }
        if (!Object.keys(data).length) return status(transferStatus, 'No portable saved values available.', 'error');
        const link = h('a', {download: 'SYNTH_Global_Settings.json'});
        link.href = URL.createObjectURL(new Blob([JSON.stringify({...envelope, data}, null, 2)], {type: 'application/json'}));
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 30000);
        status(transferStatus, 'Exported portable saved settings. Drafts, prompts and connections were excluded.');
    });

    // Check again after file selection, asynchronous reading and explicit review.
    const mayImport = () => {
        if (signal.aborted || busy) return false;
        if (!dirtyRows().length) return true;
        status(transferStatus, 'Save or discard your changes before importing.', 'error');
        return false;
    };
    importButton?.addEventListener('click', () => {
        if (!mayImport() || choosing || review.open) return;
        const picker = h('input', {type: 'file', accept: '.json,application/json'});
        const baseline = new Map(revisions);
        picker.addEventListener('change', async () => {
            const file = picker.files[0];
            if (!file || !mayImport()) return;
            choosing = true;
            refresh();
            try {
                if (file.size > 512 * 1024) throw new Error();
                const bytes = await file.arrayBuffer();
                if (!mayImport()) return;
                if (rows.some(row => baseline.get(row.key) !== revisions.get(row.key))) {
                    return status(transferStatus, 'Settings changed. Choose the file again.', 'error');
                }
                const parsed = JSON.parse(new TextDecoder('utf-8', {fatal: true}).decode(bytes));
                const data = parsed?.data;
                if (!data || typeof data !== 'object' || Array.isArray(data) ||
                    Object.entries(envelope).some(([key, value]) => parsed[key] !== value)) throw new Error();
                const changes = [];
                const skipped = [];
                for (const [key, value] of Object.entries(data)) {
                    const entry = portable.get(key);
                    if (!entry) { skipped.push(key.slice(0, 64)); continue; }
                    const {row, valid} = entry;
                    if (!valid(value) || !valid(row.saved)) {
                        return status(transferStatus, 'Invalid setting: ' + row.label + '. Nothing imported.', 'error');
                    }
                    if (!same(row.saved, value)) changes.push({row, value});
                }
                const note = skipped.length ? ' Skipped ' + skipped.length + ': ' + skipped.slice(0, 5).join(', ') +
                    (skipped.length > 5 ? '…' : '') : '';
                if (!changes.length) return status(transferStatus, 'No portable changes.' + note);
                status(transferStatus, '');
                $('[data-transfer-summary]').textContent = file.name + ' · ' + changes.length +
                    (changes.length === 1 ? ' change.' : ' changes.') + note;
                $('[data-transfer-list]').replaceChildren(...changes.map(({row, value}) =>
                    h('li', {text: row.label + ': ' + row.saved + ' → ' + value})));
                pending = changes;
                review.showModal();
            } catch {
                status(transferStatus, 'Choose a valid SYNTH Global Settings v1 JSON file up to 512 KiB.', 'error');
            } finally {
                choosing = false;
                refresh();
            }
        }, {once: true});
        picker.click();
    });
    styleDialogFrame(review, () => review.close());
    review?.addEventListener('close', () => {
        if (review.open || signal.aborted) return;
        const target = pending || saveAll.disabled ? importButton : saveAll;
        pending = null;
        target.focus();
    });
    $('[data-stage-globals]')?.addEventListener('click', () => {
        review.close();
        if (!pending || !mayImport()) return;
        for (const {row, value} of pending) row.write(value);
        pending = null;
        refresh();
        transferStatus.dataset.staged = 'true';
        status(transferStatus, 'Changes staged. Use Save All to save them or Discard to undo.');
    });

    // vrOff: settings the connected Fallout 4 VR game cannot use; empty unless VR is the connected lane.
    const render = (definitions, values, connectors, favorites, profiles, vrOff) => {
        const byKey = Object.fromEntries(definitions.map(definition => [definition.key, definition]));
        const valueOf = Object.fromEntries(values.map(item => [item.key, item]));
        const shortcuts = h('div', {class: 'st-jumps'});
        const common = h('section', {class: 'st-panel', 'data-category': 'common', 'aria-labelledby': 'st-tab-common', hidden: true},
            h('div', {class: 'synth-card st-card'}, h('h2', {text: 'Common Settings'}),
                h('p', {class: 'st-note', text: 'Jump to a setting in its category.'}), shortcuts));
        panelsBox.append(common);
        for (const [category, cards] of Object.entries(LAYOUT)) {
            if (merged.has(category)) continue;
            const extra = [...merged].find(([, parent]) => parent === category)?.[0];
            const tab = allTabs.find(item => item.dataset.tab === category);
            const panel = h('div', {class: 'st-panel', id: 'st-panel-' + category, role: 'region', 'aria-labelledby': tab.id, 'data-category': category, hidden: true});
            for (const section of cards.concat(LAYOUT[extra] || [])) {
                const [title, note, keys] = section;
                const start = catalog.length;
                const list = h('div', {class: 'st-rows'});
                const editors = [];
                for (const entry of keys) {
                    const [key, extra] = Array.isArray(entry) ? entry : [entry, {}];
                    const definition = byKey[key];
                    if (!definition) continue;
                    const {id, aliases} = destinations.get(key);
                    const label = labelFor(key, labels);
                    const chance = chances.has(key);
                    if (chance && (!configVersioned || definition.type !== 'integer' || definition.readonly !== false
                        || definition.default !== null || definition.global_only !== false || !validChance(valueOf[key])
                        || !validRevision(valueOf[key].revision))) continue;
                    const made = chance ? chanceControl(key, id, label) : key === CONTEXT ? contextControl(id, definition.readonly === true) : controlFor(definition, extra, id, connectors, profiles);
                    if (PICKERS.includes(key)) made.control = h('div', {class: 'st-pick-field'}, made.control, pickButton(key, made));
                    const scope = definition.global_only ? 'Global only' : 'Profiles can override';
                    const node = h('div', {class: 'st-row' + (made.wide || definition.type === 'longstring' ? ' is-wide' : ''), 'data-key': key},
                        h('div', {class: 'st-row-head'},
                            h('label', {for: id, class: 'st-label', text: label}),
                            h('span', {class: 'st-tag' + (definition.global_only ? ' is-global' : ''), text: scope,
                                title: definition.global_only ? 'Profile and NPC overrides do not apply to this setting.'
                                    : 'A profile or an NPC may replace this value; clearing its override inherits it again.'})),
                        made.control,
                        definition.description ? h('p', {class: 'st-help', text: definition.description.replace(/<[^>]*>/g, ' ')}) : '',
                        h('p', {class: 'st-row-error', role: 'alert', hidden: true}));
                    const item = valueOf[key];
                    made.write(chance && item.invalid_saved ? invalidSaved : item?.value ?? definition.default);
                    // Lock after write, which re-enables a chance control's parts. Out of search, Common and import; flat keeps the value.
                    if (vrOff.has(key)) {
                        for (const control of node.querySelectorAll('input, select, textarea, button')) control.disabled = true;
                        node.classList.add('is-vr-unavailable');
                        node.querySelector('.st-row-head').append(h('span', {class: 'st-tag', text: 'Flat Only',
                            title: 'Fallout 4 VR is connected and cannot use this feature.'}));
                    }
                    if (configVersioned && validRevision(item?.revision) && Object.hasOwn(item, 'value')) {
                        revisions.set(key, item.revision);
                    }
                    const row = {key, category, node, foreign: definition.type?.startsWith('foreign:'), read: made.read, write: made.write, check: made.check || (() => ''), saved: made.read()};
                    // A null default has no preset value. After input, even an empty or incomplete number must face validation.
                    if (made.control.type === 'number' && revisions.has(key) && item.source === 'default' && item.value === null) {
                        row.unsetNumber = true;
                        made.control.addEventListener('input', () => { row.unsetNumber = false; });
                    }
                    rows.push(row);
                    if (!definition.readonly && node.querySelector('input:enabled, select:enabled, textarea:enabled')) {
                        const valid = accepts(key, definition.type, definition.options, extra, definition);
                        // Unset switches have a null server default and display as off.
                        if (valid && revisions.has(key) && definition.global_only === true &&
                            (same(item.value, row.saved) || (item.value === null && definition.type === 'boolean'))) {
                            portable.set(key, {row, valid});
                        }
                        const where = tab.querySelector('.tab-label').textContent + ' › ' + title;
                        const text = [label, key, where, aliases, node.querySelector('.st-help')?.textContent].join(' ').toLowerCase();
                        catalog.push(Object.assign(row, {id, label, where, text}));
                    }
                    if (MORE.has(key)) editors.push(row);
                    else list.append(node);
                }
                if (!list.children.length && !editors.length) continue;
                const card = h('section', {class: 'synth-card st-card'}, h('h2', {text: title}), h('p', {class: 'synth-muted st-note', text: note}), list);
                if (editors.length && list.children.length) {
                    const summary = h('summary');
                    const details = h('details', {class: 'st-more'}, summary, h('div', {class: 'st-rows'}, editors.map(row => row.node)));
                    disclosures.push({details, summary, editors});
                    card.append(details);
                } else {
                    list.append(...editors.map(row => row.node));
                }
                if (!cards.includes(section)) card.dataset.legacy = extra;
                if (catalog.length > start) {
                    const item = catalog[start];
                    const shortcut = h('button', {type: 'button', text: item.label});
                    shortcut.addEventListener('click', () => reveal(item));
                    shortcuts.append(shortcut);
                }
                panel.append(card);
            }
            if (category === 'context-knowledge') {
                updatePreview = SynthUi.settingsPreview(panel, rows, contextOptions.catalog || {}, BUCKETS, ctx);
            }
            const headings = panel.querySelectorAll('.st-card > h2');
            if (headings.length > 1) {
                const jumps = h('nav', {class: 'st-jumps', 'aria-label': 'Jump to section'}, 'Jump to');
                for (const heading of headings) {
                    heading.tabIndex = -1;
                    const jump = h('button', {type: 'button', text: heading.textContent});
                    if (heading === headings[0]) jump.setAttribute('aria-current', 'location');
                    jump.addEventListener('click', () => {
                        jumps.querySelector('[aria-current]')?.removeAttribute('aria-current');
                        jump.setAttribute('aria-current', 'location');
                        heading.focus({preventScroll: true});
                        frame.scrollTop += heading.parentElement.getBoundingClientRect().top -
                            frame.getBoundingClientRect().top - jumps.offsetHeight - 8;
                    });
                    jumps.append(jump);
                }
                const top = h('button', {type: 'button', text: '↑ Top'});
                top.addEventListener('click', () => {
                    frame.scrollTop = 0;
                    syncSection();
                    $('#st-find-input').focus({preventScroll: true});
                });
                jumps.append(top);
                panel.prepend(jumps);
            }
            tab.hidden = !panel.children.length;
            for (const link of links) if (link.dataset.settingsSection === category) link.hidden = tab.hidden;
            if (!tab.hidden) panelsBox.append(panel);
        }
        const hasCommon = validFavorites(favorites) && allTabs.some(tab => tab.dataset.tab === 'common');
        if (hasCommon) mountCommon(common, favorites, byKey);
        panelsBox.addEventListener('input', refresh);
        panelsBox.addEventListener('change', refresh);
        for (const link of links) {
            if (link.dataset.settingsSection === 'common') link.hidden = !hasCommon && !shortcuts.children.length;
            link.addEventListener('click', event => {
                if (event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                activate(link.dataset.settingsSection);
            }, {signal});
        }
        tabs = allTabs.filter(tab => !tab.hidden);
        if (!tabs.length) status(statusLine, 'No settings are available.', 'error');
        tabs.forEach((tab, index) => {
            tab.addEventListener('keydown', event => {
                const step = {ArrowRight: 1, ArrowLeft: -1}[event.key];
                if (!step) return;
                event.preventDefault();
                activate(tabs[(index + step + tabs.length) % tabs.length].dataset.tab, true);
            });
        });
        SynthUi.settingsSearch?.attach(catalog, reveal);
        $('#st-find-input').disabled = !catalog.length;
        const searchRequested = location.hash === '#search-settings';
        followBookmark();
        if (searchRequested && catalog.length) SynthUi.settingsSearch?.open();
        window.addEventListener('hashchange', followBookmark, {signal});
        refresh();
    };

    saveAll.addEventListener('click', async () => {
        const dirty = dirtyRows();
        if (busy || !dirty.length || dirty.some(row => !revisions.has(row.key))) return;
        const invalid = dirty.filter(row => {
            const problem = row.check();
            const error = row.node.querySelector('.st-row-error');
            error.textContent = problem;
            error.hidden = problem === '';
            return problem !== '';
        });
        if (invalid.length) {
            status(statusLine, 'Nothing was saved. Fix the marked setting' + (invalid.length === 1 ? '' : 's') + ' first.', 'error');
            refresh();
            reveal(invalid[0]);
            return;
        }
        // Keep the validated batch stable while earlier requests are in flight.
        const submitted = new Map(dirty.map(row => [row, row.read()]));
        busy = true;
        syncPresetButtons();
        updatePreview?.invalidate?.();
        refresh();
        status(statusLine, `Saving ${dirty.length} setting${dirty.length === 1 ? '' : 's'}…`);
        let failed = 0;
        for (const row of dirty) {
            const error = row.node.querySelector('.st-row-error');
            const value = submitted.get(row);
            try {
                const chance = chances.has(row.key);
                const payload = chance && value === null ? {clear: true} : value;
                const answer = await api.json(url.edit('/config/' + encodeURIComponent(row.key)) + (chance ? '?scope=general' : ''), {
                    method: 'PATCH', body: {value: payload, expected_revision: revisions.get(row.key)}, purpose: api.EDIT, signal,
                });
                if (answer.ok !== true || answer.revision_version !== 1 || answer.item?.key !== row.key
                    || (chance && (Object.keys(answer).length !== 3 || !validChance(answer.item) || answer.item.invalid_saved))
                    || !same(answer.item.value, row.foreign ? String(value) : value)
                    || answer.item.revision === revisions.get(row.key)
                    || !validRevision(answer.item.revision) || !Object.hasOwn(answer.item, 'value')) {
                    throw new Error();
                }
                if (signal.aborted) return;
                revisions.set(row.key, answer.item.revision);
                row.saved = answer.item.value;
                if (same(row.read(), value)) {
                    row.write(row.saved);
                    row.saved = row.read();
                }
                error.hidden = true;
            } catch (problem) {
                if (signal.aborted) return;
                if (problem.unknown !== false) {
                    error.textContent = 'Save unconfirmed. The batch stopped here.';
                    error.hidden = false;
                    refresh();
                    unknownWrite();
                    reveal(row);
                    return;
                }
                failed += 1;
                // Keep a stale draft visible, but never resubmit it against a newer baseline.
                if (chances.has(row.key) && problem.status === 409) {
                    revisions.delete(row.key);
                    error.textContent = reloadHint;
                } else {
                    error.textContent = problem.message;
                }
                error.hidden = false;
            }
        }
        busy = false;
        syncPresetButtons();
        refresh();
        if (failed) {
            status(statusLine, `${failed} setting${failed === 1 ? ' was' : 's were'} rejected. Each one says why.`, 'error');
            const first = rows.find(row => !row.node.querySelector('.st-row-error').hidden);
            if (first) reveal(first);
        } else {
            status(statusLine, '');
            toast('Settings saved. Dialogue uses them from its next request.');
        }
    });
    discard.addEventListener('click', () => {
        if (busy) return;
        for (const row of dirtyRows()) { row.write(row.saved); row.node.querySelector('.st-row-error').hidden = true; }
        // Discard also resets a typed-then-cleared number whose displayed value already matches the blank baseline.
        for (const row of rows) {
            if (row.unsetNumber === false && row.saved === '') {
                row.write('');
                row.unsetNumber = true;
            }
        }
        status(statusLine, '');
        refresh();
    });

    (async () => {
        let schema, values, connectors, favorites, profiles;
        try {
            [schema, values, connectors, favorites, profiles] = await Promise.all([
                api.json(url.edit('/config/_schema'), {signal}),
                api.json(url.edit('/config'), {signal}),
                api.json(url.edit('/llm-connector') + '?limit=500&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                }),
                api.json(favoritesUrl, {signal: favoriteSignal()}).catch(() => null),
                api.json(url.edit('/profile') + '?limit=500&order=id', {signal}).catch(error => {
                    if (error?.name === 'AbortError') throw error;
                    return {items: []};
                }),
            ]);
        } catch (error) {
            if (error?.name !== 'AbortError') status(statusLine, error.message || 'The settings could not be read.', 'error');
            return;
        }
        status(statusLine, '');
        configVersioned = values.revision_version === 1;
        const vr = values.runtime_lane === 'vr' && Array.isArray(values.vr_unavailable);
        if (vr) panelsBox.before(h('p', {class: 'synth-status', role: 'status',
            text: 'Fallout 4 VR is connected. Settings marked Flat Only work in flat Fallout 4 only.'}));
        render(Array.isArray(schema.entity?.settings) ? schema.entity.settings : [], Array.isArray(values.items) ? values.items : [],
            Array.isArray(connectors.items) ? connectors.items : [], favorites, Array.isArray(profiles.items) ? profiles.items : [],
            new Set(vr ? values.vr_unavailable : []));
        loadPresets();
    })();

    // ---- Presets
    const presetToggle = $('[data-preset-toggle]');
    presetToggle.addEventListener('click', () => {
        const presets = $('#st-presets');
        presets.hidden = !presets.hidden;
        presetToggle.setAttribute('aria-expanded', String(!presets.hidden));
    });
    const presetBar = $('[data-presets]');
    const presetSelect = presetBar.querySelector('[data-preset]');
    const presetNote = presetBar.querySelector('[data-preset-note]');
    const presetButtons = {apply: presetBar.querySelector('[data-preset-apply]'), save: presetBar.querySelector('[data-preset-save]'),
        overwrite: presetBar.querySelector('[data-preset-overwrite]')};
    const presetState = {presets: [], token: '', ids: [], versioned: false};
    const presetEndpoint = presetBar.dataset.endpoint;
    const chosenPreset = () => presetState.presets.find(preset => preset.id === presetSelect.value) || null;
    const syncPresetButtons = () => {
        const preset = chosenPreset();
        const paired = configVersioned && presetState.versioned && validRevision(preset?.revision);
        const covered = paired && Array.isArray(preset.targets) && preset.targets.length > 0
            && new Set(preset.targets).size === preset.targets.length && preset.targets.every(key => revisions.has(key));
        presetSelect.disabled = busy || !presetState.token;
        presetButtons.apply.disabled = presetSelect.disabled || favoritePending || !covered;
        presetButtons.save.disabled = presetSelect.disabled;
        presetButtons.overwrite.disabled = presetSelect.disabled || !paired || preset.built_in;
        if (presetState.token) {
            presetNote.textContent = preset?.unavailable ? 'This saved preset cannot be read. Choose another preset.'
                : preset && !covered ? reloadHint : preset?.description
                || 'Presets hold the global switches, limits and context selections. Prompts, connectors and profiles stay as they are.';
        }
    };
    const showPresets = (presets, keep) => {
        presetState.presets = Array.isArray(presets) ? presets : [];
        presetSelect.replaceChildren(h('option', {value: '', text: presetState.presets.length ? 'Choose a preset…' : 'No presets yet'}),
            ...presetState.presets.map(preset => h('option', {value: preset.id, text: preset.name + (preset.built_in ? ' (built in)' : '')})));
        presetSelect.value = presetState.presets.some(preset => preset.id === keep) ? keep : '';
        syncPresetButtons();
    };
    const loadPresets = async () => {
        try {
            const answer = await api.json(presetEndpoint, {signal});
            presetState.versioned = answer.ok === true && answer.revision_version === 1;
            presetState.token = String(answer.csrf_token || '');
            presetState.ids = Array.isArray(answer.setting_ids) ? answer.setting_ids : [];
            showPresets(answer.presets, '');
            if (!signal.aborted && answer.ok === true && answer.menu_help_authorized === true) {
                document.dispatchEvent(new Event('synth:menu-help'));
            }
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
            if (!row) continue;
            const value = row.read();
            if (row.unsetNumber && row.saved === '' && value === '' && !row.check()) continue;
            settings[id] = typeof value === 'boolean' ? value : String(value ?? '');
        }
        let context = {};
        try { context = JSON.parse(byKey.get(CONTEXT)?.read() || '{}'); } catch { context = {}; }
        return {settings, prompt_context_options: context};
    };
    // Only Apply reloads. Freeze editors after consent so later input cannot be lost.
    const presetPost = async body => {
        const applying = body.action === 'apply_v2';
        busy = true;
        panelsBox.inert = applying;
        syncPresetButtons();
        refresh();
        status(statusLine, applying ? 'Applying preset…' : 'Saving preset…');
        try {
            const answer = await api.json(presetEndpoint, {method: 'POST', body: {...body, csrf_token: presetState.token}, purpose: api.EDIT, signal});
            if (signal.aborted) return;
            if (answer.ok !== true || !answer.preset?.id || (body.preset_id && answer.preset.id !== body.preset_id)) throw new Error();
            if (applying) {
                if (answer.settings_updated !== Object.keys(body.expected_settings).length) throw new Error();
                release();
                toast(`Applied "${answer.preset.name}" (${answer.settings_updated} settings). Reloading…`);
                window.location.reload();
                return;
            }
            if (!answer.presets?.some(item => item.id === answer.preset.id)) throw new Error();
            showPresets(answer.presets, answer.preset.id);
            toast(`Saved "${answer.preset.name}". Active settings are unchanged.`);
        } catch (error) {
            if (signal.aborted) return;
            panelsBox.inert = false;
            if (error.unknown !== false) {
                unknownWrite();
                return;
            }
            toast(error.message, {kind: 'error'});
        }
        busy = false;
        syncPresetButtons();
        status(statusLine, '');
        refresh();
    };
    presetButtons.apply.addEventListener('click', () => {
        if (presetButtons.apply.disabled) return;
        const preset = chosenPreset();
        const drafts = dirtyRows().length ? ' Your unsaved changes are discarded.' : '';
        if (window.confirm(`Apply "${preset.name}" to your global settings and reload the page?${drafts}`)) {
            presetPost({action: 'apply_v2', preset_id: preset.id, expected_revision: preset.revision,
                expected_settings: Object.fromEntries(preset.targets.map(key => [key, revisions.get(key)]))});
        }
    });
    presetButtons.save.addEventListener('click', () => {
        if (presetButtons.save.disabled) return;
        const name = (window.prompt('Name the new preset. It stores the values shown here, unsaved changes included; nothing is applied.') || '').trim();
        if (name) presetPost({action: 'save', name, ...snapshot()});
    });
    presetButtons.overwrite.addEventListener('click', () => {
        if (presetButtons.overwrite.disabled) return;
        const preset = chosenPreset();
        const draft = snapshot();
        // Overwrite replaces the whole snapshot. Never remove an existing target just because this page lacks its value.
        if (!Array.isArray(preset.targets) || preset.targets.some(key => key !== CONTEXT && !Object.hasOwn(draft.settings, key))) {
            toast('Some preset values are missing here. Fill them in or save a new preset.', {kind: 'error'});
            return;
        }
        if (window.confirm(`Replace "${preset.name}" with the values shown here? Active settings are unchanged.`)) {
            presetPost({action: 'overwrite_v2', preset_id: preset.id, expected_revision: preset.revision,
                name: preset.name, ...draft});
        }
    });

    return release;
});
