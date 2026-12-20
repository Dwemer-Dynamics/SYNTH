/**
 * AI Quest Manager (templates/roleplay-quests.twig), over /api/v1/edit/quests/{pt}:
 *   GET  .../quests/{pt}                     the playthroughs, the chosen one's NPCs and quests, and the two switches;
 *   POST .../quests/{pt}/save                a new revision ({definition, quest_id?, expected_revision?});
 *   POST .../quests/{pt}/generate            a model draft ({idea, character_ids}); nothing is stored;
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
    const draftForm = $('[data-draft]');
    const draftLine = $('[data-draft-status]');
    const generate = $('[data-generate]');
    let draftsReady = false;
    const params = new URLSearchParams(window.location.search);
    let pt = '';
    let activationFingerprint = null;
    let quests = [];
    let characters = [];
    let open = null;
    let dirty = false;
    const retry = h('button', {type: 'button', text: 'Retry refresh', hidden: true});
    line.after(retry);
    let pending = false;
    let recovery = null;
    let review = false;
    guard(() => dirty || (pending && !!pt));

    // Keep one owner through the write and its readback. Recovery allows only another read.
    const lock = busy => {
        pending = busy;
        const blocked = busy || !!recovery;
        ptSelect.disabled = $('[data-new]').disabled = blocked;
        stopAll.disabled = blocked || !activationFingerprint;
        $('[data-editor]').inert = blocked;
        generate.disabled = blocked || !draftsReady;
        retry.hidden = !recovery;
        retry.disabled = busy;
    };
    const focusBack = target => {
        if (!signal.aborted && document.activeElement === document.body) {
            (target.disabled || !target.isConnected ? form.elements.title : target).focus();
        }
    };
    const address = id => history.replaceState(null, '', url.ui('/', {
        section: 'roleplay', tab: 'questgen', playthrough: pt, ...(id ? {quest: id} : {}),
    }));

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
        // Reached steps belong to the active revision, which can differ from this saved definition.
        if (quest.active_revision !== quest.revision) return 'progress unavailable';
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
        if (container === topics) row.querySelector('[data-remove]').addEventListener('click', () => {
            if (pending || recovery) return;
            row.remove();
            dirty = true;
        });
        container.append(row);
    };
    const addStep = step => addRow(steps, '[data-step-template]', {
        id: step.id, objective: step.objective, character_id: step.trigger?.character_id ?? '', intent: step.trigger?.intent,
        reward_kind: step.reward?.kind ?? '', reward_amount: step.reward?.amount ?? step.reward?.count ?? '', reward_item: step.reward?.item ?? ''});
    const addTopic = topic => addRow(topics, '[data-topic-template]', topic);

    const showRevision = quest => {
        // The draft keeps its original revision, but activation belongs to the latest saved row.
        const saved = review ? quests.find(row => row.quest_id === quest?.quest_id) : quest;
        const activation = !saved ? 'saved quest unavailable' : saved.active_revision === null ? 'not active'
            : 'active revision ' + saved.active_revision + ' · ' + stateOf(saved);
        $('[data-revision]').textContent = quest ? 'Revision ' + quest.revision + ' · ' + activation : 'Not saved yet';
        list.querySelectorAll('button').forEach(button => button.setAttribute('aria-current', button.dataset.id === quest?.quest_id ? 'true' : 'false'));
    };
    // A generated draft fills the editor as a new, unsaved quest.
    const fill = (quest, draft = null) => {
        open = quest;
        review = false;
        const definition = draft ?? quest?.definition ?? {title: '', briefing: '', steps: [{id: 'step_1'}], cast: [], topics: []};
        form.elements.title.value = definition.title;
        form.elements.briefing.value = definition.briefing;
        form.elements.cast.replaceChildren(...characters.map(row => h('option', {value: String(row.id), text: row.name || '#' + row.id})));
        const cast = new Set(definition.cast ?? []);
        Array.from(form.elements.cast.options).forEach(option => { option.selected = cast.has(Number(option.value)); });
        steps.replaceChildren();
        topics.replaceChildren();
        definition.steps.forEach(addStep);
        syncSteps();
        (definition.topics ?? []).forEach(addTopic);
        $('[data-form-title]').textContent = quest ? definition.title : draft ? 'New quest (generated draft)' : 'New quest';
        showRevision(quest);
        root.querySelectorAll('[data-op]').forEach(button => { button.disabled = !quest; });
        status(notice, draft ? 'Generated draft, not saved. Check every step, add any rewards yourself, then Save revision.' : '');
        dirty = !!draft;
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
                if (pending || recovery) return;
                if (dirty && !window.confirm('Discard the unsaved changes?')) return;
                fill(quest);
                form.elements.title.focus();
                address(quest.quest_id);
            });
            return h('li', {}, button);
        }) : [h('li', {class: 'synth-muted', text: 'No quests yet. Write one with New quest.'})]));
    };
    const load = async (keep, owner) => {
        stopAll.disabled = true;
        activationFingerprint = null;
        const body = await api.json(url.root('/edit/quests/' + encodeURIComponent(owner?.pt || pt || params.get('playthrough') || 'current')), {signal});
        if (signal.aborted) return;
        // The read endpoint falls back to another playthrough if the requested one vanished.
        if (owner && (body.ok !== true || body.playthrough_id !== owner.pt
            || !body.playthroughs.some(row => row.playthrough_id === owner.pt))) {
            throw new Error('The original playthrough is unavailable.');
        }
        if (!body.playthrough_id) {
            status(line, 'No playthrough has NPCs yet. Quests can be written once the game has sent the NPCs of a playthrough.');
            return;
        }
        if (owner && (!Array.isArray(body.characters) || !Array.isArray(body.quests)
            || body.quests.some(row => !Array.isArray(row.definition?.steps) || !Array.isArray(row.reached_steps)))) {
            throw new Error('Incomplete quest details.');
        }
        const matches = body.quests.filter(quest => quest.quest_id === keep);
        const selected = matches[0];
        if (owner && (matches.length > 1 || (owner.deleted && selected)
            || (owner.saved && (!selected || !Number.isSafeInteger(selected.revision) || selected.revision < owner.saved)))) {
            throw new Error('The refreshed quests do not match the change.');
        }
        clearChoices();
        $('[data-dialogue]').hidden = body.playthrough_id !== body.loaded_playthrough_id;
        pt = body.playthrough_id;
        ptSelect.replaceChildren(...body.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + (row.playthrough_id === body.loaded_playthrough_id ? ' · last reported' : '')})));
        ptSelect.value = pt;
        characters = body.characters;
        quests = body.quests;
        const npcs = draftForm.elements.npcs;
        const picked = new Set(Array.from(npcs.selectedOptions, option => option.value));
        npcs.replaceChildren(...characters.map(row => h('option', {value: String(row.id), text: row.name || '#' + row.id})));
        Array.from(npcs.options).forEach(option => { option.selected = picked.has(option.value); });
        draftsReady = body.drafts_enabled === true && body.drafts_connector_ready === true;
        $('[data-draft-switch]').textContent = draftsReady ? 'one model call per click'
            : body.drafts_enabled === true ? 'needs a JSON chat connector (AI Quest Drafts Connector or Summaries)'
                : 'off (AI Quest Drafts, in Global Settings)';
        activationFingerprint = pt === body.loaded_playthrough_id ? body.activation_fingerprint : null;
        stopAll.title = pt !== body.loaded_playthrough_id ? 'Only available for the loaded playthrough.'
            : activationFingerprint ? 'Verify the loaded game before confirming.' : 'No active AI quests in this playthrough.';

        $('[data-switches]').textContent = 'Conversation progress ' + (body.progression_enabled ? 'on' : 'off (AI Quest Progression)')
            + ' · rewards ' + (body.rewards_enabled ? 'on' : 'off (AI Quest Rewards)') + ', in Global Settings.';
        $('[data-editor]').hidden = false;
        status(line, quests.length + ' quest' + (quests.length === 1 ? '' : 's') + ' in this playthrough.');
        render();
        if (owner && dirty && !owner.saved && !owner.deleted) {
            // An operation affects a stored revision, never the unsaved fields. Do not rebase a draft.
            review = owner.id ? !selected || selected.revision !== owner.revision : review || !!owner.uncertainNew;
            if (!review) open = selected ?? null;
            showRevision(open);
            status(notice, owner.message + (review ? ' Check Saved quests before continuing.' : ' Your edits are still unsaved.'));
        } else {
            fill(selected ?? null);
            if (owner && !owner.saved) address(selected?.quest_id);
        }
    };

    const choiceStatus = $('[data-choice-status]');
    const choiceList = $('[data-choices]');
    const suggest = $('[data-suggest-choice]');
    let offer = null;
    let expiry;
    let mark = null;
    const clearChoices = () => {
        clearTimeout(expiry);
        mark = null;
        offer = null;
        choiceList.replaceChildren();
        choiceStatus.textContent = '';
        suggest.disabled = true;
    };
    signal.addEventListener('abort', clearChoices, {once: true});
    const readChoices = async body => {
        if (pending || recovery || !pt) return;
        const prior = mark;
        clearChoices();
        lock(true);
        choiceStatus.textContent = 'Checking the loaded conversation…';
        try {
            const result = await api.json(base() + '/dialogue', {method: 'POST', purpose: api.EDIT, signal, body});
            if (signal.aborted) return;
            const live = result.dialogue;
            if (!live) {
                choiceStatus.textContent = 'No verified lines. Check the conversation, observation settings and hourly limit.';
                return;
            }
            // A mark is local to this view. It cannot activate or approve a later offer.
            if (body.confirm === 'SELECT' && result.subject === body.offer && result.marked === body.info) {
                mark = {subject: result.subject, info: result.marked, until: Date.now() + 15000};
            } else if (prior && prior.subject === result.subject && Date.now() < prior.until) {
                mark = prior;
            }
            for (const option of live.options) {
                const prefix = option.info === live.selected ? 'Observed' : option.info === mark?.info ? 'Marked'
                    : option.info === result.suggested ? 'Suggested' : '';
                const state = option.button === true ? 'Matching button enabled' :
                    option.button === false ? 'Matching button unavailable' : '';
                const row = h('li', {text: [prefix, option.words, state].filter(Boolean).join(' · ')});
                if (!live.selected && result.subject && option.button !== false) {
                    const choose = h('button', {type: 'button', text: 'Mark for manual selection'});
                    choose.addEventListener('click', () => {
                        if (pending || recovery || !choose.isConnected) return;
                        if (window.confirm('Mark “' + option.words + '”? You still need to press the button in the game.')) {
                            readChoices({confirm: 'SELECT', offer: result.subject, info: option.info});
                        }
                    });
                    row.append(choose);
                }
                choiceList.append(row);
            }
            const link = live.previous ? 'The previous reply linked to this scene. ' : '';
            const match = mark ? (live.selected === mark.info ? 'Marked player line observed. ' :
                'A different player line was observed. ') : 'Player line observed. ';
            choiceStatus.textContent = link + (live.selected
                ? match + (live.replied ? 'Matching NPC subtitle observed. Quest progress is unverified.' : 'Waiting for a matching NPC subtitle.')
                : (body.intent && !result.suggested ? 'No clear match. ' : '') +
                    'Candidate lines only. Check which buttons are enabled and choose in the game.');
            offer = live.selected || body.intent ? null : result.offer;
            suggest.disabled = !offer;
            expiry = setTimeout(() => {
                clearChoices();
                choiceStatus.textContent = 'Snapshot expired. Read the conversation again.';
            }, 15000);
        } catch (error) {
            if (!signal.aborted) choiceStatus.textContent = error.message || 'Could not check the conversation.';
        } finally {
            lock(false);
        }
    };
    $('[data-read-choices]').addEventListener('click', () => readChoices({}));
    suggest.addEventListener('click', () => {
        if (!offer || pending || recovery) return;
        const intent = window.prompt('What do you want to say? This sends your intent and the displayed lines to the decision model and may incur a charge. Press OK to request a suggestion.')?.trim();
        if (intent && offer) readChoices({intent, offer, confirm: 'SUGGEST'});
    });

    stopAll.addEventListener('click', async () => {
        if (!activationFingerprint || stopAll.disabled) return;
        lock(true);
        let stopping = false;
        try {
            status(line, 'Checking the loaded game…');
            const prepared = await api.json(base() + '/prepare-stop-all', {method: 'POST', purpose: api.EDIT, signal,
                body: {activation_fingerprint: activationFingerprint}});
            if (signal.aborted) return;
            if (prepared.ok !== true || !/^[a-f0-9]{64}$/.test(prepared.stop_all_token)) throw new Error('Could not verify the loaded game.');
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
            stopping = true;
            const body = await api.json(base() + '/stop-all', {method: 'POST', purpose: api.EDIT, signal,
                body: {confirm: typed.trim(), activation_fingerprint: activationFingerprint, stop_all_token: prepared.stop_all_token}});
            if (signal.aborted) return;
            if (body.ok !== true || !Number.isSafeInteger(body.stopped_count) || body.stopped_count < 0) throw new Error();
            activationFingerprint = null;
            stopAll.title = 'No active AI quests in this playthrough.';
            // Update only activation labels. Reloading the form would discard an unsaved draft.
            for (const quest of quests) quest.active_revision = null;
            render();
            showRevision(open);
            status(line, body.stopped_count === 1 ? 'Stopped 1 AI quest.' : `Stopped ${body.stopped_count} AI quests.`);
        } catch (error) {
            if (signal.aborted) return;
            if (stopping && error.unknown !== false) {
                recovery = {pt, id: open?.quest_id, revision: open?.revision, button: stopAll,
                    message: 'Stop all outcome unknown. Check which quests are active.'};
                status(line, recovery.message, 'error');
            } else status(line, error.message || 'Could not verify the loaded game.', 'error');
        } finally {
            lock(false);
            focusBack(recovery ? retry : stopAll);
        }
    });

    const DRAFT_ERRORS = {
        creation_disabled: 'Quest drafts are off. Turn on AI Quest Drafts in Global Settings.',
        no_connector: 'Quest drafts need a JSON chat connector. Choose AI Quest Drafts Connector or Summaries.',
        generation_in_progress: 'Another draft is being written. Try again in a moment.',
        invalid_generated_definition: 'The model did not write a usable quest. Try again or reword the idea.',
    };
    draftForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (pending || recovery || !pt || !draftsReady) return;
        const idea = draftForm.elements.idea.value.trim();
        const ids = Array.from(draftForm.elements.npcs.selectedOptions, option => Number(option.value));
        if (!idea || ids.length < 1 || ids.length > maxSteps) {
            status(draftLine, 'Write an idea and choose 1 to ' + maxSteps + ' NPCs.', 'error');
            return;
        }
        if (dirty && !window.confirm('Replace the unsaved changes with a generated draft?')) return;
        const owner = pt;
        lock(true);
        generate.textContent = 'Writing draft…';
        status(draftLine, 'Writing a draft. This can take a minute.');
        try {
            const result = await api.json(base() + '/generate', {method: 'POST', purpose: api.EDIT, signal,
                body: {idea, character_ids: ids}});
            if (signal.aborted) return;
            if (owner !== pt || result.ok !== true || !Array.isArray(result.definition?.steps)) throw new Error('The server sent an answer this page cannot read.');
            fill(null, result.definition);
            address(null);
            status(draftLine, 'Draft ready below. Nothing was saved.');
            form.elements.title.focus();
        } catch (error) {
            if (signal.aborted) return;
            status(draftLine, (DRAFT_ERRORS[error.code] || error.message || 'The draft could not be written.') + ' Nothing was saved.', 'error');
        } finally {
            generate.textContent = 'Generate draft';
            lock(false);
        }
    });

    form.addEventListener('input', () => { dirty = true; });
    const addStepButton = $('[data-add-step]');
    const maxSteps = 8;
    // Position changes independently of the authored ID. Recheck duplicates in the new order.
    const syncSteps = () => {
        const count = steps.children.length;
        const used = new Set();
        Array.from(steps.children).forEach((row, index) => {
            const number = index + 1;
            row.querySelector('[data-position]').textContent = 'Step ' + number;
            for (const direction of ['up', 'down']) {
                const button = row.querySelector('[data-move="' + direction + '"]');
                button.disabled = direction === 'up' ? index === 0 : number === count;
                button.setAttribute('aria-label', 'Move step ' + number + ' ' + direction);
            }
            const remove = row.querySelector('[data-remove]');
            remove.disabled = count <= 1;
            remove.setAttribute('aria-label', 'Remove step ' + number);
            const field = row.querySelector('[name=id]');
            const id = field.value.trim();
            const message = id && used.has(id) ? 'This step ID is already in use.' : '';
            field.setCustomValidity(message);
            row.querySelector('[data-id-error]').textContent = message;
            used.add(id);
        });
        addStepButton.disabled = count >= maxSteps;
        addStepButton.textContent = `Add step (${count} of ${maxSteps})`;
    };
    steps.addEventListener('input', event => {
        if (event.target.name === 'id') syncSteps();
    });
    steps.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || button.disabled || pending || recovery) return;
        const row = button.closest('li');
        const up = button.dataset.move === 'up';
        const adjacent = up ? row.previousElementSibling : row.nextElementSibling;
        if (button.hasAttribute('data-remove')) {
            const next = adjacent || row.previousElementSibling;
            if (!next) return;
            row.remove();
            syncSteps();
            next.querySelector('[name=id]').focus();
        } else if (adjacent && button.hasAttribute('data-move')) {
            if (up) adjacent.before(row);
            else adjacent.after(row);
            syncSteps();
            (button.disabled ? row.querySelector('[data-move]:enabled') : button).focus();
        } else return;
        dirty = true;
    });
    addStepButton.addEventListener('click', () => {
        if (pending || recovery || steps.children.length >= maxSteps) return;
        const used = new Set(Array.from(steps.querySelectorAll('[name=id]'), field => field.value.trim()));
        let n = 1;
        while (used.has('step_' + n)) n++;
        addStep({id: 'step_' + n});
        syncSteps();
        dirty = true;
        steps.lastElementChild.querySelector('[name=objective]').focus();
    });
    $('[data-add-topic]').addEventListener('click', () => { addTopic({}); dirty = true; });
    $('[data-new]').addEventListener('click', () => {
        if (pending || recovery || (dirty && !window.confirm('Discard the unsaved changes?'))) return;
        fill(null);
        address(null);
    });
    ptSelect.addEventListener('change', () => {
        if (pending || recovery) { ptSelect.value = pt; return; }
        window.location.assign(url.ui('/', {section: 'roleplay', tab: 'questgen', playthrough: ptSelect.value}));
    });

    // Both the first readback and Retry use the original target, never another POST.
    const refresh = async owner => {
        lock(true);
        status(line, owner.message + ' Refreshing quests…');
        try {
            if (owner.saved && !recovery) address(owner.id);
            await load(owner.id, owner);
            if (signal.aborted) return;
            recovery = null;
            toast(owner.message + (owner.saved && open?.revision === owner.saved && open.active_revision != null && open.active_revision !== owner.saved
                ? ' Activate it to use it.' : ''));
        } catch (error) {
            if (signal.aborted) return;
            recovery = owner;
            status(line, owner.message + ' Refresh failed. ' + error.message, 'error');
        } finally {
            lock(false);
            focusBack(recovery ? retry : owner.button);
        }
    };
    retry.addEventListener('click', () => {
        if (!pending && recovery) refresh(recovery);
    });

    const write = async (button, op, body) => {
        const owner = {pt, id: open?.quest_id, revision: open?.revision, button};
        const saving = op === 'save';
        const path = saving ? '/save' : '/' + encodeURIComponent(owner.id) + '/' + op;
        lock(true);
        status(line, saving ? 'Saving revision…' : 'Updating quest…');
        status(notice, '');
        try {
            const result = await api.json(base() + path, {method: 'POST', body, purpose: api.EDIT, signal});
            if (signal.aborted) return;
            if (result.ok !== true) throw new Error();
            if (saving) {
                if (typeof result.quest_id !== 'string' || !/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(result.quest_id)
                    || (!owner.id && quests.some(quest => quest.quest_id === result.quest_id))
                    || (owner.id && result.quest_id !== owner.id) || result.revision !== (owner.revision ?? 0) + 1) throw new Error();
                owner.id = result.quest_id;
                owner.saved = result.revision;
                owner.message = 'Saved revision ' + result.revision + '.';
            } else {
                const accepted = {activate: result.active_revision === owner.revision, complete: result.recorded === true,
                    restart: Number.isSafeInteger(result.forgotten_steps), stop: typeof result.stopped === 'boolean', delete: result.deleted === true};
                if (!accepted[op]) throw new Error();
                owner.deleted = op === 'delete';
                owner.message = {activate: 'Activated.', complete: 'Step marked done.', restart: 'Restarted.',
                    stop: result.stopped ? 'Stopped.' : 'Already inactive.', delete: 'Deleted.'}[op];
            }
        } catch (error) {
            if (signal.aborted) return;
            if (error.unknown === false) {
                status(line, 'Quest change refused.', 'error');
                status(notice, error.message, 'error');
            } else {
                owner.uncertainNew = saving && !owner.id;
                owner.message = 'Change outcome unknown. Check Saved quests before trying again.';
                recovery = owner;
                status(line, owner.message, 'error');
            }
            lock(false);
            focusBack(recovery ? retry : button);
            return;
        }
        await refresh(owner);
    };

    form.addEventListener('submit', event => {
        event.preventDefault();
        if (pending || recovery || !pt) return;
        if (review && !window.confirm('Check Saved quests first. Saving again may duplicate a quest or conflict with a newer revision. Continue?')) return;
        const request = {definition: definition()};
        if (open) Object.assign(request, {quest_id: open.quest_id, expected_revision: open.revision});
        write(form.querySelector('button[type="submit"]'), 'save', request);
    });
    const QUESTIONS = {
        restart: 'Forget every step this quest reached?',
        delete: 'Delete this quest and all its revisions? This cannot be undone.',
        activate: 'Activate this revision? An active quest switching revision starts again at its first step.',
    };
    root.querySelectorAll('[data-op]').forEach(button => button.addEventListener('click', () => {
        const op = button.dataset.op;
        if (pending || recovery || !open) return;
        if (review) {
            status(notice, 'Reopen the saved quest before using this action.', 'error');
            return;
        }
        if (dirty && op !== 'delete' && !window.confirm('Your unsaved changes are not part of this revision. Continue?')) return;
        if (QUESTIONS[op] && !window.confirm(QUESTIONS[op])) return;
        write(button, op, op === 'activate' ? {revision: open.revision} : {});
    }));

    lock(true);
    load(params.get('quest')).catch(error => {
        if (error?.name !== 'AbortError') status(line, error.message || 'The quests could not be read.', 'error');
    }).finally(() => lock(false));
});
