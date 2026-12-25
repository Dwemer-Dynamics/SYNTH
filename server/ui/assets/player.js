/**
 * Player (templates/player.twig), in CHIM 4's Player layout. GET /api/v1/player/summary fills Character, Diary, the
 * newest diary entries, the reported quests, the newest reads, the voice fields and Stats and Inventory; the active
 * playthrough (GET /api/v1/edit/playthrough-profile) fills the Save bar. Without one, only Save and Voice show.
 * Character and Diary each save only their changed fields with PATCH /api/v1/player/background
 * ({purpose: SynthUi.api.EDIT}); leaving with unsaved changes asks first. Each Voice row saves on its own: the voice
 * fields through the same route; Speak My Lines, Respeech, Voice My Dialogue Choices and Skip Goodbye Choices through
 * PATCH /api/v1/edit/config/<key> (CONFIG_ROWS). Preview speaks the saved
 * voice (POST /api/v1/tts/studio) only when pressed, with the session token. Export and Import move the saved biography,
 * appearance and speech style as a file; an import only stages edits.
 */
SynthUi.page('player', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, guard, toast} = ctx;
    const $ = selector => root.querySelector(selector);
    const $$ = selector => [...root.querySelectorAll(selector)];
    const form = $('[data-character]');
    const save = $('[data-save]');
    const revert = $('[data-revert]');
    const clearBio = $('[data-clear-bio]');
    const CHARACTER = ['bio', 'appearance', 'speech_style', 'bio_known_by_all'];
    const DIARY = ['diary_enabled', 'auto_diary_enabled', 'auto_diary_wait_enabled'];
    const VOICE = ['tts_connector_id', 'tts_voice_override', 'tts_elevenlabs_model_id', 'tts_elevenlabs_speed',
        'tts_elevenlabs_stability', 'tts_elevenlabs_similarity_boost', 'tts_elevenlabs_style',
        'tts_elevenlabs_use_speaker_boost', 'tts_elevenlabs_v3_audio_tags'];
    // Voice rows that are Global Settings rather than player voice fields.
    const CONFIG_ROWS = ['PLAYER_TTS', 'PLAYER_RESPEECH', 'PLAYER_MENU_VOICE', 'PLAYER_MENU_VOICE_SKIP_GOODBYE'];
    const keys = [...CHARACTER, ...DIARY, ...VOICE];
    const node = key => $('[data-field="' + key + '"]');
    const fields = [...CHARACTER, ...DIARY].map(node);
    const valueOf = input => (input.type === 'checkbox' ? input.checked : input.value);
    const saved = {};
    const line = $('[data-save-status]');
    const check = $('[data-check-saved]');
    const review = $('[data-review]');
    const load = $('[data-load-saved]');
    const keep = $('[data-keep-draft]');
    let revisions = null;
    let busy = false;
    let pending = null;
    let latest = null;
    let uncertain = false;
    let rows = [];

    // A partial or mixed-version response cannot establish a safe baseline.
    const exact = (map, names) => map && typeof map === 'object' && !Array.isArray(map)
        && Object.keys(map).length === names.length && names.every(key => Object.hasOwn(map, key));
    const validTokens = (map, names) => exact(map, names)
        && names.every(key => typeof map[key] === 'string' && /^[a-f0-9]{64}$/.test(map[key]));
    const summaryValue = (data, key) => (key.startsWith('tts_') ? data.voice?.[key] : data.player?.[key]);
    const validSummary = data => data?.ok === true && validTokens(data.revisions, keys)
        && fields.every(input => typeof summaryValue(data, input.dataset.field) === typeof valueOf(input))
        && VOICE.every(key => typeof data.voice?.[key] === 'string');
    const changesOf = names => Object.fromEntries(names.map(node).filter(input => valueOf(input) !== saved[input.dataset.field])
        .map(input => [input.dataset.field, valueOf(input)]));
    const characterDirty = () => busy || pending !== null || Object.keys(changesOf(CHARACTER)).length > 0;
    const diary = {busy: false};
    const diaryDirty = () => diary.busy || Object.keys(changesOf(DIARY)).length > 0;
    const dirty = () => (revisions !== null && (characterDirty() || diaryDirty())) || rows.some(row => row.busy || row.changed());
    const transfer = $('[data-player-transfer]');
    let invalidateImport = null;

    // Characters used beside each Character text box, as in CHIM.
    const counts = () => {
        for (const counter of $$('[data-count]')) {
            counter.textContent = node(counter.dataset.count).value.length.toLocaleString() + ' / 20,000';
        }
    };
    const refreshSave = () => {
        if (characterDirty()) invalidateImport?.();
        const changed = Object.keys(changesOf(CHARACTER)).length > 0;
        save.disabled = !revisions || busy || !!pending || !changed;
        revert.disabled = !revisions || busy || !changed;
        clearBio.disabled = !revisions || busy || !!pending || node('bio').value === '';
        check.hidden = !pending;
        check.disabled = busy;
        counts();
    };
    form.addEventListener('input', refreshSave);
    form.addEventListener('change', refreshSave);
    const release = guard(dirty);

    // Writes the given background fields only; answers the server's values and revisions or throws {conflict, refused}.
    const patchBackground = async values => {
        const names = Object.keys(values);
        const expected = Object.fromEntries(names.map(key => [key, revisions[key]]));
        const {status: code, data} = await api.send(url.root('/player/background'), {
            method: 'PATCH', body: {...values, expected_revisions: expected}, purpose: api.EDIT, signal,
        });
        if (code === 409) throw Object.assign(new Error('Saved fields changed elsewhere.'), {conflict: true});
        if ([400, 403, 413, 422].includes(code) && data?.ok === false) {
            throw Object.assign(new Error('Save refused. ' + (data.error || '')), {refused: true});
        }
        if (code !== 200 || data?.ok !== true || !Array.isArray(data.saved) || data.saved.length !== names.length
            || !exact(data.values, names) || !validTokens(data.revisions, names)
            || !names.every(key => data.saved.includes(key) && data.values[key] === values[key])) {
            throw new Error('Save unconfirmed.');
        }
        for (const key of names) revisions[key] = data.revisions[key];
        return data;
    };

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!revisions || busy || pending) return;
        const draft = changesOf(CHARACTER);
        const names = Object.keys(draft);
        if (!names.length) return;
        const values = {...draft};
        uncertain = false;
        busy = true;
        refreshSave();
        status(line, 'Saving…');
        try {
            await patchBackground(values);
            if (signal.aborted) return;
            for (const key of names) saved[key] = values[key];
            status(line, Object.keys(changesOf(CHARACTER)).length ? 'Saved. Newer edits are unsaved.' : 'Saved.');
            toast('Character saved.');
        } catch (error) {
            if (signal.aborted) return;
            if (error.refused) {
                status(line, error.message + ' Your draft is still here.', 'error');
                return;
            }
            pending = {values, draft};
            uncertain = !error.conflict;
            status(line, error.conflict ? 'Saved fields changed elsewhere. Check saved text to review your draft.'
                : 'Save unconfirmed. Check saved text before saving again.', 'error');
        } finally {
            busy = false;
            refreshSave();
        }
    });
    revert.addEventListener('click', () => {
        if (busy) return;
        for (const key of CHARACTER) fill(node(key), saved[key]);
        status(line, '');
        refreshSave();
    });
    clearBio.addEventListener('click', () => {
        if (busy || !confirm('Clear the biography in this draft? Save Character keeps the change.')) return;
        node('bio').value = '';
        status(line, 'Biography cleared. Save to apply.');
        refreshSave();
        save.focus();
    });

    // Read only. Never silently adopt a conflicting revision or refresh unrelated fields.
    check.addEventListener('click', async () => {
        if (busy || !pending) return;
        busy = true;
        latest = null;
        review.hidden = true;
        refreshSave();
        status(line, 'Checking saved fields…');
        try {
            const data = await api.json(url.root('/player/summary'), {signal});
            if (signal.aborted) return;
            if (displayedScope && data?.portrait_scope !== displayedScope) invalidateGallery();
            if (!validSummary(data)) throw new Error();
            const shown = [];
            for (const key of Object.keys(pending.values)) {
                const value = data.player[key];
                if (value === pending.values[key]) {
                    saved[key] = value;
                    revisions[key] = data.revisions[key];
                    delete pending.values[key];
                    continue;
                }
                const label = node(key).labels[0]?.textContent.trim() || key;
                shown.push(h('label', {}, 'Saved · ' + label, h('textarea', {readonly: true, rows: 3,
                    text: typeof value === 'boolean' ? (value ? 'On' : 'Off') : value})));
            }
            if (!shown.length) {
                pending = null;
                status(line, Object.keys(changesOf(CHARACTER)).length ? 'Submitted values match. Your draft still differs.' : 'Checked fields match.');
                return;
            }
            latest = data;
            $('[data-saved-fields]').replaceChildren(...shown);
            review.hidden = false;
            status(line, 'Review the saved fields below. Your draft is unchanged.'
                + (uncertain ? ' The original save may still finish later.' : ''));
            review.focus();
        } catch {
            if (!signal.aborted) status(line, 'Could not check saved fields. Your draft is here. Try Check Saved Text again.', 'error');
        } finally {
            busy = false;
            refreshSave();
        }
    });

    // Both choices apply only to the displayed differences. A later Save still checks their revisions.
    const resolve = useSaved => {
        if (busy || !latest || !pending) return;
        if (useSaved && !confirm('Replace your current edits for the listed fields with the saved values?')) return;
        for (const key of Object.keys(pending.values)) {
            const input = node(key);
            const value = latest.player[key];
            if (useSaved) {
                fill(input, value);
                saved[key] = valueOf(input);
            } else {
                // Keep the draft and compare it with the checked value using textarea line endings.
                saved[key] = input.tagName === 'TEXTAREA' ? value.replace(/\r\n?/g, '\n') : value;
            }
            revisions[key] = latest.revisions[key];
        }
        latest = pending = null;
        review.hidden = true;
        refreshSave();
        const changed = Object.keys(changesOf(CHARACTER)).length > 0;
        status(line, (changed ? 'Draft ready. Save to apply your edits.' : 'Checked fields match.')
            + (uncertain ? ' The original save may still finish later.' : ''));
        (changed ? save : line).focus();
    };
    load.addEventListener('click', () => resolve(true));
    keep.addEventListener('click', () => resolve(false));

    const fill = (input, value) => {
        if (input.tagName === 'SELECT' && value && ![...input.options].some(option => option.value === value)) {
            input.append(h('option', {value, text: '#' + value + ' (missing)'}));
        }
        if (input.type === 'checkbox') input.checked = value === true;
        else input.value = typeof value === 'string' ? value : '';
    };

    // ---- Diary switches: their own Cancel and Save, like CHIM's Diary card. ----
    const diarySave = $('[data-diary-save]');
    const diaryRevert = $('[data-diary-revert]');
    const diaryLine = $('[data-diary-status]');
    const refreshDiary = () => {
        const changed = Object.keys(changesOf(DIARY)).length > 0;
        diarySave.disabled = !revisions || diary.busy || !changed;
        diaryRevert.disabled = !revisions || diary.busy || !changed;
    };
    $('[data-diary-form]').addEventListener('change', refreshDiary);
    diaryRevert.addEventListener('click', () => {
        for (const key of DIARY) fill(node(key), saved[key]);
        status(diaryLine, '');
        refreshDiary();
    });
    diarySave.addEventListener('click', async () => {
        const values = changesOf(DIARY);
        if (!revisions || diary.busy || !Object.keys(values).length) return;
        diary.busy = true;
        refreshDiary();
        status(diaryLine, 'Saving…');
        try {
            await patchBackground(values);
            if (signal.aborted) return;
            Object.assign(saved, values);
            status(diaryLine, 'Saved.');
        } catch (error) {
            if (signal.aborted) return;
            status(diaryLine, error.conflict ? 'Changed elsewhere. Reload to check before saving again.'
                : error.refused ? error.message : 'Save unconfirmed. Reload to check before saving again.', 'error');
        } finally {
            diary.busy = false;
            refreshDiary();
        }
    });

    // ---- Voice: one row per setting with its own Save, Undo and Reset To Default, as in CHIM. ----
    const connectorSelect = $('#player-tts-connector');
    const drivers = new Map();
    const moreDetails = $('[data-voice-more]');
    const moreCount = $('[data-more-count]');
    const previewStatus = $('[data-preview-status]');
    let configItems = new Map();
    const syncEleven = () => { $('[data-eleven]').hidden = !/elevenlabs/i.test(drivers.get(connectorSelect.value) ?? ''); };
    const paintMore = () => {
        const unsaved = rows.filter(row => moreDetails.contains(row.form) && row.changed()).length;
        moreCount.textContent = unsaved ? ' · ' + unsaved + ' unsaved' : '';
    };

    // Builds a row over its form: a player voice field (background route) or a Global Setting (edit config).
    const makeRow = (form, store) => {
        const key = form.dataset.row;
        const control = form.elements.namedItem('value');
        const bool = control.type === 'checkbox';
        const actions = form.querySelector('.player-voice-actions');
        const saveButton = h('button', {type: 'submit', class: 'btn-primary btn-sm', text: 'Save', hidden: true});
        const undo = h('button', {type: 'button', class: 'btn-sm', text: 'Undo', hidden: true});
        const label = form.querySelector('.player-voice-label').textContent;
        const reset = h('button', {type: 'button', class: 'player-link-button', text: 'Reset To Default',
            'aria-label': 'Reset ' + label + ' to the default'});
        actions.append(saveButton, undo, reset);
        const line = form.querySelector('[data-row-status]');
        const switchText = form.querySelector('[data-switch-text]');
        const row = {
            key, store, form, control, busy: false, saved: bool ? false : '', revision: null,
            fallback: bool ? false : '',
            read: () => (bool ? control.checked : control.value),
            show: value => { if (bool) control.checked = value === true; else fill(control, value); },
        };
        row.changed = () => row.read() !== row.saved;
        row.paint = () => {
            const changed = row.changed();
            control.disabled = row.busy || row.revision === null;
            saveButton.hidden = !changed && !row.busy;
            saveButton.disabled = row.busy || !changed;
            undo.hidden = !changed || row.busy;
            reset.disabled = row.busy || row.revision === null || row.read() === row.fallback;
            form.classList.toggle('is-changed', changed);
            if (switchText) switchText.textContent = control.checked ? 'On' : 'Off';
            paintMore();
        };
        const edited = () => {
            if (!row.busy) status(line, '');
            if (control === connectorSelect) syncEleven();
            row.paint();
        };
        control.addEventListener('input', edited);
        control.addEventListener('change', edited);
        undo.addEventListener('click', () => {
            row.show(row.saved);
            status(line, '');
            edited();
            control.focus();
        });
        reset.addEventListener('click', () => {
            row.show(row.fallback);
            edited();
            status(line, row.changed() ? 'Default staged. Save to apply.' : '');
            (saveButton.hidden ? control : saveButton).focus();
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (row.busy || !row.changed() || row.revision === null) return;
            const draft = row.read();
            // Voice overrides are stored trimmed.
            const value = bool ? draft : draft.replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, '');
            row.busy = true;
            row.paint();
            status(line, 'Saving…');
            try {
                if (store === 'config') {
                    const answer = await api.json(url.edit('/config/' + encodeURIComponent(key)), {
                        method: 'PATCH', body: {value, expected_revision: row.revision}, purpose: api.EDIT, signal,
                    });
                    if (answer.ok !== true || answer.item?.key !== key || answer.item.value !== value
                        || typeof answer.item.revision !== 'string') throw Object.assign(new Error('Save unconfirmed.'), {unknown: true});
                    row.revision = answer.item.revision;
                } else {
                    await patchBackground({[key]: value});
                    row.revision = revisions[key];
                    saved[key] = value;
                }
                if (signal.aborted) return;
                row.saved = value;
                if (row.read() === draft) row.show(value);
                status(line, 'Saved.');
            } catch (error) {
                if (signal.aborted) return;
                const conflict = error.conflict || error.status === 409;
                status(line, conflict ? 'Changed elsewhere. Copy your change before reloading.'
                    : error.refused || (error.status >= 400 && error.status < 500 && !error.unknown) ? error.message
                    : 'It is not known whether this was saved. Reload to check before saving again.', 'error');
                if (!form.closest('.player-voice-rows[data-voice-main]')) moreDetails.open = true;
            } finally {
                row.busy = false;
                if (control === connectorSelect) syncEleven();
                row.paint();
            }
        });
        return row;
    };
    const preview = $('[data-preview]');
    const csrf = root.dataset.csrf || '';
    preview.addEventListener('click', async () => {
        if (rows.some(row => row.store === 'background' && row.changed())) {
            status(previewStatus, 'Save first: Preview speaks the saved voice.', 'error');
            return;
        }
        preview.disabled = true;
        status(previewStatus, 'Speaking the test line…');
        try {
            const response = await api.send(url.root('/tts/studio'), {method: 'POST', body: {csrf_token: csrf}, signal});
            const answer = response.data ?? {};
            if (!response.ok || answer.status !== 'success' || !answer.url) throw new Error(answer.message || answer.error || 'The voice could not be previewed.');
            const audio = $('[data-preview-audio]');
            // Run through /api, the preview names the file from the server root; put the install path in front.
            const base = (root.dataset.uiBase || '').replace(/\/ui\/?$/, '');
            audio.src = base && !answer.url.startsWith(base + '/') ? base + answer.url : answer.url;
            audio.hidden = false;
            audio.play().catch(() => {});
            status(previewStatus, '');
        } catch (error) {
            if (error?.name !== 'AbortError') status(previewStatus, error.message || 'The voice could not be previewed.', 'error');
        } finally {
            preview.disabled = false;
        }
    });

    // ---- Export and Import in the header: the saved biography, appearance and speech style only. ----
    const bindTransfer = () => {
        const labels = {bio: 'Biography', appearance: 'Appearance', speech_style: 'Speech style'};
        const names = Object.keys(labels);
        const opener = $('[data-import-player]');
        const message = $('[data-transfer-status]');
        const panel = $('[data-transfer-review]');
        const stage = $('[data-stage-player]');
        const summary = $('[data-transfer-summary]');
        const characterShown = () => !form.closest('[data-save-only]').hidden;
        const invalidText = value => typeof value !== 'string' || /[\0\uD800-\uDFFF]/u.test(value) || value.length > 20000;
        // Check the largest save this file could require on another Player page.
        const fitsSave = data => {
            const expected = Object.fromEntries(Object.keys(data).map(key => [key, revisions[key]]));
            return new Blob([JSON.stringify({...data, expected_revisions: expected})]).size <= 262144;
        };
        const mayImport = () => !signal.aborted && root.isConnected && characterShown() && !characterDirty();
        let selection = null;
        let draft = null;
        const reset = text => {
            selection = draft = null;
            panel.hidden = true;
            summary.textContent = '';
            status(message, text);
        };
        invalidateImport = () => {
            if (selection) reset('Import stopped. Finish editing before importing a file.');
        };
        $('[data-export-player]').addEventListener('click', () => {
            if (busy || pending) return status(message, 'Resolve the current save before exporting.');
            const data = Object.fromEntries(names.map(key => [key, saved[key]]));
            const invalid = names.find(key => invalidText(data[key]));
            if (invalid) return status(message, labels[invalid] + ' exceeds the editor limits. No file was exported.', 'error');
            if (!fitsSave(data)) return status(message, 'The saved text is too large to import together. No file was exported.', 'error');
            const file = JSON.stringify({format: 'SYNTH-settings', version: 1, scope: 'player', data}, null, 2);
            const link = document.createElement('a');
            link.href = URL.createObjectURL(new Blob([file], {type: 'application/json'}));
            link.download = 'SYNTH_Player.json';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 30000);
            status(message, 'Exported saved text. Unsaved edits were excluded.');
        });
        opener.addEventListener('click', () => {
            reset('');
            if (!characterShown()) return status(message, 'Load a save to import into its character.');
            if (!mayImport()) return status(message, 'Finish editing before importing a file.');
            const picker = document.createElement('input');
            picker.type = 'file';
            picker.accept = '.json,application/json';
            selection = picker;
            picker.addEventListener('cancel', () => {
                if (selection === picker) reset('Import cancelled.');
            });
            picker.addEventListener('change', async () => {
                const file = picker.files[0];
                if (selection !== picker || !mayImport() || !file) return;
                if (file.size > 524288) return reset('Choose a Player file up to 512 KiB.');
                let parsed;
                try {
                    const bytes = await file.arrayBuffer();
                    parsed = JSON.parse(new TextDecoder('utf-8', {fatal: true}).decode(bytes));
                } catch {
                    if (selection === picker && mayImport()) reset('Choose a valid UTF-8 JSON file.');
                    return;
                }
                if (selection !== picker || !mayImport()) return;
                const data = parsed?.data;
                if (parsed?.format !== 'SYNTH-settings' || parsed.version !== 1 || parsed.scope !== 'player'
                    || !data || typeof data !== 'object' || Array.isArray(data)) {
                    return reset('Choose a SYNTH Player export (version 1).');
                }
                const edits = [];
                for (const key of names) {
                    if (!Object.hasOwn(data, key)) continue;
                    const value = data[key];
                    if (invalidText(value)) {
                        return reset('Invalid ' + key + '. Use text up to 20,000 characters.');
                    }
                    const text = value.replace(/\r\n?/g, '\n');
                    if (text !== saved[key]) edits.push([key, text]);
                }
                if (!fitsSave(Object.fromEntries(edits))) return reset('The edited text is too large to save together.');
                const skipped = Object.keys(data).filter(key => !names.includes(key));
                const shown = skipped.slice(0, 5).map(key => key.slice(0, 64));
                const more = skipped.length > shown.length ? ' and ' + (skipped.length - shown.length) + ' more' : '';
                draft = edits;
                summary.textContent = file.name + ' · Changed fields: ' + edits.length
                    + (edits.length ? ' (' + edits.map(([key]) => labels[key]).join(', ') + ')' : '')
                    + '. Skipped fields: ' + skipped.length + (shown.length ? ' (' + shown.join(', ') + more + ')' : '') + '.';
                stage.disabled = !edits.length;
                panel.hidden = false;
                (edits.length ? stage : $('[data-cancel-player]')).focus();
            }, {once: true});
            picker.click();
        });
        $('[data-cancel-player]').addEventListener('click', () => {
            reset('Import cancelled.');
            opener.focus();
        });
        stage.addEventListener('click', () => {
            if (!draft?.length || !mayImport()) return invalidateImport();
            const first = draft[0][0];
            for (const [key, text] of draft) node(key).value = text;
            reset('');
            status(line, 'Text staged. Review your edits, then Save to apply them.');
            refreshSave();
            node(first).focus();
        });
        transfer.hidden = false;
    };

    // ---- Stats and Inventory: the game's last report, read only. ----
    const SURVIVAL = {
        hunger: ['Hunger', ['Well fed', 'Peckish', 'Hungry', 'Starving', 'Critically starving', 'Dying of starvation']],
        dehydration: ['Thirst', ['Hydrated', 'Thirsty', 'Dehydrated', 'Severely dehydrated', 'Critically dehydrated', 'Dying of dehydration']],
        sleep_deprivation: ['Sleep', ['Well rested', 'Tired', 'Sleep deprived', 'Severely sleep deprived', 'Critically sleep deprived', 'Near collapse']],
        radiation: ['Radiation', ['No radiation sickness', 'Minor radiation poisoning', 'Advanced radiation poisoning', 'Critical radiation poisoning', 'Deadly radiation poisoning', 'Fatal radiation exposure']],
    };
    const label = key => String(key).replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
    const card = (title, ...body) => h('div', {class: 'pl-game-card player-game-block'}, h('h3', {text: title}), ...body);
    const pairs = list => h('ul', {class: 'player-game-list'}, ...list.map(([name, value]) => h('li', {}, h('span', {text: name}), h('strong', {text: String(value)}))));
    const renderGame = game => {
        const stats = game.stats ?? {};
        const survival = game.survival ?? {};
        const inventory = Array.isArray(game.inventory) ? [...game.inventory] : Object.values(game.inventory ?? {});
        const equipment = Object.entries(game.equipment ?? {}).filter(([, value]) => value !== '' && value !== null && typeof value !== 'object');
        const skills = Object.entries(game.skills ?? {}).filter(([, value]) => Number.isFinite(Number(value)));
        const cards = [];
        if (Object.keys(stats).length) {
            const ratio = (a, b) => `${Math.round(Number(stats[a] ?? 0))} / ${Math.round(Number(stats[b] ?? 0))}`;
            cards.push(card('Character', pairs([['Level', Number(stats.level ?? 1)], ['Health', ratio('health', 'health_max')],
                ['Action Points', ratio('action_points', 'action_points_max')], ['Karma', Number(stats.karma ?? 0)]])));
        }
        if (Object.keys(survival).length) {
            const list = [['Hardcore mode', survival.hardcore_enabled ? 'On' : 'Off']];
            for (const [key, [name, stages]] of Object.entries(SURVIVAL)) {
                const item = key === 'radiation' ? survival.radiation : survival.needs?.[key];
                if (!item) continue;
                const stage = Math.max(0, Math.min(5, Number(item.stage ?? 0) | 0));
                list.push([name, `${stages[stage]} (${Math.round(Number(item.value ?? 0) * 10) / 10}${key === 'radiation' ? ' rads' : ''})`]);
            }
            cards.push(card('Survival', pairs(list), survival.updated_at ? h('p', {class: 'synth-muted player-game-missing', text: 'Synced ' + localTime(survival.updated_at)}) : ''));
        }
        if (equipment.length) cards.push(card('Equipment', pairs(equipment.map(([slot, item]) => [label(slot), item]))));
        if (skills.length) cards.push(card('Skills', pairs(skills.sort((a, b) => Number(b[1]) - Number(a[1])).map(([name, value]) => [label(name), Math.round(Number(value))]))));
        if (inventory.length) {
            inventory.sort((a, b) => String(a?.name ?? '').localeCompare(String(b?.name ?? '')));
            cards.push(card(`Inventory (${inventory.length})`, h('ul', {class: 'player-game-list player-game-scroll'},
                ...inventory.map(item => h('li', {}, h('span', {text: item?.name || 'Unknown item'}), h('span', {class: 'synth-muted', text: '×' + (Number(item?.count ?? 1) | 0)}))))));
        }
        $('[data-game]').replaceChildren(...(cards.length ? cards : [empty('Nothing reported yet. Load a save; the game sends stats, survival, equipment and inventory as you play.')]));
    };

    const when = value => { const d = new Date(String(value ?? '')); return Number.isNaN(d.getTime()) ? '' : d.toLocaleString(); };

    // ---- Portrait: automatic Afterglow portrait + pinned gallery picture (captures, uploads, tool outputs). ----
    const gallery = $('[data-player-gallery]');
    const portraitLine = $('[data-portrait-status]');
    const portrait = $('[data-player-portrait]');
    const diaryPortrait = $('[data-diary-portrait]');
    const resetPortrait = $('[data-reset-portrait]');
    const pick = $('[data-photo-pick]');
    const refreshBtn = $('[data-photo-refresh]');
    const copyBtn = $('[data-photo-copy]');
    const describeBtn = $('[data-photo-describe]');
    const photoHint = $('[data-photo-hint]');
    const previewBox = $('[data-photo-preview]');
    const previewText = $('[data-photo-preview-text]');
    const applyPreviewBtn = $('[data-photo-apply]');
    const cancelPreviewBtn = $('[data-photo-cancel]');
    const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui$/, '');
    let selection = null;
    let displayedScope = null;
    let activePlaythroughId = null;
    let selectedPlaythroughId = new URLSearchParams(location.search).get('playthrough') || '';
    let request = null;
    let refreshPollTimer = null;

    const clearGallery = () => {
        selection = null;
        if (refreshPollTimer) { clearTimeout(refreshPollTimer); refreshPollTimer = null; }
        for (const btn of [resetPortrait, refreshBtn, copyBtn, describeBtn]) if (btn) btn.disabled = true;
        gallery.replaceChildren();
        for (const img of [portrait, diaryPortrait]) {
            img.hidden = true;
            img.removeAttribute('src');
        }
    };
    const invalidateGallery = () => {
        displayedScope = null;
        request?.abort();
        clearGallery();
        pick.disabled = true;
        status(portraitLine, 'Gallery unavailable. Save or copy your edits before reloading Player.', 'error');
    };

    const paintPortraitState = p => {
        selection = p;
        const effective = p?.effective_url ? appBase + '/' + String(p.effective_url).replace(/^\/+/, '') : '';
        const hasPortrait = Boolean(effective);
        const pinned = Boolean(p?.pinned);
        const isLive = Boolean(p?.active);
        const queued = Boolean(p?.refresh_requested);

        for (const img of [portrait, diaryPortrait]) {
            if (hasPortrait) {
                img.onerror = () => { img.hidden = true; };
                img.src = effective;
                img.hidden = false;
            } else {
                img.hidden = true;
                img.removeAttribute('src');
            }
        }
        if (refreshBtn) refreshBtn.disabled = !isLive || queued;
        if (resetPortrait) {
            resetPortrait.hidden = !pinned;
            resetPortrait.disabled = !pinned;
        }
        if (copyBtn) copyBtn.disabled = !hasPortrait;
        if (describeBtn) describeBtn.disabled = !hasPortrait;
        if (photoHint) photoHint.hidden = hasPortrait;

        const msg = queued
            ? 'Refresh queued. A new Afterglow portrait is taken automatically in game when you resume play.'
            : pinned ? 'Gallery selection'
            : hasPortrait ? 'Automatic portrait'
            : isLive ? 'Resume Fallout 4 with Afterglow to take an automatic portrait, or choose a picture from Gallery.'
            : 'Choose a picture from Gallery or load this character in Fallout 4.';
        status(portraitLine, msg + (pinned && queued ? ' Your gallery selection stays pinned.' : ''));

        if (queued && isLive && !signal.aborted) {
            if (refreshPollTimer) clearTimeout(refreshPollTimer);
            refreshPollTimer = setTimeout(() => { if (!signal.aborted && !request) showGallery(); }, 4000);
        }

        // Populate unified gallery picker: PipVision captures + Gallery uploads/tool results.
        gallery.replaceChildren();
        const items = Array.isArray(p?.items) ? p.items : [];
        const files = Array.isArray(p?.files) ? p.files : [];
        const addChoice = (src, label, isCurrent, onPick) => {
            const image = h('img', {alt: (isCurrent ? 'Pinned: ' : 'Pin: ') + label, loading: 'lazy'});
            const button = h('button', {type: 'button', class: 'btn-sm', title: label}, image);
            button.disabled = true;
            image.onload = () => { button.disabled = isCurrent || !gallery.contains(button); };
            image.onerror = () => { button.textContent = 'Unavailable'; };
            image.src = src;
            button.addEventListener('click', onPick);
            gallery.append(button);
        };
        for (const item of items) {
            const label = [item.subject_name, item.location_name, item.captured_at].filter(Boolean).join(' · ') || 'PipVision picture';
            const isCurrent = p.selected && String(item.id) === String(p.selected) && !p.selected_file;
            addChoice(appBase + '/media.php/' + item.media_id, label, isCurrent, () => {
                runPortraitAction({action: 'choose', capture_id: String(item.id), playthrough_id: p.playthrough})
                    .then(ok => { if (ok) { gallery.hidden = true; pick.setAttribute('aria-expanded', 'false'); } });
            });
        }
        for (const file of files) {
            const src = appBase + '/data/pictures/gallery/' + String(file.path).split('/').map(encodeURIComponent).join('/');
            const isCurrent = p.selected_file === file.path;
            addChoice(src, file.name || file.path, isCurrent, () => {
                runPortraitAction({action: 'choose', file_path: file.path, playthrough_id: p.playthrough})
                    .then(ok => { if (ok) { gallery.hidden = true; pick.setAttribute('aria-expanded', 'false'); } });
            });
        }
        if (!items.length && !files.length) gallery.append(h('p', {class: 'synth-muted', text: 'No pictures yet. Upload in PipVision Gallery or capture in game.'}));
    };

    async function showGallery() {
        const pt = selectedPlaythroughId || activePlaythroughId;
        if (request || (!displayedScope && !pt) || signal.aborted) return;
        const current = new AbortController();
        request = current;
        const cancel = () => current.abort();
        signal.addEventListener('abort', cancel, {once: true});
        pick.disabled = true;
        status(portraitLine, 'Loading portrait…');
        try {
            const query = pt ? '?playthrough=' + encodeURIComponent(pt) : '';
            const answer = await api.json(url.root('/player/portrait') + query, {signal: current.signal});
            if (current.signal.aborted) return;
            if (answer?.ok !== true || !answer.portrait) {
                status(portraitLine, 'No portrait stored for this save yet.');
                return;
            }
            paintPortraitState(answer.portrait);
        } catch {
            if (!current.signal.aborted) status(portraitLine, 'Could not load the portrait. Open Gallery again to retry.', 'error');
        } finally {
            signal.removeEventListener('abort', cancel);
            if (request === current) {
                request = null;
                pick.disabled = signal.aborted;
            }
        }
    }

    async function runPortraitAction(body) {
        if (request || signal.aborted) return false;
        const current = new AbortController();
        request = current;
        const cancel = () => current.abort();
        signal.addEventListener('abort', cancel, {once: true});
        for (const btn of [pick, resetPortrait, refreshBtn, copyBtn, describeBtn]) if (btn) btn.disabled = true;
        status(portraitLine, body.action === 'describe' ? 'Describing appearance with your vision connector…'
            : body.action === 'copy' ? 'Saving a copy to the gallery…'
            : body.action === 'refresh' ? 'Queuing portrait refresh…' : 'Updating portrait…');
        try {
            const answer = await api.json(url.root('/player/portrait'), {method: 'POST', purpose: api.EDIT, body, signal: current.signal});
            if (current.signal.aborted) return false;
            if (body.action === 'describe') {
                if (previewText) previewText.textContent = answer.description || '';
                if (previewBox) previewBox.hidden = !answer.description;
                if (selection) paintPortraitState(selection);
                status(portraitLine, 'Review the draft appearance below and click Use In Draft to copy it into Appearance.');
                return true;
            }
            if (answer.portrait) paintPortraitState(answer.portrait);
            if (body.action === 'copy') toast('Saved a copy of the player portrait to the gallery.');
            if (body.action === 'refresh') toast('Portrait refresh queued for the game.');
            return true;
        } catch (error) {
            if (!current.signal.aborted) {
                status(portraitLine, error?.message || 'The portrait action could not complete.', 'error');
                if (selection) paintPortraitState(selection);
            }
            return false;
        } finally {
            signal.removeEventListener('abort', cancel);
            if (request === current) {
                request = null;
                pick.disabled = signal.aborted;
            }
        }
    }

    signal.addEventListener('abort', clearGallery, {once: true});
    pick.addEventListener('click', () => {
        const open = gallery.hidden;
        gallery.hidden = !open;
        pick.setAttribute('aria-expanded', String(open));
        if (open) showGallery();
    });
    resetPortrait.addEventListener('click', () => {
        if (selection?.playthrough) runPortraitAction({action: 'automatic', playthrough_id: selection.playthrough});
    });
    refreshBtn?.addEventListener('click', () => {
        if (selection?.playthrough) runPortraitAction({action: 'refresh', playthrough_id: selection.playthrough});
    });
    copyBtn?.addEventListener('click', () => {
        if (selection?.playthrough) runPortraitAction({action: 'copy', playthrough_id: selection.playthrough});
    });
    describeBtn?.addEventListener('click', () => {
        if (!selection?.playthrough) return;
        if (!window.confirm('Send this portrait to your vision connector once to draft an Appearance description? This may be a paid call.')) return;
        runPortraitAction({action: 'describe', playthrough_id: selection.playthrough});
    });
    applyPreviewBtn?.addEventListener('click', () => {
        const text = previewText?.textContent?.trim() || '';
        const field = node('appearance');
        if (field && text) {
            field.value = text;
            field.dispatchEvent(new Event('input', {bubbles: true}));
            field.focus();
            toast('Copied into Appearance draft. Click Save Character to keep it.');
        }
        if (previewBox) previewBox.hidden = true;
    });
    cancelPreviewBtn?.addEventListener('click', () => { if (previewBox) previewBox.hidden = true; });

    // ---- Manual Player Diary: Preview events & Write an entry now ----
    const diaryPreviewBtn = $('[data-diary-preview]');
    const diaryWriteBtn = $('[data-diary-write]');
    const diaryManualStatus = $('[data-diary-manual-status]');
    const diaryPreviewBox = $('[data-diary-preview-box]');
    let diaryFingerprint = null;
    const renderDiaryEntries = list => {
        $('[data-diary]').replaceChildren(list.length ? h('ul', {class: 'pl-diary'}, ...list.map(entry => h('li', {},
            h('details', {},
                h('summary', {}, h('strong', {text: entry.topic || 'Diary entry'}), h('span', {class: 'synth-muted', text: ' · ' + [when(entry.written_at), entry.location].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text: entry.content})))))
            : empty('No diary entries written yet.'));
    };
    diaryPreviewBtn?.addEventListener('click', async () => {
        diaryPreviewBtn.disabled = true;
        status(diaryManualStatus, 'Reading recent events…');
        try {
            const answer = await api.json(url.root('/player/diary'), {method: 'POST', purpose: api.EDIT, body: {action: 'preview'}, signal});
            diaryFingerprint = answer.fingerprint || null;
            const list = Array.isArray(answer.events) ? answer.events : [];
            const conn = answer.connector ? `${answer.connector.label || 'Connector #' + answer.connector.id}${answer.connector.model ? ' (' + answer.connector.model + ')' : ''}` : 'None configured';
            diaryPreviewBox.replaceChildren(
                h('p', {class: 'synth-muted', text: `${list.length} recent events · Diary model: ${conn}`}),
                list.length ? h('ul', {}, ...list.map(ev => h('li', {text: (ev.location ? '[' + ev.location + '] ' : '') + ev.text})))
                    : h('p', {class: 'synth-muted', text: 'No recent events recorded yet.'})
            );
            diaryPreviewBox.hidden = false;
            status(diaryManualStatus, list.length ? 'Preview ready.' : 'No events to write about yet.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(diaryManualStatus, error?.message || 'Could not preview events.', 'error');
        } finally {
            diaryPreviewBtn.disabled = false;
        }
    });
    diaryWriteBtn?.addEventListener('click', async () => {
        if (!window.confirm('Write a new player diary entry now using your Diary LLM connector? This sends one model request.')) return;
        diaryWriteBtn.disabled = true;
        if (diaryPreviewBtn) diaryPreviewBtn.disabled = true;
        status(diaryManualStatus, 'Writing diary entry…');
        try {
            const answer = await api.json(url.root('/player/diary'), {
                method: 'POST', purpose: api.EDIT,
                body: {action: 'write', ...(diaryFingerprint ? {fingerprint: diaryFingerprint} : {})},
                signal,
            });
            diaryFingerprint = null;
            if (diaryPreviewBox) diaryPreviewBox.hidden = true;
            toast('Player diary entry written.');
            status(diaryManualStatus, 'Entry saved.');
            const refreshed = await api.json(url.root('/player/summary'), {signal}).catch(() => null);
            if (refreshed?.ok && Array.isArray(refreshed.diary)) renderDiaryEntries(refreshed.diary);
            else if (answer.entry) renderDiaryEntries([answer.entry]);
        } catch (error) {
            if (error?.name !== 'AbortError') status(diaryManualStatus, error?.message || 'Could not write diary entry.', 'error');
        } finally {
            diaryWriteBtn.disabled = false;
            if (diaryPreviewBtn) diaryPreviewBtn.disabled = false;
        }
    });

    // ---- In-game embedded tabs (?ingame) ----
    if (new URLSearchParams(location.search).has('ingame')) {
        const tabBar = $('[data-ingame-tabs]');
        const sectionMap = {
            character: $('[data-character]'),
            voice: $('.player-voice-defaults'),
            diary: $('.player-diary'),
        };
        if (tabBar) {
            tabBar.hidden = false;
            const selectTab = key => {
                for (const [k, nodeEl] of Object.entries(sectionMap)) if (nodeEl) nodeEl.hidden = k !== key;
                tabBar.querySelectorAll('[data-ingame-tab]').forEach(btn => btn.setAttribute('aria-pressed', String(btn.dataset.ingameTab === key)));
            };
            tabBar.querySelectorAll('[data-ingame-tab]').forEach(btn => btn.addEventListener('click', () => selectTab(btn.dataset.ingameTab)));
            selectTab('character');
        }
    }

    const localTime = seconds => (Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toLocaleString() : '');
    const empty = text => h('p', {class: 'synth-muted', text});

    (async () => {
        const loading = $('[data-status]');
        const scopeNote = $('[data-scope-note]');
        let data;
        let active = null;
        let saves = 0;
        let savesFailed = false;
        try {
            const [summary, connectors, current, any, config] = await Promise.all([
                api.json(url.root('/player/summary'), {signal}),
                api.json(url.edit('/tts-connector') + '?limit=500&order=id', {signal}).catch(() => ({items: []})),
                api.json(url.edit('/playthrough-profile?limit=1&filter[is_active]=true'), {signal}).catch(() => null),
                api.json(url.edit('/playthrough-profile?limit=100&order=-last_gamets'), {signal}).catch(() => null),
                api.json(url.edit('/config'), {signal}).catch(() => null),
            ]);
            if (signal.aborted) return;
            data = summary;
            savesFailed = !current || !any;
            const allSaves = Array.isArray(any?.items) ? any.items : [];
            active = current?.items?.[0] ?? null;
            if (active?.name) activePlaythroughId = String(active.name);
            saves = Number(any?.total) || allSaves.length;
            const savePicker = $('[data-save-picker]');
            const savePickerWrap = $('[data-save-picker-wrap]');
            if (savePicker && savePickerWrap && allSaves.length > 1) {
                savePicker.replaceChildren(...allSaves.map(item => h('option', {
                    value: String(item.name || item.id),
                    text: (item.player_name ? item.player_name + ' · ' : '') + (item.name || 'Save #' + item.id) + (item.is_active ? ' (Playing now)' : ''),
                    selected: selectedPlaythroughId ? String(item.name || item.id) === selectedPlaythroughId : Boolean(item.is_active),
                })));
                savePickerWrap.hidden = false;
                savePicker.addEventListener('change', () => {
                    const nextUrl = new URL(location.href);
                    if (savePicker.value) nextUrl.searchParams.set('playthrough', savePicker.value);
                    else nextUrl.searchParams.delete('playthrough');
                    location.href = nextUrl.toString();
                });
            }
            configItems = new Map((Array.isArray(config?.items) ? config.items : [])
                .filter(item => CONFIG_ROWS.includes(item?.key)).map(item => [item.key, item]));
            for (const item of connectors.items ?? []) {
                drivers.set(String(item.id), String(item.driver ?? ''));
                connectorSelect.append(h('option', {value: String(item.id), text: item.label || 'Connector #' + item.id}));
            }
        } catch (error) {
            if (error?.name !== 'AbortError') {
                status(loading, error.message || 'The player could not be read.', 'error');
                status(scopeNote, '');
                status($('[data-voice]'), 'Voice settings could not be read.', 'error');
            }
            return;
        }
        status(loading, '');
        loading.hidden = true;

        // Header and Save bar: the player name and the facts the game reported, read only.
        const player = data.player ?? {};
        const stats = data.game?.stats ?? {};
        const name = String(player.name || active?.player_name || '').trim();
        const level = Number.isInteger(Number(stats.level)) && Number(stats.level) > 0 ? String(Number(stats.level)) : '';
        const playerName = $('[data-player-name]');
        playerName.textContent = name;
        playerName.hidden = !active || !name;
        if (active) {
            const chip = $('[data-save-chip]');
            chip.textContent = [active.name || name || 'New game', name && name !== active.name ? name : '', level ? 'Level ' + level : '']
                .filter(Boolean).join(' · ');
            chip.hidden = false;
            $('[data-scope-label]').hidden = true;
            $('[data-fact="character"]').textContent = name || 'Not reported yet';
            $('[data-fact="level"]').textContent = level || 'Not reported yet';
            $('[data-fact="id"]').textContent = 'Save ID: ' + String(active.id ?? '');
            $('[data-save-details]').hidden = false;
            status(scopeNote, '');
            scopeNote.hidden = true;
            $('[data-photo-name]').textContent = name || 'Player';
            $('[data-photo-facts]').textContent = level ? 'Level ' + level : '';
        } else {
            status(scopeNote, savesFailed ? 'Saves could not be read.' : saves ? 'No save is playing now. Load one in Fallout 4 to edit its character.'
                : 'No save yet. Load a game to start one.', savesFailed ? 'error' : '');
        }
        for (const section of $$('[data-save-only]')) section.hidden = !active;

        for (const input of fields) {
            fill(input, player[input.dataset.field]);
            saved[input.dataset.field] = valueOf(input);
        }
        if (validSummary(data)) revisions = data.revisions;
        else status(line, 'Saving unavailable. Reload with matching Player assets and server.', 'error');

        // Voice rows: the player voice fields, and each Global Setting row that was read.
        const voice = data.voice ?? {};
        $('[data-voice]').hidden = true;
        $('[data-voice-main]').hidden = false;
        moreDetails.hidden = false;
        for (const rowForm of $$('form[data-row]')) {
            const config = CONFIG_ROWS.includes(rowForm.dataset.row);
            const item = configItems.get(rowForm.dataset.row);
            if (config && (!item || typeof item.revision !== 'string')) {
                rowForm.remove();
                continue;
            }
            const row = makeRow(rowForm, config ? 'config' : 'background');
            if (config) {
                row.saved = item.value === true;
                row.fallback = item.default === true;
                row.revision = item.revision;
            } else if (revisions) {
                row.show(voice[row.key]);
                row.saved = row.read();
                row.revision = revisions[row.key];
            }
            row.show(row.saved);
            rows.push(row);
        }
        for (const row of rows) row.paint();
        syncEleven();

        if (active && typeof data.portrait_scope === 'string' && /^[a-f0-9]{64}$/.test(data.portrait_scope) && validSummary(data)) {
            displayedScope = data.portrait_scope;
            showGallery();
        } else if (selectedPlaythroughId || activePlaythroughId) {
            showGallery();
        } else if (active) invalidateGallery();
        refreshSave();
        refreshDiary();
        if (revisions) bindTransfer();
        if (!active) return;
        renderGame(data.game ?? {});

        const entries = Array.isArray(data.diary) ? data.diary : [];
        $('[data-diary]').replaceChildren(entries.length ? h('ul', {class: 'pl-diary'}, ...entries.map(entry => h('li', {},
            h('details', {},
                h('summary', {}, h('strong', {text: entry.topic}), h('span', {class: 'synth-muted', text: ' · ' + [when(entry.written_at), entry.location].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text: entry.content})))))
            : empty(player.diary_enabled ? 'No diary entries written yet.' : 'The diary is off. Turn on Diary on and save.'));

        const quests = Array.isArray(data.quests) ? data.quests : [];
        $('[data-quests]').replaceChildren(quests.length ? h('ul', {class: 'hd-quests'}, ...quests.map(q => h('li', {},
            h('p', {class: 'hd-quest-name'}, h('strong', {text: q.name || 'Unnamed quest'}), q.status === 'selected' ? h('span', {class: 'synth-pill is-ok', text: 'Tracked'}) : '',
                q.id ? h('span', {class: 'synth-mono synth-muted', text: q.id}) : ''),
            h('ul', {class: 'pl-objectives'}, h('li', {text: q.objective || 'No current objective reported.'})))))
            : empty('No tracked quests yet. They appear once the game sends the quest log.'));

        const readables = Array.isArray(data.readables) ? data.readables : [];
        $('[data-readables]').replaceChildren(readables.length ? h('ul', {class: 'pl-readables'}, ...readables.map(item => {
            const text = String(item.text ?? '');
            const title = text.length > 140 ? text.slice(0, 139) + '…' : text;
            return h('li', {}, h('details', {},
                h('summary', {}, h('span', {text: title}), h('span', {class: 'synth-muted', text: ' · ' + [item.location, localTime(item.localts)].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text})));
        })) : empty('Nothing read yet. Notes, terminal entries, magazines and holotapes appear here after your character reads them.'));
        // A #active-quests or #player-books link (Home) scrolls to that card once the summary revealed it, as in CHIM.
        if (!signal.aborted && ['#active-quests', '#player-books'].includes(location.hash)) {
            $(location.hash)?.scrollIntoView({block: 'start'});
        }
    })();

    return release;
});
