/**
 * Automations (templates/automations.twig): triggers, saved scripts and what runs now, over
 * /api/v1/edit/automation-scripts. A trigger says when, a saved script says what, and the values handed to it say who and
 * where. The script editor is automation-editor.js; automations.js draws the NPCs' own routines, commitments and visits
 * below, under the same search box while the All filter is on.
 */
SynthUi.page('automation-scripts', ctx => {
    'use strict';
    const {root, escape, signal} = ctx;
    const W = SynthUi.automationWords;
    const {b, words, val, sentence, step, when, plain, clip, PARAM_TYPES} = W;
    const $ = selector => root.querySelector(selector);
    const POLL_MS = 4000;
    const FILTERS = {all: 'All', on: 'On', off: 'Off', plugins: 'From plugins', mine: 'Yours'};
    const box = $('[data-automation-lists]');
    const searchInput = $('[data-search]');
    let data = null, filter = 'all', query = '', timer = 0, loading = false, again = false, busy = false, gameReason = null;
    // What each list last drew, so an unchanged poll leaves it alone. Trigger ids whose Recent runs are open stay open.
    const drawn = {};
    const openHistories = new Set();

    // ---- server -------------------------------------------------------------------------------------------------

    const address = path => ctx.url.edit('/automation-scripts' + path);
    const read = async (path = '') => {
        const reply = await ctx.api.send(address(path), {signal});
        if (!reply.ok || !reply.readable || !reply.data || typeof reply.data !== 'object') throw new Error(reply.data?.error || 'Automations could not be loaded.');
        return reply.data;
    };
    const post = async (path, body) => {
        const reply = await ctx.api.send(address(path), {method: 'POST', body, purpose: ctx.api.EDIT});
        if (!reply.ok) throw new Error(reply.data?.error || 'The change failed.');
        return reply.data;
    };
    // Event types, place types and starters for the forms, read when a form first needs them.
    let vocabulary;
    const loadWords = async () => {
        if (!vocabulary) { vocabulary = await read('/words'); options('events', vocabulary.events); }
        return vocabulary;
    };

    // ---- small pieces -------------------------------------------------------------------------------------------

    const isMine = item => (item.plugin ?? null) === null;
    const scriptLabel = (name, plugin) => plugin && name.startsWith(`${plugin}.`) ? words(name.slice(plugin.length + 1)) : name;
    const paramLabel = param => param.description || words(param.name).replace(/^./, letter => letter.toUpperCase());
    const paramsOf = name => (data?.scripts ?? []).find(item => item.name.toLowerCase() === String(name).toLowerCase())?.params ?? [];
    const ownerPill = plugin => plugin ? `<span class="auto-pill" data-tone="plugin" title="Shipped by the server plugin ${escape(plugin)}">From plugin ${escape(plugin)}</span>` : '';
    // The switch already says On or Off; a chip only marks a run-once trigger that has had its run.
    const statusPill = status => status === 'spent' ? '<span class="auto-pill" data-tone="done" title="Set to run once and it has run. Switch it on to arm it again.">Done</span>' : '';
    const gameSpan = minutes => minutes % 60 ? `${minutes} game min` : `${minutes / 60} game hour${minutes === 60 ? '' : 's'}`;
    // The whole trigger: when, then which script, with the values handed to it.
    const triggerSentence = item => {
        const args = Object.entries(item.args ?? {}).map(([name, value]) => `${escape(words(name))}: ${escape(clip(val(value)))}`);
        const filter = item.filter.script ? {...item.filter, script: scriptLabel(item.filter.script, item.script_owner)} : item.filter;
        return `${when(item.event, filter)} <span class="auto-arrow" aria-hidden="true">→</span><span class="visually-hidden">, then</span> run ${b(scriptLabel(item.script, item.script_owner))}`
            + (args.length ? ` <span class="auto-args">(${args.join(', ')})</span>` : '');
    };
    const SKIP_WORDS = {cooldown: 'still resting from its last run'};
    const OUTCOME_WORDS = {completed: 'finished', failed: 'failed', cancelled: 'was stopped', rewound: 'was undone by a load'};
    const skipWords = reason => SKIP_WORDS[reason] ?? String(reason ?? '').replace(/^[a-z_]+(?:\[\d+\])*(?:\.[a-z_]+(?:\[\d+\])*)*: /, '');
    // The last result, when it means the trigger did not start its script.
    const problem = text => { const skip = String(text ?? '').match(/^skipped \((.*)\): ([\s\S]*)$/); return skip ? `Skipped: ${skipWords(skip[2])}` : ''; };
    // Postgres timestamps ("2026-12-16 10:00:00.12+00") in the browser's time zone: a time today, else a short date.
    const time = value => {
        const date = new Date(String(value ?? '').replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00'));
        if (Number.isNaN(date.getTime())) return String(value ?? '');
        const clock = date.toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'});
        return date.toDateString() === new Date().toDateString() ? clock : `${date.toLocaleDateString([], {month: 'short', day: 'numeric', year: 'numeric'})} ${clock}`;
    };

    // ---- lists --------------------------------------------------------------------------------------------------

    $('[data-filters]').innerHTML = Object.entries(FILTERS).map(([key, label]) =>
        `<button type="button" class="btn-base btn-secondary" data-filter="${key}" aria-pressed="${key === filter}">${label} <span class="auto-count" data-count="${key}"></span></button>`).join('');

    // Remembers which control had focus, so a redraw can give it back.
    const focusKey = () => {
        const active = document.activeElement;
        if (!active || !box.contains(active)) return null;
        for (const attr of ['data-toggle', 'data-steps', 'data-stop', 'data-run']) if (active.hasAttribute(attr)) return `[${attr}="${CSS.escape(active.getAttribute(attr))}"]`;
        return null;
    };

    const ownerPasses = mine => filter === 'mine' ? mine : filter === 'plugins' ? !mine : true;
    const matchesQuery = text => !query || text.toLowerCase().includes(query);
    const visibleTriggers = () => (data?.triggers ?? []).filter(item => {
        if (filter === 'on' && item.status !== 'active') return false;
        if (filter === 'off' && item.status === 'active') return false;
        return ownerPasses(isMine(item)) && matchesQuery(`${plain(triggerSentence(item))} ${item.plugin ?? ''} ${item.last_result ?? ''}`);
    });
    const visibleScripts = () => filter === 'on' || filter === 'off' ? [] : (data?.scripts ?? []).filter(item =>
        ownerPasses(isMine(item)) && matchesQuery(`${item.name} ${item.description ?? ''} ${item.params.map(param => param.name).join(' ')} ${item.plugin ?? ''}`));

    // What a running step is waiting for, by the kind of wait the server reports.
    const WAITING = {sleep: 'waiting', watch: 'checking', ask: 'waiting for the model', decide: 'waiting for the model', narrate: 'waiting for the narrator', leave: 'finishing', step: 'in progress'};
    const runningItem = item => {
        const npcs = (item.npcs ?? []).filter(Boolean);
        const now = (item.doing ?? []).map(entry => {
            const waiting = entry.waiting_on ? ` <span class="auto-dim">(${escape(WAITING[entry.waiting_on] ?? words(entry.waiting_on))})</span>` : '';
            return (entry.node ? sentence(entry.node) : 'Finishing') + waiting;
        }).join('<br>') || 'Getting ready';
        const origin = String(item.origin ?? '');
        const by = origin.startsWith('trigger:') ? 'a trigger' : origin.startsWith('plugin:') ? `plugin ${escape(origin.slice(7))}` : 'you';
        return `<li class="auto-run">
            <div class="auto-run-main">
                <p class="auto-run-title">${b(item.name)}${npcs.length ? ` <span class="auto-run-who">with ${escape(npcs.join(', '))}</span>` : ''}</p>
                <p class="auto-run-step"><span class="auto-dim">Now:</span> ${now}</p>
                <p class="auto-run-meta">Started ${escape(time(item.started_at))} by ${by}</p>
            </div>
            <button type="button" class="btn-base btn-secondary auto-stop" data-stop="${escape(item.id)}" title="Stop it now and let its NPCs go back to what they were doing">Stop</button></li>`;
    };

    // A ⋯ button holding a card's rarer actions, so they never sit on the card as stray words.
    const moreMenu = (label, buttons) => `<details class="auto-more"><summary title="More" aria-label="More for ${escape(label)}">⋯</summary><div class="auto-menu">${buttons}</div></details>`;
    const menuItem = (action, key, label, title = '') => `<button type="button" class="btn-linklike auto-menu-item" data-${action}="${escape(key)}"${title ? ` title="${escape(title)}"` : ''}>${label}</button>`;

    // The last firings of a trigger, newest first: game time, started or skipped and why, and how the script ended.
    const historyBlock = item => {
        if (!item.history?.length) return '';
        const rows = item.history.map(entry => {
            const at = escape(`${entry.time ?? ''} ${entry.date ?? ''}`.trim());
            const outcome = entry.outcome ? ` · ${escape(OUTCOME_WORDS[entry.outcome.status] ?? entry.outcome.status)}${entry.outcome.reason && entry.outcome.status === 'failed' ? `: ${escape(clip(skipWords(entry.outcome.reason), 120))}` : ''}` : '';
            const detail = entry.started ? `Started${outcome}` : `Skipped: ${escape(clip(skipWords(entry.reason), 120))}`;
            return `<li data-started="${entry.started ? 'yes' : 'no'}"><span class="auto-history-when" title="${escape(entry.at ? `Real time ${time(entry.at)}` : '')}">${at || 'Earlier'}</span><span class="auto-history-what" title="${escape(entry.what ?? '')}">${detail}</span></li>`;
        }).join('');
        return `<details class="auto-history" data-history="${escape(item.trigger_id)}"${openHistories.has(item.trigger_id) ? ' open' : ''}><summary>Recent runs (${item.history.length})</summary><ul>${rows}</ul></details>`;
    };

    const triggerCard = item => {
        const text = triggerSentence(item), label = plain(text), on = item.status === 'active', warning = problem(item.last_result);
        const rules = [item.once ? ['Runs once', 'It switches itself off after its first run'] : null,
            item.cooldown_minutes ? [`Rests ${gameSpan(item.cooldown_minutes)}`, `Waits at least ${item.cooldown_minutes} game minutes between runs`] : null].filter(Boolean);
        const pills = statusPill(item.status) + ownerPill(item.plugin) + rules.map(([rule, hint]) => `<span class="auto-pill" data-tone="rule" title="${escape(hint)}">${escape(rule)}</span>`).join('');
        const fired = item.fired ? `Ran ${item.fired === 1 ? 'once' : `${item.fired}×`}${item.last_fired ? ` · last ${escape(item.last_fired.date)}` : ''}` : 'Not run yet';
        return `<li class="auto-card auto-trigger" data-status="${escape(item.status)}">
            <div class="auto-card-main">
                <p class="auto-sentence">${text}</p>
                ${pills ? `<div class="auto-pills">${pills}</div>` : ''}
                <p class="auto-facts"${item.last_fired ? ` title="Last ran at ${escape(item.last_fired.time)} on ${escape(item.last_fired.date)}"` : ''}>${fired}</p>
                ${warning ? `<p class="auto-result" data-tone="warn" title="${escape(item.last_result)}">⚠ ${escape(warning)}</p>` : ''}
                ${historyBlock(item)}
            </div>
            <div class="auto-card-side">
                <label class="synth-switch auto-switch" title="${on ? 'Switch off: it stops waiting, and you can switch it on again later' : 'Switch on: it starts waiting from now'}"><input type="checkbox" role="switch" data-toggle="${escape(item.trigger_id)}"${on ? ' checked' : ''} aria-label="${escape(label)}"><span aria-hidden="true"></span><b>${on ? 'On' : 'Off'}</b></label>
                ${moreMenu(label, isMine(item) ? `${menuItem('edit', item.trigger_id, 'Edit')}<button type="button" class="btn-linklike auto-remove" data-remove="${escape(item.trigger_id)}" data-label="${escape(label)}">Remove trigger</button>`
                    : menuItem('copy', item.trigger_id, 'Make my own copy', 'The plugin keeps its own; you get one you can change'))}
            </div></li>`;
    };

    const scriptCard = item => {
        const users = (data?.triggers ?? []).filter(trigger => trigger.script.toLowerCase() === item.name.toLowerCase()).length;
        const label = scriptLabel(item.name, item.plugin);
        const blocked = data.playthrough === null ? 'Load a save in Fallout 4 first' : gameReason;
        return `<li class="auto-card auto-script">
            <div class="auto-card-main">
                <h3 class="auto-script-name"${item.plugin ? ` title="${escape(item.name)}"` : ''}>${escape(label)}</h3>
                ${item.description ? `<p class="auto-desc">${escape(item.description)}</p>` : ''}
                ${item.plugin ? `<div class="auto-pills">${ownerPill(item.plugin)}</div>` : ''}
                <p class="auto-facts">${users ? `Used by ${users} trigger${users === 1 ? '' : 's'}` : 'No trigger runs it yet'}</p>
            </div>
            <div class="auto-card-side">
                <div class="auto-script-buttons"><button type="button" class="btn-base btn-secondary" data-run="${escape(item.name)}" ${blocked ? `disabled title="${escape(blocked)}"` : 'title="Run it once now, in your game"'}>Run now</button><button type="button" class="btn-base btn-secondary" data-steps="${escape(item.name)}">View steps</button></div>
                ${moreMenu(label, (isMine(item) ? menuItem('script-edit', item.name, 'Edit script') : '') + menuItem('script-copy', item.name, 'Edit a copy')
                    + (isMine(item) ? `<button type="button" class="btn-linklike auto-remove" data-delete="${escape(item.name)}">Delete script</button>` : ''))}
            </div></li>`;
    };

    // What stands in for the lists when they show nothing, counting the NPCs' own work too.
    const renderEmpty = () => {
        if (!data) return;
        const work = !$('[data-work]').hidden, asked = query !== '' || filter !== 'all';
        const nothing = !data.triggers.length && !data.scripts.length;
        $('[data-toolbar]').hidden = nothing && !work && !asked;
        $('[data-empty]').hidden = !nothing || asked;
        $('[data-nomatch]').hidden = !asked || work || !$('[data-triggers]').hidden || !$('[data-scripts]').hidden;
    };

    // Draws every section from data; a section whose data did not change since the last draw is left alone.
    const draw = (name, list, key, html) => {
        const next = JSON.stringify(key);
        if (next === drawn[name]) return;
        drawn[name] = next;
        $(list).innerHTML = html();
    };
    const render = () => {
        if (!data) return;
        const focused = focusKey();
        const loaded = data.playthrough !== null;
        const note = $('[data-note]');
        note.hidden = loaded && !gameReason;
        note.innerHTML = loaded ? escape(gameReason ?? '') : '<b>No game is loaded.</b> Load a save in Fallout 4 to see its triggers and what is running. Saved scripts below work in every save.';

        $('[data-running]').hidden = !loaded || !(data.triggers.length || data.scripts.length || data.running.length);
        $('[data-running]').classList.toggle('is-idle', !data.running.length);
        draw('running', '[data-running-list]', data.running, () => data.running.map(runningItem).join('') || '<li class="auto-run-none">Nothing is running right now.</li>');

        const triggers = visibleTriggers(), scripts = visibleScripts();
        draw('triggers', '[data-trigger-list]', triggers, () => triggers.map(triggerCard).join(''));
        draw('scripts', '[data-script-list]', [scripts, data.triggers.map(item => item.script), loaded, gameReason], () => scripts.map(scriptCard).join(''));
        $('[data-triggers]').hidden = !triggers.length;
        $('[data-scripts]').hidden = !scripts.length;
        // The NPCs' own work below follows the All filter and this search box.
        root.dispatchEvent(new CustomEvent('automations:view', {detail: {shown: filter === 'all', query}}));
        renderEmpty();

        const counts = {all: data.triggers.length + data.scripts.length, on: 0, off: 0, plugins: 0, mine: 0};
        for (const item of data.triggers) counts[item.status === 'active' ? 'on' : 'off']++;
        for (const item of [...data.triggers, ...data.scripts]) counts[isMine(item) ? 'mine' : 'plugins']++;
        for (const [name, count] of Object.entries(counts)) $(`[data-count="${name}"]`).textContent = String(count);
        root.querySelectorAll('[data-filter]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.filter === filter)));
        if (focused) box.querySelector(focused)?.focus();
    };

    // A load asked for while one runs (after a change) runs again once it ends, so the change always shows.
    const load = async (quiet = false) => {
        if (signal.aborted) return;
        if (loading) { again = true; return; }
        loading = true;
        try {
            const before = data?.playthrough;
            data = await read();
            $('[data-error]').hidden = true;
            render();
            // Asking the game is slower than reading the lists, so it is asked once per load of the page or save, and on Refresh.
            if (!quiet || before !== data.playthrough) readGame();
        } catch (error) {
            // A failed background poll keeps the last good lists on screen.
            if (error?.name !== 'AbortError' && (!quiet || !data)) {
                $('[data-error]').textContent = error.message;
                $('[data-error]').hidden = false;
            }
        } finally {
            loading = false;
            $('[data-loading]')?.remove();
            if (again) { again = false; load(true); }
        }
    };
    const readGame = async () => {
        if (data.playthrough === null) { gameReason = null; return; }
        try { gameReason = (await read('/game')).reason; } catch { gameReason = null; }
        if (!signal.aborted) render();
    };

    // Polls only while the page is visible; a hidden tab makes no requests.
    const startPolling = () => { clearInterval(timer); timer = document.hidden ? 0 : setInterval(() => { if (!busy) load(true); }, POLL_MS); };
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(true); startPolling(); }, {signal});

    // One change at a time, then the lists are read again so the page shows what the server now holds.
    const act = async (control, path, body, done) => {
        if (busy) return false;
        busy = true;
        // Read before disabling: a disabled control drops focus, and the redraw gives it back (or to the page).
        const refocus = document.activeElement === control ? focusKey() : null;
        control.disabled = true;
        try {
            await post(path, body);
            ctx.toast(done, {duration: 2500});
            await load(true);
            if (refocus) (box.querySelector(refocus) ?? $('[data-refresh]')).focus();
            return true;
        } catch (error) {
            ctx.toast(error.message, {duration: 6000, kind: 'error'});
            return false;
        } finally {
            control.disabled = false;
            busy = false;
        }
    };

    // ---- dialogs ------------------------------------------------------------------------------------------------

    let dialogs = 0;
    // A dialog with a title bar, a scrolling body and a row of buttons; the body may be a form, which the buttons then belong to.
    const openDialog = ({title, body, buttons = '', form = false, size = '', leave = () => true}, opener) => {
        const id = `auto-dialog-${++dialogs}`, tag = form ? 'form' : 'div';
        const dialog = document.createElement('dialog');
        dialog.className = `auto-dialog${size ? ` auto-dialog-${size}` : ''}`;
        dialog.setAttribute('aria-labelledby', id);
        dialog.innerHTML = `<${tag} class="auto-dialog-frame"><div class="synth-dialog-head"><h2 id="${id}">${escape(title)}</h2><button type="button" class="synth-dialog-close" aria-label="Close" data-close>×</button></div>
            <div class="auto-dialog-body">${body}${form ? '<p class="error" data-form-error role="alert" hidden></p>' : ''}</div>
            ${buttons ? `<div class="auto-dialog-actions synth-dialog-foot">${buttons}</div>` : ''}</${tag}>`;
        root.append(dialog);
        const close = () => { if (!dialog.isConnected) return; dialog.close(); dialog.remove(); if (opener?.isConnected) opener.focus(); };
        const dismiss = async () => { if (await leave()) close(); };
        dialog.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
        dialog.addEventListener('click', event => { if (event.target.closest('[data-close]')) dismiss(); });
        dialog.showModal();
        return {dialog, form: dialog.querySelector('form'), body: dialog.querySelector('.auto-dialog-body'), close};
    };
    const CANCEL = '<button type="button" class="btn-base btn-secondary" data-close>Cancel</button>';

    // A small confirm: resolves true only when the named red button is pressed.
    const confirmAction = ({title, text, confirm}, opener) => new Promise(resolve => {
        const {dialog, close} = openDialog({title, body: `<p>${text}</p>`, size: 'small', buttons: `${CANCEL}<button type="button" class="btn-base btn-danger" data-yes>${escape(confirm)}</button>`}, opener);
        dialog.addEventListener('close', () => resolve(false));
        dialog.querySelector('[data-yes]').addEventListener('click', () => { resolve(true); close(); });
        dialog.querySelector('.auto-dialog-actions [data-close]').focus();
    });

    // Sends what body() reads from a dialog's form; a refusal shows inside the dialog, so the player can fix a value and send again.
    const sendForm = async (form, path, body, done, close, refused = null) => {
        if (busy) return;
        busy = true;
        const submit = form.querySelector('[type=submit]'), error = form.querySelector('[data-form-error]');
        submit.disabled = true;
        error.hidden = true;
        try {
            const reply = await post(path, body());
            close(reply);
            ctx.toast(done, {duration: 3500});
            await load(true);
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
            if (!refused?.(failure.message, error)) error.scrollIntoView({block: 'nearest'});
        } finally {
            submit.disabled = false;
            busy = false;
        }
    };

    const showSteps = async (name, opener) => {
        const {body} = openDialog({title: name, body: '<p role="status">Loading steps…</p>', size: 'wide'}, opener);
        try {
            const {script} = await read('/script?' + new URLSearchParams({name}));
            body.innerHTML = `${script.description ? `<p class="auto-desc">${escape(script.description)}</p>` : ''}
                ${script.plugin ? `<div class="auto-pills">${ownerPill(script.plugin)}</div>` : ''}
                ${script.params.length ? `<h3>What it can be given</h3><ul class="auto-chips-list">${script.params.map(param => `<li class="auto-chip" title="${escape(param.description || PARAM_TYPES[param.type])}">${escape(words(param.name))} <span>${escape(PARAM_TYPES[param.type])}, normally ${escape(clip(val(param.default), 30))}</span></li>`).join('')}</ul>` : ''}
                <h3>Steps</h3>
                <ol class="auto-steps">${script.program.map(node => step(node)).join('')}</ol>
                <button type="button" class="btn-linklike auto-raw-toggle" data-raw aria-expanded="false" aria-controls="auto-raw">Show raw</button>
                <pre class="modal-pre auto-raw" id="auto-raw" hidden></pre>`;
            const raw = body.querySelector('[data-raw]'), pre = body.querySelector('pre');
            pre.textContent = JSON.stringify(script.program, null, 2);
            raw.addEventListener('click', () => {
                pre.hidden = !pre.hidden;
                raw.setAttribute('aria-expanded', String(!pre.hidden));
                raw.textContent = pre.hidden ? 'Show raw' : 'Hide raw';
            });
        } catch (error) {
            body.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p>`;
        }
    };

    // ---- forms --------------------------------------------------------------------------------------------------

    // Pick lists every form shares: names come from the server as the player types; "who" also offers the roles.
    const lists = document.createElement('div');
    lists.hidden = true;
    lists.innerHTML = ['npc', 'who', 'place', 'types', 'events', 'scripts'].map(name => `<datalist id="auto-pick-${name}"></datalist>`).join('');
    root.append(lists);
    const options = (name, values) => { lists.querySelector(`#auto-pick-${name}`).innerHTML = values.map(value => `<option value="${escape(value)}"></option>`).join(''); };
    options('who', Object.values(W.ROLES));
    let pickTimer = 0, pickSearch = 0;
    root.addEventListener('input', event => {
        const pick = event.target.dataset?.pick, text = pick ? event.target.value.trim() : '';
        clearTimeout(pickTimer);
        if (text.length < 2) return;
        pickTimer = setTimeout(async () => {
            const mine = ++pickSearch;
            try {
                const {names} = await read('/names?' + new URLSearchParams({kind: pick === 'place' ? 'place' : 'npc', q: text}));
                if (mine === pickSearch) options(pick, pick === 'who' ? [...Object.values(W.ROLES), ...names] : names);
            } catch { /* Suggestions are optional. */ }
        }, 250);
    }, {signal});
    const PICK_HINTS = {npc: 'Type to pick an NPC SYNTH knows', who: 'Type to pick an NPC SYNTH knows', place: 'Type to pick a known place'};
    const pickAttrs = pick => !pick ? '' : ` list="auto-pick-${pick}"${PICK_HINTS[pick] ? ` data-pick="${pick}"` : ''}`;
    const optional = ' <span class="auto-dim">(optional)</span>';

    /** One labelled box: {key, label, hint, value, type, pick, choices, required, rows}. */
    const field = (f, attr = 'name') => {
        const value = f.value ?? '';
        const control = f.choices
            ? `<select ${attr}="${escape(f.key)}">${Object.entries(f.choices).map(([key, label]) => `<option value="${escape(key)}"${key === String(value) ? ' selected' : ''}>${escape(label)}</option>`).join('')}</select>`
            : f.rows ? `<textarea ${attr}="${escape(f.key)}" rows="${f.rows}" maxlength="${f.max ?? 2000}" spellcheck="${f.code ? 'false' : 'true'}"${f.required ? ' required' : ''} placeholder="${escape(f.hint ?? '')}">${escape(value)}</textarea>`
            : `<input type="${f.type ?? 'text'}" ${attr}="${escape(f.key)}" value="${escape(value)}" autocomplete="off" ${f.type === 'number' ? `min="${f.min ?? 0}" max="${f.max}" step="1" inputmode="numeric"` : `maxlength="${f.max ?? 200}"`}`
                + ` placeholder="${escape(f.hint ?? PICK_HINTS[f.pick] ?? '')}"${pickAttrs(f.pick)}${f.required ? ' required' : ''}>`;
        return `<label class="auto-field${f.wide ? ' auto-wide' : ''}"><span>${escape(f.label)}${f.required || f.choices || f.quiet ? '' : optional}</span>${control}</label>`;
    };

    // What can start a trigger: its event, the boxes it asks for, and how its filter is read into them and back.
    const KINDS = [
        {event: 'enter', key: 'place', label: 'I arrive at a place', fields: [{key: 'place', label: 'Place', required: true, pick: 'place'}]},
        {event: 'enter', key: 'place_type', label: 'I arrive at a type of place', fields: [{key: 'place_type', label: 'Type of place', required: true, types: true}]},
        {event: 'time', label: 'It is a time of day', fields: [{key: 'time', label: 'Game time', type: 'time', value: '08:00', required: true}]},
        {event: 'combat_start', label: 'A fight starts', fields: []},
        {event: 'combat_end', label: 'A fight ends', fields: []},
        {event: 'sees', label: 'An NPC sees me', fields: [{key: 'npc', label: 'NPC', required: true, pick: 'npc'}]},
        {event: 'dialogue', label: 'I say certain words', fields: [{key: 'text', label: 'Words', hint: 'Such as good morning', required: true}]},
        {event: 'memory', label: 'An NPC makes a new memory', fields: [{key: 'npc', label: 'NPC', hint: 'Empty for any NPC', pick: 'npc'}]},
        {event: 'diary', label: 'Someone writes in a diary', fields: [{key: 'npc', label: 'NPC', hint: 'Empty for anyone', pick: 'npc'},
            {key: 'source', label: 'Which diary', choices: {'': 'Any diary', npc: "An NPC's own", narrator: "The narrator's", player: 'Mine'}}]},
        {event: 'relationship', label: "An NPC's feelings change", fields: [{key: 'npc', label: 'NPC', hint: 'Empty for any NPC', pick: 'npc'},
            {key: 'direction', label: 'Which way', choices: {'': 'Either way', up: 'They like someone more', down: 'They like someone less'}}]},
        {event: 'script_finished', label: 'Another script ends', fields: [{key: 'script', label: 'Script', hint: 'Empty for any script', pick: 'scripts'},
            {key: 'status', label: 'How it ends', choices: {'': 'Any way', completed: 'It finishes', failed: 'It fails', cancelled: 'It is stopped', rewound: 'It is undone by a load'}}]},
        {event: 'event', label: 'A game or plugin event happens', fields: [{key: 'type', label: 'Event', hint: 'Pick one, or type plugin.<id>.<name>', required: true, pick: 'events'},
            {key: 'actor', label: 'Involving', hint: 'Empty for anyone', pick: 'npc'},
            {key: 'where', label: 'Only when', hint: 'One per line, such as\naction = trade', rows: 2, wide: true}]},
    ];
    const kindOf = (event, f) => KINDS.findIndex(kind => kind.event === event && (!kind.key || kind.key in f));
    // "name = value" lines and an object, both ways; numbers and true/false keep their type.
    const literal = text => /^-?\d+(\.\d+)?$/.test(text) ? Number(text) : text === 'true' ? true : text === 'false' ? false : text;
    const lines = object => Object.entries(object ?? {}).map(([key, value]) => `${key} = ${value}`).join('\n');
    const parseLines = text => Object.fromEntries(text.split('\n').map(line => line.trim()).filter(Boolean).map(line => {
        const at = line.indexOf('=');
        if (at < 1) throw new Error(`“${line}” needs a name, = and a value.`);
        return [line.slice(0, at).trim(), literal(line.slice(at + 1).trim())];
    }));
    const kindFields = (kind, f = {}, bound = {}) => kind.fields.map(item => field({...item, ...(bound[item.key] ?? {}), key: item.key,
        choices: item.types ? Object.fromEntries(vocabulary.place_types.map(type => [type, W.placeType(type).replace(/^./, letter => letter.toUpperCase())])) : item.choices,
        value: item.key === 'time' && 'hour' in f ? `${String(f.hour).padStart(2, '0')}:${String(f.minute ?? 0).padStart(2, '0')}` : item.key === 'where' ? lines(f.where)
            : typeof f[item.key] === 'string' ? f[item.key] : bound[item.key]?.value ?? item.value}, 'data-when')).join('');
    // cleared lists an emptied box as null, which takes a template's own value away.
    const readKind = (kind, form, cleared = false) => {
        const out = {};
        for (const item of kind.fields) {
            const value = form.querySelector(`[data-when="${item.key}"]`).value.trim();
            if (item.key === 'time') [out.hour, out.minute] = value.split(':').map(Number);
            else if (item.key === 'where') { const pairs = parseLines(value); if (Object.keys(pairs).length) out.where = pairs; }
            else if (value) out[item.key] = value;
            else if (cleared) out[item.key] = null;
        }
        return out;
    };

    // The values a script is given: one box per parameter, empty for its default.
    const argFields = (params, args = {}) => params.map(param => {
        const value = args[param.name], normally = clip(val(param.default), 40);
        const person = param.type === 'actor', shared = {key: param.name, label: paramLabel(param), quiet: true, hint: `${PARAM_TYPES[param.type]}; empty: ${normally}`};
        if (param.type === 'bool' && typeof value !== 'string') return field({...shared, choices: {'': `Normally (${normally})`, true: 'Yes', false: 'No'}, value: value ?? ''}, 'data-arg');
        return field({...shared, value: person ? W.whoText(value) : value, pick: person ? 'who' : param.type === 'place' ? 'place' : ''}, 'data-arg');
    }).join('');
    const readArgs = (params, form) => {
        const args = {};
        for (const param of params) {
            const text = form.querySelector(`[data-arg="${CSS.escape(param.name)}"]`).value.trim();
            if (!text) continue;
            args[param.name] = /\{\{/.test(text) ? text : param.type === 'actor' ? W.who(text) : param.type === 'string' || param.type === 'place' ? text : literal(text);
        }
        return args;
    };
    // What an event tells the script, as {{values}} a box may use.
    const valuesHint = (event, params) => {
        const values = event === 'event' ? [] : vocabulary.values[event] ?? [];
        return !params.length ? '' : event === 'event' ? 'A box can use what happened: write a field of the event as {{field}}.'
            : values.length ? `A box can use what happened: ${values.map(value => `{{${value}}}`).join(', ')}.` : '';
    };
    const ruleFields = (once, rest) => `<div class="auto-new-options"><label class="auto-check"><input type="checkbox" name="once"${once ? ' checked' : ''}> Run Only Once</label>
        <label class="auto-field auto-rest"><span>Rest Between Runs (Game Minutes)</span><input type="number" name="rest" min="0" max="10080" step="1" inputmode="numeric" placeholder="0" value="${rest || ''}"></label></div>`;
    const readRules = form => ({once: form.elements.once.checked, cooldown_minutes: Math.trunc(Number(form.elements.rest.value) || 0)});

    // Run now: the script's values for this run only.
    const runScript = (name, opener) => {
        const params = paramsOf(name);
        const {dialog, form, close} = openDialog({title: `Run ${name}`, form: true, size: 'small', buttons: `${CANCEL}<button type="submit" class="btn-base btn-primary">Run now</button>`,
            body: params.length ? `<p class="auto-dim">Who, where and what, for this run only. The saved script does not change.</p><div class="auto-new-fields">${argFields(params)}</div>`
                : '<p>It starts now in your game and shows under Running now.</p>'}, opener);
        (dialog.querySelector('[data-arg]') ?? form.querySelector('[type=submit]')).focus();
        form.addEventListener('submit', event => {
            event.preventDefault();
            sendForm(form, '/script/run', () => ({name, args: readArgs(params, form)}), 'Started. It shows under Running now.', close);
        });
    };

    // Edit: what starts it (the event itself stays), the values handed to the script, run once, and the rest time.
    const editTrigger = async (id, opener) => {
        const item = data.triggers.find(trigger => trigger.trigger_id === id);
        if (!item) return;
        await loadWords();
        const kind = KINDS[kindOf(item.event, item.filter)], params = paramsOf(item.script);
        const hint = valuesHint(item.event, params);
        const {dialog, form, close} = openDialog({title: 'Edit Trigger', form: true, buttons: `${CANCEL}<button type="submit" class="btn-base btn-save">Save</button>`,
            body: `<p class="auto-sentence">${triggerSentence(item)}</p>
                ${kind.fields.length ? `<fieldset class="auto-new-when"><legend>When: ${escape(kind.label)}</legend><div class="auto-new-fields">${kindFields(kind, item.filter)}</div></fieldset>` : ''}
                ${params.length ? `<fieldset class="auto-new-when"><legend>Give The Script</legend><div class="auto-new-fields">${argFields(params, item.args)}</div>${hint ? `<p class="auto-dim">${escape(hint)}</p>` : ''}</fieldset>` : ''}
                ${ruleFields(item.once, item.cooldown_minutes)}`}, opener);
        dialog.querySelector('.auto-dialog-body :is(input, select)').focus();
        form.addEventListener('submit', event => {
            event.preventDefault();
            sendForm(form, '/trigger/edit', () => ({id, filter: readKind(kind, form), args: readArgs(params, form), ...readRules(form)}), 'Trigger saved.', close);
        });
    };

    const editor = SynthUi.automationEditor({ctx, read, openDialog, confirmAction, sendForm, field, loadWords, lines, parseLines, literal, CANCEL,
        scripts: () => data?.scripts ?? [], ready: () => data?.playthrough !== null});

    // New Automation: a template, or your own mix of an event and a saved script. from prefills the form with a trigger's values.
    const newAutomation = async (opener, from = null) => {
        try { await loadWords(); } catch (error) { ctx.toast(error.message, {duration: 6000, kind: 'error'}); return; }
        const {form, close} = openDialog({title: 'New Automation', form: true, buttons: `${CANCEL}<button type="submit" class="btn-base btn-save">Add</button>`,
            body: `${from ? '' : `<fieldset class="auto-templates"><legend>Start From</legend><div class="auto-filters" role="group" aria-label="Templates"><button type="button" class="btn-base btn-secondary" data-template="" aria-pressed="true">Your own</button>${vocabulary.starters.map(item =>
                `<button type="button" class="btn-base btn-secondary" data-template="${escape(item.id)}" aria-pressed="false" title="${escape(item.description)}">${escape(item.title)}</button>`).join('')}</div></fieldset>`}
                <p class="auto-new-preview" data-about hidden></p>
                <fieldset class="auto-new-when"><legend>When…</legend>
                    <label class="auto-field"><span>What Starts It</span><select data-new-kind>${KINDS.map((kind, index) => `<option value="${index}">${escape(kind.label)}</option>`).join('')}</select></label>
                    <div class="auto-new-fields" data-new-fields></div></fieldset>
                <fieldset class="auto-new-when"><legend>What Should Happen</legend>
                    <div class="auto-pick-script" data-script-box><label class="auto-field"><span>Saved Script</span><select data-new-script></select></label><button type="button" class="btn-base btn-secondary" data-write>Write a new script</button></div>
                    <p class="auto-dim" data-script-about></p>
                    <div class="auto-new-fields" data-new-args></div>
                    <p class="auto-dim" data-values></p></fieldset>
                ${ruleFields(from?.once, from?.cooldown_minutes)}
                ${data.playthrough === null ? '<p class="auto-note">Load a save in Fallout 4 to add it. Triggers belong to a save.</p>' : ''}`}, opener);
        const pick = selector => form.querySelector(selector);
        const kind = () => KINDS[Number(pick('[data-new-kind]').value)];
        const chosen = () => paramsOf(pick('[data-new-script]').value);
        let template = null;
        const drawScripts = (selected = '') => {
            const scripts = data.scripts;
            pick('[data-new-script]').innerHTML = scripts.length ? scripts.map(item => `<option value="${escape(item.name)}"${item.name === selected ? ' selected' : ''}>${escape(scriptLabel(item.name, item.plugin))}${item.plugin ? ` (${escape(item.plugin)})` : ''}</option>`).join('')
                : '<option value="">No saved scripts yet: write one</option>';
            options('scripts', scripts.map(item => item.name));
        };
        const drawValues = () => { pick('[data-values]').textContent = template ? '' : valuesHint(kind().event, chosen()); };
        const drawArgs = args => {
            const item = data.scripts.find(script => script.name === pick('[data-new-script]').value);
            pick('[data-script-about]').textContent = item?.description ?? '';
            pick('[data-new-args]').innerHTML = argFields(chosen(), args);
            drawValues();
        };
        // A template's own boxes stand in the When part where its filter uses them, and under What Should Happen otherwise.
        const useTemplate = id => {
            template = vocabulary.starters.find(item => item.id === id) ?? null;
            form.querySelectorAll('[data-template]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.template === (template?.id ?? ''))));
            pick('[data-about]').hidden = !template;
            pick('[data-about]').textContent = template?.description ?? '';
            pick('[data-script-box]').hidden = Boolean(template);
            pick('[data-new-kind]').disabled = Boolean(template);
            if (!template) { pick('[data-new-kind]').value = '0'; pick('[data-new-fields]').innerHTML = kindFields(kind()); drawArgs(); return; }
            const asked = Object.fromEntries(template.fields.map(item => [item.name, {label: item.label, value: item.default, required: true, pick: item.type === 'actor' ? 'npc' : item.type === 'place' ? 'place' : ''}]));
            const bound = Object.fromEntries(Object.entries(template.filter).filter(([, value]) => typeof value?.field === 'string').map(([key, value]) => [key, asked[value.field]]));
            pick('[data-new-kind]').value = String(kindOf(template.event, template.filter));
            pick('[data-new-fields]').innerHTML = kindFields(kind(), template.filter, bound);
            pick('[data-script-about]').textContent = template.fields.length ? '' : 'Nothing to fill in.';
            pick('[data-new-args]').innerHTML = template.fields.filter(item => !Object.values(bound).includes(asked[item.name])).map(item => field({key: item.name, ...asked[item.name]}, 'data-arg')).join('');
            pick('[data-values]').textContent = '';
            form.elements.once.checked = template.once;
            form.elements.rest.value = template.cooldown_minutes || '';
            form.querySelector('[data-new-fields] input, [data-new-args] input')?.focus();
        };
        drawScripts(from?.script);
        if (from) pick('[data-new-kind]').value = String(kindOf(from.event, from.filter));
        pick('[data-new-fields]').innerHTML = kindFields(kind(), from?.filter);
        drawArgs(from?.args);
        pick('[type=submit]').disabled = data.playthrough === null;
        form.addEventListener('click', event => {
            const button = event.target.closest('[data-template]');
            if (button) useTemplate(button.dataset.template);
            else if (event.target.closest('[data-write]')) editor.open({opener: event.target, saved: async name => { await load(true); drawScripts(name); drawArgs(); }});
        });
        pick('[data-new-kind]').addEventListener('change', () => { pick('[data-new-fields]').innerHTML = kindFields(kind()); drawValues(); });
        pick('[data-new-script]').addEventListener('change', () => drawArgs());
        (pick('[data-template]') ?? pick('[data-new-kind]')).focus();
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (template) {
                const args = () => Object.fromEntries(template.fields.map(item => {
                    const key = Object.keys(template.filter).find(name => template.filter[name]?.field === item.name);
                    return [item.name, form.querySelector(key ? `[data-when="${key}"]` : `[data-arg="${CSS.escape(item.name)}"]`).value.trim()];
                }));
                sendForm(form, '/starter', () => ({id: template.id, args: args(), filter: readKind(kind(), form, true), ...readRules(form)}), `Added “${template.title}”. It is under Triggers, switched on.`, close);
                return;
            }
            sendForm(form, '/trigger/add', () => ({event: kind().event, filter: readKind(kind(), form), script: pick('[data-new-script]').value, args: readArgs(chosen(), form), ...readRules(form)}),
                'Added. It is under Triggers, switched on.', close);
        });
    };

    // ---- events -------------------------------------------------------------------------------------------------

    root.addEventListener('automations:work', renderEmpty, {signal});
    searchInput.addEventListener('input', () => { query = searchInput.value.trim().toLowerCase(); render(); }, {signal});
    box.addEventListener('change', async event => {
        const input = event.target.closest('[data-toggle]');
        if (!input) return;
        const on = input.checked;
        if (!await act(input, '/trigger', {id: input.dataset.toggle, action: on ? 'on' : 'off'}, on ? 'Switched on.' : 'Switched off.')) input.checked = !on;
    }, {signal});
    $('[data-filters]').addEventListener('click', event => {
        const button = event.target.closest('[data-filter]');
        if (button) { filter = button.dataset.filter; render(); }
    }, {signal});
    $('[data-clear]').addEventListener('click', () => { filter = 'all'; query = searchInput.value = ''; render(); searchInput.focus(); }, {signal});
    box.addEventListener('click', async event => {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        const menu = button.closest('details.auto-more'), opener = menu?.querySelector('summary') ?? button, item = button.dataset;
        if (menu) menu.open = false;
        try {
            if (item.stop) act(button, '/stop', {id: item.stop}, 'Stopped. Its NPCs are free again.');
            else if (item.run) runScript(item.run, button);
            else if (item.steps) showSteps(item.steps, button);
            else if (item.edit) await editTrigger(item.edit, opener);
            else if (item.copy) await newAutomation(opener, data.triggers.find(trigger => trigger.trigger_id === item.copy));
            else if (item.scriptEdit) await editor.open({name: item.scriptEdit, opener});
            else if (item.scriptCopy) await editor.open({name: item.scriptCopy, copy: true, opener});
            else if (item.remove) {
                if (await confirmAction({title: 'Remove this trigger?', text: `<q>${escape(item.label)}</q> will be gone for good. To keep it for later, switch it off instead.`, confirm: 'Remove trigger'}, opener)) act(button, '/trigger', {id: item.remove, action: 'remove'}, 'Trigger removed.');
            } else if (item.delete) {
                const users = data.triggers.filter(trigger => trigger.script.toLowerCase() === item.delete.toLowerCase()).length;
                if (await confirmAction({title: 'Delete this script?', text: `${b(item.delete)} will be deleted${users ? `, with the ${users} trigger${users === 1 ? '' : 's'} here that run${users === 1 ? 's' : ''} it` : ''}. Its triggers in your other saves go too.`, confirm: 'Delete script'}, opener)) act(button, '/script/delete', {name: item.delete}, 'Script deleted.');
            }
        } catch (error) { ctx.toast(error.message, {duration: 6000, kind: 'error'}); }
    }, {signal});
    box.addEventListener('toggle', event => {
        const history = event.target.dataset?.history;
        if (history) openHistories[event.target.open ? 'add' : 'delete'](history);
        else if (event.target.matches?.('details.auto-more') && event.target.open) closeMenus(event.target);
    }, {signal, capture: true});
    const closeMenus = except => box.querySelectorAll('details.auto-more[open]').forEach(menu => { if (menu !== except) menu.open = false; });
    document.addEventListener('click', event => { if (!event.target.closest?.('details.auto-more')) closeMenus(null); }, {signal});
    document.addEventListener('keydown', event => {
        const open = event.key === 'Escape' ? box.querySelector('details.auto-more[open]') : null;
        if (open) { open.open = false; open.querySelector('summary').focus(); }
    }, {signal});
    $('[data-new]').addEventListener('click', event => { if (data) newAutomation(event.currentTarget); }, {signal});
    $('[data-new-script-button]').addEventListener('click', event => editor.open({opener: event.currentTarget}), {signal});
    $('[data-refresh]').addEventListener('click', () => load(), {signal});

    load();
    startPolling();
    return () => clearInterval(timer);
}, {root: '.automations-page'});
