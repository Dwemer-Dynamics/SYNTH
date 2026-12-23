/**
 * Automations (templates/automations.twig), in chevo's automations.js layout, over SYNTH's playthrough work from
 * GET /api/v1/edit/automations: social visits under way show in Running now, daily routines are the Triggers, and open
 * commitments with their errand scripts are the Saved scripts. Edits, withdrawals and errand steps go through
 * POST /api/v1/edit/automations. New Automation opens an open commitment's errand script builder.
 */
SynthUi.page('automations', ctx => {
    'use strict';
    const {root, h, api, url, signal, status} = ctx;
    const $ = selector => root.querySelector(selector);
    const search = $('[data-search]');
    const line = $('[data-status]');
    const result = $('[data-result]');
    const context = $('[data-context]');
    const refresh = $('[data-refresh]');
    const lists = {visits: $('[data-running-list]'), routines: $('[data-trigger-list]'), commitments: $('[data-script-list]')};
    const groups = {routines: 'Daily routines', commitments: 'Open commitments', visits: 'Social visits'};
    const effect = 'The game stops scheduling this routine when it receives the updated list. '
        + 'Travel or sleep already underway may continue.';
    const phases = {waiting_departure: 'Waiting for departure', waiting_return: 'Waiting for return',
        ready: 'Ready to start when both actors are available', travelling: 'Travel phase',
        arrived: 'Arrival recorded', conversing: 'Conversation phase'};
    const pad = n => String(n).padStart(2, '0');
    const clock = minute => pad(Math.floor(minute / 60)) + ':' + pad(minute % 60);
    const stamp = value => new Date(value).toLocaleString();
    let editor, data, request, timer, resultLoad, uncertainWrite;

    // chevo's filter chips: All plus one per kind of work, each with its count.
    const filters = $('[data-filters]');
    let selected = '';
    for (const [value, text] of [['', 'All'], ...Object.entries(groups)]) {
        const button = h('button', {type: 'button', class: 'btn-base btn-secondary', value}, text, ' ', h('span', {class: 'auto-count'}));
        button.addEventListener('click', () => {
            selected = button.value;
            render();
        }, {signal});
        filters.append(button);
    }

    // Totals describe active work before search. Never carry them across loads.
    function updateFilters() {
        for (const button of filters.children) {
            button.setAttribute('aria-pressed', String(button.value === selected));
            button.lastChild.textContent = !data ? '' : button.value ? data[button.value].length
                : data.routines.length + data.commitments.length + data.visits.length;
        }
    }

    // Distinguish a stored plan from a current execution claim.
    function card(group, row, index) {
        const identity = row.npc_plugin + ' · ' + row.npc_form_id;
        let title, detail;
        if (group === 'routines') {
            const start = Number(row.start_minute), end = Number(row.end_minute);
            title = (row.activity === 'sleep' ? 'Sleep' : 'Work') + ' · ' + clock(start) + '–' + clock(end)
                + (end < start ? ' next day' : '') + (row.place_name ? ' · ' + row.place_name : '');
            detail = (!data.schedule_limit ? 'Scheduling unavailable for this runtime'
                : index >= data.schedule_limit ? 'Outside the first ' + data.schedule_limit + ' entries' : 'Scheduled daily')
                + ' · Revision ' + row.revision + ' · Updated ' + stamp(row.updated_at);
        } else if (group === 'commitments') {
            const ticks = Number(row.due_gamets);
            title = row.task_text;
            detail = 'Open · ' + row.kind + ' · Created ' + stamp(row.created_at);
            title += ticks ? ' · Due on game day ' + Math.floor(ticks / 10000000) + ' at '
                + clock(Math.floor(ticks % 10000000 * 1440 / 10000000)) : ' · No deadline';
        } else {
            // An expired lease and a previous load both leave only the recorded phase.
            const phase = phases[row.status] || row.status;
            let step = 'Last recorded · ' + phase;
            if (row.claimed) {
                if (row.status === 'travelling') step = 'Visit claimed · Awaiting arrival';
                else if (row.status === 'arrived') step = 'Arrival recorded · Awaiting spoken confirmation';
                else step = 'Visit claimed · ' + phase;
            }
            title = 'Visit ' + row.recipient + (row.place_name ? ' at ' + row.place_name : '') + ' · ' + step;
            detail = row.recipient_plugin + ' · ' + row.recipient_form_id
                + (row.when === 'on_return' ? ' · On return' : ' · Requested immediately')
                + ' · Revision ' + row.revision + ' · Recorded ' + stamp(row.recorded_at);
        }
        const routine = group === 'routines' && row.cancel_revision;
        const action = routine || (group === 'commitments' && row.revision)
            ? h('button', {type: 'button', class: 'btn-base btn-secondary', 'data-withdraw': true, text: routine ? 'Cancel routine' : 'Drop commitment'}) : null;
        if (action) action.addEventListener('click', () => withdraw(group, row, identity, title));
        const eligible = routine && data.runtime === 'flat' && index < data.schedule_limit
            && typeof row.id === 'string' && /^[1-9][0-9]{0,18}$/.test(row.id)
            && typeof data.load === 'string' && /^[a-f0-9]{64}$/.test(data.load);
        const edit = eligible && data.hours_available === true
            ? h('button', {type: 'button', class: 'btn-base btn-secondary', 'data-hours': true, text: 'Edit hours'}) : null;
        edit?.addEventListener('click', () => editRoutine(row, title, edit));
        const destination = eligible && data.places_available === true && ['work', 'sleep'].includes(row.activity)
            ? h('button', {type: 'button', class: 'btn-base btn-secondary', 'data-place': true, text: 'Edit place'}) : null;
        destination?.addEventListener('click', () => editRoutine(row, title, destination, true));
        const key = JSON.stringify([group, row.id, row.npc_form_id, row.npc_plugin.toLowerCase()]);
        const facts = identity + (group === 'visits' ? ' · Task ID ' : ' · ') + row.id;
        if (group === 'visits') {
            // A visit under way is a Running now row: who, the recorded step, then the identity and when.
            return h('li', {class: 'auto-run', 'data-key': key, 'data-claimed': row.claimed || false},
                h('div', {class: 'auto-run-main'},
                    h('p', {class: 'auto-run-title'}, h('b', {text: row.npc_name}), ' ', h('span', {class: 'auto-run-who', text: title})),
                    h('p', {class: 'auto-run-meta', text: facts + ' · ' + detail})));
        }
        if (group === 'routines') {
            // A routine reads as a trigger sentence: the hour it starts, then what the NPC does.
            const start = Number(row.start_minute), end = Number(row.end_minute);
            const sentence = h('p', {class: 'auto-sentence'}, 'Every day at ', h('b', {text: clock(start)}), ' ',
                h('span', {class: 'auto-arrow', 'aria-hidden': 'true', text: '→'}), h('span', {class: 'visually-hidden', text: ', then'}), ' ',
                h('b', {text: row.npc_name}), row.activity === 'sleep' ? ' sleeps' : ' works',
                row.place_name ? [' at ', h('b', {text: row.place_name})] : '', ' until ' + clock(end) + (end < start ? ' next day' : ''));
            return h('li', {class: 'auto-card auto-trigger', 'data-key': key},
                h('div', {class: 'auto-card-main'}, sentence, h('p', {class: 'auto-facts', text: detail}), h('p', {class: 'auto-facts', text: facts})),
                h('div', {class: 'auto-card-side'}, edit, destination, action));
        }
        return h('li', {class: 'auto-card auto-script', 'data-key': key},
            h('div', {class: 'auto-card-main'}, h('h3', {class: 'auto-script-name', text: row.task_text}),
                h('p', {class: 'auto-desc', text: row.npc_name + title.slice(row.task_text.length)}),
                h('p', {class: 'auto-facts', text: detail}), h('p', {class: 'auto-facts', text: facts})),
            h('div', {class: 'auto-card-side'}, action));
    }

    const placeLabel = place => place.name + ' · ' + place.location_plugin + ' · ' + place.location_form_id;
    const validLocation = place => typeof place?.name === 'string' && place.name.trim()
        && typeof place.location_form_id === 'string' && /^0x[0-9A-F]{8}$/.test(place.location_form_id)
        && typeof place.location_plugin === 'string' && place.location_plugin.trim();

    // A remembered name can be rebound. Compare the complete listed identity before offering Save.
    function decision(review, row, body, selectedPlace) {
        const {who, what, when, warning, expected, revision} = review;
        const place = what.place;
        const validPlace = place === null ? what.activity === 'sleep' && row.place_name === null
            : validLocation(place) && place.name === row.place_name;
        const proposed = what.proposed;
        if (selectedPlace) {
            if (proposed.choice !== body.choice || proposed.choice !== selectedPlace.choice
                || proposed.name !== selectedPlace.name || proposed.location_plugin !== selectedPlace.location_plugin
                || proposed.location_form_id !== selectedPlace.location_form_id || Object.hasOwn(when, 'proposed')
                || typeof warning !== 'string' || !warning.trim()) throw new Error();
        } else if (when.proposed !== clock(body.from_hour * 60) + '-' + clock(body.to_hour * 60)
            || warning !== 'Changing these hours may cause another attempt on the same game day.') throw new Error();
        if (review.id !== row.id || !Number.isSafeInteger(revision) || revision < 1 || String(revision) !== row.revision
            || who.playthrough_id !== data.playthrough || !Number.isSafeInteger(who.actor) || who.actor < 1
            || who.npc_form_id !== row.npc_form_id || who.npc_plugin !== row.npc_plugin
            || !['work', 'sleep'].includes(what.activity) || what.activity !== row.activity || !validPlace || when.daily !== true
            || when.current !== clock(row.start_minute) + '-' + clock(row.end_minute)
            || typeof expected !== 'string' || !/^[a-f0-9]{64}$/.test(expected) || expected === row.cancel_revision) {
            throw new Error();
        }
        const windowText = value => value + (value.slice(6) < value.slice(0, 5) ? ' (next day)' : '');
        const activity = what.activity === 'work' ? 'Work' : 'Sleep';
        const current = place ? placeLabel(place) : 'No fixed place';
        const change = selectedPlace ? [
            activity + ' · Daily ' + windowText(when.current) + ' (unchanged)',
            'Current place · ' + current,
            'Proposed place · ' + placeLabel(proposed),
        ] : [
            activity + ' · ' + current,
            'Current daily hours ' + windowText(when.current),
            'Proposed daily hours ' + windowText(when.proposed),
        ];
        return [
            'Playthrough ' + who.playthrough_id + ' · Routine #' + review.id + ' · Revision ' + revision,
            row.npc_name + ' · Actor ' + who.actor + ' · ' + who.npc_plugin + ' · ' + who.npc_form_id,
            ...change,
            warning,
        ].map(text => h('p', {text}));
    }

    // Native modality keeps the background actions inert. Retire pending reviews synchronously on dismissal.
    function editRoutine(row, title, opener, choosing = false) {
        const field = choosing ? 'place' : 'hours';
        const active = () => !signal.aborted && !document.hidden && data?.routines.includes(row) && opener.isConnected;
        if (editor || !active()) return;
        const hour = minute => h('select', {}, h('option', {value: '', text: 'Choose an hour'}),
            Array.from({length: 24}, (_, n) => h('option', {value: n, selected: n * 60 === Number(minute), text: clock(n * 60)})));
        const start = choosing ? null : hour(row.start_minute), end = choosing ? null : hour(row.end_minute);
        const choices = new Map();
        const picker = h('select', {disabled: true}, h('option', {value: '', text: 'Choose a remembered place'}));
        const cancel = h('button', {type: 'button', text: 'Cancel'});
        const review = h('button', {type: 'button', class: 'btn-primary', text: 'Review ' + field});
        const message = h('p', {role: 'status'});
        const head = SynthUi.dialogHead('Edit Routine ' + (field.charAt(0).toUpperCase() + field.slice(1)), () => cancel.click(), {id: 'hours-title', tabindex: '-1'});
        const heading = head.querySelector('h2');
        const body = h('div', {class: 'routine-hours-body'},
            h('p', {text: row.npc_name + ' · ' + title}),
            choosing ? h('label', {}, 'Remembered place', picker)
                : [h('label', {}, 'Start hour', start), h('label', {}, 'End hour', end)],
            message);
        const dialog = h('dialog', {class: 'routine-hours', 'aria-labelledby': heading.id}, head, body,
            h('footer', {class: 'synth-dialog-foot'}, cancel, review));
        let pending;
        function dismiss() {
            if (editor?.dismiss !== dismiss) return;
            editor = null;
            if (pending && request === pending) {
                pending.abort();
                request = null;
            }
            dialog.close();
            dialog.remove();
            if (active()) opener.focus();
        }
        editor = {row, dismiss, capability: choosing ? 'places_available' : 'hours_available'};
        cancel.onclick = () => { dismiss(); load(); };
        dialog.oncancel = event => { event.preventDefault(); cancel.click(); };
        dialog.onclose = () => { if (editor?.dismiss === dismiss) cancel.click(); };
        picker.onchange = () => {
            const place = choices.get(picker.value);
            review.disabled = !place;
            message.textContent = place ? placeLabel(place) : 'Select a place to review the change.';
        };
        review.onclick = () => {
            if (pending || !dialog.open || !active()) return;
            if (choosing) {
                if (!choices.has(picker.value)) return;
                picker.disabled = review.disabled = true;
                cancel.focus();
                message.textContent = 'Checking the loaded game and routine…';
                send({id: row.id, load: data.load, choice: picker.value, confirm: 'REVIEW_ROUTINE_PLACE'});
                return;
            }
            const from = Number(start.value), to = Number(end.value);
            if (!start.value || !end.value || ![from, to].every(n => Number.isInteger(n) && n >= 0 && n <= 23)
                || from === to || (from * 60 === Number(row.start_minute) && to * 60 === Number(row.end_minute))) {
                message.textContent = 'Choose two different hours and change at least one saved hour.';
                (!end.value || from === to ? end : start).focus();
                return;
            }
            start.disabled = end.disabled = review.disabled = true;
            message.textContent = 'Checking the loaded game and routine…';
            cancel.focus();
            send({id: row.id, load: data.load, from_hour: from, to_hour: to, confirm: 'REVIEW_ROUTINE_HOURS'});
        };

        // Share the overview request slot with withdrawals. A save consumes its decision before awaiting any reply.
        async function send(body) {
            if (!active() || !dialog.open || editor?.dismiss !== dismiss || pending) return;
            const saving = body.confirm === 'EDIT_ROUTINE_HOURS' || body.confirm === 'EDIT_ROUTINE_PLACE';
            clearTimeout(timer);
            request?.abort();
            const current = request = new AbortController();
            const timeout = setTimeout(() => current.abort(), 12000);
            if (saving) {
                clear('Saving routine ' + field + '…');
                resultLoad = body.load;
                uncertainWrite = true;
                status(result, 'Save unconfirmed. Refresh to verify the saved ' + field + ' before editing again.', 'error');
                result.hidden = true;
            } else pending = current;
            try {
                const reply = await api.json(url.root('/edit/automations'), {
                    method: 'POST', purpose: api.EDIT, body, signal: current.signal,
                });
                if (current !== request || signal.aborted || document.hidden) return;
                if (current.signal.aborted || reply.ok !== true) throw new Error();
                if (saving) {
                    if (reply.saved !== true) throw new Error();
                    uncertainWrite = false;
                    status(result, choosing ? 'Routine place saved for the next accepted game context.' : 'Routine hours saved.');
                    result.hidden = false;
                } else {
                    if (!active() || !dialog.open) return;
                    if (body.confirm === 'LIST_ROUTINE_PLACES') {
                        if (!Array.isArray(reply.places)) throw new Error();
                        for (const place of reply.places) {
                            if (!validLocation(place) || typeof place.choice !== 'string'
                                || !/^[a-f0-9]{64}$/.test(place.choice) || choices.has(place.choice)) throw new Error();
                            choices.set(place.choice, place);
                            picker.append(h('option', {value: place.choice, text: placeLabel(place)}));
                        }
                        picker.disabled = !choices.size;
                        message.textContent = choices.size ? 'Select a place to review the change.'
                            : 'No other remembered places are available for this routine.';
                        if (choices.size && document.activeElement === heading) picker.focus();
                        return;
                    }
                    if (choosing && (!choices.has(body.choice) || picker.value !== body.choice)) throw new Error();
                    const lines = decision(reply.review, row, body, choices.get(body.choice));
                    const save = h('button', {type: 'button', class: 'btn-primary', text: 'Save ' + field});
                    const expected = reply.review.expected;
                    save.onclick = () => send({...body, confirm: choosing ? 'EDIT_ROUTINE_PLACE' : 'EDIT_ROUTINE_HOURS', expected});
                    heading.textContent = 'Review routine ' + field;
                    dialog.replaceChildren(heading, ...lines, h('footer', {}, cancel, save));
                    heading.focus();
                }
            } catch (error) {
                if (current !== request || signal.aborted || document.hidden) return;
                pending = null;
                if (!saving) clear('Refreshing automations…');
                resultLoad = body.load;
                uncertainWrite = saving && !(error.status === 409 && error.unknown === false && error.code === 'stale_routine');
                result.hidden = false;
                if (!uncertainWrite) status(result, 'Could not verify routine ' + field + '. Refresh and review again.', 'error');
            } finally {
                clearTimeout(timeout);
                if (current === request) {
                    pending = request = null;
                    load();
                }
            }
        }
        root.append(dialog);
        dialog.showModal();
        if (choosing) {
            heading.focus();
            review.disabled = true;
            message.textContent = 'Reading remembered places…';
            send({id: row.id, load: data.load, confirm: 'LIST_ROUTINE_PLACES'});
        } else start.focus();
    }

    // Confirm the displayed row. Never retry a write after an uncertain response.
    async function withdraw(group, row, identity, title) {
        const currentRow = () => !editor && data?.[group].includes(row) && !signal.aborted && !document.hidden;
        const routine = group === 'routines';
        const question = routine ? 'Permanently cancel this daily routine for ' : 'Drop this commitment for ';
        if (!currentRow() || !window.confirm(question + row.npc_name + '?\n' + identity + ' · #' + row.id
            + '\n' + (routine ? title + ' · Revision ' + row.revision : row.task_text)
            + '\n\n' + (routine ? effect : 'This closes the reminder permanently. It cannot stop movement.'))
            || !currentRow()) return;
        request?.abort();
        const body = {id: row.id, revision: routine ? row.cancel_revision : row.revision, load: data.load,
            confirm: routine ? 'CANCEL_ROUTINE' : 'DROP'};
        clearTimeout(timer);
        const current = request = new AbortController();
        const timeout = setTimeout(() => current.abort(), 12000);
        clear('Verifying the loaded game…');
        try {
            const reply = await api.json(url.root('/edit/automations'), {
                method: 'POST', purpose: api.EDIT, body, signal: current.signal,
            });
            if (reply.ok !== true || (routine ? reply.cancelled : reply.dropped) !== true) throw new Error();
            if (current === request) status(result, routine ? 'Routine removed. ' + effect : 'Commitment dropped.');
        } catch (error) {
            if (current === request) {
                const conflict = routine ? 'Game or routine could not be verified. Nothing was cancelled.'
                    : 'Game or commitment could not be verified. Nothing was dropped.';
                const uncertain = routine ? 'Cancellation unconfirmed.' : 'Drop unconfirmed.';
                uncertainWrite = error.status !== 409;
                status(result, uncertainWrite ? uncertain + ' Refresh to verify the saved state.' : conflict, 'error');
            }
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                resultLoad = body.load;
                request = null;
                load();
            }
        }
    }

    // Only terminal records belong here. Older overviews omit this list.
    function recentVisits(query) {
        if (!data.social || !Array.isArray(data.recent_visits)) return null;
        const outcomes = {completed: 'Recorded complete', cancelled: 'Cancelled', failed: 'Failed'};
        const steps = {
            waiting_departure: 'Waiting to leave', waiting_return: 'Waiting for return',
            ready: 'Ready', travelling: 'Travel claimed', arrived: 'Arrival confirmed'
        };
        const rows = [];
        for (const row of data.recent_visits.slice(0, 5)) {
            if (!row || !Object.hasOwn(outcomes, row.status)) continue;
            const showStep = (row.status === 'failed' || row.status === 'cancelled')
                && typeof row.previous_step === 'string' && Object.hasOwn(steps, row.previous_step);
            const detail = row.npc_name + ' → ' + row.recipient + (row.place_name ? ' at ' + row.place_name : '')
                + (row.when === 'on_return' ? ' · On return' : ' · Requested immediately')
                + ' · ' + outcomes[row.status] + ' · Task ID ' + row.id
                + (showStep ? ' · Last recorded step — ' + steps[row.previous_step] : '');
            const actors = row.npc_plugin + ' · ' + row.npc_form_id + ' → ' + row.recipient_plugin + ' · ' + row.recipient_form_id;
            // Only the server can date the observation in the loaded game.
            const game = typeof row.game_time === 'string' && row.game_time.trim() ? 'Game time ' + row.game_time + ' · ' : '';
            const item = h('li', {'data-outcome': row.status},
                h('span', {text: game + 'Recorded (local) ' + stamp(row.recorded_at)}),
                h('span', {text: detail}), ' ',
                h('span', {class: 'synth-muted', text: actors}));
            if (!query || item.textContent.toLowerCase().includes(query)) rows.push(item);
        }
        return rows.length ? h('details', {class: 'visit-history', 'data-key': 'recent-visits'},
            h('summary', {text: 'Recent visits (' + rows.length + ')'}), h('ul', {}, rows)) : null;
    }

    // Restore the history disclosure and keyboard focus only within the same load.
    function render(sameLoad = true) {
        updateFilters();
        if (!data) return;
        const historyOpen = sameLoad && root.querySelector('[data-key="recent-visits"]')?.open;
        const active = document.activeElement;
        const focusedCard = root.contains(active) ? active.closest('[data-key]') : null;
        const focused = focusedCard && sameLoad ? focusedCard.dataset.key : null;
        const control = active?.matches?.('[data-place]') ? '[data-place]' : active?.matches?.('[data-hours]') ? '[data-hours]'
            : active?.matches?.('[data-withdraw]') ? '[data-withdraw]' : 'summary';
        const query = search.value.trim().toLowerCase();
        let count = 0, focus;
        for (const [key, list] of Object.entries(lists)) {
            const cards = [];
            if (!selected || selected === key) {
                data[key].forEach((row, index) => {
                    const node = card(key, row, index);
                    if (query && !node.textContent.toLowerCase().includes(query)) return;
                    if (focused === node.dataset.key) focus = node.querySelector(control) || node.querySelector('button');
                    cards.push(node);
                });
            }
            count += cards.length;
            if (key === 'visits') {
                const history = (!selected || selected === key) && recentVisits(query);
                if (history) {
                    history.open = Boolean(historyOpen);
                    if (focused === 'recent-visits') focus = history.firstChild;
                    cards.push(h('li', {class: 'auto-run-history'}, history));
                }
                if (!cards.length) cards.push(h('li', {class: 'auto-run-none', text: 'Nothing is running right now.'}));
                $('[data-running]').classList.toggle('is-idle', !data.visits.length);
            }
            list.replaceChildren(...cards);
        }
        const total = data.routines.length + data.commitments.length + data.visits.length + (data.errands?.length || 0);
        const shownErrands = !selected || selected === 'commitments';
        $('[data-errands]').hidden = !shownErrands;
        $('[data-running]').hidden = !total || (selected && selected !== 'visits');
        $('[data-triggers]').hidden = !lists.routines.childElementCount;
        $('[data-scripts]').hidden = !lists.commitments.childElementCount && !(shownErrands && $('[data-errands]').querySelector('.auto-errand'));
        $('[data-toolbar]').hidden = !total;
        $('[data-empty]').hidden = Boolean(total);
        $('[data-nomatch]').hidden = !total || count > 0;
        if (focused) (focus || refresh).focus({preventScroll: true});
        context.textContent = data.playthrough + ' · ' + data.runtime + ' · Last context ' + stamp(data.context_at)
            + (data.social ? '' : ' · Social visits unavailable for this runtime');
        if (line.textContent) status(line, '');
    }

    // Keep drafts across polling only while the displayed task and options are unchanged.
    const errands = $('[data-errands]');
    let errandKey;
    let panels = new Map();
    function showErrands() {
        if (!errands) return;
        const scope = [data.load, data.playthrough, data.runtime, data.hours_available, data.schedule_limit];
        const key = JSON.stringify([scope, data.errands, data.commitments]);
        if (key === errandKey) return;
        errandKey = key;
        const previous = panels;
        const focused = document.activeElement;
        panels = new Map();
        errands.replaceChildren();
        if (!data.errands?.length) {
            if (data.hours_available && data.schedule_limit) {
                errands.append(h('p', {class: 'synth-muted'},
                    'Errands need meetings enabled and an NPC with an open commitment and a remembered place.'));
            }
            return;
        }
        errands.append(h('p', {class: 'auto-lead auto-errand-lead'},
            'Errand scripts use an open commitment and remembered places. Travel takes priority over daily routines for up to three game hours. '
            + 'A delay does not hold the NPC in place. Finishing leaves the commitment open.'));
        for (const row of data.errands) {
            const task = data.commitments.find(item => item.id === row.id);
            if (!task) continue;
            // Reuse only this exact task, script and load. Detached controls cannot confirm.
            const identity = JSON.stringify([scope, task, row]);
            if (previous.has(identity)) {
                const panel = previous.get(identity);
                // A saved source may have changed or disappeared. Keep the destination draft.
                panel.querySelector('[data-script-copies]')?.replaceChildren();
                panels.set(identity, panel);
                errands.append(panel);
                continue;
            }
            const who = task.npc_name + ' · ' + task.npc_form_id + ' · ' + task.npc_plugin + ' · #' + row.id;
            const active = ['ready', 'armed', 'travelling', 'delay', 'question', 'waiting', 'action', 'sending', 'uncertain', 'stale'].includes(row.phase);
            const steps = [...row.steps];
            const label = code => row.options[code] || 'Step unavailable';
            const branch = index => steps[index]?.startsWith('if-');
            const describe = (code, index) => (branch(index - 1) ? 'Then · ' : branch(index - 2) ? 'Otherwise · ' : '') + label(code);
            const list = h('ol');
            const actions = h('div', {class: 'work-actions'});
            const phase = row.phase === 'question' ? 'Continue this errand?' : row.phase === 'stale'
                ? 'Unavailable on this load. Cancel before restarting.' : row.phase;
            const panel = h('details', {class: 'auto-card auto-errand', 'data-errand': row.id}, h('summary', {}, who + ' · ' + phase),
                h('p', {}, task.task_text), list, actions);
            const triggers = {ARM: 'targeting this NPC', ARM_SAFE: 'observing this NPC peaceful and out of combat',
                ...(row.options['if-safe'] ? {
                    ARM_TARGET_SAFE: 'targeting this NPC while observed peaceful and out of combat',
                    ARM_NIGHT: 'a night snapshot (00:00–06:00)', ARM_AFTERNOON: 'an afternoon snapshot (12:00–18:00)',
                } : {}),
                ARM_MORNING: 'a morning snapshot (06:00–12:00)', ARM_EVENING: 'an evening snapshot (18:00–24:00)'};
            if (row.trigger) panel.append(h('p', {}, 'Repeat on ' + triggers[row.condition === 'target' || !row.condition
                ? 'ARM' : 'ARM_' + row.condition.toUpperCase()] + ' after a full game day of cooldown.'));
            if (row.last_action) {
                const outcomes = {done: 'Visit completed', sent: 'Line queued', not_sent: 'Line declined',
                    blocked: 'Visit blocked', rate_limited: 'Wait before asking again', unavailable: 'Game unavailable',
                    unknown: 'No reliable reply', unconfirmed: 'No confirmed result'};
                panel.append(h('p', {}, label(row.last_action.step) + ' · ' +
                    (outcomes[row.last_action.outcome] || row.last_action.outcome)));
            }
            if (['sending', 'uncertain'].includes(row.phase)) panel.append(h('p', {},
                'The action may already have run. Wait for a result or cancel. It will not be sent again.'));
            const button = (text, click) => {
                const node = h('button', {type: 'button', class: 'btn-base btn-secondary'}, text);
                node.addEventListener('click', click);
                actions.append(node);
                return node;
            };
            const send = (command, title) => {
                const body = {id: row.id, load: data.load, revision: row.revision, confirm: 'ERRAND_' + command};
                if (command === 'SAVE') body.steps = steps.join(',');
                const warning = triggers[command] ? 'Repeat on ' + triggers[command] + ' with a one-day cooldown until cancelled.'
                    : command === 'EXECUTE' ? 'Send once now. Cancellation cannot undo an action already sent.'
                    : command === 'CANCEL' ? 'Movement already underway may continue.' : '';
                if (!panel.isConnected || editor || document.hidden || signal.aborted
                    || !window.confirm([title + '?', who, task.task_text, ...steps.map(describe), warning].join('\n'))) return;
                saveErrand(body);
            };
            const draw = () => list.replaceChildren(...steps.map((step, index) =>
                h('li', {}, (active && index === row.index ? 'Current · ' : '') + describe(step, index))));
            draw();
            if (active) {
                if (row.phase === 'action') {
                    const current = label(steps[row.index]);
                    button(current, () => send('EXECUTE', current));
                }
                if (row.phase === 'question') button('Continue', () => send('CONTINUE', 'Continue this errand'));
                button('Cancel errand', () => send('CANCEL', 'Cancel this errand and its trigger'));
            } else {
                if (row.can_start) {
                    button('Start once', () => send('START', 'Start saved errand'));
                    const trigger = h('select', {'aria-label': 'Recurring trigger'}, Object.entries(triggers)
                        .map(([value, text]) => h('option', {value}, 'On ' + text)));
                    actions.append(trigger);
                    button('Arm recurring trigger', () => send(trigger.value, 'Arm saved errand'));
                }
                if (row.steps.length) button('Delete script', () => send('DELETE', 'Delete saved script'));
                if (row.enabled) {
                    const pick = h('select', {'aria-label': 'Next errand step'}, Object.entries(row.options)
                        .map(([value, text]) => h('option', {value}, text)));
                    actions.append(pick);
                    const update = () => {
                        draw();
                        const inside = branch(steps.length - 1) || branch(steps.length - 2);
                        for (const option of pick.options) {
                            if (option.value.startsWith('if-')) option.disabled = inside || steps.length > 9;
                        }
                        if (pick.selectedOptions[0]?.disabled) pick.selectedIndex = 0;
                        add.disabled = steps.length >= 12;
                        add.textContent = branch(steps.length - 1) ? 'Add then step' : inside ? 'Add otherwise step' : 'Add step';
                        undo.disabled = !steps.length;
                        save.disabled = inside || steps.length < 2 || !steps.some(step => step.startsWith('go-'))
                            || steps.some(step => !row.options[step]);
                        for (const control of saved) control.disabled = steps.join() !== row.steps.join();
                    };
                    const saved = [...actions.querySelectorAll('button')];
                    const add = button('Add step', () => { steps.push(pick.value); update(); });
                    const undo = button('Remove last', () => { steps.pop(); update(); });
                    const save = button('Save script', () => send('SAVE', 'Save these steps'));
                    panel.append(h('p', {}, 'Choose 2–12 steps including a destination. After If, add one step for each outcome. '
                        + 'Missing or ambiguous NPC evidence waits for another observation.'));
                    // Copy only step codes from the displayed load. Each travel leg needs a destination on this task.
                    const copies = h('div', {'data-script-copies': 'true'});
                    button('Copy another script', () => {
                        copies.replaceChildren();
                        const sources = data.errands.filter(other => other.id !== row.id && other.steps.length
                            && other.steps.every(code => code.startsWith('go-') || row.options[code]));
                        if (!sources.length) {
                            copies.append(h('p', {}, 'No compatible saved scripts on other commitments.'));
                            return;
                        }
                        const source = h('select', {'aria-label': 'Saved script'}, sources.map(other => {
                            const owner = data.commitments.find(item => item.id === other.id);
                            return h('option', {value: other.id}, '#' + other.id + ' · ' + owner.npc_name + ' · ' + owner.task_text);
                        }));
                        const preview = h('div');
                        const review = () => {
                            if (!source.isConnected) return;
                            const other = sources.find(item => item.id === source.value);
                            const draft = [...other.steps];
                            const apply = h('button', {type: 'button'}, 'Replace draft with these steps');
                            const destinations = Object.entries(row.options).filter(([code]) => code.startsWith('go-'));
                            preview.replaceChildren();
                            draft.forEach((code, index) => {
                                if (!code.startsWith('go-')) return;
                                draft[index] = '';
                                apply.disabled = true;
                                const title = 'Step ' + (index + 1) + ' · ' + (other.options[code] || 'Previous destination');
                                const place = h('select', {'aria-label': title}, h('option', {value: ''}, 'Choose destination'),
                                    ...destinations.map(([value, text]) => h('option', {value}, text)));
                                place.addEventListener('change', () => {
                                    draft[index] = place.value;
                                    apply.disabled = draft.includes('');
                                });
                                preview.append(h('label', {}, title, place));
                            });
                            apply.addEventListener('click', () => {
                                if (!apply.isConnected || apply.disabled) return;
                                steps.splice(0, steps.length, ...draft);
                                copies.replaceChildren();
                                update();
                            });
                            preview.append(apply);
                        };
                        source.addEventListener('change', review);
                        copies.append(source, preview);
                        review();
                    });
                    panel.append(copies);
                    update();
                }
            }
            panels.set(identity, panel);
            errands.append(panel);
        }
        // Only unchanged panels still contain the original control after polling.
        if (focused && errands.contains(focused)) focused.focus({preventScroll: true});
    }

    // After an uncertain reply, only a fresh overview can authorize another operation.
    async function saveErrand(body) {
        request?.abort();
        clearTimeout(timer);
        const current = request = new AbortController();
        const timeout = setTimeout(() => current.abort(), body.confirm === 'ERRAND_EXECUTE' ? 20000 : 12000);
        clear('Verifying errand…');
        try {
            const reply = await api.json(url.root('/edit/automations'), {
                method: 'POST', purpose: api.EDIT, body, signal: current.signal,
            });
            if (!reply.ok || !reply.saved) throw new Error();
            if (current === request) status(result, 'Errand updated.');
        } catch (error) {
            if (current === request) {
                uncertainWrite = error.status !== 409;
                status(result, uncertainWrite ? 'Change unconfirmed. Check saved progress before retrying.'
                    : 'Check the loaded game, commitment, existing meetings and script.', 'error');
            }
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                resultLoad = body.load;
                request = null;
                load();
            }
        }
    }

    // Remove stale records when their context is unavailable.
    function clear(message, type, keepUncertain = false) {
        editor?.dismiss();
        if (!keepUncertain || !uncertainWrite) {
            resultLoad = null;
            uncertainWrite = false;
        }
        result.hidden = !resultLoad;
        data = null;
        errandKey = null;
        panels.clear();
        errands?.replaceChildren();
        updateFilters();
        if (Object.values(lists).some(list => list.contains(document.activeElement))) refresh.focus();
        for (const list of Object.values(lists)) list.replaceChildren();
        for (const part of ['[data-running]', '[data-triggers]', '[data-scripts]', '[data-toolbar]', '[data-nomatch]', '[data-empty]', '[data-note]']) $(part).hidden = true;
        context.textContent = '';
        status(line, message, type);
    }

    // Allow one visible refresh at a time and ignore retired requests.
    async function load() {
        if (request || document.hidden || signal.aborted) return;
        clearTimeout(timer);
        const current = request = new AbortController();
        const timeout = setTimeout(() => current.abort(), 12000);
        try {
            const body = await api.json(url.root('/edit/automations'), {signal: current.signal});
            if (current !== request) return;
            if (current.signal.aborted) throw new Error();
            if (!body.ok || !Object.hasOwn(body, 'overview')) throw new Error();
            if (!body.overview) {
                clear('');
                $('[data-note]').hidden = false;
                $('[data-empty]').hidden = false;
                return;
            }
            const next = body.overview;
            // Keep the focused form during ordinary context updates, never across a changed routine or load.
            if (editor) {
                const index = next.routines.findIndex(row => row.id === editor.row.id);
                if (next.load === data.load && next.playthrough === data.playthrough && next.runtime === 'flat'
                    && next[editor.capability] === true && index >= 0 && index < next.schedule_limit
                    && JSON.stringify(next.routines[index]) === JSON.stringify(editor.row)) return;
                editor.dismiss();
                refresh.focus();
            }
            if (JSON.stringify(next) === JSON.stringify(data)) return;
            const sameLoad = data?.load === next.load;
            if (resultLoad !== next.load) {
                resultLoad = null;
                uncertainWrite = false;
            }
            result.hidden = !resultLoad;
            data = next;
            showErrands();
            render(sameLoad);
        } catch {
            if (current === request) clear('Could not read automations. Select Refresh to retry.', 'error', true);
        } finally {
            clearTimeout(timeout);
            if (current === request) {
                request = null;
                timer = setTimeout(load, 4000);
            }
        }
    }

    // Retire the request when the page becomes hidden.
    function pause() {
        clearTimeout(timer);
        request?.abort();
        request = null;
        clear('Waiting for the loaded playthrough…', undefined, true);
    }

    search.addEventListener('input', () => render(), {signal});
    updateFilters();
    // New Automation: SYNTH creates errand scripts for open commitments, so this lists the commitments that can take one.
    $('[data-new]').addEventListener('click', event => {
        const opener = event.currentTarget;
        const close = h('button', {type: 'button', class: 'btn-base btn-secondary', text: 'Cancel'});
        const head = SynthUi.dialogHead('New Automation', () => close.click(), {id: 'auto-new-title'});
        const rows = (data?.errands || []).map(row => [row, data.commitments.find(item => item.id === row.id)]).filter(([, task]) => task);
        const body = h('div', {class: 'auto-dialog-body'});
        if (!data) body.append(h('p', {text: 'Load a save in Fallout 4 first. Automations belong to the loaded playthrough.'}));
        else if (!rows.length) body.append(h('p', {text: 'Errand scripts need meetings enabled and an NPC with an open commitment and a remembered place. '
            + 'NPCs add routines, commitments and visits by themselves as you play.'}));
        else {
            body.append(h('p', {text: 'Choose an open commitment to give it an errand script: the steps its NPC follows, then a trigger that starts them.'}));
            body.append(h('ul', {class: 'auto-new-list'}, rows.map(([row, task]) => {
                const choose = h('button', {type: 'button', class: 'btn-base btn-secondary', text: row.steps.length ? 'Edit steps' : 'Add steps'});
                choose.addEventListener('click', () => {
                    dialog.close();
                    const panel = root.querySelector('[data-errand="' + CSS.escape(row.id) + '"]');
                    if (!panel) return;
                    panel.open = true;
                    panel.scrollIntoView({block: 'start'});
                    panel.querySelector('summary').focus({preventScroll: true});
                });
                return h('li', {}, h('span', {}, h('b', {text: task.npc_name}), ' · ' + task.task_text), choose);
            })));
        }
        const dialog = h('dialog', {class: 'auto-dialog auto-new', 'aria-labelledby': 'auto-new-title'}, head, body,
            h('div', {class: 'auto-dialog-actions synth-dialog-foot'}, close));
        close.addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => {
            dialog.remove();
            if (opener.isConnected && !root.contains(document.activeElement)) opener.focus();
        });
        root.append(dialog);
        dialog.showModal();
    }, {signal});
    $('[data-clear]').addEventListener('click', () => {
        selected = search.value = '';
        render();
        search.focus();
    }, {signal});
    refresh.addEventListener('click', load, {signal});
    document.addEventListener('visibilitychange', () => document.hidden ? pause() : load(), {signal});
    window.addEventListener('pagehide', pause, {signal});
    window.addEventListener('pageshow', event => { if (event.persisted) load(); }, {signal});
    status(line, 'Reading automations…');
    load();
    return pause;
});
