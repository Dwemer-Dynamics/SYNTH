/**
 * Prompts Manager (templates/prompts.twig): GET /api/v1/prompts lists every prompt with its default and custom wording.
 * The list is searched by title, key and description; the editor shows the default read-only and the custom wording as a draft.
 * Save sends PATCH /api/v1/prompts/{prompt_key} {custom_prompt} ({purpose: SynthUi.api.EDIT}); Clear sends null, so the
 * default is used again (an empty draft saves the same). Switching prompts or leaving with an unsaved draft asks first.
 * The list is grouped by feature with readable titles (chevo's prompts-manager layout); the keys stay searchable.
 */
SynthUi.page('prompts', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const listBox = $('[data-pm-list]');
    const editorBox = $('[data-pm-editor]');
    const search = $('[data-pm-search]');
    const count = $('[data-pm-count]');

    const layout = $('.pm-layout');
    const narrow = window.matchMedia('(max-width: 900px)');
    const clearSearch = $('.pm-search-clear');
    const badge = item => h('span', {class: 'synth-pill' + (isCustom(item) ? ' is-ok' : ''), text: isCustom(item) ? 'Custom' : 'Default'});

    // chevo's Prompts Manager groups prompts by feature (PromptTemplateCatalog FEATURES order) and names each with a
    // readable title and the part of the request it fills. SYNTH's keys get the same metadata here: key => [feature,
    // title, part]. Keys ending in __fixed / __tokens take their title from the description's first clause.
    const FEATURES = {dialogue: 'Dialogue', rechat: 'Rechat', narration: 'Narration', director: 'Director',
        actions: 'Actions', decisions: 'Decisions', quests: 'Quests', books: 'Books', lore: 'Lore', vision: 'Vision',
        biography: 'Biography', memory: 'Memory', diaries: 'Diaries', background_life: 'Background Life'};
    const PARTS = {system: 'System message', turn: 'Turn message', format: 'Answer format', wording: 'Wording',
        fixed: 'Fixed instructions', tokens: 'Output token limit'};
    const META = {
        synth_system_prompt: ['dialogue', 'Roleplay Instructions', 'system'],
        synth_world_prompt: ['dialogue', 'World Framing', 'system'],
        synth_scene_prompt: ['dialogue', 'Scene Grounding', 'system'],
        synth_memory_prompt: ['dialogue', 'Memory And Relationship Rules', 'system'],
        synth_response_rules: ['dialogue', 'Response Rules', 'format'],
        dialogue_line_response: ['dialogue', 'Dialogue Turn', 'turn'],
        npc_ambient_exchange: ['dialogue', 'Ambient NPC Exchange', 'turn'],
        npc_arrival_comment: ['dialogue', 'Arrival Remark', 'turn'],
        npc_combat_over_comment: ['dialogue', 'Combat Over Remark', 'turn'],
        npc_observation_comment: ['dialogue', 'Observation Remark', 'turn'],
        npc_overheard_comment: ['dialogue', 'Overheard Conversation Remark', 'turn'],
        npc_party_change_comment: ['dialogue', 'Party Change Remark', 'turn'],
        npc_world_event_comment: ['dialogue', 'NPC Game Event Comment', 'turn'],
        player_respeech_rewrite_prompt: ['dialogue', 'Player Respeech', 'wording'],
        player_respeech_rewrite_strip_prompt: ['dialogue', 'Player Respeech, Narration Stripped', 'wording'],
        player_respeech_output_prompt: ['dialogue', 'Player Respeech Output', 'format'],
        player_respeech_output_strip_prompt: ['dialogue', 'Player Respeech Output, Narration Stripped', 'format'],
        player_speech_style_prompt: ['dialogue', 'Player Speech Style', 'wording'],
        rechat_listener_prompt_strict: ['rechat', 'Rechat Listener, Strict', 'system'],
        rechat_listener_prompt_relaxed: ['rechat', 'Rechat Listener, Relaxed', 'system'],
        rechat_response_prompt_strict_1: ['rechat', 'Rechat Cue, Strict 1', 'turn'],
        rechat_response_prompt_strict_2: ['rechat', 'Rechat Cue, Strict 2', 'turn'],
        rechat_response_prompt_strict_3: ['rechat', 'Rechat Cue, Strict 3', 'turn'],
        rechat_response_prompt_relaxed_1: ['rechat', 'Rechat Cue, Relaxed 1', 'turn'],
        rechat_response_prompt_relaxed_2: ['rechat', 'Rechat Cue, Relaxed 2', 'turn'],
        rechat_response_prompt_relaxed_3: ['rechat', 'Rechat Cue, Relaxed 3', 'turn'],
        dialogue_line_inline_response_npc: ['narration', 'Inline Narration, NPC Voice', 'system'],
        dialogue_line_inline_response_narrator: ['narration', 'Inline Narration, Narrator Voice', 'system'],
        inline_narration_prompt_npc: ['narration', 'Inline Narration Format, NPC Voice', 'format'],
        inline_narration_prompt_narrator: ['narration', 'Inline Narration Format, Narrator Voice', 'format'],
        narrator_welcome_prompt: ['narration', 'Narrator Welcome', 'turn'],
        narrator_bored_prompt: ['narration', 'Narrator Bored Line', 'turn'],
        random_narration_prompt: ['narration', 'Random Narration', 'turn'],
        narrator_smart_wait: ['narration', 'Smart Wait Narration', 'turn'],
        private_narrator_welcome: ['narration', 'Private Narrator Welcome', 'turn'],
        private_narrator_random: ['narration', 'Private Narrator Random Line', 'turn'],
        private_narrator_bored: ['narration', 'Private Narrator Bored Line', 'turn'],
        director_system_prompt: ['director', 'Director System Prompt', 'system'],
        director_instruction_rules: ['director', 'Director Instruction Rules', 'system'],
        director_examples_prompt: ['director', 'Director Examples', 'wording'],
        directorSuggestionSystem: ['director', 'Director Suggestions', 'system'],
        npc_quest_comment: ['quests', 'NPC Quest Comment', 'turn'],
        quest_comment_prompt: ['quests', 'Quest Comment', 'turn'],
        private_narrator_quest: ['quests', 'Private Narrator Quest Comment', 'turn'],
        private_narrator_quest_unnamed: ['quests', 'Private Narrator Quest Comment, Unnamed', 'turn'],
        companion_reading_remark: ['books', 'Companion Reading Reaction', 'turn'],
        private_narrator_readable: ['books', 'Private Narrator Note Comment', 'turn'],
        custom_worldknowledge: ['lore', 'World Knowledge Topic Routing', 'system'],
        item_auto_description: ['lore', 'Automatic Item Description', 'wording'],
        ai_vision_appearance: ['vision', 'Character Appearance From Picture', 'wording'],
        vision_npc_appearance: ['vision', 'NPC Appearance Description', 'wording'],
        vision_place_background: ['vision', 'Place Background Description', 'wording'],
        character_profile_generation: ['biography', 'Character Profile Generation', 'wording'],
        biography_first_draft: ['biography', 'First Biography', 'wording'],
        dynamic_prompt_personality: ['biography', 'Dynamic Personality', 'wording'],
        dynamic_prompt_occupation: ['biography', 'Dynamic Occupation', 'wording'],
        dynamic_prompt_skills: ['biography', 'Dynamic Skills', 'wording'],
        dynamic_prompt_speechstyle: ['biography', 'Dynamic Speech Style', 'wording'],
        dynamic_prompt_goals: ['biography', 'Dynamic Goals', 'wording'],
        height_descriptions: ['biography', 'Height Descriptions', 'wording'],
        rel_llm_analysis: ['biography', 'Relationship Analysis', 'system'],
        rel_llm_evaluation: ['biography', 'Relationship Evaluation', 'system'],
        rel_llm_npc_to_npc: ['biography', 'NPC To NPC Relationships', 'system'],
        rel_tier_reference: ['biography', 'Relationship Tiers', 'wording'],
        memory_subsystem_summary: ['memory', 'Memory Summary', 'system'],
        memory_subsystem_summary_individual: ['memory', 'Individual Memory Bank', 'system'],
        memory_individual_request: ['memory', 'Individual Memory Request', 'turn'],
        memory_record: ['memory', 'Memory Record', 'turn'],
        summary_prompt: ['memory', 'Summary Instructions', 'wording'],
        middleterm_narrative_summarizer: ['memory', 'Middle-Term Narrative Summarizer', 'system'],
        middleterm_narrative_request: ['memory', 'Middle-Term Narrative Request', 'turn'],
        bgl_thought_style: ['background_life', 'Private Thought Style', 'wording'],
        bgl_diary_style: ['background_life', 'Diary Entry Style', 'wording'],
        bgl_letter_style: ['background_life', 'Letter Style', 'wording'],
        bgl_letter_reply_style: ['background_life', 'Letter Reply Style', 'wording'],
        npc_drunk: ['dialogue', 'Drunk NPCs', 'wording'],
    };
    // Features of the request controls (key without __fixed / __tokens) that have no wording entry of their own.
    const CONTROL_FEATURES = {bgl_conversation: 'background_life', bgl_life: 'background_life', character_draft: 'biography',
        dynamic_personality: 'biography', dynamic_profile: 'biography', combat_decision: 'decisions',
        continue_dialogue: 'dialogue', continue_speaking: 'dialogue', interrupted_reply: 'dialogue', npc_hypnosis: 'dialogue',
        player_auto_chat: 'dialogue', player_auto_chat_suggestions: 'dialogue', player_respeech: 'dialogue',
        individual_memory: 'memory', memory_summary: 'memory', middleterm: 'memory', inventory_reply: 'actions',
        surroundings_reply: 'actions', narrator_diary: 'diaries', npc_diary: 'diaries', player_diary: 'diaries',
        private_narrator: 'narration', quest_progression: 'quests', rumor_judge: 'lore', rumor_scan: 'lore', vision: 'vision'};
    const featureOrder = Object.keys(FEATURES);
    const metaOrder = Object.keys(META);
    const titleCase = text => text.replace(/(^|[\s(-])(\p{L})/gu, (match, lead, letter) => lead + letter.toUpperCase());
    // {feature, title, part, order} for one prompt; unknown keys fall under Other prompts with a readable key.
    const info = item => {
        const key = item.prompt_key;
        if (META[key]) {
            const [feature, title, part] = META[key];
            return {feature, title, part, order: featureOrder.indexOf(feature) * 1000 + metaOrder.indexOf(key)};
        }
        const control = /^(.+)__(fixed|tokens)$/.exec(key);
        if (control) {
            const base = control[1];
            const feature = META[base]?.[0] || CONTROL_FEATURES[base] || '';
            const lead = String(item.description || '').split(' · ')[0].trim();
            const title = META[base]?.[1] || (lead && lead.length <= 60 ? titleCase(lead) : titleCase(base.replace(/_/g, ' ')));
            const rank = feature ? featureOrder.indexOf(feature) * 1000 : featureOrder.length * 1000;
            return {feature, title, part: control[2], order: rank + 900};
        }
        return {feature: '', title: titleCase(key.replace(/_/g, ' ')), part: '', order: featureOrder.length * 1000 + 500};
    };
    // The one-line purpose: the stored description without the source-file pointer.
    const purpose = item => String(item.description || '').replace(/\s*Used (?:in|by):?\s[^]*$/, '').trim();

    let prompts = [];
    let loaded = false;
    let reading = false;
    let current = null; // {item, dirty(), changed()}
    let busy = false;
    const release = guard(() => Boolean(current?.dirty()));
    const isCustom = item => typeof item.custom_prompt === 'string' && item.custom_prompt !== '';
    const leaveCurrent = () => !current?.dirty() || window.confirm(`Discard the unsaved wording of “${info(current.item).title}”?`);

    // Update the deep link only on explicit navigation.
    const bookmark = key => {
        const address = new URL(window.location.href);
        if (address.searchParams.get('prompt') !== key) {
            address.searchParams.set('prompt', key);
            try { history.replaceState(history.state, '', address); }
            catch { toast('The address could not be updated.', {kind: 'error'}); }
        }
        layout.dataset.pane = 'detail';
        $('.pm-title').focus();
    };

    const drawList = () => {
        clearSearch.hidden = !search.value;
        if (!loaded) return;
        const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
        const shown = prompts.filter(item => {
            const meta = info(item);
            const text = [meta.title, item.prompt_key, item.prompt_key.replace(/_/g, ' '), purpose(item), PARTS[meta.part],
                FEATURES[meta.feature], isCustom(item) ? 'custom' : 'default'].join(' ').toLowerCase();
            return words.every(word => text.includes(word));
        });
        count.textContent = !prompts.length ? 'No prompts are stored yet.'
            : shown.length === prompts.length ? `${prompts.length} prompts` : `${shown.length} of ${prompts.length} prompts`;
        $('.pm-empty').hidden = shown.length > 0 || !prompts.length;
        listBox.removeAttribute('aria-busy');
        // Feature groups in chevo's order, then Other prompts.
        const groups = new Map();
        for (const item of shown) {
            const key = info(item).feature || 'other';
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(item);
        }
        listBox.replaceChildren(...[...groups].map(([key, items]) => h('li', {class: 'pm-group'},
            h('h3', {class: 'pm-group-head', id: 'pm-group-' + key, text: FEATURES[key] || 'Other prompts'}),
            h('ul', {class: 'pm-items', 'aria-labelledby': 'pm-group-' + key}, items.map(item => {
                const on = current?.item.prompt_key === item.prompt_key;
                const meta = info(item);
                const button = h('button', {type: 'button', class: 'synth-btn pm-item', 'aria-current': on ? 'true' : null, 'data-key': item.prompt_key},
                    h('span', {class: 'pm-item-label', text: meta.title}),
                    h('span', {class: 'pm-item-meta', text: PARTS[meta.part] || 'Wording'}),
                    h('span', {class: 'pm-item-status'}, isCustom(item) ? badge(item) : '',
                        h('span', {class: 'synth-pill pm-unsaved', hidden: !on || !current.dirty(), text: 'Unsaved'})));
                button.addEventListener('click', () => {
                    if (!on && (busy || !leaveCurrent())) return;
                    if (!on) open(item.prompt_key);
                    // Only an explicit choice changes the bookmark, including a click on the default row.
                    bookmark(item.prompt_key);
                });
                return h('li', {}, button);
            })))));
        const stop = listBox.querySelector('[aria-current]') || listBox.querySelector('.pm-item');
        for (const button of listBox.querySelectorAll('.pm-item')) button.tabIndex = button === stop ? 0 : -1;
    };
    search.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape' && search.value) {
            event.preventDefault();
            clearSearch.click();
        } else if (event.key === 'ArrowDown') {
            listBox.querySelector('.pm-item')?.focus();
            event.preventDefault();
        }
    });
    listBox.addEventListener('keydown', event => {
        const buttons = [...listBox.querySelectorAll('.pm-item')];
        const index = buttons.indexOf(event.target);
        if (index < 0 || event.isComposing) return;
        let next;
        if (event.key === 'ArrowUp') next = index ? buttons[index - 1] : search;
        else if (event.key === 'ArrowDown') next = buttons[index + 1];
        else if (event.key === 'Home') next = buttons[0];
        else if (event.key === 'End') next = buttons[buttons.length - 1];
        if (!next) return;
        event.preventDefault();
        next.focus();
    });
    listBox.addEventListener('focusin', event => {
        for (const button of listBox.querySelectorAll('.pm-item')) button.tabIndex = button === event.target ? 0 : -1;
    });
    search.addEventListener('input', drawList);

    clearSearch.addEventListener('click', () => {
        search.value = '';
        drawList();
        search.focus();
    });
    $('.pm-back').addEventListener('click', () => {
        layout.dataset.pane = 'list';
        (listBox.querySelector('[aria-current]') || search).focus();
    });

    const wanted = new URLSearchParams(window.location.search).get('prompt');
    narrow.addEventListener('change', () => {
        if (!narrow.matches && wanted === null && !current && prompts.length) {
            const first = listBox.querySelector('.pm-item');
            if (first) open(first.dataset.key);
        }
    });

    // Exact reader keys only. Fixed samples contain no tokens, so replacement never needs a second pass.
    const names = {SYNTH_NAME: 'Ash', NARRATOR_NAME: 'Echo'};
    const player = {PLAYER_NAME: 'Kit'};
    const listener = {...names, PREVIOUS_SPEAKER: 'Lee'};
    const dialogue = {...names, MAXIMUM_WORDS: '(Maximum 25 words)'};
    const rewrite = {...player, SPEECH: 'Hi'};
    const director = {...player, FUNCTION_LIST: 'Wave, sit.'};
    const samples = new Map([
        ['dialogue_line_response', dialogue],
        ['dialogue_line_inline_response_npc', dialogue],
        ['dialogue_line_inline_response_narrator', dialogue],
        ['narrator_bored_prompt', {...names, ...player, TEMPLATE_DIALOG: 'Say one line.'}],
        ['quest_comment_prompt', names],
        ['player_speech_style_prompt', {...player, PLAYER_GUIDANCE: 'Keep it brief.', CURRENT_SPEECH_STYLE: 'Direct.', DIALOGUE_SAMPLES: 'Ready?'}],
        ['character_profile_generation', {SYNTH_NAME: 'Ash', CHARACTER_SEED: 'A travelling medic.'}],
        ['director_instruction_rules', director],
        ['directorSuggestionSystem', director],
        ['memory_subsystem_summary', {...player, COMPANIONS_LINE: '', SUMMARY_PROMPT: 'Recall the meeting.'}],
        ['memory_subsystem_summary_individual', {NPC_NAME: 'Ash', NPC_BIO: 'A medic.', SUMMARY_PROMPT: 'Recall the meeting.'}],
        ['middleterm_narrative_request', {SYNTH_NAME: 'Ash'}],
        ['middleterm_narrative_summarizer', {SYNTH_NAME: 'Ash'}],
        ['rel_llm_analysis', player],
    ]);
    for (const mode of ['strict', 'relaxed']) {
        samples.set('rechat_listener_prompt_' + mode, listener);
        for (const number of [1, 2, 3]) {
            samples.set('rechat_response_prompt_' + mode + '_' + number, {...listener, TEMPLATE_DIALOG: 'Say one line.'});
        }
    }
    for (const field of ['personality', 'occupation', 'skills', 'speechstyle', 'goals']) samples.set('dynamic_prompt_' + field, names);
    for (const field of ['rewrite', 'output', 'rewrite_strip', 'output_strip']) samples.set('player_respeech_' + field + '_prompt', rewrite);
    for (const key of ['summary_prompt', 'rel_llm_evaluation', 'rel_llm_npc_to_npc', 'narrator_welcome_prompt',
        'inline_narration_prompt_npc', 'inline_narration_prompt_narrator', 'random_narration_prompt', 'director_system_prompt',
        'director_examples_prompt', 'custom_worldknowledge', 'height_descriptions', 'rel_tier_reference']) samples.set(key, {});

    // Check the same JSON body as Save, counting Unicode code points for the server's character limit.
    const previewError = value => {
        if (/[\0\uD800-\uDFFF]/u.test(value)) return 'Invalid text or NUL character.';
        if (value.length > 65536 && (value.length > 131072 || Array.from(value).length > 65536)) return 'Draft exceeds 65,536 characters.';
        if (new TextEncoder().encode(JSON.stringify({custom_prompt: value})).length > 262144) return 'Draft exceeds the request size limit.';
        return '';
    };

    // Model the open row before turn assembly. Some readers use SQL COALESCE instead of PHP !empty.
    const preview = (item, value, dirty, tag, output) => {
        const key = item.prompt_key;
        const tokens = samples.get(key);
        const structured = key === 'height_descriptions' || key === 'rel_tier_reference';
        const native = ['middleterm_narrative_request', 'middleterm_narrative_summarizer', 'memory_subsystem_summary', 'summary_prompt'].includes(key);
        const clear = dirty && !value.trim();
        const error = dirty && !clear ? previewError(value) : '';
        const draft = dirty && !error && !clear;
        const custom = clear ? null : draft ? value : item.custom_prompt;
        const isRewrite = tokens === rewrite;
        const coalesce = isRewrite || structured;
        const useCustom = coalesce ? custom != null : Boolean(custom) && (!tokens || custom !== '0');
        let text = (useCustom ? custom : item.default_prompt) ?? '';
        let source = useCustom ? (draft ? 'Showing your unsaved draft.' : 'Showing the saved custom prompt.') : 'Showing the default prompt.';
        if (clear) source = 'After save · default (custom will clear)';
        if (!useCustom && custom === '0') source += ' This prompt ignores custom “0”.';
        if (error) source = error + ' Draft not shown. ' + source;
        if (!tokens) source += ' Raw wording only. Runtime use is unknown.';
        if (native) source += ' Native example.';
        if (structured) source += ' Raw structured text.';

        const relationship = key === 'rel_llm_evaluation' || key === 'rel_llm_npc_to_npc';
        const blankFallback = (native && key !== 'summary_prompt') || relationship;
        if (isRewrite || blankFallback) {
            // PHP trim excludes nonbreaking spaces. Start the trailing match only once per whitespace run.
            const trimmed = text.replace(/^[ \t\n\r\v\0]+|(?<![ \t\n\r\v\0])[ \t\n\r\v\0]+$/g, '');
            if (isRewrite || !trimmed) text = trimmed;
        }
        const unavailable = !text || (text === '0' && !!tokens && !isRewrite && !native && !relationship && key !== 'rel_llm_analysis');
        if (unavailable) {
            text = 'No stored wording · runtime fallback depends on context';
        } else if (tokens) {
            text = text.replace(/\{([A-Z_]+)\}/g, (match, token) => Object.hasOwn(tokens, token) ? tokens[token] : match);
        }
        tag.textContent = source;
        output.textContent = text;
        output.classList.toggle('pm-empty-text', unavailable);
    };

    // Validate drafts and CSV rows with the same request-specific limits as the save endpoint.
    const controlError = (item, value) => {
        if (!value.trim() || !item?.control) return '';
        const {kind, range: [min, max]} = item.control;
        if (kind === 'tokens' && (!/^[1-9][0-9]{0,4}$/.test(value) || Number(value) < min || Number(value) > max)) {
            return 'Enter a whole number from ' + min + ' to ' + max + ' without spaces or leading zeros.';
        }
        if (kind === 'fixed') {
            const limit = item.control.maxCharacters;
            if (limit && Array.from(value).length > limit) return 'Use at most ' + limit + ' characters.';
            let rest = value;
            for (const marker of item.default_prompt.match(/\{\{wording\}\}|\{[a-z]+\}/g) ?? []) {
                if (value.split(marker).length !== 2) return 'Keep ' + marker + ' exactly once.';
                rest = rest.replace(marker, '');
            }
            if (item.prompt_key.endsWith('_diary__fixed') && new TextEncoder().encode(rest).length >= 16384) {
                return 'Use up to 16,384 characters outside the diary wording placeholder.';
            }
            if (/[{}]/.test(rest)) return 'Use only the placeholders in the default instructions.';
        }
        return '';
    };

    // Shared controls point at the same saved row from every contributing prompt.
    const relatedControls = item => {
        if (!item.control) return '';
        const group = h('div', {class: 'pm-controls', role: 'group', 'aria-label': item.control.request},
            h('strong', {text: item.control.request}));
        for (const key of item.control.related) {
            const row = prompts.find(entry => entry.prompt_key === key);
            if (!row) continue;
            const kind = row.control.kind;
            const label = kind === 'tokens' ? 'Output tokens' : kind === 'fixed' ? 'Fixed instructions' : key;
            const button = h('button', {type: 'button', class: 'synth-btn', disabled: key === item.prompt_key,
                text: label + (isCustom(row) ? ' · Custom' : '')});
            button.addEventListener('click', () => {
                if (busy || !leaveCurrent()) return;
                open(key);
                bookmark(key);
            });
            group.append(button);
        }
        return group;
    };

    // The text as nodes, with each {PLACEHOLDER} or {{placeholder}} in its own span.
    const TOKENS = /(\{\{[a-z_]+\}\}|\{[A-Za-z_]+\})/;
    const withTokens = text => text.split(TOKENS).map((part, index) => index % 2 ? h('span', {class: 'pm-token', text: part}) : part);

    const open = key => {
        const item = prompts.find(entry => entry.prompt_key === key);
        if (!item) { current = null; editorBox.replaceChildren(h('p', {class: 'synth-muted', text: 'Choose a prompt.'})); drawList(); return; }
        const saved = item.custom_prompt ?? '';
        const budget = item.control?.kind === 'tokens';
        const fixed = item.control?.kind === 'fixed';
        const field = budget ? 'output tokens' : fixed ? 'fixed instructions' : 'prompt';
        const Field = titleCase(field);
        const meta = info(item);
        const defaultText = item.default_prompt ?? '';
        const variables = [...new Set(defaultText.split(TOKENS).filter((part, index) => index % 2))];
        const draft = budget ? h('input', {id: 'pm-draft', type: 'text', inputmode: 'numeric', autocomplete: 'off',
            placeholder: 'Use default', 'aria-describedby': 'pm-limit-help'}) : h('textarea', {id: 'pm-draft', rows: 10, spellcheck: 'true', 'aria-describedby': 'pm-addition-status'});
        draft.value = saved;
        const line = h('p', {class: 'synth-status', role: 'status'});
        const size = h('span', {class: 'pm-draft-count', role: 'status'});
        const save = h('button', {type: 'button', class: 'btn-save', text: 'Save Custom ' + Field, disabled: true});
        const discard = h('button', {type: 'button', text: 'Discard Changes', hidden: true});
        const clear = h('button', {type: 'button', class: 'danger', text: 'Clear…', disabled: !isCustom(item)});
        const copy = h('button', {type: 'button', class: 'synth-btn pm-link-button', text: 'Copy Default ' + Field});
        copy.hidden = budget && !/^[0-9]+$/.test(item.default_prompt);
        const unsaved = h('span', {class: 'synth-pill pm-unsaved', text: 'Unsaved'});
        const tag = h('p', {class: 'pm-help', id: 'pm-effective-tag'});
        const output = h('pre', {class: 'pm-text', id: 'pm-effective', tabindex: '0',
            'aria-label': 'Preview With Sample Values', 'aria-describedby': 'pm-effective-tag pm-preview-help'});
        const disclosure = h('details', {class: 'pm-disclosure', id: 'pm-preview', 'aria-live': 'off'},
            h('summary', {text: 'Preview With Sample Values'}), tag, output,
            h('p', {class: 'pm-help', id: 'pm-preview-help', text: 'Before SYNTH adds instructions and live context. Sample values are synthetic. No game data is read.'}));
        disclosure.open = $('.pm-title')?.textContent === key && $('#pm-preview')?.open;
        const changed = () => {
            const dirty = current.dirty();
            draft.readOnly = busy;
            copy.disabled = busy;
            discard.hidden = !dirty;
            unsaved.hidden = !dirty;
            const error = controlError(item, draft.value);
            draft.setAttribute('aria-invalid', String(Boolean(error)));
            save.disabled = busy || !dirty || Boolean(error);
            discard.disabled = busy || !dirty;
            clear.disabled = busy || !isCustom(item);
            clear.hidden = !isCustom(item);
            const length = item.control?.maxCharacters ? Array.from(draft.value).length : draft.value.length;
            size.textContent = length.toLocaleString() + ' / ' + (item.control?.maxCharacters || 65536).toLocaleString() + ' characters';
            if (budget || fixed) {
                size.textContent = error || (budget ? 'Allowed range ' + item.control.range.join('–') : size.textContent);
            } else {
                preview(item, draft.value, dirty, tag, output);
            }
            const marker = listBox.querySelector('[aria-current] .pm-unsaved');
            if (marker) marker.hidden = !dirty;
        };
        current = {item, dirty: () => draft.value !== saved, changed};
        draft.addEventListener('input', changed);
        copy.addEventListener('click', () => { draft.value = item.default_prompt ?? ''; changed(); draft.focus(); });
        discard.addEventListener('click', () => { draft.value = saved; status(line, ''); changed(); });

        const write = async (value, done) => {
            busy = true;
            changed();
            status(line, 'Saving…');
            try {
                const answer = await api.json(url.root('/prompts/' + encodeURIComponent(item.prompt_key)), {method: 'PATCH', body: {custom_prompt: value}, purpose: api.EDIT, signal});
                const fresh = {...item, custom_prompt: answer.item?.custom_prompt ?? null, default_prompt: answer.item?.default_prompt ?? item.default_prompt};
                prompts = prompts.map(entry => (entry.prompt_key === item.prompt_key ? fresh : entry));
                busy = false;
                current = null;
                open(item.prompt_key);
                toast(done);
            } catch (error) {
                if (error?.name === 'AbortError') return;
                busy = false;
                changed();
                status(line, error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message, 'error');
            }
        };
        save.addEventListener('click', () => { if (!save.disabled && current.dirty()) write(draft.value.trim() === '' ? null : draft.value, draft.value.trim() === '' ? 'Custom prompt cleared; the default is used.' : 'Custom prompt saved.'); });
        clear.addEventListener('click', () => {
            if (!busy && isCustom(item) && window.confirm(`Clear the custom wording of “${meta.title}”? The default prompt is used again.`)) write(null, 'Custom prompt cleared; the default is used.');
        });
        draft.addEventListener('keydown', event => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); save.click(); }
        });

        editorBox.replaceChildren(
            h('div', {class: 'pm-detail-head'},
                h('div', {class: 'pm-title-row'}, h('h2', {class: 'pm-title', tabindex: '-1', text: meta.title}),
                    h('div', {class: 'pm-badges'}, badge(item), unsaved)),
                h('p', {class: 'pm-context', text: [FEATURES[meta.feature] || 'Other prompts', PARTS[meta.part] || 'Wording'].join(' · ')}),
                purpose(item) ? h('p', {class: 'pm-use', text: purpose(item)}) : ''),
            relatedControls(item),
            h('section', {class: 'pm-field'}, h('h3', {class: 'pm-field-label', id: 'pm-default-label', text: 'Default ' + Field}),
                h('pre', {class: 'pm-text', tabindex: '0', 'aria-labelledby': 'pm-default-label'}, ...withTokens(defaultText))),
            h('section', {class: 'pm-field'}, h('label', {class: 'pm-field-label', for: 'pm-draft', text: 'Custom ' + Field}),
                h('p', {class: 'pm-help', id: 'pm-addition-status', text: isCustom(item) ? 'Your custom ' + field + ' is used instead of the default.'
                    : 'Empty: the default ' + field + ' is used. Write your own wording here to use it instead.'}), draft,
                h('div', {class: 'pm-draft-foot'}, copy, size),
                h('p', {class: 'pm-draft-help', id: 'pm-limit-help',
                    text: budget ? 'Maximum generated tokens for this request. Leave blank to restore the original limit.'
                        : fixed ? 'Keep all placeholders. {{wording}} inserts the current wording where shown. Output rules and quoted data stay in code.'
                            : (variables.length ? 'Variables: ' + variables.join(', ') + '. ' : '') + 'Used instead of the default. Placeholders and tags are sent as written.'})),
            budget || fixed ? '' : h('div', {class: 'pm-extras'}, disclosure),
            h('div', {class: 'pm-actionbar'}, line,
                h('div', {class: 'pm-actionbar-row'}, clear, h('span', {class: 'pm-actionbar-spacer'}), discard, save)));
        changed();
        drawList();
    };

    const retry = h('button', {type: 'button', class: 'synth-btn', text: 'Try again'});
    const loadPrompts = async () => {
        if (reading || loaded || signal?.aborted) return;
        reading = true;
        listBox.setAttribute('aria-busy', 'true');
        count.textContent = 'Loading prompts…';
        retry.disabled = true;
        try {
            const answer = await api.json(url.root('/prompts'), {signal});
            if (signal?.aborted) return;
            if (!Array.isArray(answer.items) || answer.items.some(item => typeof item?.prompt_key !== 'string' || !item.prompt_key)) {
                throw new Error('The prompts could not be read.');
            }
            prompts = answer.items.slice().sort((a, b) => info(a).order - info(b).order || info(a).title.localeCompare(info(b).title)
                || info(a).part.localeCompare(info(b).part));
            loaded = true;
        } catch (error) {
            if (signal?.aborted || error?.name === 'AbortError') return;
            listBox.removeAttribute('aria-busy');
            editorBox.replaceChildren();
            count.textContent = error.message || 'The prompts could not be read.';
            retry.disabled = false;
            count.after(retry);
            retry.focus();
            return;
        } finally {
            reading = false;
        }
        if (retry.isConnected) {
            retry.remove();
            if (wanted === null) search.focus();
        }
        if (prompts.some(item => item.prompt_key === wanted)) {
            open(wanted);
            layout.dataset.pane = 'detail';
            $('.pm-title').focus();
        } else if (wanted !== null) {
            layout.dataset.pane = 'detail';
            const unavailable = h('p', {class: 'error', role: 'alert', tabindex: '-1',
                text: 'The requested prompt is unavailable. Choose another prompt from the list.'});
            editorBox.replaceChildren(unavailable);
            unavailable.focus();
            drawList();
        } else if (prompts.length && !narrow.matches) open(prompts[0].prompt_key);
        else { editorBox.replaceChildren(h('p', {class: 'synth-muted', text: prompts.length ? 'Choose a prompt to see its wording.' : 'No prompts are stored yet.'})); drawList(); }
    };
    retry.addEventListener('click', loadPrompts);
    loadPrompts();

    return release;
});
