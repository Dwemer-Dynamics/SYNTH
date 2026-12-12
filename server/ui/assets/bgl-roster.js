/**
 * Background Life (templates/roleplay-bgl.twig), over /api/v1/edit/bgl/{pt}:
 *   GET  .../bgl/{pt}          the playthroughs, the chosen one's roster (removed NPCs too, each enrolled NPC with its
 *                              newest thoughts, diary entries and letters), the NPCs that may be added and the settings;
 *   POST .../bgl/{pt}/enroll   {identity_id}: adds that NPC (also one removed before);
 *   POST .../bgl/{pt}/remove   {form_id}: takes it off; automatic enrolment never adds it back;
 *   POST .../bgl/{pt}/letter   {form_id, body}: the player's letter to an enrolled NPC.
 * The playthrough lives in the address (?playthrough=).
 */
SynthUi.page('bgl', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const line = $('[data-status]');
    const ptSelect = $('[data-playthrough]');
    const npcSelect = $('[data-npc]');
    const rows = $('[data-rows]');
    const params = new URLSearchParams(window.location.search);
    let pt = '';

    const REASONS = {companion: 'Companion', met: 'Talked with you', manual: 'Added by you'};
    const base = () => url.root('/edit/bgl/' + encodeURIComponent(pt));
    const formName = form => form ? (form.name || form.form_id) : '';

    // Where the NPC is, as the server worked it out: seen near the player, at its routine's place, or last seen.
    const whereText = npc => {
        const seen = npc.seen;
        const place = seen ? (formName(seen.location) || formName(seen.cell) || formName(seen.worldspace) || 'an unnamed place') : '';
        if (npc.where === 'seen') return 'Near you · ' + place + (seen.dead ? ' · dead' : '');
        if (npc.where === 'routine') return npc.routine.place.name + ' (' + (npc.routine.activity === 'sleep' ? 'sleeping' : 'working')
            + ' by routine)' + (seen ? ' · last seen at ' + place : '');
        if (npc.where === 'last_seen') return place + (seen.interior ? ' · indoors' : '') + (seen.dead ? ' · dead' : '');
        return 'Not read yet';
    };

    // The NPC's newest thoughts, diary entries and letters, the player's letters to it and its meetings, collapsed under the
    // newest entry.
    const LIFE_KINDS = {thought: 'Thought', diary: 'Diary', letter: 'Letter to you'};
    const DELIVERY = {stored: 'not delivered yet', delivered: 'delivered', read: 'read'};
    const SENT = {travelling: 'on its way', arrived: 'arrived, not read yet', read: 'read'};
    const lifeCell = npc => {
        const life = (npc.life || []).map(entry => h('li', {},
            h('strong', {text: LIFE_KINDS[entry.kind] + (entry.title ? ': ' + entry.title : '')
                + (entry.delivery ? ' (' + DELIVERY[entry.delivery] + ')' : '')}),
            h('span', {class: 'synth-muted', text: ' ' + [entry.date, entry.place].filter(Boolean).join(' · ')}),
            h('p', {text: entry.text})));
        const sent = (npc.player_letters || []).map(letter => h('li', {},
            h('strong', {text: 'Your letter (' + SENT[letter.state] + ')'}),
            h('span', {class: 'synth-muted', text: ' ' + (letter.date || '')}),
            h('p', {text: letter.text})));
        const met = (npc.encounters || []).map(encounter => h('li', {},
            h('strong', {text: (encounter.with === null ? 'Ran into you' : (encounter.summary ? 'Talked with ' : 'Met ') + encounter.with)}),
            h('span', {class: 'synth-muted', text: ' ' + [encounter.date, encounter.place].filter(Boolean).join(' · ')}),
            encounter.summary && h('p', {text: encounter.summary}),
            encounter.lines.length > 0 && h('details', {}, h('summary', {text: 'What they said'}),
                h('ul', {}, ...encounter.lines.map(line => h('li', {text: line.speaker + ': ' + line.text}))))));
        if (life.length + sent.length + met.length === 0) return h('td', {text: '—'});
        const first = npc.life && npc.life.length ? LIFE_KINDS[npc.life[0].kind] + ' · ' + (npc.life[0].date || '')
            : (sent.length ? 'Your letters' : 'Meetings');
        return h('td', {}, h('details', {}, h('summary', {text: first}), h('ul', {}, ...life, ...sent, ...met)));
    };

    // Write a letter: a short form under the NPC's actions. The courier takes it to the NPC, who reads it on its next run.
    const letterForm = (npc, settings) => {
        const text = h('textarea', {rows: '4', maxlength: String(settings.letter_max), 'aria-label': 'Letter to ' + npc.name});
        const send = h('button', {type: 'submit', text: 'Send'});
        const form = h('form', {}, text, send);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (!text.value.trim()) return;
            send.disabled = true;
            try {
                await api.json(base() + '/letter', {method: 'POST', body: {form_id: npc.form_id, body: text.value}, purpose: api.EDIT, signal});
                toast('Your letter to ' + npc.name + ' is on its way (' + settings.letter_hours + ' game hours).');
                await load();
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'The letter was not sent.', 'error');
                send.disabled = false;
            }
        });
        return h('details', {}, h('summary', {text: 'Write a letter'}), form);
    };

    const render = body => {
        const roster = body.roster;
        rows.replaceChildren(...roster.npcs.map(npc => {
            const removed = npc.state === 'removed';
            const button = h('button', {type: 'button', text: removed ? 'Add again' : 'Remove'});
            button.addEventListener('click', async () => {
                if (!removed && !window.confirm('Take ' + npc.name + ' off the roster? Automatic enrolment will not add them back.')) return;
                button.disabled = true;
                try {
                    if (removed) {
                        const pick = body.pickable.find(row => row.form_id === npc.form_id);
                        if (!pick) throw new Error('That NPC is no longer in this playthrough.');
                        await api.json(base() + '/enroll', {method: 'POST', body: {identity_id: pick.id}, purpose: api.EDIT, signal});
                    } else {
                        await api.json(base() + '/remove', {method: 'POST', body: {form_id: npc.form_id}, purpose: api.EDIT, signal});
                    }
                    toast(removed ? npc.name + ' is back on the roster.' : npc.name + ' was removed.');
                    await load();
                } catch (error) {
                    if (error?.name !== 'AbortError') status(line, error.message || 'The roster was not changed.', 'error');
                    button.disabled = false;
                }
            });
            return h('tr', {class: removed ? 'synth-muted' : ''},
                h('th', {scope: 'row', text: npc.name + (removed ? ' (removed)' : '')}),
                h('td', {text: REASONS[npc.reason] || npc.reason}),
                h('td', {text: whereText(npc) + (npc.track_misses > 0 ? ' · not found in the game ' + npc.track_misses + '×' : '')}),
                h('td', {text: npc.seen ? new Date(npc.seen.at).toLocaleString() : '—'}),
                lifeCell(npc),
                h('td', {}, button, !removed && letterForm(npc, body.settings)));
        }));
        $('[data-caption]').textContent = 'Roster: ' + roster.enrolled + ' of ' + roster.max + ' NPCs';
        $('[data-region]').hidden = roster.npcs.length === 0;
        const enrolled = new Set(roster.npcs.filter(npc => npc.state === 'enrolled').map(npc => npc.form_id));
        npcSelect.replaceChildren(h('option', {value: '', text: 'Choose an NPC…'}),
            ...body.pickable.filter(row => !enrolled.has(row.form_id)).map(row => h('option', {value: String(row.id), text: row.name})));
        const settings = body.settings;
        $('[data-switches]').textContent = settings.enabled
            ? 'On · automatic roster ' + (settings.auto_enroll ? 'on (companions, and NPCs after ' + settings.min_lines + ' replies)' : 'off')
                + ' · positions every ' + settings.track_minutes + ' min while a flat game is running'
                + ' · inner life ' + (settings.life ? 'on (a thought every ' + settings.life_hours + ' game hours'
                    + (settings.letters ? ', companion letters by courier after ' + settings.letter_hours + ' game hours' : '') + ')' : 'off')
                + ' · encounters ' + (settings.encounters ? 'on' + (settings.conversations ? ' with conversations' : '') : 'off')
            : 'Background Life is off: the roster is kept, nothing is added or read (Settings › World rules › Background Life).';
        status(line, roster.npcs.length ? '' : 'No NPC is on the roster yet. Add one above'
            + (settings.auto_enroll ? ', or play on: companions and NPCs you talk with join on their own.' : '.'));
    };

    const load = async () => {
        const body = await api.json(url.root('/edit/bgl/' + encodeURIComponent(pt || params.get('playthrough') || 'current')), {signal});
        if (!body.playthrough_id) {
            status(line, 'No playthrough has NPCs yet. The roster can be filled once the game has sent the NPCs of a playthrough.');
            return;
        }
        pt = body.playthrough_id;
        ptSelect.replaceChildren(...body.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + (row.playthrough_id === body.loaded_playthrough_id ? ' · loaded' : '')})));
        ptSelect.value = pt;
        render(body);
    };

    ptSelect.addEventListener('change', () => {
        window.location.assign(url.ui('/', {section: 'roleplay', tab: 'bgl', playthrough: ptSelect.value}));
    });
    $('[data-pick]').addEventListener('submit', async event => {
        event.preventDefault();
        if (!npcSelect.value) return;
        const button = $('[data-enroll]');
        button.disabled = true;
        try {
            await api.json(base() + '/enroll', {method: 'POST', body: {identity_id: Number(npcSelect.value)}, purpose: api.EDIT, signal});
            toast('Added to the roster.');
            await load();
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The NPC was not added.', 'error');
        } finally {
            button.disabled = false;
        }
    });

    load().catch(error => {
        if (error?.name !== 'AbortError') status(line, error.message || 'The roster could not be read.', 'error');
    });
});
