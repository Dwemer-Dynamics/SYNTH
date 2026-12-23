/* Global Settings only. Keep samples and saved profile comparisons separate. Draft values never leave this page. */
(() => {
    'use strict';
    const keys = ['PROMPT_HEAD', 'NPC_PERCEPTION_ENABLED', 'POWER_AWARENESS_ENABLED', 'CONDITION_CONTEXT_ENABLED',
        'GROUND_ITEMS_DESCRIPTIONS_ONLY', 'INVENTORY_ITEMS_DESCRIPTIONS_ONLY', 'PROMPT_TIMESTAMP', 'PROMPT_TIMESTAMP_EXACT', 'HIDE_AMBIENT_COMBAT',
        'COMPACT_NPC_CONTEXT_HISTORY', 'WORLDKNOWLEDGE_INFINIUM'];
    const tokens = text => Math.ceil(Array.from(text).length / 4);

    // The turn builder removes a disabled XML tag everywhere, including names shared by several buckets.
    const compose = (draft, catalog, selected) => {
        const disabled = new Set();
        for (const [bucket, options] of Object.entries(catalog)) {
            for (const tag of Object.keys(options)) {
                if (!selected[bucket].includes(tag)) disabled.add(tag);
            }
        }
        // Roleplay text can contain blocks removed by the final system prompt filter.
        let roleplay = draft.PROMPT_HEAD?.trim() || '';
        for (const tag of disabled) {
            if (/^\w+$/.test(tag) && roleplay.includes(`<${tag}>`)) {
                roleplay = roleplay.replace(new RegExp(`\\n*<${tag}>.*?</${tag}>\\n*`, 'gs'), '\n');
            }
        }
        const samples = {
            roleplay_instructions: roleplay.trim(),
            world: 'Commonwealth, a roadside clinic at dusk.',
            knowledge: 'Caravans trade medicine for clean water.',
            available_actions_list: 'Talk', nearby_actors: 'Lee, 4 m away.', actors_nearby: 'Lee (friendly)',
            group_descriptions: 'Local traders supply the clinic.',
            nearby_items: 'Bandage (clean cloth)' + (draft.GROUND_ITEMS_DESCRIPTIONS_ONLY ? '' : ', tin'),
            adventuring_party: 'Morgan travels with the player.', points_of_interest: 'Clinic door, east.',
            scene_notes: 'A storm is approaching.', paralinguistic_tags: 'Use a quiet voice.',
            basic_summary: 'Morgan runs a field clinic.', groups: 'Caravan medics', personality: 'Practical, cautious.',
            relationships: 'Lee is a friend.', occupation: 'Medic', skills: 'First aid', rpg_skills: 'Medicine 65',
            speech_style: 'Short sentences.', goals: 'Restock the clinic.', middle_term_memory: 'Lee promised supplies.',
            group: 'Clinic staff', storyline_starring: 'Morgan', quest_topics: 'Missing delivery',
            appearance: 'Dusty coat', equipment: 'Medical bag', target_equipment: 'Player carries a rifle.',
            inventory: 'Water (sealed bottle)' + (draft.INVENTORY_ITEMS_DESCRIPTIONS_ONLY ? '' : ', scrap'),
            current_activity: 'Sorting supplies.', current_condition: 'Low health.',
            active_quests: 'Find the caravan.', equipment_descriptions: 'A patched canvas pack.',
            power_awareness: 'Lightly armed.', factions: 'Traders', custom_state: 'Waiting for payment.',
            worldspace: 'Commonwealth', location: 'Roadside clinic', weather: 'Clear', date: draft.GAME_START_DATE || '2287-10-23', time: '19:40',
            player_character: 'A courier from the south.', in_sight: 'A trader at the door.', action_outcomes: 'Morgan handed over a bandage.',
            combat: 'Lee is fighting a raider.', enemy_awareness: 'One raider behind the van.', npc_tasks: 'Meet Lee at the clinic at noon.',
            background_life: 'Morgan restocked the shelves this morning.', gameplay_knowledge: 'Morgan has met the player twice.',
            authored_quests: 'The missing caravan.', quest_progress: 'The player found the caravan.', quest_memory: 'Morgan saw the player find the caravan.',
            latest_diary_entry: 'A quiet day. No patients.', drunk: 'Morgan is tipsy.',
            interior: 'outside', place: 'The clinic lies within a trading town.', nearby_places: 'Known places nearby: the water tower (about 200 m).',
            named_place: 'The player calls this spot the Lookout.', location_about: 'Roadside clinic: open day and night.',
            first_meeting: 'Morgan and the player have never spoken before now.', nearby_audience_observation: 'Lee, 4 m away. Coverage: complete.',
            nearby_actor_states: 'Lee carries water and is unloading.', nearby_public_profiles: 'Lee: a well-known water trader.',
            world_state: 'Outdoors, clear, 19:40.', current_observed_equipment: 'Morgan holds a medical bag.',
            character_form_context: 'Lee speaks only in beeps.'
        };
        const gates = {knowledge: draft.WORLDKNOWLEDGE_INFINIUM, power_awareness: draft.POWER_AWARENESS_ENABLED === true,
            current_condition: draft.CONDITION_CONTEXT_ENABLED, in_sight: draft.NPC_PERCEPTION_ENABLED,
            first_meeting: Number(draft.FIRST_MEETING_EXCHANGES) > 0};
        const sections = [];
        const add = (group, tag, body, stable, reason = '') => {
            const text = reason ? '' : group === 'enabled_nearby_actor_subsections' ? body : `<${tag}>\n${body}\n</${tag}>`;
            sections.push({group, tag, text, stable, reason, size: tokens(text)});
        };
        for (const [bucket, options] of Object.entries(catalog)) {
            const nearby = bucket === 'enabled_nearby_actor_subsections';
            for (const tag of Object.keys(options)) {
                const body = nearby ? ({basic_summary: 'Lee delivers water.', appearance: 'Red cap', equipment: 'Pack',
                    current_activity: 'Unloading.'}[tag] || samples[tag]) : samples[tag];
                // Nearby details are plain text inside the parent block, outside the XML tag filter.
                const excluded = nearby ? !selected[bucket].includes(tag) : disabled.has(tag);
                const reason = excluded ? 'Excluded by selection' :
                    nearby && disabled.has('nearby_actors') ? 'Nearby actors excluded' :
                    nearby && tag === 'equipment_descriptions' && !selected[bucket].includes('equipment') ? 'Nearby equipment excluded' :
                    gates[tag] === false ? 'Feature off' : !body ? 'No sample' : '';
                add(bucket, tag, body, bucket === 'enabled_character_subsections' || tag === 'roleplay_instructions', reason);
            }
        }
        const history = [draft.PROMPT_TIMESTAMP && (draft.PROMPT_TIMESTAMP_EXACT ? '--- 2287-10-23 14:00 ---' : '[Earlier today]'), !draft.HIDE_AMBIENT_COMBAT && 'A raider died down the road.',
            'Player: Is the clinic open?', draft.COMPACT_NPC_CONTEXT_HISTORY ? 'Morgan: Come in.' : 'Morgan (calm, speaking to Player): Come in.'];
        add('Dialogue', 'history', history.filter(Boolean).join('\n'), true);
        add('Dialogue', 'turn', 'Player: What do you need?\nReply as Morgan in dialogue.', false);
        return sections;
    };

    // Both columns use one immutable profile. Only the section checkboxes vary.
    const comparison = (panel, context, catalog, {api, url, signal}) => {
        const h = SynthUi.h;
        const button = h('button', {type: 'button', class: 'synth-btn', text: 'Refresh'});
        const who = h('select', {id: 'st-preview-npc'}, h('option', {value: '', text: 'Last NPC who replied'}));
        const note = h('p', {role: 'status'});
        const output = h('div');
        panel.append(h('section', {class: 'synth-card st-card st-preview'},
            h('h2', {text: 'Saved vs draft'}),
            h('p', {text: 'Compare plain biography sections for an NPC who spoke in the loaded game. Only section choices apply. Estimates use characters ÷ 4 with tags. No model call or save.'}),
            h('div', {class: 'st-pick-field st-preview-npc'}, h('label', {for: who.id, text: 'NPC'}), who, button), note, output));
        let snapshot, timeout, baseline;
        let generation = 0;

        // Invalidate in-flight reads too, including a response arriving after Save All.
        const clear = message => {
            generation++;
            clearTimeout(timeout);
            snapshot = null;
            output.replaceChildren();
            note.textContent = message;
        };
        const invalidate = () => clear('Refresh for the current game and settings.');
        const render = () => {
            if (!snapshot) return;
            if (baseline !== context.saved) return invalidate();
            const draft = JSON.parse(context.read());
            const included = (selection, tag) => Object.entries(catalog).every(([bucket, options]) =>
                !Object.hasOwn(options, tag) || selection[bucket].includes(tag));
            const sections = [];
            const initial = JSON.parse(baseline);
            let savedTotal = 0, draftTotal = 0;
            for (const tag of ['personality', 'occupation', 'goals', 'appearance']) {
                const text = snapshot.sections[tag];
                if (!text) continue;
                const size = tokens(`<${tag}>\n${text}\n</${tag}>`);
                const saved = included(snapshot.saved, tag);
                if (saved !== included(initial, tag)) {
                    return clear('Saved choices changed. Your draft is still here.');
                }
                const selected = included(draft, tag);
                savedTotal += saved ? size : 0;
                draftTotal += selected ? size : 0;
                const estimate = on => on ? `~${size}` : 'excluded';
                sections.push(h('div', {}, h('strong', {text: tag}),
                    h('p', {text: `Saved ${estimate(saved)} · Draft ${estimate(selected)}`}),
                    (saved || selected) && h('pre', {text})));
            }
            note.textContent = `${snapshot.name} (#${snapshot.npc}) · ${snapshot.at} · Biography only · Saved ~${savedTotal} tokens · Draft ~${draftTotal} tokens.`;
            const measured = Number.isSafeInteger(snapshot.recorded) && snapshot.recorded > 0
                ? snapshot.recorded + ' tokens' : 'unavailable';
            output.replaceChildren(h('p', {text: 'Provider-reported input for this reply · ' + measured}), ...sections);
        };
        const load = async () => {
            clear('Reading the loaded game…');
            const request = generation;
            baseline = context.saved;
            timeout = setTimeout(invalidate, 60000);
            try {
                const {preview, speakers} = await api.json(url.root('/context/preview') + (who.value && '?npc=' + who.value), {signal});
                if (request !== generation || signal.aborted) return;
                const chosen = who.value;
                who.replaceChildren(who.options[0], ...speakers.map(npc => h('option', {value: String(npc.id), text: npc.name})));
                who.value = speakers.some(npc => String(npc.id) === chosen) ? chosen : '';
                if (!preview) return clear('No eligible speaker in the loaded game.');
                snapshot = preview;
                render();
            } catch {
                if (request === generation) clear('Preview unavailable. Try again.');
            }
        };
        button.addEventListener('click', load);
        who.addEventListener('change', load);
        signal.addEventListener('abort', invalidate, {once: true});
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) invalidate();
        }, {signal});
        return Object.assign(render, {invalidate});
    };

    SynthUi.settingsPreview = (panel, rows, catalog, labels, ctx) => {
        const h = SynthUi.h;
        const context = rows.find(row => row.key === 'PROMPT_CONTEXT_OPTIONS');
        if (!context || !Object.keys(catalog).length) return;
        const compare = ctx && comparison(panel, context, catalog, ctx);
        const summary = h('p', {role: 'status'});
        const output = h('div');
        panel.append(h('section', {class: 'synth-card st-card st-preview'}, h('h2', {text: 'Prompt preview'}),
            h('p', {class: 'synth-muted', text: 'Fictional clinic scene with Morgan. Includes unsaved section choices, roleplay text and relevant switches. No game data, profile overrides or model calls. Nothing is saved.'}),
            h('p', {class: 'synth-muted', text: 'Estimates use characters ÷ 4 per sample. Stable sections may repeat across turns. Disabling a tag removes matching XML blocks. Nearby actors have separate plain-text details.'}),
            summary, output));
        const estimates = new Map();
        for (const box of context.node.querySelectorAll('input[data-bucket]')) {
            const estimate = h('span', {class: 'synth-muted'});
            box.closest('label').querySelector('code').append(estimate);
            estimates.set(box.dataset.bucket + '/' + box.value, estimate);
        }
        const update = () => {
            if (panel.hidden) return;
            compare?.();
            for (const estimate of estimates.values()) estimate.textContent = '';
            const expanded = new Set([...output.querySelectorAll('details[open]')].map(item => item.dataset.group));
            output.replaceChildren();
            try {
                const inputs = rows.filter(row => keys.includes(row.key));
                const draft = Object.fromEntries(inputs.map(row => [row.key, row.read()]));
                if (Object.entries(draft).some(([key, value]) => key === 'PROMPT_HEAD'
                    ? typeof value !== 'string' || value.length > 32768 : typeof value !== 'boolean')) {
                    summary.textContent = 'Preview unavailable. Check the switches and keep roleplay text within 32,768 characters.';
                    return;
                }
                const sections = compose(draft, catalog, JSON.parse(context.read()));
                const total = sections.reduce((sum, part) => sum + part.size, 0);
                const stable = sections.reduce((sum, part) => sum + (part.stable ? part.size : 0), 0);
                summary.textContent = `About ${total} tokens · ${stable} stable · ${total - stable} variable`;
                const groups = new Map();
                for (const part of sections) {
                    const estimate = estimates.get(part.group + '/' + part.tag);
                    if (estimate) estimate.textContent = ' · ' + (part.reason || `~${part.size} tokens`);
                    if (!groups.has(part.group)) groups.set(part.group, []);
                    groups.get(part.group).push(part);
                }
                for (const [group, parts] of groups) {
                    const size = parts.reduce((sum, part) => sum + part.size, 0);
                    output.append(h('details', {'data-group': group, open: expanded.has(group)},
                        h('summary', {text: `${labels[group] || group} · ~${size} tokens`}),
                        parts.map(part => h('div', {}, h('span', {class: 'synth-muted', text: part.reason
                            ? `${part.tag} · ${part.reason}` : `${part.stable ? 'Stable' : 'Variable'} · ~${part.size} tokens`}),
                        part.text && h('pre', {text: part.text})))));
                }
            } catch {
                for (const estimate of estimates.values()) estimate.textContent = '';
                output.replaceChildren();
                summary.textContent = 'Preview unavailable for these settings.';
            }
        };
        return Object.assign(update, {invalidate: compare?.invalidate});
    };
})();
