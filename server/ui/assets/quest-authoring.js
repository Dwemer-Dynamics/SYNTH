/**
 * AI Quest Manager (templates/roleplay-quests.twig), over /api/v1/edit/quests/{pt}:
 *   GET  .../quests/{pt}                     the playthroughs, the chosen one's NPCs and quests, and the two switches;
 *   POST .../quests/{pt}/save                a new revision ({definition, quest_id?, expected_revision?});
 *   POST .../quests/{pt}/prepare-stop-all    verify the displayed activations against the live game;
 *   POST .../quests/{pt}/stop-all            recheck the game and stop the confirmed activations;
 *   POST .../quests/{pt}/{quest_id}/{op}     activate {revision}, complete, restart, stop or delete.
 * The playthrough and the open quest live in the address (?playthrough=&quest=).
 */
SynthUi.page('questgen', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url, guard} = ctx;
    const $ = selector => root.querySelector(selector);
    const line = $('[data-status]');
    const notice = $('[data-notice]');
    const form = $('[data-form]');
    const list = $('[data-list]');
    const steps = $('[data-steps]');
    const topics = $('[data-topics]');
    const ptSelect = $('[data-playthrough]');
    const stopAll = $('[data-stop-all]');
    const params = new URLSearchParams(window.location.search);
    let pt = '';
    let activationFingerprint = null;
    let quests = [];
    let characters = [];
    let open = null;
    let dirty = false;
    guard(() => dirty);

    const base = () => url.root('/edit/quests/' + encodeURIComponent(pt));
    const nameOf = id => characters.find(row => row.id === id)?.name || '#' + id;
    const npcOptions = select => {
        const chosen = select.value;
        select.replaceChildren(h('option', {value: '', text: 'Choose an NPC…'}),
            ...characters.map(row => h('option', {value: String(row.id), text: row.name || '#' + row.id})));
        select.value = chosen;
    };
    const stateOf = quest => {
        if (quest.active_revision === null) return 'draft';
        const done = quest.reached_steps.length;
        return done >= quest.definition.steps.length ? 'complete' : 'step ' + (done + 1) + '/' + quest.definition.steps.length;
    };
    const addRow = (container, templateSelector, fill) => {
        const row = $(templateSelector).content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[data-npc]').forEach(npcOptions);
        Object.entries(fill).forEach(([name, value]) => {
            const field = row.querySelector('[name="' + name + '"]');
            if (field) field.value = value ?? '';
        });
        row.querySelector('[data-remove]').addEventListener('click', () => { row.remove(); dirty = true; });
        container.append(row);
    };
    const addStep = step => addRow(steps, '[data-step-template]', {
        id: step.id, objective: step.objective, character_id: step.trigger?.character_id ?? '', intent: step.trigger?.intent,
        reward_kind: step.reward?.kind ?? '', reward_amount: step.reward?.amount ?? step.reward?.count ?? '', reward_item: step.reward?.item ?? ''});
    const addTopic = topic => addRow(topics, '[data-topic-template]', topic);

    const showRevision = quest => {
        $('[data-revision]').textContent = quest ? 'Revision ' + quest.revision + (quest.active_revision === null ? ' · not active'
            : ' · active revision ' + quest.active_revision + ' · ' + stateOf(quest)) : 'Not saved yet';
        list.querySelectorAll('button').forEach(button => button.setAttribute('aria-current', button.dataset.id === quest?.quest_id ? 'true' : 'false'));
    };
    const fill = quest => {
        open = quest;
        const definition = quest?.definition ?? {title: '', briefing: '', steps: [{id: 'step_1'}], cast: [], topics: []};
        form.elements.title.value = definition.title;
        form.elements.briefing.value = definition.briefing;
        const cast = new Set(definition.cast ?? []);
        Array.from(form.elements.cast.options).forEach(option => { option.selected = cast.has(Number(option.value)); });
        steps.replaceChildren();
        topics.replaceChildren();
        definition.steps.forEach(addStep);
        (definition.topics ?? []).forEach(addTopic);
        $('[data-form-title]').textContent = quest ? definition.title : 'New quest';
        showRevision(quest);
        root.querySelectorAll('[data-op]').forEach(button => { button.disabled = !quest; });
        status(notice, '');
        dirty = false;
    };
    const definition = () => {
        const intOf = value => (value.trim() === '' ? null : Number(value));
        const result = {
            version: 1,
            title: form.elements.title.value,
            briefing: form.elements.briefing.value,
            steps: Array.from(steps.children).map(row => {
                const field = name => row.querySelector('[name="' + name + '"]').value;
                const step = {id: field('id').trim(), objective: field('objective'),
                    trigger: {type: 'dialogue_intent', character_id: intOf(field('character_id')), intent: field('intent')}};
                const kind = field('reward_kind');
                if (kind === 'caps') step.reward = {kind, amount: intOf(field('reward_amount'))};
                if (kind === 'item') step.reward = {kind, item: field('reward_item'), count: intOf(field('reward_amount'))};
                return step;
            }),
        };
        const cast = Array.from(form.elements.cast.selectedOptions).map(option => Number(option.value));
        if (cast.length) result.cast = cast;
        const topicRows = Array.from(topics.children).map(row => ({name: row.querySelector('[name="name"]').value,
            character_id: intOf(row.querySelector('[name="character_id"]').value), info: row.querySelector('[name="info"]').value}));
        if (topicRows.length) result.topics = topicRows;
        return result;
    };

    const render = () => {
        list.replaceChildren(...(quests.length ? quests.map(quest => {
            const button = h('button', {type: 'button', class: 'pf-item', 'data-id': quest.quest_id},
                h('span', {class: 'pf-item-name', text: quest.definition.title}),
                h('span', {class: 'pf-item-meta', text: stateOf(quest) + ' · ' + quest.definition.steps.length + ' steps · '
                    + quest.definition.steps.map(step => nameOf(step.trigger.character_id)).filter((name, index, all) => all.indexOf(name) === index).join(', ')}));
            button.addEventListener('click', () => {
                if (dirty && !window.confirm('Discard the unsaved changes?')) return;
                fill(quest);
                form.elements.title.focus();
                history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'questgen', playthrough: pt, quest: quest.quest_id}));
            });
            return h('li', {}, button);
        }) : [h('li', {class: 'synth-muted', text: 'No quests yet. Write one with New quest.'})]));
    };
    const load = async keep => {
        stopAll.disabled = true;
        activationFingerprint = null;
        const body = await api.json(url.root('/edit/quests/' + encodeURIComponent(pt || params.get('playthrough') || 'current')), {signal});
        if (!body.playthrough_id) {
            status(line, 'No playthrough has NPCs yet. Quests can be written once the game has sent the NPCs of a playthrough.');
            return;
        }
        pt = body.playthrough_id;
        ptSelect.replaceChildren(...body.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + (row.playthrough_id === body.loaded_playthrough_id ? ' · last reported' : '')})));
        ptSelect.value = pt;
        characters = body.characters;
        quests = body.quests;
        activationFingerprint = pt === body.loaded_playthrough_id ? body.activation_fingerprint : null;
        stopAll.disabled = !activationFingerprint;
        stopAll.title = pt !== body.loaded_playthrough_id ? 'Only available for the loaded playthrough.'
            : activationFingerprint ? 'Verify the loaded game before confirming.' : 'No active AI quests in this playthrough.';
        form.elements.cast.replaceChildren(...characters.map(row => h('option', {value: String(row.id), text: row.name || '#' + row.id})));
        $('[data-switches]').textContent = 'Conversation progress ' + (body.progression_enabled ? 'on' : 'off (AI Quest Progression)')
            + ' · rewards ' + (body.rewards_enabled ? 'on' : 'off (AI Quest Rewards)') + ', in Global Settings.';
        $('[data-editor]').hidden = false;
        status(line, quests.length + ' quest' + (quests.length === 1 ? '' : 's') + ' in this playthrough.');
        render();
        fill(quests.find(quest => quest.quest_id === keep) ?? null);
    };

    stopAll.addEventListener('click', async () => {
        if (!activationFingerprint || stopAll.disabled) return;
        stopAll.disabled = true;
        $('[data-editor]').inert = true;
        ptSelect.disabled = true;
        $('[data-new]').disabled = true;
        try {
            status(line, 'Checking the loaded game…');
            const prepared = await api.json(base() + '/prepare-stop-all', {method: 'POST', purpose: api.EDIT, signal,
                body: {activation_fingerprint: activationFingerprint}});
            if (signal.aborted) return;
            const count = quests.filter(quest => quest.active_revision !== null).length;
            const typed = window.prompt(`Stop all active AI quests (${count}) in the loaded playthrough “${pt}”?

Saved revisions and progress stay. This grants no rewards and leaves Fallout 4 quests and objects alone.

Type STOP ALL to confirm.`);
            if (typed === null) {
                status(line, 'No quests stopped.');
                return;
            }
            if (typed.trim() !== 'STOP ALL') {
                status(line, 'No quests stopped. Type STOP ALL to confirm.', 'error');
                return;
            }
            status(line, 'Rechecking the loaded game…');
            const body = await api.json(base() + '/stop-all', {method: 'POST', purpose: api.EDIT, signal,
                body: {confirm: typed.trim(), activation_fingerprint: activationFingerprint, stop_all_token: prepared.stop_all_token}});
            activationFingerprint = null;
            stopAll.title = 'No active AI quests in this playthrough.';
            // Update only activation labels. Reloading the form would discard an unsaved draft.
            for (const quest of quests) quest.active_revision = null;
            render();
            showRevision(open);
            status(line, body.stopped_count === 1 ? 'Stopped 1 AI quest.' : `Stopped ${body.stopped_count} AI quests.`);
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Reload to check which quests are active.', 'error');
        } finally {
            $('[data-editor]').inert = false;
            ptSelect.disabled = false;
            $('[data-new]').disabled = false;
            stopAll.disabled = !activationFingerprint;
        }
    });

    form.addEventListener('input', () => { dirty = true; });
    $('[data-add-step]').addEventListener('click', () => { addStep({id: 'step_' + (steps.children.length + 1)}); dirty = true; });
    $('[data-add-topic]').addEventListener('click', () => { addTopic({}); dirty = true; });
    $('[data-new]').addEventListener('click', () => { if (!dirty || window.confirm('Discard the unsaved changes?')) fill(null); });
    ptSelect.addEventListener('change', () => {
        window.location.assign(url.ui('/', {section: 'roleplay', tab: 'questgen', playthrough: ptSelect.value}));
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const save = form.querySelector('button[type="submit"]');
        save.disabled = true;
        stopAll.disabled = true;
        try {
            const request = {definition: definition()};
            if (open) Object.assign(request, {quest_id: open.quest_id, expected_revision: open.revision});
            const body = await api.json(base() + '/save', {method: 'POST', body: request, purpose: api.EDIT, signal});
            dirty = false;
            await load(body.quest_id);
            toast('Saved revision ' + body.revision + '.' + (open?.active_revision !== null && open?.active_revision !== body.revision ? ' Activate it to use it.' : ''));
        } catch (error) {
            if (error?.name !== 'AbortError') status(notice, error.message || 'The quest was not saved.', 'error');
        } finally {
            save.disabled = false;
            stopAll.disabled = !activationFingerprint;
        }
    });
    const QUESTIONS = {
        restart: 'Forget every step this quest reached?',
        delete: 'Delete this quest and all its revisions? This cannot be undone.',
        activate: 'Activate this revision? An active quest switching revision starts again at its first step.',
    };
    root.querySelectorAll('[data-op]').forEach(button => button.addEventListener('click', async () => {
        const op = button.dataset.op;
        if (!open || (dirty && op !== 'delete' && !window.confirm('Your unsaved changes are not part of this revision. Continue?'))) return;
        if (QUESTIONS[op] && !window.confirm(QUESTIONS[op])) return;
        button.disabled = true;
        stopAll.disabled = true;
        try {
            await api.json(base() + '/' + encodeURIComponent(open.quest_id) + '/' + op,
                {method: 'POST', body: op === 'activate' ? {revision: open.revision} : {}, purpose: api.EDIT, signal});
            dirty = false;
            await load(op === 'delete' ? null : open.quest_id);
            toast({activate: 'Activated.', complete: 'Step marked done.', restart: 'Restarted.', stop: 'Stopped.', delete: 'Deleted.'}[op]);
        } catch (error) {
            if (error?.name !== 'AbortError') status(notice, error.message || 'The quest was not changed.', 'error');
        } finally {
            button.disabled = !open;
            stopAll.disabled = !activationFingerprint;
        }
    }));

    load(params.get('quest')).catch(error => {
        if (error?.name !== 'AbortError') status(line, error.message || 'The quests could not be read.', 'error');
    });
});
