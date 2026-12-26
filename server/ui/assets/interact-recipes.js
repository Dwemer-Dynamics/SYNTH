/**
 * Interact recipes on the Action Catalog (templates/action-catalog.twig): the stock recipes an NPC can run through the
 * Interact Recipe action, with their saved overrides, from GET /api/v1/edit/interact-compositions. Nothing is read
 * until Load recipes is pressed. Each write is checked against the revision this page read, so a change saved
 * elsewhere is shown for review and never overwritten. Every server value is placed as text.
 */
SynthUi.page('action-catalog', ctx => {
    'use strict';
    const {root, signal, url} = ctx;
    const section = root.querySelector('[data-ac-recipes]');
    if (!section) return;
    const base = url.edit('/interact-compositions');
    const loadButton = section.querySelector('[data-ac-recipes-load]');
    const listStatus = section.querySelector('[data-ac-recipes-status]');
    const listHost = section.querySelector('[data-ac-recipes-list]');
    const editorHost = section.querySelector('[data-ac-recipes-editor]');

    const CONTROL = /\p{C}/u;
    const plural = (count, one, many) => count + ' ' + (count === 1 ? one : many);
    const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
    const isInt = (value) => Number.isInteger(value) && value >= 0;
    const make = (tag, attributes = {}, text) => {
        const node = document.createElement(tag);
        Object.entries(attributes).forEach(([name, value]) => {
            if (value === false || value === null || value === undefined) return;
            node.setAttribute(name, value === true ? '' : String(value));
        });
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const button = (text, attributes, extra) => make('button', { type: 'button', class: extra, ...attributes }, text);

    // A 409 carries the recipe as it is now stored, so a failed answer keeps its body. Only a refusal stated in readable
    // JSON has a known outcome; anything else leaves a write's outcome unknown.
    async function api(address, method = 'GET', body) {
        const reply = await ctx.api.send(address, { method, body, purpose: ctx.api.EDIT, signal });
        const value = isObject(reply.data) ? reply.data : null;
        if (!reply.ok) {
            const message = value && typeof value.error === 'string' ? value.error : '';
            throw Object.assign(new Error(message || 'The server answered HTTP ' + reply.status + '.'), {
                status: reply.status, code: value && typeof value.code === 'string' ? value.code : message, body: value,
                unknown: message === '' || reply.status >= 500,
            });
        }
        if (!value) throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
        return value;
    }

    // InteractCompositions::ID_PATTERN, MAX_STEPS and the narration and label limits.
    const RECIPE_ID = /^[a-z][a-z0-9_]{0,16}:[a-z][a-z0-9_]{0,32}$/;
    const MAX_STEPS = 5;
    const LABEL_MAX = 80;
    const STEP_TEXT_MAX = 160;
    const FAILURE_MAX = 500;
    // A copy of InteractEffects for labels and early checks. The server's validator still decides.
    const EFFECTS = {
        heal: { label: 'Heal', unit: 'health', min: 1, max: 100, whole: false, target: 'living' },
        restore_limbs: { label: 'Mend crippled limbs', unit: 'limb condition', min: 1, max: 100, whole: false, target: 'living' },
        cure_rads: { label: 'Cure rads', unit: 'rads', min: 1, max: 100, whole: false, target: 'living' },
    };
    const TARGETS = { living: 'A living actor', dead: 'A dead actor', object: 'An object', any: 'Any target' };
    // Stable problem and refusal codes, as the projection and a 409 detail name them.
    const PROBLEMS = {
        disabled: 'Switched off by a saved override.',
        stale_base: 'The saved override was made for an older stock recipe, so it is not applied. Save the recipe again, or reset it to stock.',
        invalid_rev: 'The saved revision cannot be read, so the recipe is not offered.',
        invalid_override: 'The saved override cannot be read, so the recipe is not offered.',
        invalid_label: 'The label must be 1 to 80 characters with no space at either end.',
        narration_length: 'Each narration line must have text and fit its length limit.',
        step_count: 'A recipe needs 1 to 5 steps.',
        effect_unregistered: 'A step names an effect this server knows but cannot run yet.',
        unknown_effect: 'A step names an effect this server does not know.',
        target_mismatch: 'A step\'s effect does not work on this recipe\'s target.',
        value_range: 'A step\'s amount is outside its effect\'s range.',
        whole_required: 'A step\'s effect needs a whole number.',
        invalid_dependency: 'A step can only require steps that come before it.',
        alive_mismatch: 'A step does not match its effect\'s registry entry.',
        invalid_duration: 'A step does not match its effect\'s registry entry.',
        invalid_type: 'A saved value has the wrong type.',
        missing_field: 'A saved step is missing a field.',
        unknown_key: 'A saved step has a field this server does not use.',
    };
    const STEP_DETAILS = ['step_count', 'effect_unregistered', 'unknown_effect', 'target_mismatch', 'value_range', 'whole_required',
        'invalid_dependency', 'alive_mismatch', 'invalid_duration', 'invalid_type', 'missing_field', 'unknown_key'];
    // Problems an edit can repair. Any other stored problem makes the server refuse every edit until a reset.
    const EDITABLE_PROBLEMS = ['disabled', 'stale_base'];
    const FIELD_SPECS = [
        { name: 'enabled', label: 'Enabled' },
        { name: 'label', label: 'Label', max: LABEL_MAX, note: 'What the NPC picks this recipe by.' },
        { name: 'failure_narration', label: 'Failure narration', max: FAILURE_MAX, rows: 2, note: 'Narrated when the recipe fails.' },
        { name: 'steps', label: 'Steps' },
    ];

    const recipes = new Map();
    let order = [];
    let openId = null;
    let loading = false;

    const problemText = (code) => PROBLEMS[code] || code;
    const describeRecipe = (error) => (error.code === 'forbidden' ? 'This server accepts recipe changes only from a browser on its own machine.'
        : error.status === 404 ? 'This recipe is not editable on this server. Reload the recipes.' : error.message);
    const effectName = (effect) => (EFFECTS[effect] ? EFFECTS[effect].label : effect);
    const recipeUrl = (id, suffix = '') => base + '/' + encodeURIComponent(id) + suffix;
    const cleanList = (values) => [...new Set(values)].sort((left, right) => left - right);

    /** Whether a projection has every value this page needs. revision may be null; such a recipe is read-only. */
    function validRecipe(recipe) {
        return isObject(recipe) && typeof recipe.id === 'string' && RECIPE_ID.test(recipe.id)
            && (recipe.revision === null || isInt(recipe.revision)) && Array.isArray(recipe.problems)
            && typeof recipe.included === 'boolean' && isObject(recipe.default)
            && typeof recipe.default.label === 'string' && typeof recipe.default.failure_narration === 'string'
            && stepsOf(recipe.default.steps) !== null
            && (recipe.supplied === null || isObject(recipe.supplied)) && (recipe.effective === null || isObject(recipe.effective));
    }

    /** Server steps as draft steps, or null when one is not in the typed shape. Amounts are kept as typed text. */
    function stepsOf(steps) {
        if (!Array.isArray(steps)) return null;
        const out = [];
        for (const step of steps) {
            if (!isObject(step) || typeof step.effect !== 'string' || typeof step.value !== 'number' || !Number.isFinite(step.value)
                || !Array.isArray(step.requires) || !step.requires.every((index) => Number.isInteger(index) && index >= 0)
                || typeof step.narration !== 'string' || typeof step.failure_narration !== 'string') return null;
            out.push({ effect: step.effect, value: String(step.value), requires: cleanList(step.requires), narration: step.narration, failure_narration: step.failure_narration });
        }
        return out;
    }

    const copySteps = (steps) => steps.map((step) => ({ ...step, requires: [...step.requires] }));
    const defaultOf = (recipe, name) => (name === 'steps' ? stepsOf(recipe.default.steps)
        : name === 'enabled' ? recipe.default.enabled !== false : recipe.default[name]);

    /** The stored override of one field: absent, readable with its value, or stored but not readable. */
    function storedOf(recipe, name) {
        if (!recipe.supplied || !Object.hasOwn(recipe.supplied, name)) return { has: false, ok: false, value: null };
        const value = recipe.supplied[name];
        if (name === 'steps') { const steps = stepsOf(value); return { has: true, ok: steps !== null, value: steps }; }
        if (name === 'enabled') return { has: true, ok: typeof value === 'boolean', value };
        return { has: true, ok: typeof value === 'string', value };
    }

    // The wire value of a draft. Text is trimmed as the server stores it; an amount is a JSON number.
    const wireSteps = (steps) => steps.map((step) => ({
        effect: step.effect, value: Number(step.value.trim()), requires: cleanList(step.requires),
        narration: step.narration.trim(), failure_narration: step.failure_narration.trim(),
    }));
    const sameValue = (name, left, right) => (name === 'steps'
        ? JSON.stringify(wireSteps(left)) === JSON.stringify(wireSteps(right))
        : name === 'enabled' ? left === right : left.trim() === right.trim());

    // Only stale_base and disabled leave a saved override editable; any other problem needs Reset to stock.
    const repairOnly = (recipe) => recipe.problems.some((code) => typeof code !== 'string' || !EDITABLE_PROBLEMS.includes(code))
        || FIELD_SPECS.some((spec) => { const stored = storedOf(recipe, spec.name); return stored.has && !stored.ok; });
    const readOnly = (recipe) => recipe.revision === null;
    const editable = (recipe) => !readOnly(recipe) && !repairOnly(recipe);
    const hasOverride = (recipe) => recipe.supplied !== null || recipe.problems.length > 0;
    // A stale_base override can be saved again unchanged; the server then stores it on the current stock recipe.
    const restampable = (recipe) => editable(recipe) && recipe.supplied !== null && recipe.problems.includes('stale_base');

    function freshDraft(recipe) {
        const draft = {};
        FIELD_SPECS.forEach(({ name }) => {
            const stored = storedOf(recipe, name);
            const value = stored.has && stored.ok ? stored.value : defaultOf(recipe, name);
            draft[name] = { mode: stored.has && stored.ok ? 'override' : 'default', value: name === 'steps' ? copySteps(value) : value };
        });
        return draft;
    }

    function fieldDirty(recipe, name, entry) {
        const stored = storedOf(recipe, name);
        if (entry.mode === 'default') return stored.has;
        return !stored.has || !stored.ok || !sameValue(name, entry.value, stored.value);
    }
    const dirtyNames = (ed) => (ed.saved && editable(ed.saved) ? FIELD_SPECS.map((spec) => spec.name).filter((name) => fieldDirty(ed.saved, name, ed.draft[name])) : []);
    const isDirty = (ed) => dirtyNames(ed).length > 0;

    // ---- Client checks, mirroring the validator ----------------------------------------------------

    const textError = (value, max) => {
        const text = value.trim();
        if (text === '') return 'Enter text, or choose Stock.';
        if (CONTROL.test(text)) return 'Line breaks and control characters are not allowed.';
        const length = Array.from(text).length;
        return length > max ? 'Use at most ' + max + ' characters; this has ' + length + '.' : '';
    };

    /** The effects one step may name: the registered ones for this target, and any the stock recipe already uses. */
    function effectChoices(recipe) {
        const names = Object.keys(EFFECTS).filter((name) => EFFECTS[name].target === recipe.target);
        (stepsOf(recipe.default.steps) || []).forEach((step) => { if (!names.includes(step.effect)) names.push(step.effect); });
        return names;
    }

    /** Errors keyed by control: label, failure_narration, steps, and steps.{index}.{part}. */
    function draftErrors(ed) {
        const errors = {};
        const recipe = ed.saved;
        dirtyNames(ed).forEach((name) => {
            const entry = ed.draft[name];
            if (entry.mode !== 'override') return;
            if (name === 'label' || name === 'failure_narration') {
                const problem = textError(entry.value, name === 'label' ? LABEL_MAX : FAILURE_MAX);
                if (problem) errors[name] = problem;
            } else if (name === 'steps') {
                const steps = entry.value;
                if (steps.length < 1 || steps.length > MAX_STEPS) errors.steps = 'A recipe needs 1 to ' + MAX_STEPS + ' steps.';
                const choices = effectChoices(recipe);
                steps.forEach((step, index) => {
                    const key = 'steps.' + index + '.';
                    const effect = EFFECTS[step.effect];
                    if (!choices.includes(step.effect)) errors[key + 'effect'] = 'Choose a registered effect for this target.';
                    const text = step.value.trim();
                    const number = /^\d+(?:\.\d+)?$/.test(text) ? Number(text) : NaN;
                    if (!Number.isFinite(number)) errors[key + 'value'] = 'Enter an amount' + (effect ? ' from ' + effect.min + ' to ' + effect.max : '') + '.';
                    else if (effect && (number < effect.min || number > effect.max)) errors[key + 'value'] = 'Enter an amount from ' + effect.min + ' to ' + effect.max + '.';
                    else if (effect && effect.whole && !Number.isInteger(number)) errors[key + 'value'] = 'Enter a whole number.';
                    if (step.requires.some((required) => required >= index)) errors[key + 'requires'] = 'A step can only require steps before it.';
                    ['narration', 'failure_narration'].forEach((part) => {
                        const problem = textError(step[part], STEP_TEXT_MAX);
                        if (problem) errors[key + part] = problem;
                    });
                });
            }
        });
        return errors;
    }

    // ---- The list -----------------------------------------------------------------------------------

    const statusPills = (recipe, ed) => {
        const pills = [];
        if (recipe.included) pills.push(['custom', 'Offered']);
        else if (recipe.problems.length === 1 && recipe.problems[0] === 'disabled') pills.push(['disabled', 'Switched off']);
        else pills.push(['disabled', 'Not offered']);
        pills.push(recipe.supplied !== null ? ['custom', 'Overridden'] : ['base', 'Stock']);
        if (ed && isDirty(ed)) pills.push(['scope', 'Unsaved']);
        return pills;
    };
    const revisionText = (recipe) => (recipe.revision === null ? 'Unreadable' : recipe.revision === 0 ? 'None saved' : 'Saved revision ' + recipe.revision);
    const shownLabel = (recipe) => (isObject(recipe.effective) && typeof recipe.effective.label === 'string' ? recipe.effective.label : recipe.default.label);

    function renderList() {
        if (!order.length) {
            listHost.replaceChildren(make('p', { class: 'ac-section-text' }, 'This server declares no stock Interact recipes.'));
            return;
        }
        const wrap = make('div', { class: 'ac-preview-table-wrap ac-rc-list' });
        const table = make('table', { class: 'ac-preview-table' });
        table.append(make('caption', { class: 'visually-hidden' }, 'Stock Interact recipes'));
        const head = make('tr');
        ['Recipe', 'Status', 'Revision', 'Edit'].forEach((text) => head.append(make('th', { scope: 'col' }, text)));
        const thead = make('thead');
        thead.append(head);
        const tbody = make('tbody');
        order.forEach((id) => {
            const ed = recipes.get(id);
            const recipe = ed.saved;
            const tr = make('tr', { 'data-recipe': id, 'data-gate': recipe.included ? 'open' : 'closed' });
            const name = make('td', { 'data-label': 'Recipe' });
            const cell = make('div', { class: 'ac-preview-action' });
            cell.append(make('span', { class: 'action-name-text' }, shownLabel(recipe)), make('code', { class: 'ac-code' }, recipe.id));
            name.append(cell);
            const state = make('td', { 'data-label': 'Status' });
            const pills = make('div', { class: 'advanced-status-list' });
            statusPills(recipe, ed).forEach(([kind, text]) => pills.append(make('span', { class: 'status-pill ' + kind }, text)));
            state.append(pills);
            const revision = make('td', { 'data-label': 'Revision' }, revisionText(recipe));
            const open = make('td', { 'data-label': 'Edit', class: 'ac-preview-open' });
            const expanded = openId === id;
            open.append(button(expanded ? 'Close' : 'Edit', {
                'data-ac-recipe-open': id, 'aria-expanded': expanded ? 'true' : 'false', 'aria-controls': 'ac-rc-editor',
                'aria-label': (expanded ? 'Close recipe ' : 'Edit recipe ') + shownLabel(recipe),
            }, 'btn-sm'));
            tr.append(name, state, revision, open);
            tbody.append(tr);
        });
        table.append(thead, tbody);
        wrap.append(table);
        listHost.replaceChildren(wrap);
    }

    /** Repaints one recipe's list row without rebuilding the list, so focus in the list is kept. */
    function paintRow(id) {
        const ed = recipes.get(id);
        const row = listHost.querySelector('tr[data-recipe="' + CSS.escape(id) + '"]');
        if (!ed || !row) { renderList(); return; }
        const recipe = ed.saved;
        row.dataset.gate = recipe.included ? 'open' : 'closed';
        row.querySelector('.action-name-text').textContent = shownLabel(recipe);
        const pills = row.querySelector('.advanced-status-list');
        pills.replaceChildren(...statusPills(recipe, ed).map(([kind, text]) => make('span', { class: 'status-pill ' + kind }, text)));
        row.querySelector('td[data-label="Revision"]').textContent = revisionText(recipe);
        const toggle = row.querySelector('[data-ac-recipe-open]');
        const expanded = openId === id;
        toggle.textContent = expanded ? 'Close' : 'Edit';
        toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        toggle.setAttribute('aria-label', (expanded ? 'Close recipe ' : 'Edit recipe ') + shownLabel(recipe));
    }

    const anyBusy = () => Array.from(recipes.values()).some((ed) => ed.busy);
    const setListStatus = (text, isError) => {
        listStatus.textContent = text;
        listStatus.classList.toggle('is-error', Boolean(isError));
    };

    async function loadRecipes() {
        if (loading || anyBusy()) return;
        loading = true;
        loadButton.disabled = true;
        section.setAttribute('aria-busy', 'true');
        setListStatus('Reading recipes…', false);
        let failure = null;
        let list = null;
        try {
            const value = await api(base);
            if (!Array.isArray(value.compositions) || !value.compositions.every(validRecipe)) {
                throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
            }
            list = value.compositions;
        } catch (error) {
            failure = error;
        }
        loading = false;
        loadButton.disabled = false;
        section.removeAttribute('aria-busy');
        if (failure) {
            const text = failure.code === 'forbidden'
                ? 'This server shows and edits Interact recipes only for a browser on its own machine.'
                : failure.status === 404 || failure.status === 405
                    ? 'This server does not offer the Interact recipe editor. It may be older than this page.'
                    : 'The recipes could not be read. ' + describeRecipe(failure) + ' Press ' + loadButton.textContent + ' to try again.';
            setListStatus(text + (order.length ? ' The list below is from the last read.' : ''), true);
            listStatus.focus();
            return;
        }
        const kept = [];
        const review = [];
        list.forEach((recipe) => {
            const ed = recipes.get(recipe.id);
            if (!ed) { recipes.set(recipe.id, newRecipeEditor(recipe)); return; }
            if (ed.conflictKnown) {
                // A pending review stays; a newer read replaces the revision it compares against.
                if (!ed.conflict || (isInt(recipe.revision) && (!isInt(ed.conflict.revision) || recipe.revision > ed.conflict.revision))) ed.conflict = recipe;
                review.push(shownLabel(recipe));
                return;
            }
            if (!ed.unknown && isDirty(ed) && recipe.revision !== ed.saved.revision) {
                // A draft is never moved onto a revision saved elsewhere without the user choosing to.
                ed.conflictKnown = true;
                ed.conflict = recipe;
                ed.message = { text: 'Not saved yet: this recipe changed elsewhere while you were editing it.', error: true, keep: true };
                review.push(shownLabel(recipe));
                return;
            }
            // A clean editor, or a draft on the same revision, takes the read as it is.
            const moved = recipe.revision !== ed.saved.revision;
            adoptRecipe(ed, recipe, true);
            if (isDirty(ed)) kept.push(shownLabel(recipe));
            else if (moved) ed.message = null;
        });
        order = list.map((recipe) => recipe.id);
        Array.from(recipes.keys()).forEach((id) => { if (!order.includes(id)) recipes.delete(id); });
        if (openId !== null && !recipes.has(openId)) closeEditor(false);
        loadButton.textContent = 'Reload recipes';
        setListStatus(plural(order.length, 'stock recipe', 'stock recipes') + ' read.'
            + (kept.length ? ' Unsaved changes are kept for: ' + kept.join(', ') + '.' : '')
            + (review.length ? ' Changed elsewhere; review your unsaved changes for: ' + review.join(', ') + '.' : ''), false);
        renderList();
        if (openId !== null) renderEditor(recipes.get(openId));
    }

    // ---- One recipe's editor ------------------------------------------------------------------------

    function newRecipeEditor(recipe) {
        return { id: recipe.id, saved: recipe, draft: freshDraft(recipe), errors: {}, message: null, busy: false, unknown: false, conflict: null, conflictKnown: false, confirmReset: false, ui: null };
    }

    /** Takes a server projection as the saved state; with keepDraft, fields the user had changed keep their draft. */
    function adoptRecipe(ed, recipe, keepDraft) {
        const before = ed.saved;
        const draft = freshDraft(recipe);
        if (keepDraft && before && editable(before) && editable(recipe)) {
            FIELD_SPECS.forEach(({ name }) => {
                const entry = ed.draft[name];
                if (entry && fieldDirty(before, name, entry)) draft[name] = { mode: entry.mode, value: name === 'steps' ? copySteps(entry.value) : entry.value };
            });
        }
        ed.saved = recipe;
        ed.draft = draft;
        ed.errors = {};
        ed.conflict = null;
        ed.conflictKnown = false;
        ed.unknown = false;
    }

    const recipeMounted = (ed) => ed.ui !== null && openId === ed.id && ed.ui.form.isConnected;

    function openEditor(id) {
        const ed = recipes.get(id);
        if (!ed) return;
        const previous = openId;
        if (previous !== null && previous !== id) { const old = recipes.get(previous); if (old) { if (!old.busy) old.confirmReset = false; old.ui = null; } }
        openId = id;
        if (!ed.busy) ed.confirmReset = false;
        if (isDirty(ed) && !ed.busy) ed.message = { text: 'Your unsaved changes from earlier are still here.', keep: true };
        editorHost.hidden = false;
        renderEditor(ed);
        if (previous !== null && previous !== id) paintRow(previous);
        paintRow(id);
        ed.ui.title.focus();
    }

    function closeEditor(focusRow = true) {
        const id = openId;
        const ed = id === null ? null : recipes.get(id);
        if (ed) { if (!ed.busy) ed.confirmReset = false; ed.ui = null; }
        openId = null;
        editorHost.hidden = true;
        editorHost.replaceChildren();
        if (id !== null && recipes.has(id)) paintRow(id);
        if (focusRow && id !== null) listHost.querySelector('[data-ac-recipe-open="' + CSS.escape(id) + '"]')?.focus();
    }

    /** Builds the whole editor; structural edits and server answers rebuild it, typing only refreshes it. */
    function renderEditor(ed, focusKey) {
        const recipe = ed.saved;
        editorHost.replaceChildren();
        const form = make('form', { class: 'ac-meta-form', novalidate: true, 'aria-labelledby': 'ac-rc-title' });
        const header = make('div', { class: 'ac-rc-head' });
        const title = make('h3', { class: 'ac-preview-result-title', id: 'ac-rc-title', tabindex: '-1' }, shownLabel(recipe));
        const close = button('Close editor', { 'data-ac-rc-close': true });
        header.append(title, close);
        const status = make('p', { class: 'ac-meta-status', id: 'ac-rc-status', role: 'status', tabindex: '-1' });
        ed.ui = { form, title, status, fields: {} };
        form.append(header, renderProvenance(recipe), status);

        const problems = recipe.problems.filter((code) => code !== 'disabled');
        if (problems.length || readOnly(recipe)) {
            const note = make('div', { class: 'ac-notice ac-notice-error ac-meta-blocked', 'data-ac-rc-problems': true });
            const lead = make('p');
            lead.append(make('strong', {}, recipe.included ? 'Saved override not fully applied.' : 'Recipe not offered.'), ' ',
                readOnly(recipe) ? 'Its saved revision cannot be read, so it cannot be changed here. Reload the recipes to try again.'
                    : repairOnly(recipe) ? 'The game does not get this recipe until it is repaired. The saved override cannot be edited; Reset to stock removes it.'
                        : 'The game does not get this recipe until it is saved again or reset to stock.');
            note.append(lead);
            const list = make('ul');
            problems.forEach((code) => list.append(make('li', {}, problemText(code))));
            if (problems.length) note.append(list);
            form.append(note);
        }

        if (editable(recipe)) {
            FIELD_SPECS.forEach((spec) => form.append(spec.name === 'steps' ? renderSteps(ed) : renderField(ed, spec)));
        } else {
            form.append(renderReadOnly(recipe));
        }

        const review = make('div', { class: 'ac-notice ac-notice-error ac-meta-review', tabindex: '-1', hidden: true });
        ed.ui.review = review;
        form.append(review);
        const confirm = make('div', { class: 'ac-notice ac-notice-error ac-meta-confirm', role: 'group', 'aria-labelledby': 'ac-rc-confirm-text', hidden: true });
        confirm.append(make('p', { id: 'ac-rc-confirm-text' }));
        const confirmButtons = make('div', { class: 'ac-meta-buttons' });
        confirmButtons.append(button('Cancel', { 'data-ac-rc-cancel-reset': true }), button('Reset To Stock', { 'data-ac-rc-do-reset': true }, 'btn-danger'));
        confirm.append(confirmButtons);
        ed.ui.confirm = confirm;
        form.append(confirm);

        const bar = make('div', { class: 'ac-meta-bar' });
        const count = make('span', { class: 'ac-meta-count', 'aria-live': 'polite' });
        const buttons = make('div', { class: 'ac-meta-buttons' });
        const saveButton = make('button', { type: 'submit', class: 'btn-save' }, 'Save recipe');
        const discard = button('Discard changes', { 'data-ac-rc-discard': true });
        const resetAll = button('Reset to stock', { 'data-ac-rc-reset': true }, 'ac-danger-button');
        buttons.append(saveButton, discard, resetAll);
        bar.append(count, buttons);
        Object.assign(ed.ui, { count, saveButton, discard, resetAll });
        form.append(bar);

        form.addEventListener('submit', (event) => { event.preventDefault(); saveRecipe(ed); });
        form.addEventListener('input', (event) => onRecipeInput(ed, event));
        form.addEventListener('change', (event) => onRecipeInput(ed, event));
        form.addEventListener('keydown', (event) => {
            // Narration holds no line breaks, so Enter in its box neither adds one nor saves.
            if (event.key === 'Enter' && event.target.matches('textarea')) event.preventDefault();
            if (event.key === 'Escape' && ed.confirmReset && !ed.busy) { event.preventDefault(); cancelRecipeReset(ed); }
        });
        form.addEventListener('click', (event) => onRecipeClick(ed, event));
        editorHost.append(form);
        refreshEditor(ed);
        if (focusKey) form.querySelector('[data-focus-key="' + CSS.escape(focusKey) + '"]')?.focus();
    }

    /** The fixed identity and the revisions: code, saved row, the row's base and the one the game matches. */
    function renderProvenance(recipe) {
        const box = make('div', { class: 'ac-meta-scopes', 'data-ac-rc-provenance': true });
        const facts = make('dl', { class: 'ac-facts' });
        const code = (text) => { const dd = make('dd'); dd.append(make('code', {}, text)); return dd; };
        const target = make('dd');
        target.append(TARGETS[recipe.target] || String(recipe.target), ' ', make('code', {}, String(recipe.target)));
        facts.append(make('dt', {}, 'Recipe ID'), code(recipe.id),
            make('dt', {}, 'Owner'), code(typeof recipe.owner === 'string' && recipe.owner ? recipe.owner : recipe.id.split(':')[0]),
            make('dt', {}, 'Target'), target,
            make('dt', {}, 'Stock revision'), make('dd', {}, Number.isInteger(recipe.code_rev) ? String(recipe.code_rev) : 'Unknown'),
            make('dt', {}, 'Saved revision'), make('dd', {}, recipe.revision === null ? 'Unreadable'
                : recipe.revision === 0 ? '0 (nothing saved)' : String(recipe.revision)
                    + (Number.isInteger(recipe.based_on_code_rev) ? ', made for stock revision ' + recipe.based_on_code_rev : '')),
            make('dt', {}, 'Published revision'), make('dd', {}, Number.isInteger(recipe.effective_rev)
                ? recipe.effective_rev + (recipe.included ? ' (the revision the game matches)' : ' (not published: the recipe is not offered)') : 'None'));
        box.append(facts, make('p', { class: 'helper-text' }, 'Shipped with SYNTH. The recipe ID, owner and target are fixed and cannot be edited here.'));
        return box;
    }

    /** A recipe this page cannot edit: its stock values and, when stored, the saved override as the server sent it. */
    function renderReadOnly(recipe) {
        const box = make('div', { class: 'ac-meta-field', 'data-ac-rc-readonly': true });
        const facts = make('dl', { class: 'ac-facts ac-meta-values' });
        facts.append(make('dt', {}, 'Stock label'), make('dd', { class: 'ac-meta-text' }, recipe.default.label),
            make('dt', {}, 'Stock failure narration'), make('dd', { class: 'ac-meta-text' }, recipe.default.failure_narration));
        box.append(facts, make('h5', {}, 'Stock steps'), stepSummary(stepsOf(recipe.default.steps)));
        if (recipe.supplied !== null) {
            box.append(make('h5', {}, 'Saved override (not applied)'), make('pre', { class: 'json-preview' }, JSON.stringify(recipe.supplied, null, 2)));
        }
        return box;
    }

    /** A read-only list of steps, as the game would run them. */
    function stepSummary(steps) {
        const list = make('ol', { class: 'ac-rc-stock' });
        steps.forEach((step) => {
            const item = make('li');
            const effect = EFFECTS[step.effect];
            const line = make('p', { class: 'ac-rc-stock-line' });
            line.append(make('strong', {}, effectName(step.effect)), ' ' + step.value + (effect ? ' ' + effect.unit : ''), ' ', make('code', {}, step.effect));
            if (step.requires.length) line.append(make('span', { class: 'helper-text' }, ' · only after step ' + step.requires.map((index) => index + 1).join(' and ') + ' succeeds'));
            item.append(line, make('p', { class: 'helper-text ac-meta-text' }, 'Success: ' + step.narration), make('p', { class: 'helper-text ac-meta-text' }, 'Failure: ' + step.failure_narration));
            list.append(item);
        });
        return list;
    }

    /** The mode select shared by every field: Stock uses the code value, Override saves the value shown. */
    function modeControl(spec) {
        const wrap = make('div', { class: 'ac-meta-mode' });
        const id = 'ac-rc-' + spec.name + '-mode';
        wrap.append(make('label', { for: id }, 'Value'));
        const select = make('select', { id, 'data-ac-rc-mode': spec.name, 'data-focus-key': spec.name + '.mode' });
        select.append(make('option', { value: 'default' }, 'Stock'), make('option', { value: 'override' }, 'Override'));
        wrap.append(select);
        return { wrap, select };
    }

    function legendFor(spec) {
        const legend = make('legend', {}, spec.label + ' ');
        const pill = make('span', { class: 'status-pill' });
        const dirtyMark = make('span', { class: 'status-pill scope', hidden: true }, 'Unsaved');
        legend.append(pill, ' ', dirtyMark);
        return { legend, pill, dirtyMark };
    }

    function renderField(ed, spec) {
        const recipe = ed.saved;
        const box = make('fieldset', { class: 'ac-meta-field', 'data-field': spec.name });
        const { legend, pill, dirtyMark } = legendFor(spec);
        box.append(legend);
        const controls = make('div', { class: 'ac-meta-controls' });
        const { wrap, select } = modeControl(spec);
        const valueWrap = make('div', { class: 'ac-meta-value' });
        const baseId = 'ac-rc-' + spec.name;
        const hint = make('p', { class: 'helper-text ac-meta-hint', id: baseId + '-hint' });
        const error = make('p', { class: 'ac-meta-error', id: baseId + '-error', hidden: true });
        let input;
        if (spec.name === 'enabled') {
            input = make('input', { type: 'checkbox', id: baseId + '-value', 'data-ac-rc-value': spec.name, 'data-focus-key': spec.name, 'aria-describedby': baseId + '-error' });
            const check = make('label', { class: 'ac-meta-check', for: baseId + '-value' });
            check.append(input, ' Offer this recipe to the game');
            valueWrap.append(check);
            hint.hidden = true;
        } else {
            valueWrap.append(make('label', { for: baseId + '-value' }, 'Text'));
            input = spec.rows
                ? make('textarea', { id: baseId + '-value', rows: spec.rows, 'data-ac-rc-value': spec.name, 'data-focus-key': spec.name })
                : make('input', { type: 'text', id: baseId + '-value', autocomplete: 'off', 'data-ac-rc-value': spec.name, 'data-focus-key': spec.name });
            input.setAttribute('aria-describedby', baseId + '-note ' + baseId + '-hint ' + baseId + '-error');
            valueWrap.append(input);
        }
        controls.append(wrap, valueWrap);
        box.append(controls, hint, error);
        if (spec.note) box.append(make('p', { class: 'helper-text ac-meta-note', id: baseId + '-note' }, spec.note));
        const stored = storedOf(recipe, spec.name);
        const shown = (value) => (spec.name === 'enabled' ? (value ? 'On' : 'Off (not offered)') : value);
        const facts = make('dl', { class: 'ac-facts ac-meta-values' });
        facts.append(make('dt', {}, 'Stock'), make('dd', { class: 'ac-meta-text' }, shown(defaultOf(recipe, spec.name))),
            make('dt', {}, 'Saved override'), make('dd', { class: 'ac-meta-text' }, stored.has ? shown(stored.value) : 'None'));
        box.append(facts);
        ed.ui.fields[spec.name] = { box, pill, dirtyMark, mode: select, input, hint, error };
        return box;
    }

    /** The steps field: Stock shows the code steps; Override edits a typed list of one to five registered steps. */
    function renderSteps(ed) {
        const recipe = ed.saved;
        const spec = FIELD_SPECS.find((candidate) => candidate.name === 'steps');
        const entry = ed.draft.steps;
        const box = make('fieldset', { class: 'ac-meta-field ac-rc-steps', 'data-field': 'steps' });
        const { legend, pill, dirtyMark } = legendFor(spec);
        box.append(legend);
        const controls = make('div', { class: 'ac-meta-controls' });
        const { wrap, select } = modeControl(spec);
        const about = make('p', { class: 'helper-text ac-rc-steps-note', id: 'ac-rc-steps-note' },
            'The game runs the steps in order. Each step applies one registered effect to the target, and can wait for earlier steps to succeed.');
        controls.append(wrap, about);
        box.append(controls);
        const error = make('p', { class: 'ac-meta-error', id: 'ac-rc-steps-error', tabindex: '-1', hidden: true });
        box.append(error);
        const parts = { box, pill, dirtyMark, mode: select, input: null, error, steps: [] };
        ed.ui.fields.steps = parts;
        if (entry.mode === 'default') {
            box.append(stepSummary(stepsOf(recipe.default.steps)));
            return box;
        }
        const list = make('ol', { class: 'ac-rc-step-list' });
        const choices = effectChoices(recipe);
        entry.value.forEach((step, index) => list.append(renderStep(ed, step, index, entry.value.length, choices, parts)));
        box.append(list);
        const add = button('Add step', { 'data-ac-rc-add': true, 'data-focus-key': 'steps.add', 'aria-describedby': 'ac-rc-steps-limit' });
        const addRow = make('div', { class: 'ac-meta-buttons ac-rc-add' });
        addRow.append(add, make('span', { class: 'helper-text', id: 'ac-rc-steps-limit' }, 'Up to ' + MAX_STEPS + ' steps.'));
        parts.add = add;
        box.append(addRow);
        const stock = make('details', { class: 'ac-rc-stock-details' });
        stock.append(make('summary', {}, 'Stock steps'), stepSummary(stepsOf(recipe.default.steps)));
        if (storedOf(recipe, 'steps').has) {
            stock.append(make('p', { class: 'helper-text' }, 'A saved step list replaces these. Choose Stock above to return to them.'));
        }
        box.append(stock);
        return box;
    }

    function renderStep(ed, step, index, total, choices, parts) {
        const item = make('li', { class: 'ac-rc-step', 'data-step': index });
        const group = make('fieldset', { class: 'ac-rc-step-box' });
        group.append(make('legend', {}, 'Step ' + (index + 1)));
        const key = 'steps.' + index + '.';
        const baseId = 'ac-rc-step-' + index;
        const controls = {};
        const errorOf = (part) => make('p', { class: 'ac-meta-error', id: baseId + '-' + part + '-error', hidden: true });

        const grid = make('div', { class: 'ac-rc-step-grid' });
        const effectWrap = make('div', { class: 'ac-meta-value' });
        effectWrap.append(make('label', { for: baseId + '-effect' }, 'Effect'));
        const effect = make('select', { id: baseId + '-effect', 'data-ac-rc-step': index, 'data-part': 'effect', 'data-focus-key': key + 'effect', 'aria-describedby': baseId + '-effect-error' });
        const names = choices.includes(step.effect) ? choices : [...choices, step.effect];
        names.forEach((name) => effect.append(make('option', { value: name }, effectName(name) + (choices.includes(name) ? '' : ' (not registered)'))));
        effect.value = step.effect;
        const effectError = errorOf('effect');
        effectWrap.append(effect, effectError);
        controls.effect = { input: effect, error: effectError };

        const valueWrap = make('div', { class: 'ac-meta-value' });
        const info = EFFECTS[step.effect];
        valueWrap.append(make('label', { for: baseId + '-value' }, 'Amount' + (info ? ' (' + info.unit + ')' : '')));
        const value = make('input', {
            type: 'number', id: baseId + '-value', inputmode: 'decimal', step: info && info.whole ? 1 : 'any',
            min: info ? info.min : null, max: info ? info.max : null, 'data-ac-rc-step': index, 'data-part': 'value', 'data-focus-key': key + 'value',
            'aria-describedby': baseId + '-value-hint ' + baseId + '-value-error',
        });
        value.value = step.value;
        const valueError = errorOf('value');
        valueWrap.append(value, make('p', { class: 'helper-text ac-meta-hint', id: baseId + '-value-hint' },
            info ? 'From ' + info.min + ' to ' + info.max + (info.whole ? ', whole numbers' : '') + '.' : 'Checked by the server.'), valueError);
        controls.value = { input: value, error: valueError };
        grid.append(effectWrap, valueWrap);
        group.append(grid);

        if (index > 0) {
            const requires = make('fieldset', { class: 'ac-rc-requires', 'aria-describedby': baseId + '-requires-error' });
            requires.append(make('legend', {}, 'Runs only after these steps succeed'));
            const row = make('div', { class: 'ac-rc-require-row' });
            for (let earlier = 0; earlier < index; earlier += 1) {
                const id = baseId + '-requires-' + earlier;
                const check = make('input', { type: 'checkbox', id, 'data-ac-rc-step': index, 'data-part': 'requires', 'data-required': earlier, 'data-focus-key': key + 'requires.' + earlier });
                check.checked = step.requires.includes(earlier);
                const label = make('label', { class: 'ac-meta-check', for: id });
                label.append(check, ' Step ' + (earlier + 1));
                row.append(label);
            }
            const requiresError = errorOf('requires');
            requires.append(row, requiresError);
            controls.requires = { input: requires.querySelector('input'), error: requiresError };
            group.append(requires);
        }

        ['narration', 'failure_narration'].forEach((part) => {
            const wrap = make('div', { class: 'ac-meta-value ac-rc-step-text' });
            const id = baseId + '-' + part;
            wrap.append(make('label', { for: id }, part === 'narration' ? 'Success narration' : 'Failure narration'));
            const input = make('input', {
                type: 'text', id, autocomplete: 'off', 'data-ac-rc-step': index, 'data-part': part, 'data-focus-key': key + part,
                'aria-describedby': id + '-hint ' + id + '-error',
            });
            input.value = step[part];
            const hint = make('p', { class: 'helper-text ac-meta-hint', id: id + '-hint' });
            const error = errorOf(part);
            wrap.append(input, hint, error);
            controls[part] = { input, error, hint };
            group.append(wrap);
        });

        const label = 'step ' + (index + 1);
        const moves = make('div', { class: 'ac-meta-buttons ac-rc-step-buttons' });
        moves.append(
            button('Move up', { 'data-ac-rc-move': index, 'data-dir': -1, 'data-focus-key': key + 'up', disabled: index === 0, 'aria-label': 'Move ' + label + ' up' }),
            button('Move down', { 'data-ac-rc-move': index, 'data-dir': 1, 'data-focus-key': key + 'down', disabled: index === total - 1, 'aria-label': 'Move ' + label + ' down' }),
            button('Remove', { 'data-ac-rc-remove': index, 'data-focus-key': key + 'remove', disabled: total <= 1, 'aria-label': 'Remove ' + label }, 'ac-danger-button'),
        );
        group.append(moves);
        item.append(group);
        parts.steps[index] = controls;
        return item;
    }

    function paintEditorField(ed, spec) {
        const parts = ed.ui.fields[spec.name];
        const entry = ed.draft[spec.name];
        if (!parts || !entry) return;
        const locked = ed.busy || ed.unknown;
        const overriding = entry.mode === 'override';
        const stored = storedOf(ed.saved, spec.name);
        parts.mode.value = entry.mode;
        parts.mode.disabled = locked;
        parts.pill.className = 'status-pill ' + (stored.has ? 'custom' : 'base');
        parts.pill.textContent = stored.has ? 'Overridden' : 'Stock';
        parts.dirtyMark.hidden = !fieldDirty(ed.saved, spec.name, entry);
        const paintError = (control, message) => {
            control.error.textContent = message || '';
            control.error.hidden = !message;
            if (control.input) { if (message) control.input.setAttribute('aria-invalid', 'true'); else control.input.removeAttribute('aria-invalid'); }
        };
        if (spec.name === 'steps') {
            parts.error.textContent = ed.errors.steps || '';
            parts.error.hidden = !ed.errors.steps;
            parts.steps.forEach((controls, index) => {
                Object.entries(controls).forEach(([part, control]) => {
                    paintError(control, ed.errors['steps.' + index + '.' + part]);
                    if (control.hint) control.hint.textContent = Array.from(control.input.value.trim()).length + ' of ' + STEP_TEXT_MAX + ' characters';
                });
            });
            parts.box.querySelectorAll('.ac-rc-step-list :is(input, select, button)').forEach((control) => {
                if (control.matches('[data-ac-rc-move], [data-ac-rc-remove]')) {
                    const index = Number(control.dataset.acRcMove ?? control.dataset.acRcRemove);
                    const total = entry.value.length;
                    control.disabled = locked || (control.dataset.acRcRemove !== undefined ? total <= 1
                        : Number(control.dataset.dir) < 0 ? index === 0 : index === total - 1);
                } else {
                    control.disabled = locked;
                }
            });
            if (parts.add) parts.add.disabled = locked || entry.value.length >= MAX_STEPS;
            return;
        }
        parts.input.disabled = locked || !overriding;
        const shown = overriding ? entry.value : defaultOf(ed.saved, spec.name);
        if (spec.name === 'enabled') parts.input.checked = shown;
        else {
            if (parts.input.value !== shown) parts.input.value = shown;
            parts.hint.textContent = Array.from(shown.trim()).length + ' of ' + spec.max + ' characters' + (overriding ? '' : ' (stock)');
        }
        paintError(parts, ed.errors[spec.name]);
    }

    /** Paints the draft, counts, buttons and status without rebuilding; writes stay locked while busy, unknown or stale. */
    function refreshEditor(ed) {
        if (!recipeMounted(ed)) return;
        const recipe = ed.saved;
        const canEdit = editable(recipe);
        const writeLocked = ed.busy || ed.unknown || ed.conflictKnown;
        if (canEdit) FIELD_SPECS.forEach((spec) => paintEditorField(ed, spec));
        const changed = dirtyNames(ed).length;
        const restamp = changed === 0 && restampable(recipe);
        ed.ui.count.textContent = !canEdit ? 'Read-only here' : restamp ? 'No unsaved changes; Save applies the saved override to the current stock recipe'
            : changed === 0 ? 'No unsaved changes' : plural(changed, 'unsaved change', 'unsaved changes');
        ed.ui.form.setAttribute('aria-busy', ed.busy ? 'true' : 'false');
        ed.ui.saveButton.hidden = !canEdit;
        ed.ui.discard.hidden = !canEdit;
        ed.ui.saveButton.disabled = writeLocked || (changed === 0 && !restamp);
        ed.ui.saveButton.textContent = ed.busy ? 'Saving…' : 'Save recipe';
        ed.ui.discard.disabled = ed.busy || changed === 0;
        ed.ui.resetAll.hidden = readOnly(recipe) || !hasOverride(recipe);
        ed.ui.resetAll.disabled = writeLocked;
        const text = ed.message ? ed.message.text : 'Saved revision ' + (recipe.revision ?? 'unreadable')
            + (recipe.supplied === null ? ': nothing saved, every field uses the stock recipe.' : '.');
        if (ed.ui.status.textContent !== text) ed.ui.status.textContent = text;
        ed.ui.status.classList.toggle('is-error', Boolean(ed.message && ed.message.error));
        paintRecipeReview(ed);
        const confirm = ed.ui.confirm;
        confirm.hidden = !ed.confirmReset;
        if (ed.confirmReset) {
            confirm.querySelector('#ac-rc-confirm-text').textContent = 'Remove every saved override for this recipe? It goes back to the stock recipe and gets a new revision.'
                + (isDirty(ed) ? ' Your unsaved changes are discarded too.' : '');
            confirm.querySelectorAll('button').forEach((control) => { control.disabled = ed.busy; });
        }
        paintRow(ed.id);
    }

    function paintRecipeReview(ed) {
        const panel = ed.ui.review;
        panel.replaceChildren();
        if (!ed.unknown && !ed.conflictKnown) { panel.hidden = true; return; }
        const actions = make('div', { class: 'ac-meta-buttons' });
        if (ed.conflict) {
            const moved = FIELD_SPECS.filter(({ name }) => JSON.stringify(storedOf(ed.saved, name)) !== JSON.stringify(storedOf(ed.conflict, name))).map((spec) => spec.label);
            panel.append(make('p', {}, 'Not saved. This recipe was changed elsewhere and is now at revision ' + ed.conflict.revision + '. Your changes are kept below.'),
                make('p', {}, moved.length ? 'Saved elsewhere: ' + moved.join(', ') + '.' : 'No field changed; only the revision moved.'));
            actions.append(button('Keep my changes on the new revision', { 'data-ac-rc-keep': true }),
                button('Discard my changes and use the saved recipe', { 'data-ac-rc-take': true }));
        } else {
            panel.append(make('p', {}, ed.unknown
                ? 'The server did not confirm whether this was saved. Your changes are kept. Read the saved recipe before saving again.'
                : 'Not saved. This recipe was changed elsewhere. Your changes are kept. Read the saved recipe to review them.'));
            actions.append(button(ed.busy ? 'Reading…' : 'Read saved recipe', { 'data-ac-rc-reread': true, disabled: ed.busy }));
        }
        panel.append(actions);
        panel.hidden = false;
    }

    function onRecipeInput(ed, event) {
        const target = event.target;
        if (ed.busy || ed.unknown || !editable(ed.saved)) return;
        let rebuild = null;
        if (target.dataset.acRcMode) {
            const name = target.dataset.acRcMode;
            const entry = ed.draft[name];
            const next = target.value === 'override' ? 'override' : 'default';
            if (entry.mode === next) return;
            // Stock shows the stock value without forgetting the draft, so Override brings it back.
            entry.mode = next;
            Object.keys(ed.errors).forEach((key) => { if (key === name || key.startsWith(name + '.')) delete ed.errors[key]; });
            if (name === 'steps') rebuild = 'steps.mode';
        } else if (target.dataset.acRcValue) {
            const entry = ed.draft[target.dataset.acRcValue];
            if (!entry || entry.mode !== 'override') return;
            entry.value = target.type === 'checkbox' ? target.checked : target.value;
            if (ed.errors[target.dataset.acRcValue]) recheck(ed);
        } else if (target.dataset.acRcStep !== undefined) {
            const steps = ed.draft.steps.value;
            const step = steps[Number(target.dataset.acRcStep)];
            if (!step || ed.draft.steps.mode !== 'override') return;
            const part = target.dataset.part;
            if (part === 'requires') {
                const required = Number(target.dataset.required);
                step.requires = cleanList(target.checked ? [...step.requires, required] : step.requires.filter((index) => index !== required));
            } else if (part === 'effect') {
                if (event.type !== 'change' || step.effect === target.value) return;
                step.effect = target.value;
                // Units and bounds belong to the effect, so its amount controls are rebuilt.
                rebuild = target.dataset.focusKey;
            } else if (part === 'value' || part === 'narration' || part === 'failure_narration') {
                step[part] = target.value;
            } else {
                return;
            }
            if (Object.keys(ed.errors).length) recheck(ed);
        } else {
            return;
        }
        if (ed.message && !ed.message.keep) ed.message = null;
        if (rebuild) renderEditor(ed, rebuild); else refreshEditor(ed);
    }

    /** Rechecks a draft that already shows errors, so a fixed value stops being marked. */
    function recheck(ed) {
        const errors = draftErrors(ed);
        ed.errors = Object.fromEntries(Object.keys(ed.errors).filter((key) => errors[key]).map((key) => [key, errors[key]]));
    }

    /** Moves or removes a step and renumbers every requires list; a requirement that would point forward is dropped. */
    function restructure(ed, mapping, focusKey, note) {
        const steps = ed.draft.steps.value;
        const next = [];
        const dropped = [];
        mapping.forEach((from, to) => {
            const step = { ...steps[from], requires: [] };
            steps[from].requires.forEach((required) => {
                const moved = mapping.indexOf(required);
                if (moved >= 0 && moved < to) step.requires.push(moved); else dropped.push(to + 1);
            });
            step.requires = cleanList(step.requires);
            next.push(step);
        });
        ed.draft.steps.value = next;
        Object.keys(ed.errors).forEach((key) => { if (key.startsWith('steps')) delete ed.errors[key]; });
        const lost = [...new Set(dropped)];
        ed.message = { text: note + (lost.length ? ' Step ' + lost.join(' and ') + ' no longer waits for a step that is now after it or removed.' : '') };
        renderEditor(ed, focusKey);
    }

    function onRecipeClick(ed, event) {
        const target = event.target.closest('button');
        if (!target || target.disabled) return;
        const steps = ed.draft.steps ? ed.draft.steps.value : [];
        if (target.hasAttribute('data-ac-rc-close')) {
            closeEditor();
        } else if (target.hasAttribute('data-ac-rc-add')) {
            if (ed.busy || steps.length >= MAX_STEPS) return;
            const first = effectChoices(ed.saved)[0] || '';
            steps.push({ effect: first, value: '', requires: [], narration: '', failure_narration: '' });
            ed.message = { text: 'Step ' + steps.length + ' added. Choose its amount and narration.' };
            renderEditor(ed, 'steps.' + (steps.length - 1) + '.effect');
        } else if (target.dataset.acRcMove !== undefined) {
            const index = Number(target.dataset.acRcMove);
            const other = index + Number(target.dataset.dir);
            if (other < 0 || other >= steps.length) return;
            const mapping = steps.map((_, position) => position);
            mapping[index] = other;
            mapping[other] = index;
            const focus = 'steps.' + other + '.' + (other === 0 ? 'down' : other === steps.length - 1 ? 'up' : Number(target.dataset.dir) < 0 ? 'up' : 'down');
            restructure(ed, mapping, focus, 'Step ' + (index + 1) + ' is now step ' + (other + 1) + '.');
        } else if (target.dataset.acRcRemove !== undefined) {
            const index = Number(target.dataset.acRcRemove);
            if (steps.length <= 1) return;
            const mapping = steps.map((_, position) => position).filter((position) => position !== index);
            const focus = mapping.length > index ? 'steps.' + index + '.effect' : 'steps.add';
            restructure(ed, mapping, focus, 'Step ' + (index + 1) + ' removed.');
        } else if (target.hasAttribute('data-ac-rc-discard')) {
            ed.draft = freshDraft(ed.saved);
            ed.errors = {};
            ed.message = { text: 'Changes discarded. Nothing was sent.' };
            renderEditor(ed);
            ed.ui.status.focus();
        } else if (target.hasAttribute('data-ac-rc-reset')) {
            ed.confirmReset = true;
            refreshEditor(ed);
            ed.ui.confirm.querySelector('[data-ac-rc-cancel-reset]').focus();
        } else if (target.hasAttribute('data-ac-rc-cancel-reset')) {
            cancelRecipeReset(ed);
        } else if (target.hasAttribute('data-ac-rc-do-reset')) {
            writeRecipe(ed, 'POST', recipeUrl(ed.id, '/reset'), { expected_revision: ed.saved.revision }, []);
        } else if (target.hasAttribute('data-ac-rc-keep') || target.hasAttribute('data-ac-rc-take')) {
            const keep = target.hasAttribute('data-ac-rc-keep');
            adoptRecipe(ed, ed.conflict, keep);
            ed.message = { text: keep ? 'Now at revision ' + ed.saved.revision + '. Your changes are kept; review them and save again.' : 'Showing the saved recipe. Your changes were discarded.' };
            renderEditor(ed);
            ed.ui.status.focus();
        } else if (target.hasAttribute('data-ac-rc-reread')) {
            rereadRecipe(ed);
        }
    }

    function cancelRecipeReset(ed) {
        ed.confirmReset = false;
        refreshEditor(ed);
        ed.ui.resetAll.focus();
    }

    async function rereadRecipe(ed) {
        ed.busy = true;
        refreshEditor(ed);
        try {
            const value = await api(recipeUrl(ed.id));
            if (!validRecipe(value.composition) || value.composition.id !== ed.id) throw new Error('The server sent an answer this page cannot read.');
            if (ed.unknown) {
                adoptRecipe(ed, value.composition, true);
                ed.message = { text: 'Read revision ' + ed.saved.revision + '. Changes still marked Unsaved were not stored.' };
            } else {
                ed.conflict = value.composition;
            }
        } catch (error) {
            ed.message = { text: 'The saved recipe could not be read: ' + describeRecipe(error) + ' Your changes are kept.', error: true, keep: true };
        } finally {
            ed.busy = false;
        }
        if (!recipeMounted(ed)) { paintRow(ed.id); return; }
        renderEditor(ed);
        (ed.conflictKnown ? ed.ui.review : ed.ui.status).focus();
    }

    function saveRecipe(ed) {
        if (ed.busy || ed.unknown || ed.conflictKnown || !editable(ed.saved)) return;
        ed.confirmReset = false;
        const errors = draftErrors(ed);
        ed.errors = errors;
        const keys = Object.keys(errors);
        if (keys.length) {
            ed.message = { text: 'Nothing was saved. Fix the marked ' + (keys.length === 1 ? 'value' : 'values') + ' first.', error: true, keep: true };
            refreshEditor(ed);
            const first = ed.ui.form.querySelector('[aria-invalid="true"]') || ed.ui.fields.steps?.error;
            (first || ed.ui.status).focus();
            return;
        }
        const set = {};
        const clear = [];
        dirtyNames(ed).forEach((name) => {
            const entry = ed.draft[name];
            if (entry.mode === 'default') { clear.push(name); return; }
            set[name] = name === 'steps' ? wireSteps(entry.value) : name === 'enabled' ? entry.value : entry.value.trim();
        });
        // Nothing changed is sent only to store a stale_base override again on the current stock recipe.
        if (!Object.keys(set).length && !clear.length && !restampable(ed.saved)) return;
        writeRecipe(ed, 'PUT', recipeUrl(ed.id), { expected_revision: ed.saved.revision, set, clear }, Object.keys(set));
    }

    /** Sends one revision-checked write; the editor shows only what the server answers. */
    async function writeRecipe(ed, method, address, body, sentSet) {
        ed.busy = true;
        ed.message = { text: method === 'PUT' ? 'Saving…' : 'Resetting…', keep: true };
        refreshEditor(ed);
        let focus = 'status';
        try {
            const value = await api(address, method, body);
            if (!validRecipe(value.composition) || value.composition.id !== ed.id) {
                throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
            }
            adoptRecipe(ed, value.composition, false);
            ed.confirmReset = false;
            const folded = sentSet.filter((name) => !storedOf(ed.saved, name).has);
            ed.message = {
                text: (method === 'PUT' ? (value.changed === false ? 'Nothing changed; the saved recipe already matched.' : 'Saved.') : 'Back to the stock recipe.')
                    + ' Revision ' + ed.saved.revision + '.'
                    + (folded.length ? ' A value equal to the stock recipe is kept as Stock, not as an override.' : '')
                    + (ed.saved.included ? '' : ' The recipe is not offered to the game.'),
            };
        } catch (error) {
            ed.confirmReset = false;
            const returned = error.body && validRecipe(error.body.composition) && error.body.composition.id === ed.id ? error.body.composition : null;
            if (error.status === 409 && error.code === 'stale_revision') {
                ed.conflictKnown = true;
                ed.conflict = returned;
                ed.message = { text: 'Not saved: this recipe changed elsewhere.', error: true, keep: true };
                focus = 'review';
            } else if (error.status === 409 && error.code === 'invalid_override' && returned && returned.revision !== ed.saved.revision) {
                // Refused on a newer row than this page read: review that first, as for a stale revision.
                ed.conflictKnown = true;
                ed.conflict = returned;
                ed.message = { text: 'Not saved: this recipe changed elsewhere, and the server refused the merged recipe.', error: true, keep: true };
                focus = 'review';
            } else if (error.status === 409 && error.code === 'invalid_override') {
                const detail = typeof error.body?.detail === 'string' ? error.body.detail : '';
                const field = detail === 'invalid_label' ? 'label' : STEP_DETAILS.includes(detail) ? 'steps' : null;
                const text = detail ? problemText(detail) : 'The server refused the merged recipe.';
                if (field && ed.draft[field]?.mode === 'override') { ed.errors[field] = text; focus = field; }
                ed.message = { text: 'Not saved: ' + text + ' Your changes are kept.', error: true, keep: true };
            } else if (error.status === 409 && error.code === 'revision_exhausted') {
                ed.message = { text: 'Not saved: this recipe has used every revision number, so this server cannot store another change to it.', error: true, keep: true };
            } else if (error.unknown) {
                ed.unknown = true;
                ed.message = { text: 'Outcome unknown: ' + describeRecipe(error), error: true, keep: true };
                focus = 'review';
            } else {
                const text = error.status === 404 ? 'This recipe is no longer editable on this server. Reload the recipes.' : describeRecipe(error);
                ed.message = { text: 'Not saved: ' + text + ' Your changes are kept.', error: true, keep: true };
            }
        } finally {
            ed.busy = false;
        }
        if (!recipeMounted(ed)) { paintRow(ed.id); return; }
        renderEditor(ed);
        if (focus === 'review') ed.ui.review.focus();
        else if (focus === 'label') ed.ui.fields.label.input.focus();
        else if (focus === 'steps') ed.ui.fields.steps.error.focus();
        else ed.ui.status.focus();
    }

    loadButton.addEventListener('click', loadRecipes);
    listHost.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-ac-recipe-open]');
        if (!toggle) return;
        const id = toggle.dataset.acRecipeOpen;
        if (openId === id) closeEditor(); else openEditor(id);
    });
    window.addEventListener('beforeunload', (event) => {
        if (Array.from(recipes.values()).some((ed) => isDirty(ed) || ed.busy)) { event.preventDefault(); event.returnValue = ''; }
    });
});
