/**
 * Player (templates/player.twig): GET /api/v1/player/summary fills the background form, the newest player diary
 * entries, the reported quests and the newest reads. Save sends only the changed background fields with
 * PATCH /api/v1/player/background ({purpose: SynthUi.api.EDIT}); leaving with unsaved changes asks first. R13c: the player
 * voice fields save the same way (TTS connectors from the edit API), Preview speaks the saved voice (POST /api/v1/tts/studio)
 * and Generate asks for a speech style (POST /api/v1/player/speech-style), each only when pressed and with the session
 * token; Stats & Inventory shows what the game last reported.
 */
SynthUi.page('player', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, guard, toast} = ctx;
    const $ = selector => root.querySelector(selector);
    const form = $('[data-background]');
    const save = $('[data-save]');
    const fields = [...form.querySelectorAll('[data-field]')].filter(node => !node.readOnly);
    const valueOf = node => (node.type === 'checkbox' ? node.checked : node.value);
    const saved = {};
    const line = $('[data-save-status]');
    const check = $('[data-check-saved]');
    const review = $('[data-review]');
    const load = $('[data-load-saved]');
    const keep = $('[data-keep-draft]');
    const keys = fields.map(node => node.dataset.field);
    let revisions = null;
    let busy = false;
    let pending = null;
    let latest = null;
    let uncertain = false;

    // A partial or mixed-version response cannot establish a safe baseline.
    const exact = (map, names) => map && typeof map === 'object' && !Array.isArray(map)
        && Object.keys(map).length === names.length && names.every(key => Object.hasOwn(map, key));
    const validTokens = (map, names) => exact(map, names)
        && names.every(key => typeof map[key] === 'string' && /^[a-f0-9]{64}$/.test(map[key]));
    const validSummary = data => data?.ok === true && validTokens(data.revisions, keys) && fields.every(node => {
        const key = node.dataset.field;
        const value = key.startsWith('tts_') ? data.voice?.[key] : data.player?.[key];
        return typeof value === typeof valueOf(node);
    });
    const changes = () => Object.fromEntries(fields.filter(node => valueOf(node) !== saved[node.dataset.field])
        .map(node => [node.dataset.field, valueOf(node)]));
    const dirty = () => !form.hidden && (busy || pending !== null || Object.keys(changes()).length > 0);
    const previewStatus = $('[data-preview-status]');
    let previewNeedsSave = false;
    const transfer = $('[data-player-transfer]');
    let invalidateImport = null;
    const refreshSave = () => {
        if (dirty()) invalidateImport?.();
        save.disabled = !revisions || busy || !!pending || !dirty();
        if (check) {
            check.hidden = !pending;
            check.disabled = busy;
        }
        if (!dirty() && previewNeedsSave) {
            status(previewStatus, '');
            previewNeedsSave = false;
        }
    };
    form.addEventListener('input', refreshSave);
    form.addEventListener('change', refreshSave);
    const release = guard(dirty);

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!revisions || busy || pending) return;
        const draft = changes();
        const names = Object.keys(draft);
        if (!names.length) return;
        // Voice overrides are stored trimmed. Keep the original input to detect later typing.
        const values = Object.fromEntries(names.map(key => [key, key.startsWith('tts_')
            ? draft[key].replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, '') : draft[key]]));
        const expected = Object.fromEntries(names.map(key => [key, revisions[key]]));
        uncertain = false;
        busy = true;
        refreshSave();
        status(line, 'Saving…');
        try {
            const {status: code, data} = await api.send(url.root('/player/background'), {
                method: 'PATCH', body: {...values, expected_revisions: expected}, purpose: api.EDIT, signal,
            });
            if (signal.aborted) return;
            if (code === 409) {
                pending = {values, draft};
                status(line, 'Saved fields changed elsewhere. Check saved to review your draft.', 'error');
                return;
            }
            if ([400, 403, 413, 422].includes(code) && data?.ok === false) {
                status(line, 'Save refused. Your draft is still here. ' + (data.error || ''), 'error');
                return;
            }
            if (code !== 200 || data?.ok !== true || !Array.isArray(data.saved) || data.saved.length !== names.length
                || !exact(data.values, names) || !validTokens(data.revisions, names)
                || !names.every(key => data.saved.includes(key) && data.values[key] === values[key])) {
                throw new Error();
            }
            for (const key of names) {
                const node = form.querySelector('[data-field="' + key + '"]');
                if (values[key] !== draft[key] && valueOf(node) === draft[key]) node.value = values[key];
                saved[key] = values[key];
                revisions[key] = data.revisions[key];
            }
            status(line, Object.keys(changes()).length ? 'Saved. Newer edits are unsaved.' : 'Saved.');
            toast('Player background saved.');
        } catch {
            if (signal.aborted) return;
            pending = {values, draft};
            uncertain = true;
            status(line, 'Save unconfirmed. Check saved before saving again.', 'error');
        } finally {
            busy = false;
            refreshSave();
        }
    });

    // Read only. Never silently adopt a conflicting revision or refresh unrelated fields.
    check?.addEventListener('click', async () => {
        if (busy || !pending) return;
        busy = true;
        latest = null;
        review.hidden = true;
        refreshSave();
        status(line, 'Checking saved fields…');
        try {
            const data = await api.json(url.root('/player/summary'), {signal});
            if (signal.aborted) return;
            if (gallery && displayedScope && data?.portrait_scope !== displayedScope) invalidateGallery();
            if (!validSummary(data)) throw new Error();
            const rows = [];
            for (const key of Object.keys(pending.values)) {
                const value = key.startsWith('tts_') ? data.voice[key] : data.player[key];
                const node = form.querySelector('[data-field="' + key + '"]');
                if (value === pending.values[key]) {
                    // Normalize only the submitted input, preserving any later typing.
                    if (value !== pending.draft[key] && valueOf(node) === pending.draft[key]) node.value = value;
                    saved[key] = value;
                    revisions[key] = data.revisions[key];
                    delete pending.values[key];
                    continue;
                }
                const label = node.labels[0]?.textContent.trim() || key;
                rows.push(h('label', {}, 'Saved · ' + label, h('textarea', {readonly: true, rows: 3,
                    text: typeof value === 'boolean' ? (value ? 'On' : 'Off') : value})));
            }
            if (!rows.length) {
                pending = null;
                status(line, Object.keys(changes()).length ? 'Submitted values match. Your draft still differs.' : 'Checked fields match.');
                return;
            }
            latest = data;
            $('[data-saved-fields]').replaceChildren(...rows);
            review.hidden = false;
            status(line, 'Review the saved fields below. Your draft is unchanged.'
                + (uncertain ? ' The original save may still finish later.' : ''));
            review.focus();
        } catch {
            if (!signal.aborted) status(line, 'Could not check saved fields. Your draft is here. Try Check saved again.', 'error');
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
            const node = form.querySelector('[data-field="' + key + '"]');
            const value = key.startsWith('tts_') ? latest.voice[key] : latest.player[key];
            if (useSaved) {
                // Match initial load. Browsers can sanitize numbers and strip line breaks from inputs.
                fill(node, value);
                saved[key] = valueOf(node);
            } else {
                // Keep the draft and compare it with the checked value using textarea line endings.
                saved[key] = node.tagName === 'TEXTAREA' ? value.replace(/\r\n?/g, '\n') : value;
            }
            revisions[key] = latest.revisions[key];
        }
        latest = pending = null;
        review.hidden = true;
        syncEleven();
        refreshSave();
        status(line, (dirty() ? 'Draft ready. Save to apply your edits.' : 'Checked fields match.')
            + (uncertain ? ' The original save may still finish later.' : ''));
        (dirty() ? save : line).focus();
    };
    load?.addEventListener('click', () => resolve(true));
    keep?.addEventListener('click', () => resolve(false));

    // ---- Player voice: the ElevenLabs overrides show only for an ElevenLabs connector. ----
    const connectorSelect = $('[data-field="tts_connector_id"]');
    const drivers = new Map();
    const fill = (node, value) => {
        if (node === connectorSelect && value && ![...node.options].some(option => option.value === value)) {
            node.append(h('option', {value, text: '#' + value + ' (missing)'}));
        }
        if (node.type === 'checkbox') node.checked = value === true;
        else node.value = typeof value === 'string' ? value : '';
    };
    const syncEleven = () => { $('[data-eleven]').hidden = !/elevenlabs/i.test(drivers.get(connectorSelect.value) ?? ''); };
    connectorSelect.addEventListener('change', syncEleven);
    const csrf = root.dataset.csrf || '';
    const preview = $('[data-preview]');
    preview.addEventListener('click', async () => {
        const line = previewStatus;
        previewNeedsSave = dirty();
        if (previewNeedsSave) {
            status(line, 'Save first: Preview speaks the saved voice.', 'error');
            line.scrollIntoView({block: 'nearest'});
            return;
        }
        preview.disabled = true;
        status(line, 'Speaking the test line…');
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
            status(line, '');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The voice could not be previewed.', 'error');
        } finally {
            preview.disabled = false;
        }
    });
    // Only the matching template exposes transfer, and only after a revisioned summary.
    const bindTransfer = () => {
        const labels = {bio: 'Biography', appearance: 'Appearance', speech_style: 'Speech style'};
        const names = Object.keys(labels);
        const opener = $('[data-import-player]');
        const message = $('[data-transfer-status]');
        const panel = $('[data-transfer-review]');
        const stage = $('[data-stage-player]');
        const summary = $('[data-transfer-summary]');
        const invalidText = value => typeof value !== 'string' || /[\0\uD800-\uDFFF]/u.test(value) || value.length > 20000;
        // Check the largest save this file could require on another Player page.
        const fitsSave = data => {
            const expected = Object.fromEntries(Object.keys(data).map(key => [key, revisions[key]]));
            return new Blob([JSON.stringify({...data, expected_revisions: expected})]).size <= 262144;
        };
        const mayImport = () => !signal.aborted && root.isConnected && !dirty() && !generate.disabled;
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
            for (const [key, text] of draft) form.querySelector('[data-field="' + key + '"]').value = text;
            reset('');
            status(line, 'Text staged. Review your edits, then Save to apply them.');
            refreshSave();
            form.querySelector('[data-field="' + first + '"]').focus();
        });
        transfer.hidden = false;
    };

    const generate = $('[data-generate]');
    generate.addEventListener('click', async () => {
        const line = $('[data-generate-status]') || $('[data-save-status]');
        const speech = $('[data-field="speech_style"]');
        const original = speech.value;
        generate.disabled = true;
        invalidateImport?.();
        status(line, 'Generating a speech style…');
        try {
            const response = await api.send(url.root('/player/speech-style'), {method: 'POST', purpose: api.EDIT, signal,
                body: {csrf_token: csrf, player_guidance: $('[data-guidance]').value, current_speech_style: speech.value}});
            const answer = response.data ?? {};
            const text = answer.new_value ?? '';
            if (!response.ok || answer.status !== 'success' || !text) throw new Error(answer.message || answer.error || 'No speech style came back.');
            if (speech.value !== original) {
                status(line, 'Speech style changed while generating. Your edit was kept.');
                return;
            }
            speech.value = text;
            refreshSave();
            status(line, 'Generated. Save keeps it.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'No speech style came back.', 'error');
        } finally {
            generate.disabled = false;
        }
    });

    // ---- Stats & Inventory: the game's last report, read only. ----
    const SURVIVAL = {
        hunger: ['Hunger', ['Well fed', 'Peckish', 'Hungry', 'Starving', 'Critically starving', 'Dying of starvation']],
        dehydration: ['Thirst', ['Hydrated', 'Thirsty', 'Dehydrated', 'Severely dehydrated', 'Critically dehydrated', 'Dying of dehydration']],
        sleep_deprivation: ['Sleep', ['Well rested', 'Tired', 'Sleep deprived', 'Severely sleep deprived', 'Critically sleep deprived', 'Near collapse']],
        radiation: ['Radiation', ['No radiation sickness', 'Minor radiation poisoning', 'Advanced radiation poisoning', 'Critical radiation poisoning', 'Deadly radiation poisoning', 'Fatal radiation exposure']],
    };
    const label = key => String(key).replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
    const card = (title, ...body) => h('div', {class: 'pl-game-card'}, h('h3', {text: title}), ...body);
    const pairs = list => h('dl', {class: 'pl-pairs'}, ...list.flatMap(([name, value]) => [h('dt', {text: name}), h('dd', {text: String(value)})]));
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
            const rows = [['Hardcore mode', survival.hardcore_enabled ? 'On' : 'Off']];
            for (const [key, [name, stages]] of Object.entries(SURVIVAL)) {
                const item = key === 'radiation' ? survival.radiation : survival.needs?.[key];
                if (!item) continue;
                const stage = Math.max(0, Math.min(5, Number(item.stage ?? 0) | 0));
                rows.push([name, `${stages[stage]} (${Math.round(Number(item.value ?? 0) * 10) / 10}${key === 'radiation' ? ' rads' : ''})`]);
            }
            cards.push(card('Survival', pairs(rows), survival.updated_at ? h('p', {class: 'synth-muted', text: 'Synced ' + localTime(survival.updated_at)}) : ''));
        }
        if (equipment.length) cards.push(card('Equipment', pairs(equipment.map(([slot, item]) => [label(slot), item]))));
        if (skills.length) cards.push(card('Skills', pairs(skills.sort((a, b) => Number(b[1]) - Number(a[1])).map(([name, value]) => [label(name), Math.round(Number(value))]))));
        if (inventory.length) {
            inventory.sort((a, b) => String(a?.name ?? '').localeCompare(String(b?.name ?? '')));
            cards.push(card(`Inventory (${inventory.length})`, h('ul', {class: 'pl-inventory'},
                ...inventory.map(item => h('li', {}, h('span', {text: item?.name || 'Unknown item'}), h('span', {class: 'synth-muted', text: '×' + (Number(item?.count ?? 1) | 0)}))))));
        }
        $('[data-game]').replaceChildren(...(cards.length ? cards : [empty('Nothing reported yet. Load a save; the game sends stats, survival, equipment and inventory as you play.')]));
    };

    const when = value => { const d = new Date(String(value ?? '')); return Number.isNaN(d.getTime()) ? '' : d.toLocaleString(); };
    // Pinning is independent of unsaved biography, diary and voice fields.
    const gallery = $('[data-player-gallery]');
    const portraitLine = $('[data-portrait-status]');
    const portrait = $('[data-player-portrait]');
    const diaryPortrait = $('[data-diary-portrait]');
    const reset = $('[data-reset-portrait]');
    const refresh = $('[data-refresh-gallery]');
    const appBase = String(root.dataset.uiBase ?? '').replace(/\/ui$/, '');
    let selection = null;
    let displayedScope = null;
    let request = null;

    // Remove both previews and all write authority before waiting for a reply.
    const clearGallery = () => {
        selection = null;
        reset.disabled = true;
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
        refresh.disabled = true;
        status(portraitLine, 'Gallery unavailable. Save or copy your edits before reloading Player with one active playthrough.', 'error');
    };

    // Only the original summary can establish the load, never a later gallery response.
    async function showGallery(selected = undefined) {
        if (request || !displayedScope || signal.aborted || (selected !== undefined && !selection)) return;
        const revision = selection?.revision;
        const current = new AbortController();
        request = current;
        const cancel = () => current.abort();
        signal.addEventListener('abort', cancel, {once: true});
        refresh.disabled = true;
        clearGallery();
        status(portraitLine, selected === undefined ? 'Loading gallery…' : 'Saving portrait…');
        const timeout = setTimeout(() => {
            cancel();
            signal.removeEventListener('abort', cancel);
            request = null;
            refresh.disabled = !displayedScope || signal.aborted;
            if (displayedScope && !signal.aborted) status(portraitLine, 'Request timed out. Refresh the gallery to check.', 'error');
        }, 15000);
        try {
            const options = {signal: current.signal};
            if (selected !== undefined) Object.assign(options, {
                method: 'PATCH', purpose: api.EDIT, body: {selected, revision},
            });
            const answer = await api.json(url.root('/player/portrait'), options);
            if (current.signal.aborted) return;
            if (answer?.ok !== true || answer.portrait?.scope !== displayedScope) return invalidateGallery();
            if (typeof answer.portrait.revision !== 'string' || !/^[a-f0-9]{64}$/.test(answer.portrait.revision)
                || !Array.isArray(answer.portrait.items)
                || (selected !== undefined && answer.portrait.selected !== selected)) throw new Error();
            selection = answer.portrait;
            reset.disabled = selection.selected === null;
            const items = selection.items;
            const pinned = items.find(item => item.id === selection.selected);
            const media = item => appBase + '/media.php/' + item.media_id;
            status(portraitLine, selection.playthrough + ' · ' + (pinned ? 'Portrait pinned.'
                : selection.selected ? 'Picture unavailable. Reset or choose another.'
                : items.length ? 'No portrait pinned.' : 'No saved PipVision pictures for this playthrough.'));
            if (pinned) {
                for (const img of [portrait, diaryPortrait]) {
                    img.onerror = () => { img.hidden = true; };
                    img.src = media(pinned);
                    img.hidden = false;
                }
            }
            for (const item of items) {
                const label = [item.subject_name, item.location_name, item.captured_at].filter(Boolean).join(' · ');
                const image = h('img', {alt: '', loading: 'lazy'});
                const button = h('button', {type: 'button', class: 'btn-sm'}, image,
                    h('span', {text: (item === pinned ? 'Pinned · ' : 'Pin · ') + label}));
                button.disabled = true;
                image.onload = () => { button.disabled = item === pinned || !gallery.contains(button); };
                image.onerror = () => { button.textContent = 'Unavailable · ' + label; };
                image.src = media(item);
                button.addEventListener('click', () => { if (gallery.contains(button)) showGallery(item.id); });
                gallery.append(button);
            }
        } catch (error) {
            if (!current.signal.aborted && displayedScope) {
                clearGallery();
                status(portraitLine, 'Could not confirm the portrait. Refresh the gallery to check.', 'error');
            }
        } finally {
            clearTimeout(timeout);
            signal.removeEventListener('abort', cancel);
            if (request === current) {
                request = null;
                refresh.disabled = !displayedScope || signal.aborted;
            }
        }
    }
    if (gallery) {
        refresh.disabled = true;
        signal.addEventListener('abort', clearGallery, {once: true});
        refresh.addEventListener('click', () => showGallery());
        reset.addEventListener('click', () => showGallery(null));
    }

    const localTime = seconds => (Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toLocaleString() : '');
    const empty = text => h('p', {class: 'synth-muted', text});

    (async () => {
        const line = $('[data-status]');
        let data;
        try {
            const [summary, connectors] = await Promise.all([api.json(url.root('/player/summary'), {signal}),
                api.json(url.edit('/tts-connector') + '?limit=500&order=id', {signal}).catch(() => ({items: []}))]);
            if (signal.aborted) return;
            data = summary;
            for (const item of connectors.items ?? []) {
                drivers.set(String(item.id), String(item.driver ?? ''));
                connectorSelect.append(h('option', {value: String(item.id), text: item.label || 'Connector #' + item.id}));
            }
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The player could not be read.', 'error');
            return;
        }
        status(line, '');
        line.hidden = true;

        const player = {...(data.player ?? {}), ...(data.voice ?? {})};
        form.querySelector('[data-field="name"]').value = player.name || 'Not reported yet';
        for (const node of fields) {
            fill(node, player[node.dataset.field]);
            saved[node.dataset.field] = valueOf(node);
        }
        if (check && review && load && keep && validSummary(data)) revisions = data.revisions;
        else status($('[data-save-status]'), 'Saving unavailable. Reload with matching Player assets and server.', 'error');
        form.hidden = false;
        if (gallery) {
            if (validSummary(data) && typeof data.portrait_scope === 'string' && /^[a-f0-9]{64}$/.test(data.portrait_scope)) {
                displayedScope = data.portrait_scope;
                showGallery();
            } else invalidateGallery();
        }
        syncEleven();
        refreshSave();
        if (transfer && revisions) bindTransfer();
        renderGame(data.game ?? {});

        const diary = Array.isArray(data.diary) ? data.diary : [];
        $('[data-diary]').replaceChildren(diary.length ? h('ul', {class: 'pl-diary'}, ...diary.map(entry => h('li', {},
            h('details', {},
                h('summary', {}, h('strong', {text: entry.topic}), h('span', {class: 'synth-muted', text: ' · ' + [when(entry.written_at), entry.location].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text: entry.content})))))
            : empty(player.diary_enabled ? 'No diary entries written yet.' : 'The player diary is off. Turn it on under Player Diary.'));

        const quests = Array.isArray(data.quests) ? data.quests : [];
        $('[data-quests]').replaceChildren(quests.length ? h('ul', {class: 'hd-quests'}, ...quests.map(q => h('li', {},
            h('p', {class: 'hd-quest-name'}, h('strong', {text: q.name || 'Unnamed quest'}), q.status === 'selected' ? h('span', {class: 'synth-pill is-ok', text: 'Tracked'}) : '',
                q.id ? h('span', {class: 'synth-mono synth-muted', text: q.id}) : ''),
            h('ul', {class: 'pl-objectives'}, h('li', {text: q.objective || 'No current objective reported.'})))))
            : empty('No quests reported yet. They appear once the game sends the quest log.'));

        const readables = Array.isArray(data.readables) ? data.readables : [];
        $('[data-readables]').replaceChildren(readables.length ? h('ul', {class: 'pl-readables'}, ...readables.map(item => {
            const text = String(item.text ?? '');
            const title = text.length > 140 ? text.slice(0, 139) + '…' : text;
            return h('li', {}, h('details', {},
                h('summary', {}, h('span', {text: title}), h('span', {class: 'synth-muted', text: ' · ' + [item.location, localTime(item.localts)].filter(Boolean).join(' · ')})),
                h('p', {class: 'pl-entry-text', text})));
        })) : empty('Nothing read yet. Notes, terminal entries, magazines and holotapes appear here after the player reads them.'));
        // The summary reveals the quest target after the browser handles the initial fragment.
        if (!signal?.aborted && /^#player-(quests|game|character|voice|dialogue|diary)$/.test(location.hash)) {
            $(location.hash)?.scrollIntoView({block: 'start'});
        }
    })();

    return release;
});
