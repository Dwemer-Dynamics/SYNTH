/**
 * Prompts Manager (templates/prompts.twig): GET /api/v1/prompts lists every prompt with its default and custom wording.
 * The list is searched by key and description; the editor shows the default read-only and the custom wording as a draft.
 * Save sends PATCH /api/v1/prompts/{prompt_key} {custom_prompt} ({purpose: SynthUi.api.EDIT}); Clear sends null, so the
 * default is used again (an empty draft saves the same). Switching prompts or leaving with an unsaved draft asks first.
 * Export CSV writes the custom prompts as the classic page did (prompt_key,custom_prompt); Import CSV reads that file
 * and sends one PATCH per known prompt (an empty cell clears it), then reports what it skipped.
 */
SynthUi.page('prompts', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const listBox = $('[data-pm-list]');
    const editorBox = $('[data-pm-editor]');
    const search = $('[data-pm-search]');
    const customOnly = $('[data-pm-custom-only]');
    const count = $('[data-pm-count]');

    const layout = $('.pm-layout');
    const narrow = window.matchMedia('(max-width: 900px)');
    const clearSearch = $('.pm-search-clear');
    const badge = item => h('span', {class: 'synth-pill' + (isCustom(item) ? ' is-ok' : ''), text: isCustom(item) ? 'Custom' : 'Default'});

    let prompts = [];
    let loaded = false;
    let reading = false;
    let current = null; // {item, dirty(), changed()}
    let busy = false;
    const release = guard(() => Boolean(current?.dirty()));
    const isCustom = item => typeof item.custom_prompt === 'string' && item.custom_prompt !== '';
    const leaveCurrent = () => !current?.dirty() || window.confirm(`Discard the unsaved wording of “${current.item.prompt_key}”?`);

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
        const shown = prompts.filter(item => (!customOnly.checked || isCustom(item))
            && words.every(word => (item.prompt_key + ' ' + (item.description || '')).toLowerCase().includes(word)));
        count.textContent = prompts.length ? `${shown.length} of ${prompts.length} prompts · ${prompts.filter(isCustom).length} customised` : 'No prompts are stored yet.';
        $('.pm-empty').hidden = shown.length > 0 || !prompts.length;
        listBox.removeAttribute('aria-busy');
        listBox.replaceChildren(...shown.map(item => {
            const on = current?.item.prompt_key === item.prompt_key;
            const button = h('button', {type: 'button', class: 'synth-btn pm-item', 'aria-current': on ? 'true' : null},
                h('span', {class: 'pm-item-label', text: item.prompt_key}),
                h('span', {class: 'pm-item-meta', text: item.description || 'No description'}),
                h('span', {class: 'pm-item-status'}, badge(item),
                    h('span', {class: 'synth-pill pm-unsaved', hidden: !on || !current.dirty(), text: 'Unsaved'})));
            button.addEventListener('click', () => {
                if (!on && (busy || !leaveCurrent())) return;
                if (!on) open(item.prompt_key);
                // Only an explicit choice changes the bookmark, including a click on the default row.
                bookmark(item.prompt_key);
            });
            return h('li', {}, button);
        }));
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
    customOnly.addEventListener('change', drawList);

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
            const first = listBox.querySelector('.pm-item-label');
            if (first) open(first.textContent);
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

    const open = key => {
        const item = prompts.find(entry => entry.prompt_key === key);
        if (!item) { current = null; editorBox.replaceChildren(h('p', {class: 'synth-muted', text: 'Choose a prompt.'})); drawList(); return; }
        const saved = item.custom_prompt ?? '';
        const budget = item.control?.kind === 'tokens';
        const fixed = item.control?.kind === 'fixed';
        const field = budget ? 'output tokens' : fixed ? 'fixed instructions' : 'prompt';
        const draft = budget ? h('input', {id: 'pm-draft', type: 'text', inputmode: 'numeric', autocomplete: 'off',
            placeholder: 'Use default', 'aria-describedby': 'pm-limit-help'}) : h('textarea', {id: 'pm-draft', rows: 10, spellcheck: 'true', placeholder: 'Empty: the default prompt is used.'});
        draft.value = saved;
        const line = h('p', {class: 'synth-status', role: 'status'});
        const size = h('span', {class: 'pm-draft-count', role: 'status'});
        const save = h('button', {type: 'button', class: 'btn-save', text: 'Save custom ' + field, disabled: true});
        const discard = h('button', {type: 'button', text: 'Discard changes', hidden: true});
        const clear = h('button', {type: 'button', class: 'danger', text: 'Clear…', disabled: !isCustom(item)});
        const copy = h('button', {type: 'button', class: 'synth-btn pm-link-button', text: 'Copy the default into the custom ' + field});
        copy.hidden = budget && !/^[0-9]+$/.test(item.default_prompt);
        const unsaved = h('span', {class: 'synth-pill pm-unsaved', text: 'Unsaved'});
        const tag = h('p', {class: 'pm-help', id: 'pm-effective-tag'});
        const output = h('pre', {class: 'pm-text', id: 'pm-effective', tabindex: '0',
            'aria-label': 'Preview with sample values', 'aria-describedby': 'pm-effective-tag pm-preview-help'});
        const disclosure = h('details', {class: 'pm-disclosure', id: 'pm-preview', 'aria-live': 'off'},
            h('summary', {text: 'Preview with sample values'}), tag, output,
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
            const length = item.control?.maxCharacters ? Array.from(draft.value).length : draft.value.length;
            size.textContent = length.toLocaleString() + ' characters';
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
            if (!busy && isCustom(item) && window.confirm(`Clear the custom wording of “${item.prompt_key}”? The default prompt is used again.`)) write(null, 'Custom prompt cleared; the default is used.');
        });
        draft.addEventListener('keydown', event => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); save.click(); }
        });

        editorBox.replaceChildren(
            h('div', {class: 'pm-detail-head'},
                h('div', {class: 'pm-title-row'}, h('h2', {class: 'pm-title', tabindex: '-1', text: item.prompt_key}),
                    h('div', {class: 'pm-badges'}, badge(item), unsaved)),
                item.description ? h('p', {class: 'pm-use', text: item.description}) : ''),
            relatedControls(item),
            h('section', {class: 'pm-field'}, h('h3', {class: 'pm-field-label', id: 'pm-default-label', text: 'Default ' + field}),
                h('pre', {class: 'pm-text', tabindex: '0', 'aria-labelledby': 'pm-default-label', text: item.default_prompt ?? ''})),
            h('section', {class: 'pm-field'}, h('label', {class: 'pm-field-label', for: 'pm-draft', text: 'Custom ' + field}),
                h('p', {class: 'pm-help', text: isCustom(item) ? 'Custom ' + field + ' saved.' : 'Using the default ' + field + '.'}), draft,
                h('div', {class: 'pm-draft-foot'}, copy, size),
                h('p', {class: 'pm-draft-help', id: 'pm-limit-help',
                    text: budget ? 'Maximum generated tokens for this request. Leave blank to restore the original limit.'
                        : fixed ? 'Keep all placeholders. {{wording}} inserts the current wording where shown. Output rules and quoted data stay in code.'
                            : 'Used instead of the default. Placeholders and tags are sent as written.'})),
            budget || fixed ? '' : h('div', {class: 'pm-extras'}, disclosure),
            h('div', {class: 'pm-actionbar'}, line,
                h('div', {class: 'pm-actionbar-row'}, clear, h('span', {class: 'pm-actionbar-spacer'}), discard, save)));
        changed();
        drawList();
    };

    // ---- CSV export and import (the classic file)
    const cell = value => '"' + String(value ?? '').replaceAll('"', '""') + '"';
    $('[data-pm-export]').addEventListener('click', () => {
        const rows = prompts.filter(isCustom);
        if (!rows.length) { toast('No prompt has custom wording to export.'); return; }
        const text = 'prompt_key,custom_prompt\r\n' + rows.map(item => cell(item.prompt_key) + ',' + cell(item.custom_prompt)).join('\r\n') + '\r\n';
        const link = h('a', {href: URL.createObjectURL(new Blob([text], {type: 'text/csv'})), download: 'custom_prompts_' + new Date().toISOString().slice(0, 19).replace(/[T:]/g, '-') + '.csv'});
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    });
    // Quoted cells may hold commas, doubled quotes and line breaks.
    const parseCsv = text => {
        const rows = [];
        let row = [], value = '', quoted = false;
        text = text.replace(/^\uFEFF/, '');
        for (let i = 0; i <= text.length; i++) {
            const c = i === text.length ? '\n' : text[i];
            if (quoted) {
                if (i === text.length) throw new Error('a quoted value is not closed');
                if (c === '"' && text[i + 1] === '"') { value += '"'; i++; } else if (c === '"') quoted = false; else value += c;
            } else if (c === ',' || c === '\n' || c === '\r') {
                row.push(value); value = '';
                if (c !== ',') { if (row.some(part => part.trim() !== '')) rows.push(row); row = []; if (c === '\r' && text[i + 1] === '\n') i++; }
            } else if (c === '"' && value === '') quoted = true;
            else value += c;
        }
        return rows;
    };
    const importFile = $('[data-pm-import-file]');
    $('[data-pm-import]').addEventListener('click', () => { if (!busy) importFile.click(); });
    importFile.addEventListener('change', async () => {
        const file = importFile.files[0];
        importFile.value = '';
        if (!file || busy) return;
        let rows;
        try {
            if (file.size > 2097152) throw new Error('the file is larger than 2 MB');
            rows = parseCsv(await file.text()).slice(1).filter(row => row.length >= 2 && row[0].trim() !== '');
        } catch (error) {
            toast('Not imported: ' + error.message + '.', {kind: 'error'});
            return;
        }
        if (busy || signal?.aborted) return;
        const known = new Set(prompts.map(item => item.prompt_key));
        const unknown = rows.filter(row => !known.has(row[0].trim())).map(row => row[0].trim());
        const wanted = rows.filter(row => known.has(row[0].trim()));
        if (!wanted.length) { toast('No prompt in the file matches a prompt here.' + (unknown.length ? ' Unknown: ' + unknown.slice(0, 5).join(', ') : ''), {kind: 'error'}); return; }
        const byKey = new Map(prompts.map(item => [item.prompt_key, item]));
        for (const [key, value] of wanted) {
            const error = controlError(byKey.get(key.trim()), value);
            if (error) { toast(key.trim() + ' · ' + error, {kind: 'error'}); return; }
        }
        // File reading can outlast an edit. Only a successful replacement may discard that draft.
        const key = current?.item.prompt_key;
        const replacing = wanted.some(row => row[0].trim() === key);
        if (replacing && !leaveCurrent()) return;
        if (!window.confirm(`Replace the custom wording of ${wanted.length} prompt${wanted.length === 1 ? '' : 's'} from ${file.name}?`)) return;
        busy = true;
        current?.changed();
        let done = 0;
        let replacedCurrent = false;
        const failed = [];
        for (const [key, text] of wanted) {
            try {
                const answer = await api.json(url.root('/prompts/' + encodeURIComponent(key.trim())), {method: 'PATCH', body: {custom_prompt: text.trim() === '' ? null : text}, purpose: api.EDIT, signal});
                prompts = prompts.map(entry => (entry.prompt_key === key.trim() ? {...entry, custom_prompt: answer.item?.custom_prompt ?? null} : entry));
                if (key.trim() === current?.item.prompt_key) replacedCurrent = true;
                done += 1;
            } catch (error) {
                if (error?.name === 'AbortError') return;
                failed.push(key.trim());
            }
        }
        busy = false;
        if (replacedCurrent) open(key);
        else {
            // A linked setting can change without replacing this editor's unsaved text.
            if (current?.item.control) editorBox.querySelector('.pm-controls')?.replaceWith(relatedControls(current.item));
            current?.changed();
            drawList();
        }
        toast(`Imported ${done} prompt${done === 1 ? '' : 's'}.` + (failed.length ? ` Refused: ${failed.slice(0, 5).join(', ')}.` : '')
            + (unknown.length ? ` Unknown keys skipped: ${unknown.slice(0, 5).join(', ')}${unknown.length > 5 ? '…' : ''}.` : ''), {kind: failed.length ? 'error' : undefined});
    });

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
            prompts = answer.items;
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
