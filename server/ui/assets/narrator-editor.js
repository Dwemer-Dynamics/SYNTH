/**
 * The narrator editor window of templates/narrator.twig, used by assets/narrator.js. One window edits the built-in narrator's
 * shared settings (PATCH /api/v1/narrator/settings, changed fields only), a private narrator or a talking object (POST
 * /api/v1/narrator/private, a new revision each time), and shows a retired narrator read only. Fields are drafts until Save.
 * The chorus controls belong to the save, not the narrator, so they save on their own as soon as they change.
 *
 * host: {profiles, dynamicFields, library(), shared(), roster(), saveName(roster), canEditSave(), standing(item), post(path, body),
 * navigate(target, prefill), saved(id), sharedSaved(settings), saveGroup(change), offer(item, revision, change),
 * exportItems(items), retire(items), link(item)}
 */
SynthUi.narratorEditor = (ctx, host) => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const dialog = $('[data-editor]');
    const form = $('[data-editor-form]');
    const head = form.querySelector('.nr-editor-head');
    const line = $('[data-editor-status]');
    const draftNote = $('[data-editor-draft]');
    const saveButton = $('[data-editor-save]');
    const more = form.querySelector('.nr-more');
    const tabBar = $('[data-editor-tabs]');
    const panelBox = $('[data-editor-panels]');
    const TABS = [['general', 'General'], ['roleplay', 'Roleplay'], ['behaviour', 'Behaviour'], ['prompts', 'Prompts']];
    // Links into the Prompts Manager for the built-in narrator.
    const PROMPTS = [
        ['narrator_welcome_prompt', 'Welcome'], ['random_narration_prompt', 'Random narration'], ['narrator_bored_prompt', 'Bored'],
        ['quest_comment_prompt', 'Quest comment'], ['player_speech_style_prompt', 'Player speech style'],
        ['inline_narration_prompt_narrator', 'Inline narration (narrator)'], ['dialogue_line_inline_response_narrator', 'Inline response (narrator)'],
        ['inline_narration_prompt_npc', 'Inline narration (NPC)'], ['dialogue_line_inline_response_npc', 'Inline response (NPC)'],
    ];
    const SHARED_NOTE = ' Shared setting follows The Narrator’s own card.';
    const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

    let item = null;        // The open record: a card item, or {isNew: true, ...prefill}.
    let fields = [];        // {key, label, tab, input, row, read(), write(v), base, sub, behaviour, kind}
    let live = [];          // Functions that redraw the parts that follow the save.
    let acting = null;      // The live control being used. It is disabled while it works, which drops its focus.
    let tab = 'general';
    let busy = false;
    let stale = false;
    let voice = null;
    let connectors = null;
    let connectorsFailed = false;

    const changed = () => fields.filter(field => !same(field.read(), field.base));
    const isReadOnly = () => item !== null && (!!item.retired || (!item.isNew && item.scope === 'object'));
    const dirty = () => item !== null && !isReadOnly() && changed().length > 0;

    // ---- Fields -----------------------------------------------------------------------------------------------------

    const profileOptions = () => (item.builtIn ? host.profiles : host.library().profiles)
        .map(profile => [String(profile.id), profile.label || 'Profile ' + profile.id]);

    const control = (spec, id) => {
        if (spec.kind === 'switch') {
            const box = h('input', {type: 'checkbox', role: 'switch', class: 'nr-switch', id});
            // An own switch that has no shared setting behind it stores nothing while it is off.
            return {input: box, read: () => (box.checked ? true : (spec.behaviour ? null : false)), write: v => { box.checked = v === true; }};
        }
        if (spec.kind === 'inherit') {
            const shared = host.shared()[spec.key];
            const select = h('select', {id},
                h('option', {value: '', text: 'Shared setting' + (typeof shared === 'boolean' ? (shared ? ' (on)' : ' (off)') : '')}),
                h('option', {value: '1', text: 'On'}), h('option', {value: '0', text: 'Off'}));
            return {input: select, read: () => (select.value === '' ? null : select.value === '1'), write: v => { select.value = v == null ? '' : (v ? '1' : '0'); }};
        }
        if (spec.kind === 'number') {
            const shared = spec.behaviour ? host.shared()[spec.key] : undefined;
            const input = h('input', {type: 'number', id, min: spec.min, max: spec.max, step: 1,
                placeholder: spec.behaviour ? (shared === undefined ? 'Default' : 'Shared: ' + shared) : null});
            return {input, read: () => (input.value.trim() === '' ? (input.validity.badInput ? NaN : null) : Number(input.value)), write: v => { input.value = v ?? ''; }};
        }
        if (spec.kind === 'select' || spec.kind === 'profile') {
            const options = spec.kind === 'select' ? spec.options : [...(item.builtIn ? [] : [['', 'Server Default']]), ...profileOptions()];
            const select = h('select', {id}, ...options.map(([value, text]) => h('option', {value, text})));
            const number = spec.kind === 'profile';
            return {input: select, read: () => (number ? (select.value === '' ? null : Number(select.value)) : select.value), write: v => {
                const value = String(v ?? '');
                if (![...select.options].some(option => option.value === value)) {
                    // The built-in narrator keeps a profile that is gone; a private narrator's save refuses one.
                    select.append(h('option', {value, text: value === '0' || value === '' ? 'Server Default' : 'Profile ' + value + ' (unavailable)', disabled: !item.builtIn}));
                }
                select.value = value;
            }};
        }
        if (spec.kind === 'checks') {
            const boxes = spec.options.map(name => h('input', {type: 'checkbox', value: name}));
            return {input: h('div', {class: 'nr-checks', id, role: 'group', 'aria-label': spec.label}, ...boxes.map(box => h('label', {}, box, ' ', box.value.replace(/_/g, ' ')))),
                read: () => boxes.filter(box => box.checked).map(box => box.value), write: v => { boxes.forEach(box => { box.checked = (v ?? []).includes(box.value); }); }};
        }
        const input = spec.kind === 'long' ? h('textarea', {id, rows: 3, maxlength: spec.max}) : h('input', {type: 'text', id, maxlength: spec.max, placeholder: spec.placeholder ?? null});
        // Browsers keep the text as typed; the server trims it, so a reopened draft may lose outer blank lines.
        return {input, read: () => input.value, write: v => { input.value = v ?? ''; }};
    };

    // One labelled row. Help opens from the round "i" button, as on the NPC editor.
    const row = spec => {
        const id = 'nr-f-' + spec.key;
        const made = control(spec, id);
        const help = spec.help ? h('small', {class: 'synth-muted', id: id + '-help', hidden: true, text: spec.help + (spec.kind === 'inherit' ? SHARED_NOTE : '')}) : null;
        const tip = help ? h('button', {type: 'button', class: 'nr-tip', 'aria-label': 'About ' + spec.label, 'aria-expanded': 'false', 'aria-controls': help.id}, h('i', {'aria-hidden': 'true', text: 'i'})) : null;
        tip?.addEventListener('click', () => {
            help.hidden = !help.hidden;
            tip.setAttribute('aria-expanded', String(!help.hidden));
        });
        const node = h('div', {class: 'nr-row' + (spec.kind === 'long' || spec.kind === 'checks' ? ' is-wide' : '') + (spec.kind === 'number' ? ' is-number' : '')
            + (spec.sub ? ' is-sub' : '') + (spec.kind === 'switch' ? ' is-switch' : '')},
        h('span', {class: 'nr-row-name'}, tip, spec.kind === 'checks' ? h('span', {text: spec.label}) : h('label', {for: id, text: spec.label})), made.input, help);
        made.write(spec.value);
        if (isReadOnly()) {
            for (const input of made.input.matches('div') ? made.input.querySelectorAll('input') : [made.input]) {
                if (input.matches('textarea, [type="text"], [type="number"]')) input.readOnly = true;
                else input.disabled = true;
            }
        }
        fields.push({...spec, ...made, row: node, base: made.read()});
        return node;
    };
    const group = (title, note, ...content) => h('section', {class: 'nr-group'}, h('h3', {text: title}),
        note ? h('p', {class: 'synth-muted', text: note}) : null, ...content);
    const column = (...content) => h('div', {class: 'nr-column'}, ...content);

    // A detail row shows only while the switch above it is on, whether that comes from this narrator or the shared setting.
    const showSubs = () => {
        for (const field of fields) {
            if (!field.sub) continue;
            const parent = fields.find(other => other.key === field.sub);
            field.row.hidden = (parent.read() ?? host.shared()[parent.key] ?? parent.kind === 'inherit') !== true;
        }
    };

    // ---- Parts that follow the save -----------------------------------------------------------------------------------

    const liveCard = (title, draw) => {
        const body = h('div', {class: 'nr-live'});
        live.push(() => body.replaceChildren(...draw().filter(Boolean)));
        return group(title, null, body);
    };
    // Buttons and ticks here act at once. After a redraw, focus returns to the same control.
    const act = (key, node, type, run) => {
        node.dataset.liveKey = key;
        node.addEventListener(type, async () => {
            acting = key;
            node.disabled = true;
            await run();
            acting = null;
            if (!signal.aborted && node.isConnected) node.disabled = false;
        });
        return node;
    };
    const standingCard = () => liveCard('In This Save', () => {
        const roster = host.roster();
        if (!roster) return [h('p', {class: 'synth-muted', text: 'No save uses private narrators yet. In game, use /narrator select to add one.'})];
        const at = host.standing(item);
        const chorus = h('input', {type: 'checkbox', disabled: !at.canJoin});
        chorus.checked = at.joined;
        return [
            h('p', {}, h('strong', {text: at.text}), h('span', {class: 'synth-muted', text: ' · ' + host.saveName(roster)})),
            at.applied && !at.lead ? h('label', {class: 'nr-inline'}, act('join', chorus, 'change', () => host.saveGroup({[chorus.checked ? 'join' : 'leave']: [item.definition_id]})), ' In the chorus') : null,
            at.canLead ? act('lead', h('button', {type: 'button', class: 'btn-sm', text: 'Make active'}), 'click', () => host.offer(item, at.applied, true)) : null,
            at.newer ? act('send', h('button', {type: 'button', class: 'btn-sm', text: 'Send rev ' + item.revision_id + ' to game'}), 'click', () => host.offer(item, item.revision_id, false)) : null,
            at.note ? h('p', {class: 'synth-muted', text: at.note}) : null,
        ];
    });
    // Chance, limit and who comments apply to every narrator in this save, so each change saves by itself.
    const chorusCard = () => {
        const chance = h('input', {type: 'number', id: 'nr-g-chance', min: 0, max: 100, step: 1});
        const limit = h('select', {id: 'nr-g-limit'}, ...['1', '2', '3'].map(value => h('option', {value, text: value})));
        const automatic = h('select', {id: 'nr-g-automatic'}, h('option', {value: 'lead', text: 'Lead voice only'}), h('option', {value: 'decide', text: 'Decision model picks'}));
        const clear = h('button', {type: 'button', class: 'btn-sm', text: 'Clear the chorus'});
        const count = h('p', {class: 'synth-muted'});
        const note = h('p', {class: 'synth-status', role: 'status'});
        const controls = [chance, limit, automatic, clear];
        const fill = () => {
            const group = host.roster()?.conversation;
            if (!group) return;
            if (document.activeElement !== chance) chance.value = group.chance ?? 15;
            limit.value = String(group.limit ?? 2);
            automatic.value = group.automatic === 'decide' ? 'decide' : 'lead';
            const members = group.included ?? [];
            const here = members.filter(id => host.roster().applied.some(entry => entry.definition_id === id)).length;
            count.textContent = here + ' in the chorus' + (members.length > here ? ', ' + (members.length - here) + ' not in this save' : '');
            clear.hidden = members.length === 0;
        };
        const send = async change => {
            controls.forEach(node => { node.setAttribute('aria-busy', 'true'); });
            status(note, 'Saving…');
            const problem = await host.saveGroup(change);
            if (signal.aborted) return;
            controls.forEach(node => { node.removeAttribute('aria-busy'); });
            status(note, problem ? 'Not saved: ' + problem : 'Saved for every narrator in this save.', problem ? 'error' : 'status');
            if (problem && 'chance' in change) chance.value = host.roster()?.conversation?.chance ?? 15;
            fill();
        };
        chance.addEventListener('change', () => {
            const value = Number(chance.value);
            if (chance.value.trim() === '' || !Number.isInteger(value) || value < 0 || value > 100) {
                status(note, 'Chance to join must be a whole number from 0 to 100.', 'error');
                return;
            }
            send({chance: value});
        });
        chance.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); chance.blur(); }
        });
        limit.addEventListener('change', () => send({limit: Number(limit.value)}));
        automatic.addEventListener('change', () => send({automatic: automatic.value}));
        clear.addEventListener('click', () => {
            if (window.confirm('Take every narrator out of the chorus of this save?')) send({clear: true});
        });
        const plain = (label, input, text) => h('div', {class: 'nr-row' + (input === chance || input === limit ? ' is-number' : '')},
            h('span', {class: 'nr-row-name'}, h('label', {for: input.id, text: label})), input, h('small', {class: 'synth-muted', text}));
        const body = h('div', {}, plain('Chance to join (%)', chance, 'The chance that another narrator in the chorus may add a line after a reply. 0 means never.'),
            plain('Extra replies', limit, 'The most extra narrator lines after one reply. Each is one more model and voice request.'),
            plain('Automatic comments', automatic, 'Who makes welcome, random, bored, quest and note comments. Decision model picks asks it once per comment while chorus decisions are on. The lead voice’s switches, chances and cooldowns still decide whether a comment happens.'),
            h('div', {class: 'nr-inline'}, count, clear), note);
        const empty = h('p', {class: 'synth-muted', text: 'Play a save with private narrators first. These settings belong to the save.'});
        live.push(() => { const ready = host.canEditSave(); body.hidden = !ready; empty.hidden = ready; fill(); });
        return group('Chorus', 'Applies to every narrator in this save. After a narrator replies, another narrator in the chorus may add a line.', body, empty);
    };

    // Per-playthrough dynamic profile consent for a private narrator; saves immediately without altering authored text.
    const dynamicProfileCard = () => {
        const switches = {};
        const note = h('p', {class: 'synth-status', role: 'status'});
        const rows = [];
        let savingChoice = false;
        const currentSaved = () => {
            const saved = host.roster()?.dynamic_profiles?.[item.definition_id];
            return {
                enabled: saved?.enabled === true,
                fields: Array.isArray(saved?.fields) ? saved.fields : [],
                revision: Number.isInteger(saved?.revision) ? saved.revision : 0,
            };
        };
        const syncControls = () => {
            const row = host.roster();
            const ready = !!row?.playthrough_id && Number.isSafeInteger(row.state_id) && row.state_id > 0;
            const saved = currentSaved();
            for (const [key, input] of Object.entries(switches)) {
                input.checked = key === 'enabled' ? saved.enabled : saved.fields.includes(key);
                input.disabled = !ready || savingChoice || busy;
            }
            body.hidden = !ready;
            empty.hidden = ready;
        };
        const submitChoice = async () => {
            const saved = currentSaved();
            const selectedFields = ['personality', 'style', 'goals'].filter(field => switches[field].checked);
            const enabled = switches.enabled.checked;
            savingChoice = true;
            syncControls();
            status(note, 'Saving…');
            const result = await host.saveDynamicProfile(item.definition_id, enabled, selectedFields, saved.revision);
            savingChoice = false;
            if (signal.aborted) return;
            syncControls();
            if (result.error) {
                status(note, 'Not saved: ' + result.error, 'error');
            } else {
                status(note, enabled && !selectedFields.length ? 'Choose at least one field to allow updates.' : 'Saved for this narrator.');
            }
        };
        for (const [key, label] of [['enabled', 'Enable updates'], ['personality', 'Personality'], ['style', 'Speech style'], ['goals', 'Goals']]) {
            const id = 'nr-dp-' + key;
            const input = switches[key] = h('input', {id, type: 'checkbox', role: 'switch', class: 'nr-switch'});
            input.addEventListener('input', event => event.stopPropagation());
            input.addEventListener('change', event => {
                event.stopPropagation();
                submitChoice();
            });
            rows.push(h('div', {class: 'nr-row is-switch'},
                h('span', {class: 'nr-row-name'}, h('label', {for: id, text: label})),
                input));
        }
        const body = h('div', {}, ...rows, note);
        const empty = h('p', {class: 'synth-muted', text: 'Play a save with private narrators first. Dynamic profile consent belongs to each playthrough.'});
        live.push(syncControls);
        return group(
            'Dynamic Profile',
            'Choices save immediately for this narrator in this playthrough. In game, open the active narrator and press Update Dynamic Profile to send recent Wasteland events to the profile model. Only selected fields affect narration. Your original text stays here.',
            body,
            empty
        );
    };

    // ---- Voice preview ------------------------------------------------------------------------------------------------

    // Speaks a sample line with the saved profile's voice service. Nothing is requested until Preview voice is pressed.
    const voiceCard = () => {
        const sample = h('input', {type: 'text', id: 'nr-sample', maxlength: 300, value: 'This is the narrator’s voice. Only you can hear me.'});
        const play = h('button', {type: 'button', text: 'Preview voice'});
        const stop = h('button', {type: 'button', text: 'Stop', hidden: true});
        const audio = h('audio', {controls: true, hidden: true});
        const about = h('p', {class: 'synth-muted'});
        const note = h('p', {class: 'synth-status', role: 'status'});
        let request = null;
        let blob = '';
        const field = key => fields.find(entry => entry.key === key);
        const profile = () => {
            const id = field('profile_id').base;
            return host.profiles.find(entry => (id ? entry.id === id : ['1', 't', true, 1].includes(entry.default_narrator)));
        };
        const show = () => {
            const own = String(field(item.builtIn ? 'voiceid' : 'voice').base ?? '').trim();
            const connector = connectors?.find(entry => String(entry.id) === String(profile()?.tts_connector_id));
            const unsaved = item.isNew || changed().some(entry => ['profile_id', 'voice', 'voiceid'].includes(entry.key));
            const reason = unsaved ? 'Save to preview voice or profile changes.' : !connectors ? (connectorsFailed ? 'The voice services could not be read. Reload the page to try again.' : 'Reading the voice services…')
                : !connector ? 'This profile has no voice service.' : !own ? 'Set a Voice ID to hear a preview.' : '';
            about.textContent = reason || `${connector.label || 'TTS connector ' + connector.id} · ${own}`;
            play.disabled = !!reason || request !== null;
            return reason ? null : {connector_id: Number(connector.id), voice_id: own};
        };
        const halt = () => {
            request?.abort();
            request = null;
            audio.pause();
            audio.hidden = true;
            audio.removeAttribute('src');
            if (blob) URL.revokeObjectURL(blob);
            blob = '';
            stop.hidden = true;
        };
        play.addEventListener('click', async () => {
            const target = show();
            const text = sample.value.trim();
            if (!target) return;
            if (!text) { status(note, 'Type a sample line first.', 'error'); return; }
            halt();
            const own = request = new AbortController();
            stop.hidden = false;
            play.disabled = true;
            status(note, 'Making the sample…');
            try {
                const answer = await fetch(url.root('/voice/preview.php'), {method: 'POST', cache: 'no-store', credentials: 'same-origin',
                    signal: AbortSignal.any([own.signal, signal]), headers: {'Content-Type': 'application/json', Accept: 'audio/wav, application/json'},
                    body: JSON.stringify({...target, text, csrf_token: root.dataset.csrf || ''})});
                if (!answer.ok) throw new Error((await answer.json().catch(() => null))?.error || 'The voice service did not answer.');
                const sound = await answer.blob();
                if (request !== own) return;
                blob = URL.createObjectURL(sound);
                audio.src = blob;
                audio.hidden = false;
                status(note, answer.headers.get('X-Voice-Fallback') === '1' ? 'That voice was not available, so the fallback voice spoke.' : '');
                await audio.play().catch(() => {});
            } catch (error) {
                if (request === own && error?.name !== 'AbortError') {
                    status(note, error.message, 'error');
                    stop.hidden = true;
                }
            } finally {
                if (request === own) { request = null; show(); }
            }
        });
        stop.addEventListener('click', () => { halt(); status(note, ''); show(); play.focus(); });
        audio.addEventListener('ended', () => { stop.hidden = true; });
        sample.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); play.click(); } });
        if (!connectors) {
            api.json(url.edit('/tts-connector') + '?limit=500', {signal}).then(answer => { connectors = answer.items ?? []; }, error => {
                connectorsFailed = error?.name !== 'AbortError';
            }).then(() => { if (voice?.note === note) show(); });
        }
        voice = {note, show, halt};
        return group('Voice Preview', null, h('div', {class: 'nr-row is-wide'}, h('span', {class: 'nr-row-name'}, h('label', {for: 'nr-sample', text: 'Sample line'})), sample), about,
            h('div', {class: 'nr-inline'}, play, stop), audio, note,
            h('p', {class: 'synth-muted', text: 'Plays the sample line. Paid voice services may charge for it, even if you press Stop.'}));
    };

    // ---- Narrator actions ----------------------------------------------------------------------------------------------

    // The catalog's actions offered to the narrator, with a switch each.
    const actionsCard = () => {
        const actionRows = h('tbody');
        const actionStatus = h('p', {class: 'synth-status', role: 'status', text: 'Loading actions…'});
        const table = h('div', {class: 'synth-table-scroll', hidden: true}, h('table', {class: 'synth-table'}, h('thead', {}, h('tr', {},
            ...['Action', 'Code', 'State'].map(text => h('th', {scope: 'col', text})), h('th', {scope: 'col'}, h('span', {class: 'visually-hidden', text: 'Switch'})))), actionRows));
        // Each row owns its pending intent. A reread for one switch cannot replace another pending row.
        const actionRow = action => {
            const code = action.code;
            const label = h('td');
            const badge = h('span');
            const button = h('button', {type: 'button', class: 'btn-sm'});
            const note = h('div', {role: 'status'});
            const row = h('tr', {}, label, h('td', {class: 'synth-mono', text: code}), h('td', {}, badge), h('td', {}, button, note));
            let wanted = !action.activated;
            let checkOnly = false;
            const valid = item => item?.code === code && typeof item.activated === 'boolean' && typeof item.prompt_name === 'string'
                && typeof item.offers?.narrator === 'boolean'
                && (!Object.hasOwn(item, 'revision') || (typeof item.revision === 'string' && /^[a-f0-9]{64}$/.test(item.revision)));
            const show = () => {
                label.textContent = action.prompt_name || code;
                badge.className = 'synth-pill' + (action.activated ? ' is-ok' : '');
                badge.textContent = action.activated ? 'On' : 'Off';
                button.textContent = wanted ? 'Switch On' : 'Switch Off';
            };
            show();
            button.addEventListener('click', async () => {
                if (button.disabled || signal.aborted) return;
                button.disabled = true;
                let reason = '';
                try {
                    let current;
                    if (!checkOnly && valid(action)) {
                        status(note, 'Saving…');
                        const body = {activated: wanted, expected_revision: action.revision};
                        try {
                            const reply = await api.json(url.edit('/action-catalog/' + encodeURIComponent(code)) + '?scope=narrator',
                                {method: 'PATCH', body, purpose: api.EDIT, signal});
                            if (signal.aborted) return;
                            if (reply.ok === true && reply.code === code && valid(reply.action)
                                && reply.action.revision && reply.activated === reply.action.activated) current = reply.action;
                        } catch (error) {
                            if (signal.aborted) return;
                            if (!error.unknown) reason = error.code === 'stale_revision'
                                ? 'Another edit was saved first.' : error.message;
                        }
                    }
                    if (!current) {
                        status(note, 'Checking current state…');
                        const latest = await api.json(url.edit('/action-catalog'), {signal});
                        if (signal.aborted) return;
                        current = [...latest.actions, ...latest.custom].find(item => item.code === code);
                        if (current && !valid(current)) throw new Error();
                    }
                    if (!current?.offers.narrator) {
                        row.remove();
                        status(actionStatus, code + ' is no longer offered to the narrator.');
                        return;
                    }
                    action = current;
                    checkOnly = false;
                    if (action.activated === wanted) {
                        wanted = !action.activated;
                        show();
                        status(note, '');
                        toast(code + (action.activated ? ' is on.' : ' is off.'));
                    } else {
                        show();
                        button.textContent = wanted ? 'Retry Switch On' : 'Retry Switch Off';
                        status(note, (reason || 'Change not confirmed.') + (wanted ? ' Currently off. Requested on.' : ' Currently on. Requested off.')
                            + (action.revision ? '' : ' This server cannot check for concurrent edits.'), 'error');
                    }
                } catch (error) {
                    if (signal.aborted) return;
                    checkOnly = true;
                    button.textContent = 'Check Current State';
                    status(note, 'Could not verify the switch.' + (wanted ? ' Requested on.' : ' Requested off.'), 'error');
                } finally {
                    button.disabled = false;
                    if (document.activeElement === document.body) button.focus({preventScroll: true});
                }
            });
            return row;
        };
        readActions().then(actions => {
            status(actionStatus, actions.length ? '' : 'No action is offered to the narrator.');
            actionRows.replaceChildren(...actions.map(actionRow));
            table.hidden = actions.length === 0;
        }, error => {
            if (error?.name !== 'AbortError') status(actionStatus, error.message || 'The narrator actions could not be read.', 'error');
        });
        return group('Narrator Actions', 'Actions the narrator may be offered. Switching one off removes it for everyone who is offered it.', actionStatus, table);
    };
    const readActions = async () => {
        const catalog = await api.json(url.edit('/action-catalog'), {signal});
        return [...(catalog.actions ?? []), ...(catalog.custom ?? [])].filter(action => action.offers?.narrator);
    };
    // The private turn accepts only these catalog entries, even when other narrator modes have more.
    const PRIVATE_ACTIONS = new Set(['SpawnCaps', 'SpawnItem', 'TeleportActor', 'BringNpc']);
    const allowActionsCard = own => {
        const off = h('p', {class: 'synth-muted', hidden: true, text: 'All private narrator actions are off on the Actions page.'});
        readActions().then(actions => { off.hidden = actions.some(action => PRIVATE_ACTIONS.has(action.code) && action.activated); }, () => {});
        return group('Narrator Actions', null, row({key: 'narrator_actions_enabled', label: 'Narrator actions', kind: 'switch', value: own.narrator_actions_enabled ?? true,
            help: 'Off stops this narrator from suggesting caps, items or travel, even when the Actions page turns them on. You still confirm each action in game.'}), off,
        h('p', {class: 'synth-muted'}, 'Which actions exist and their global switches are on the ', h('a', {href: url.ui('/configuration', {tab: 'actions'}), text: 'Actions page'}), '.'));
    };

    // ---- Panels ---------------------------------------------------------------------------------------------------------

    const builtInPanels = () => {
        const settings = host.shared();
        const make = (key, label, kind, extra = {}) => (key in settings ? row({key, label, kind, value: settings[key], ...extra}) : null);
        const long = (key, label, help) => make(key, label, 'long', {max: 20000, help});
        return {
            general: () => [
                column(group('Narrator', 'Whether the narrator speaks, under which name and voice, and with which profile’s connectors.',
                    make('enabled', 'Narrator talks', 'switch'), make('roleplay_name', 'Roleplay name', 'text', {max: 64}),
                    make('profile_id', 'Profile', 'profile'), make('voiceid', 'Voice ID', 'text', {max: 20000, help: 'The narrator’s own TTS voice.'}),
                    make('hide_from_context', 'Hide narrator lines from NPC context', 'switch')),
                group('Diary', 'The narrator’s own diary.', make('diary_enabled', 'Diary', 'switch'), make('auto_diary_enabled', 'Auto diary', 'switch'),
                    make('only_diary_access', 'Only diary access', 'switch'))),
                column(voiceCard(), !host.roster() ? null : liveCard('In This Save', () => [h('p', {}, h('strong', {text: host.standing(item).text}),
                    h('span', {class: 'synth-muted', text: ' · ' + host.saveName(host.roster())})), h('p', {class: 'synth-muted', text: 'The Narrator speaks while a save has no private narrator selected. Private narrators use these settings wherever they have none of their own.'})])),
            ],
            roleplay: () => [
                column(group('Character', 'Who the narrator is.', long('core', 'Core'), long('personality', 'Personality', 'Who the narrator is and how it reacts.'),
                    long('background', 'Background', 'What the narrator knows and where it comes from.'), long('speechstyle', 'Speech style', 'How it talks: length, tone, wording.'))),
                column(group('Direction', null, long('goals', 'Goals', 'What the narrator wants.'), make('worldknowledge', 'World knowledge tags', 'text', {max: 20000}),
                    long('prompt_head', 'Prompt head')),
                group('Dynamic Profile', 'Lets play update the ticked fields.', make('dynamic_profile', 'Dynamic profile', 'switch'),
                    make('dynamic_profile_fields', 'Dynamic profile fields', 'checks', {options: host.dynamicFields, sub: 'dynamic_profile'}))),
            ],
            behaviour: () => [
                column(group('When It Speaks', 'Private narrators follow these unless they set their own. Cooldowns are in minutes.',
                    make('welcome_enabled', 'Welcome', 'switch'), make('welcome_cooldown', 'Welcome cooldown', 'number', {min: 1, max: 1440, sub: 'welcome_enabled'}),
                    make('random_enabled', 'Random narration', 'switch'), make('random_chance', 'Random chance (%)', 'number', {min: 1, max: 100, sub: 'random_enabled'}),
                    make('random_cooldown', 'Random cooldown', 'number', {min: 0, max: 10, sub: 'random_enabled'}),
                    make('bored_enabled', 'Bored comments', 'switch'), make('bored_chance', 'Bored chance (%)', 'number', {min: 1, max: 100, sub: 'bored_enabled'}),
                    make('quest_comment_enabled', 'Quest comments', 'switch'), make('quest_comment_chance', 'Quest comment chance (%)', 'number', {min: 1, max: 100, sub: 'quest_comment_enabled'}),
                    make('quest_comment_cooldown', 'Quest comment cooldown', 'number', {min: 1, max: 60, sub: 'quest_comment_enabled'}),
                    make('readable_enabled', 'Note comments', 'switch'), make('readable_cooldown', 'Note comment cooldown', 'number', {min: 1, max: 60, sub: 'readable_enabled'}),
                    make('smart_wait_enabled', 'Smart Wait', 'switch', {help: 'Tells a described wait (/narrator wait in game). One model call per wait.'}))),
                column(actionsCard()),
            ],
            prompts: () => [column(group('Narration Prompts', 'The prompt texts narration uses. Each opens in the Prompts Manager.',
                h('ul', {class: 'nr-links'}, ...PROMPTS.map(([key, label]) => h('li', {}, h('a', {href: url.ui('/configuration', {tab: 'prompts', prompt: key}), text: label}), ' ', h('code', {class: 'synth-muted', text: key}))))))],
        };
    };
    const privatePanels = () => {
        const own = item.behaviour ?? {};
        const object = item.scope === 'object';
        const make = (key, label, kind, extra = {}) => row({key, label, kind, value: item[key], ...extra});
        const mine = (key, label, kind, extra = {}) => row({key, label, kind, value: own[key], behaviour: true, ...extra});
        const prompt = (key, label, what) => mine(key, label, 'long', {max: 600, help: `Leads the ${what} request; its own rules still follow. Blank adds nothing.`});
        const panels = {
            general: () => [
                column(group('Identity', object ? 'Legacy talking objects are retired in favour of unified Item NPCs. This record is read-only and may be retired from the More menu.' : 'Only the player hears this narrator. Its lines never enter NPC dialogue, diaries or memories.',
                    make('name', 'Name', 'text', {max: 64}), make('profile_id', 'Profile', 'profile', {help: 'Supplies the language model and the voice service. Replies need a profile with a voice.'}),
                    make('voice', 'Voice ID', 'text', {max: 128, placeholder: 'Connector default', help: 'This narrator’s own TTS voice. Blank uses the voice connector’s default voice.'}),
                    object ? make('object_hint', 'Object hint', 'text', {max: 200, placeholder: 'For example a Vault-Tec wall terminal', help: 'Legacy object hint (read-only).'}) : null),
                voiceCard()),
                column(item.isNew || item.retired || object ? null : standingCard(),
                    object ? null : group('Memory', null, mine('read_all_history', 'Reads all narrators', 'switch', {help: 'This narrator also reads recent shared lines of the other narrators in this save. Lines from /narrator talk stay private.'})),
                    item.isNew || item.retired ? null : group('Revisions', 'Every save here adds a revision. A game save keeps the revision it applied until you send it a newer one.',
                        h('ul', {class: 'nr-history synth-muted'}, ...item.history.map(entry => h('li', {text: 'Revision ' + entry.revision_id + ' · ' + entry.name + ' · ' + SynthUi.formatLocalTime(entry.created_at)}))),
                        h('small', {class: 'synth-muted', text: 'ID ' + item.definition_id}))),
            ],
            roleplay: () => [
                column(group('Character', null, make('personality', 'Personality', 'long', {max: 4000, help: 'Who the narrator is and how it reacts.'}),
                    make('style', 'Speech style', 'long', {max: 2000, help: 'How it talks: length, tone, wording.'}))),
                column(group('Background', null, make('background', 'Background', 'long', {max: 4000, help: 'What the narrator knows and where it comes from.'})),
                    item.isNew || item.retired || object ? null : dynamicProfileCard()),
            ],
            behaviour: () => [
                column(group('Automatic Comments', 'The lead voice’s settings decide whether a comment happens. Blank numbers follow the shared setting.',
                    mine('welcome_enabled', 'Welcome back on load', 'inherit', {help: 'Speaks when a save loads.'}), mine('welcome_cooldown', 'Welcome cooldown (minutes)', 'number', {min: 1, max: 1440, sub: 'welcome_enabled'}),
                    mine('random_enabled', 'Random scene lines', 'inherit', {help: 'Comments on the scene now and then.'}), mine('random_chance', 'Random chance (%)', 'number', {min: 1, max: 100, sub: 'random_enabled'}),
                    mine('random_cooldown', 'Random cooldown (minutes)', 'number', {min: 0, max: 10, sub: 'random_enabled'}),
                    mine('bored_enabled', 'Bored remarks when idle', 'inherit', {help: 'Speaks when nothing has happened for a while.'}), mine('bored_chance', 'Bored chance (%)', 'number', {min: 1, max: 100, sub: 'bored_enabled'}),
                    mine('quest_comment_enabled', 'Quest comments', 'inherit', {help: 'Comments when a quest moves on.'}), mine('quest_comment_chance', 'Quest comment chance (%)', 'number', {min: 1, max: 100, sub: 'quest_comment_enabled'}),
                    mine('quest_comment_cooldown', 'Quest comment cooldown (minutes)', 'number', {min: 1, max: 60, sub: 'quest_comment_enabled'}),
                    mine('smart_wait_enabled', 'Smart Wait', 'inherit', {help: 'Tells a described wait (/narrator wait in game). One model call per wait.'}))),
                column(group('Reading', null, mine('readable_enabled', 'Note comments', 'inherit', {help: 'Comments on a note you just read.'}),
                    mine('readable_cooldown', 'Note comment cooldown (minutes)', 'number', {min: 1, max: 60, sub: 'readable_enabled'}),
                    mine('reading_comments_enabled', 'Comments while reading aloud', 'inherit', {help: 'Adds a remark after each passage this narrator reads aloud with /narrator read.'}),
                    mine('reading_lines', 'Lines per passage', 'number', {min: 1, max: 8, help: 'How many lines this narrator reads aloud at a time.'})),
                allowActionsCard(item), item.retired ? null : chorusCard()),
            ],
            prompts: () => [
                column(group('Direction', null, mine('prompt_head', 'Author direction', 'long', {max: 2000, help: 'Added to this narrator’s own turns. Blank adds nothing.'}),
                    mine('goals', 'Goals', 'long', {max: 1000, help: 'What this narrator wants.'}),
                    mine('knowledge_enabled', 'World knowledge', 'switch', {help: 'Lets this narrator use matching entries from the World Knowledge page.'}),
                    mine('knowledge_tags', 'Knowledge tags', 'text', {max: 500, sub: 'knowledge_enabled', help: 'Leave empty and this narrator may use all world knowledge. Add tags, separated by commas, to limit it.'}))),
                column(group('Automatic Comment Prompts', null, prompt('welcome_prompt', 'Welcome', 'welcome'), prompt('random_prompt', 'Random line', 'random line'),
                    prompt('bored_prompt', 'Bored line', 'bored line'), prompt('quest_comment_prompt', 'Quest comment', 'quest comment'), prompt('readable_prompt', 'Note comment', 'note comment'))),
            ],
        };
        if (object) {
            delete panels.behaviour;
            delete panels.prompts;
        }
        return panels;
    };

    // ---- The window -------------------------------------------------------------------------------------------------------

    const portrait = $('[data-editor-portrait]');
    // What the window says about the draft; also hides rows whose switch is off.
    const refresh = () => {
        if (!item) return;
        showSubs();
        const edits = changed();
        const tabs = new Set(edits.map(field => field.tab));
        tabBar.querySelectorAll('button').forEach(button => {
            const on = tabs.has(button.dataset.tab) && !item.retired;
            button.textContent = button.dataset.label + (on ? ' •' : '');
            button.toggleAttribute('data-dirty', on);
        });
        draftNote.textContent = item.retired ? 'Retired, read only' : isReadOnly() ? 'Legacy talking object, read only'
            : edits.length ? 'Unsaved changes · ' + tabs.size + (tabs.size === 1 ? ' tab' : ' tabs')
            : item.isNew ? 'Not created yet' : 'No unsaved changes';
        saveButton.disabled = busy || stale || isReadOnly() || (!item.isNew && edits.length === 0);
        const discard = more.querySelector('[data-discard]');
        if (discard) discard.disabled = edits.length === 0;
        voice?.show();
    };
    const showTab = (key, focus = false) => {
        tab = tabBar.querySelector(`[data-tab="${key}"]:not([hidden])`) ? key : 'general';
        tabBar.querySelectorAll('button').forEach(button => {
            const on = button.dataset.tab === tab;
            button.setAttribute('aria-selected', String(on));
            button.tabIndex = on ? 0 : -1;
            if (on && focus) button.focus();
        });
        [...panelBox.children].forEach(panel => { panel.hidden = panel.dataset.panel !== tab; });
    };
    tabBar.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (button) showTab(button.dataset.tab);
    });
    tabBar.addEventListener('keydown', event => {
        const buttons = [...tabBar.querySelectorAll('button:not([hidden])')];
        const at = buttons.findIndex(button => button.dataset.tab === tab);
        const next = {ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: buttons.length - 1}[event.key];
        if (next === undefined) return;
        event.preventDefault();
        showTab(buttons[(next + buttons.length) % buttons.length].dataset.tab, true);
    });

    const tool = (text, run, attrs = {}) => {
        const button = h('button', {type: 'button', text, ...attrs});
        button.addEventListener('click', () => { more.open = false; more.querySelector('summary').focus(); run(); });
        return button;
    };
    const build = () => {
        voice?.halt();
        voice = null;
        fields = [];
        live = [];
        stale = false;
        const panels = item.builtIn ? builtInPanels() : privatePanels();
        const keys = TABS.filter(([key]) => panels[key]);
        tabBar.replaceChildren(...keys.map(([key, text]) => h('button', {type: 'button', role: 'tab', id: 'nr-tab-' + key, 'data-tab': key, 'data-label': text, 'aria-controls': 'nr-panel-' + key, text})));
        panelBox.replaceChildren(...keys.map(([key]) => {
            const from = fields.length;
            const content = panels[key]();
            fields.slice(from).forEach(field => { field.tab = key; });
            return h('div', {class: 'nr-panel', role: 'tabpanel', id: 'nr-panel-' + key, 'data-panel': key, 'aria-labelledby': 'nr-tab-' + key}, ...content);
        }));
        const name = item.isNew ? (item.name || 'New narrator') : item.name;
        $('[data-editor-eyebrow]').textContent = item.isNew ? 'New narrator' : item.retired ? 'Retired narrator' : item.scope === 'object' ? 'Legacy talking object' : 'Edit narrator';
        $('[data-editor-name]').textContent = item.isNew && !item.name ? 'Unnamed' : name;
        $('[data-editor-meta]').textContent = item.isNew ? 'Created on this server. Add it to a save in game.' : item.builtIn ? 'Built-In · shared settings'
            : item.retired ? 'Revision ' + item.revision_id + ' · retired ' + SynthUi.formatLocalTime(item.retired_at)
            : 'Revision ' + item.revision_id + ' · ' + item.revisions + (item.revisions === 1 ? ' revision' : ' revisions');
        portrait.textContent = SynthUi.narratorInitial(name);
        saveButton.textContent = item.isNew ? 'Create narrator' : 'Save';
        saveButton.hidden = isReadOnly();
        const tools = [
            isReadOnly() || item.isNew ? null : tool('Discard changes', () => {
                fields.forEach(field => field.write(field.base));
                status(line, '');
                refresh();
            }, {'data-discard': ''}),
            item.builtIn || item.isNew || item.scope === 'object' ? null : tool('Duplicate', () => host.navigate('new', {...item, scope: 'narrator', name: Array.from(item.name).slice(0, 59).join('') + ' copy'})),
            item.builtIn || item.isNew || item.scope === 'object' ? null : tool('Export', () => host.exportItems([item])),
            item.isNew ? null : tool('Copy link', async () => {
                try {
                    await navigator.clipboard.writeText(new URL(host.link(item), location.href).href);
                    toast('Link copied.');
                } catch { status(line, 'The browser did not allow copying. Copy the address bar instead.', 'error'); }
            }),
            item.builtIn || item.isNew || item.retired ? null : h('hr'),
            item.builtIn || item.isNew || item.retired ? null : tool('Retire…', () => {
                if (dirty()) status(line, 'Save or discard your changes before retiring this narrator.', 'error');
                else host.retire([item]);
            }, {class: 'btn-danger', 'data-retire': ''}),
        ].filter(Boolean);
        $('[data-editor-tools]').replaceChildren(...tools);
        more.hidden = tools.length === 0;
        more.open = false;
        live.forEach(draw => draw());
        refresh();
    };

    // Shows a record in the window, or closes it with null. A prefill (import, duplicate) opens as an unsaved draft.
    const show = (next, options = {}) => {
        const again = next && item && dialog.open;
        const scroll = again && options.keep ? dialog.scrollTop : 0;
        const from = again && options.keep ? tab : 'general';
        status(line, options.note ?? '');
        if (!next) {
            voice?.halt();
            item = null;
            fields = [];
            live = [];
            dialog.close();
            return;
        }
        item = next;
        build();
        if (next.isNew && options.draft) {
            // Compare with an empty narrator, so an unsaved copy counts as unsaved.
            for (const field of fields) field.base = {name: '', voice: '', personality: '', background: '', style: '', profile_id: null, narrator_actions_enabled: true}[field.key]
                ?? (field.kind === 'text' || field.kind === 'long' ? '' : null);
            refresh();
        }
        showTab(from);
        if (!dialog.open) dialog.showModal();
        dialog.scrollTop = scroll;
        if (next.isNew) fields.find(field => field.key === 'name').input.focus();
        else if (!options.keep) $('#nr-editor-title').focus({preventScroll: true});
    };

    const fail = (message, field) => {
        status(line, message, 'error');
        if (field) {
            showTab(field.tab);
            field.row.hidden = false;
            field.input.focus();
        } else {
            line.focus();
        }
    };
    const save = async () => {
        if (!item || busy || saveButton.disabled || item.retired) return;
        // A hidden detail row that is not valid keeps its saved value, because its switch is off.
        for (const field of fields) {
            if (field.kind !== 'number') continue;
            const wrong = !field.input.validity.valid || (field.read() === null && !field.behaviour);
            if (wrong && field.row.hidden) field.write(field.base);
            else if (wrong) { fail(`${field.label} must be a whole number from ${field.min} to ${field.max}${field.behaviour ? ', or blank to leave it unset' : ''}.`, field); return; }
        }
        const value = Object.fromEntries(fields.filter(field => !field.behaviour).map(field => [field.key, field.read()]));
        const name = fields.find(field => field.key === 'name');
        const profile = fields.find(field => field.key === 'profile_id');
        if (name && !value.name.trim()) { fail('A narrator needs a name.', name); return; }
        if (!item.builtIn && profile.input.selectedOptions[0]?.disabled) { fail('Choose an available profile or Server Default.', profile); return; }
        const submitted = fields.map(field => field.read());
        const target = item;
        busy = form.inert = true;
        status(line, 'Saving…');
        refresh();
        try {
            if (target.builtIn) {
                const body = Object.fromEntries(changed().map(field => [field.key, field.read()]));
                const answer = await api.json(url.root('/narrator/settings'), {method: 'PATCH', body, purpose: api.EDIT, signal});
                if (signal.aborted) return;
                status(line, '');
                toast('Narration saved. The narrator uses it from its next line.');
                busy = false;
                host.sharedSaved(answer.settings);
            } else {
                if (isReadOnly()) return;
                const body = {name: value.name, voice: value.voice, profile_id: value.profile_id, personality: value.personality, background: value.background, style: value.style,
                    narrator_actions_enabled: value.narrator_actions_enabled,
                    behaviour: Object.fromEntries(fields.filter(field => field.behaviour).map(field => [field.key, field.read()]).filter(([, own]) => own !== null && own !== ''))};
                if (target.isNew) body.scope = 'narrator';
                else Object.assign(body, {definition_id: target.definition_id, expected_revision: target.revision_id});
                const answer = await host.post('', body);
                if (signal.aborted) return;
                fields.forEach((field, i) => { field.base = submitted[i]; });
                item = {...target, isNew: false, definition_id: answer.definition_id, revision_id: answer.revision_id, scope: 'narrator', name: value.name.trim()};
                status(line, '');
                toast('Saved ' + value.name.trim() + ' as revision ' + answer.revision_id
                    + (target.isNew ? '. Select it in game with /narrator select to add it to a save.' : '. Send it to your save, or select it in game, to use it.'));
                busy = false;
                await host.saved(answer.definition_id);
            }
        } catch (error) {
            if (signal.aborted || error?.name === 'AbortError') return;
            fail(error.unknown ? 'The server did not confirm the change. Reload to see whether it was saved.' : error.message);
        } finally {
            busy = form.inert = false;
            refresh();
            if (!signal.aborted && dialog.open && !dialog.contains(document.activeElement)) (saveButton.disabled ? $('#nr-editor-title') : saveButton).focus({preventScroll: true});
        }
    };
    form.addEventListener('submit', event => { event.preventDefault(); save(); });
    panelBox.addEventListener('input', refresh);
    panelBox.addEventListener('change', refresh);
    $('[data-editor-close]').addEventListener('click', () => host.navigate(null));
    // Escape closes the open menu first, then the window, asking about unsaved changes.
    const leave = event => {
        event.preventDefault();
        if (more.open) {
            more.open = false;
            more.querySelector('summary').focus();
        } else {
            host.navigate(null);
        }
    };
    dialog.addEventListener('cancel', event => { if (event.target === dialog) leave(event); });
    dialog.addEventListener('keydown', event => { if (event.key === 'Escape' && !event.isComposing) leave(event); });
    dialog.addEventListener('click', event => { if (!more.contains(event.target)) more.open = false; });
    more.addEventListener('focusout', event => { if (event.relatedTarget && !more.contains(event.relatedTarget)) more.open = false; });
    // Keep a focused field clear of the sticky head.
    panelBox.addEventListener('focusin', ({target}) => {
        if (getComputedStyle(head).position !== 'sticky') return;
        const gap = target.getBoundingClientRect().top - head.getBoundingClientRect().bottom - 8;
        if (gap < 0) dialog.scrollTop += gap;
    });

    return {
        show, dirty,
        item: () => item,
        busy: () => busy,
        note: (text, kind = 'error') => status(line, text, kind),
        // The save's roster, chorus or offers changed: redraw only what follows them.
        follow: () => {
            const key = dialog.contains(document.activeElement) ? document.activeElement.dataset.liveKey : acting;
            live.forEach(draw => draw());
            if (key && !dialog.contains(document.activeElement)) (panelBox.querySelector(`[data-live-key="${key}"]:not(:disabled)`) ?? $('#nr-editor-title')).focus({preventScroll: true});
        },
        // The library was read again. A clean window shows the new record; a draft whose record changed keeps its text and cannot save.
        sync: current => {
            if (!item || item.isNew) return;
            if (current && !dirty()) { show(current, {keep: true}); return; }
            stale = !current || current.revision_id !== item.revision_id;
            if (stale) status(line, 'This narrator changed or is unavailable. Your draft is preserved. Copy what you need, then close and reopen it.', 'error');
            refresh();
        },
    };
};

// The letter on a narrator's portrait tile: its first letter, without a leading "The".
SynthUi.narratorInitial = name => (Array.from(String(name).trim().replace(/^the\s+/i, ''))[0] || '?').toUpperCase();
