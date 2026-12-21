/**
 * Background Life (templates/roleplay-bgl.twig), over /api/v1/edit/bgl/{pt}:
 *   GET  .../bgl/{pt}          the playthroughs, the chosen one's roster (removed NPCs too, each enrolled NPC with its
 *                              newest thoughts, diary entries and letters), the NPCs that may be added and the settings;
 *   POST .../bgl/{pt}/enroll   {identity_id}: adds that NPC (also one removed before);
 *   POST .../bgl/{pt}/remove   {form_id, plugin}: takes it off; automatic enrolment never adds it back;
 *   POST .../bgl/{pt}/letter   {form_id, body}: the player's letter to an enrolled NPC;
 *   POST .../bgl/{pt}/rules    {form_id, drive, job, merchant}: the NPC's drive mode, job and shop;
 *   POST .../bgl/{pt}/run      {form_id}: Run now, the NPC's next inner-life run comes first on the worker's next pass.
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
    let pendingTimer = 0;
    let pendingChecks = 0;

    const REASONS = {companion: 'Companion', met: 'Talked with you', manual: 'Added by you'};
    const base = () => url.root('/edit/bgl/' + encodeURIComponent(pt));
    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        const text = String(value).trim();
        if (!text) return '';
        const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
        const date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        if (Number.isNaN(date.getTime())) return text;
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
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

    // The NPC's newest thoughts, diary entries and letters, the player's letters to it, its meetings and what it did on its own
    // (drive mode), collapsed under the newest entry.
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
        const done = (npc.activity || []).map(row => h('li', {class: row.status === 'done' ? '' : 'synth-muted'},
            h('strong', {text: ACTIONS[row.action] || row.action}),
            h('span', {class: 'synth-muted', text: ' ' + [row.date, row.place].filter(Boolean).join(' · ')}),
            h('p', {text: row.text})));
        if (life.length + sent.length + met.length + done.length === 0) return h('td', {text: '—'});
        const first = npc.life && npc.life.length ? LIFE_KINDS[npc.life[0].kind] + ' · ' + (npc.life[0].date || '')
            : (sent.length ? 'Your letters' : (met.length ? 'Meetings' : 'On their own'));
        return h('td', {}, h('details', {}, h('summary', {text: first}), h('ul', {}, ...life, ...sent, ...met, ...done)));
    };

    // Drive mode: what the NPC does with its days, its job and the shop it keeps, saved together; then its purse and its
    // newest trip.
    const ACTIONS = {work: 'Worked', sell: 'Sold', buy: 'Bought', travel: 'Went somewhere', socialize: 'Visited', rest: 'Rested'};
    const word = value => value === 'none' ? 'None' : value.charAt(0).toUpperCase() + value.slice(1);
    const daysCell = (npc, settings) => {
        if (npc.state !== 'enrolled') return h('td', {text: '—'});
        const selects = ['drive', 'job', 'merchant'].map(key => {
            const element = h('select', {'aria-label': {drive: 'Drive', job: 'Job', merchant: 'Shop'}[key] + ' of ' + npc.name},
                ...settings.choices[key].map(value => h('option', {value, text: word(value)})));
            element.value = npc.rules[key];
            return element;
        });
        const save = h('button', {type: 'submit', text: 'Save'});
        const form = h('form', {}, h('label', {}, 'Drive', selects[0]), h('label', {}, 'Job', selects[1]),
            h('label', {}, 'Shop', selects[2]), save);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const [drive, job, merchant] = selects.map(select => select.value);
            save.disabled = true;
            try {
                await api.json(base() + '/rules', {method: 'POST', body: {form_id: npc.form_id, drive, job, merchant}, purpose: api.EDIT, signal});
                toast(npc.name + (drive === 'none' ? ' is observed only.' : ' now spends their days: ' + drive + '.'));
                await load();
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'The rules were not saved.', 'error');
                save.disabled = false;
            }
        });
        const purse = npc.purse ? npc.purse.caps + ' caps'
            + Object.entries(npc.purse.goods).map(([goods, count]) => ', ' + count + ' ' + goods).join('') : '';
        const trip = npc.trip ? 'Went to ' + npc.trip.place + (npc.trip.date ? ' (' + npc.trip.date + ')' : '') : '';
        return h('td', {}, form, purse && h('p', {class: 'synth-muted', text: purse}), trip && h('p', {class: 'synth-muted', text: trip}));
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
                const sent = await api.json(base() + '/letter', {method: 'POST', body: {form_id: npc.form_id, body: text.value}, purpose: api.EDIT, signal});
                toast('Your letter to ' + npc.name + ' is on its way (' + (sent?.travel_hours ?? settings.letter_hours) + ' game hours).');
                await load();
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'The letter was not sent.', 'error');
                send.disabled = false;
            }
        });
        return h('details', {}, h('summary', {text: 'Write A Letter'}), form);
    };

    // Run now: queues one inner-life run of the NPC. While it waits, the button says so; the page reads the roster again until
    // the run is done (at most 20 checks, 15 s apart) to show what the NPC wrote.
    const PENDING_POLL_MS = 15000;
    const PENDING_MAX_CHECKS = 20;
    const runButton = (npc, body) => {
        const pending = (body.run_pending || []).includes(npc.form_id);
        const button = h('button', {type: 'button', text: pending ? 'Run Queued…' : 'Run Now',
            title: body.settings.life ? 'Run their inner life on the next pass (one model call).'
                : 'Turn on Background Life: Inner Life to run NPCs.'});
        button.disabled = pending || !body.settings.life;
        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                const queued = await api.json(base() + '/run', {method: 'POST', body: {form_id: npc.form_id}, purpose: api.EDIT, signal});
                toast(queued?.created === false ? npc.name + ' already has a run queued.'
                    : npc.name + ' runs on the next Background Life pass.');
                pendingChecks = 0;
                await load();
            } catch (error) {
                if (error?.name !== 'AbortError') status(line, error.message || 'The run was not queued.', 'error');
                button.disabled = false;
            }
        });
        return button;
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
                        const pick = body.pickable.find(row => row.form_id === npc.form_id
                            && row.plugin.toLowerCase() === npc.plugin.toLowerCase());
                        if (!pick) throw new Error('That NPC is no longer in this playthrough.');
                        await api.json(base() + '/enroll', {method: 'POST', body: {identity_id: pick.id}, purpose: api.EDIT, signal});
                    } else {
                        const result = await api.json(base() + '/remove', {method: 'POST',
                            body: {form_id: npc.form_id, plugin: npc.plugin}, purpose: api.EDIT, signal});
                        if (!result.removed) throw new Error('The roster changed. Reload and try again.');
                    }
                    toast(removed ? npc.name + ' is back on the roster.' : npc.name + ' was removed.');
                    await load();
                } catch (error) {
                    if (error?.name !== 'AbortError') status(line, error.message || 'The roster was not changed.', 'error');
                    button.disabled = false;
                }
            });
            return h('tr', {class: removed ? 'synth-muted' : ''},
                h('th', {scope: 'row', title: 'Form ID: ' + npc.form_id, text: npc.name + (removed ? ' (removed)' : '')}),
                h('td', {text: REASONS[npc.reason] || npc.reason}),
                h('td', {text: whereText(npc) + (npc.track_misses > 0 ? ' · not found in the game ' + npc.track_misses + '×' : '')}),
                h('td', {class: 'control-nowrap'}, npc.seen ? h('time', {class: 'control-time', datetime: String(npc.seen.at ?? ''), title: String(npc.seen.at ?? ''), text: formatLocalTime(npc.seen.at)}) : '—'),
                lifeCell(npc),
                daysCell(npc, body.settings),
                h('td', {}, button, !removed && ' ', !removed && runButton(npc, body), !removed && letterForm(npc, body.settings),
                    !removed && h('a', {target: '_blank', rel: 'noopener', text: 'History',
                        href: url.ui('/', {section: 'roleplay', tab: 'bglhistory', playthrough: pt, npc: npc.form_id})}),
                    !removed && ' · ',
                    !removed && h('a', {target: '_blank', rel: 'noopener', text: 'Map',
                        href: url.ui('/', {section: 'roleplay', tab: 'bglmap', playthrough: pt, npc: npc.form_id})})));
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
                + ' · drive mode ' + (settings.drive ? 'on' + (settings.economy ? ' with the caps economy' : '') : 'off')
            : 'Background Life is off: the roster is kept, nothing is added or read (Settings › World & Lore › Background Life).';
        status(line, roster.npcs.length ? '' : 'No NPC is on the roster yet. Add one above'
            + (settings.auto_enroll ? ', or play on: companions and NPCs you talk with join on their own.' : '.'));
        window.clearTimeout(pendingTimer);
        if ((body.run_pending || []).length && pendingChecks < PENDING_MAX_CHECKS) {
            pendingChecks++;
            pendingTimer = window.setTimeout(() => load().catch(error => {
                if (error?.name !== 'AbortError') status(line, error.message || 'The roster could not be read.', 'error');
            }), PENDING_POLL_MS);
        }
    };

    const load = async () => {
        const body = await api.json(url.root('/edit/bgl/' + encodeURIComponent(pt || params.get('playthrough') || 'current')), {signal});
        if (!body.playthrough_id) {
            status(line, 'No playthrough has NPCs yet. The roster can be filled once the game has sent the NPCs of a playthrough.');
            return;
        }
        // Only focus on arrival. A refresh after editing must not jump back to the original NPC.
        const requested = !pt && params.get('npc');
        // After the first read, even a generic link must stay on the resolved save.
        const save = requested && params.get('playthrough');
        const expected = pt || (save !== 'current' && save);
        if (expected && expected !== body.playthrough_id) {
            status(line, 'The requested playthrough is unavailable. Open the roster again to choose another.', 'error');
            return;
        }
        pt = body.playthrough_id;
        $('[data-history]').href = url.ui('/', {section: 'roleplay', tab: 'bglhistory', playthrough: pt});
        $('[data-history]').hidden = false;
        // Keep the selected playthrough when History is opened from the dashboard menu.
        for (const link of document.querySelectorAll('a[href$="tab=bglhistory"]')) {
            link.href = $('[data-history]').href;
            link.target = '_blank';
            link.rel = 'noopener';
        }
        ptSelect.replaceChildren(...body.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + (row.playthrough_id === body.loaded_playthrough_id ? ' · loaded' : '')})));
        ptSelect.value = pt;
        render(body);
        if (!requested) return;
        const matches = body.roster.npcs.filter(npc => npc.form_id === requested && npc.state === 'enrolled');
        if (matches.length !== 1) {
            status(line, 'Could not identify one enrolled NPC for this link in this playthrough.');
            return;
        }
        const heading = rows.rows[body.roster.npcs.indexOf(matches[0])].cells[0];
        heading.tabIndex = -1;
        heading.focus();
        heading.scrollIntoView({block: 'center', inline: 'nearest'});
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
