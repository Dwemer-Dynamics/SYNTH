/**
 * The script editor of the Automations page: SynthUi.automationEditor(tools).open({name, copy, opener, saved}) writes a new
 * saved script, changes one, or changes a copy of one. The script itself is the model and every box writes into it as it is
 * typed in, so what the player leaves alone is saved exactly as it was. A step or condition the boxes cannot show is edited
 * as JSON. The server checks the whole script on Save and names the step that is wrong, which is then marked.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};
    const W = SynthUi.automationWords, escape = SynthUi.dom.escape;

    const ACTOR = ['actor', 'NPC', 'who', {required: true}];
    const TARGET = ['target', 'Who To', 'who', {required: true, hint: 'An NPC, or player for you'}];
    const PLACE = ['place', 'Place', 'place', {required: true}];
    const INTO = ['into', 'Keep The Answer As', 'name', {required: true, hint: 'A name, such as answer'}];
    const number = (key, label, max, more = {}) => [key, label, 'number', {max, ...more}];
    // Every step: its group, its name, the boxes it has, and the blocks of steps it holds. either offers one key of several.
    const STEPS = {
        travel: {group: 'NPC', label: 'Go to a place', fields: [ACTOR, PLACE]},
        stay: {group: 'NPC', label: 'Stay at a place', fields: [ACTOR, PLACE, number('minutes', 'Game Minutes', 2880, {required: true})]},
        approach: {group: 'NPC', label: 'Walk up to someone', fields: [ACTOR, TARGET]},
        follow_player: {group: 'NPC', label: 'Follow me', fields: [ACTOR]},
        sit: {group: 'NPC', label: 'Take a seat', fields: [ACTOR]},
        stand: {group: 'NPC', label: 'Stop waiting or following', fields: [ACTOR]},
        go_home: {group: 'NPC', label: 'Go home', fields: [ACTOR]},
        go_to_bed: {group: 'NPC', label: 'Go to bed', fields: [ACTOR]},
        say: {group: 'NPC', label: 'Say something', fields: [ACTOR, ['mode', 'How', 'select', {choices: {'': 'These exact words', improvise: 'In their own words, about this'}}],
            ['text', 'Words', 'text', {required: true, max: 300, rows: 2}]]},
        give: {group: 'NPC', label: 'Give something', fields: [ACTOR, TARGET, ['item', 'Item', 'text', {required: true, max: 200, hint: 'Something they carry, or caps'}], number('count', 'How Many', 100, {hint: '1'})]},
        wait: {group: 'Flow', label: 'Wait', either: {label: 'Measured In', keys: {seconds: ['Real seconds', number('seconds', 'How Long', 3600, {required: true}), 5], minutes: ['Game minutes', number('minutes', 'How Long', 2880, {required: true}), 30]}}},
        wait_until: {group: 'Flow', label: 'Wait until something is true', cond: 'cond', fields: [number('timeout_s', 'Give Up After (Real Seconds)', 3600, {required: true}), number('poll_ms', 'Check Every (Milliseconds)', 60000, {hint: '1000'})]},
        if: {group: 'Flow', label: 'If', cond: 'cond', blocks: {then: 'Then', else: 'Otherwise'}},
        repeat: {group: 'Flow', label: 'Repeat', either: {label: 'How Long', keys: {times: ['A number of times', number('times', 'Times', 100, {required: true}), 3], until: ['Until something is true', null, null]}}, blocks: {body: 'Each Time'}},
        parallel: {group: 'Flow', label: 'Do things at the same time', tracks: 'branches', fields: [['join', 'Go On When', 'select', {choices: {'': 'All tracks are done', any: 'The first track is done'}}]]},
        decide: {group: 'AI', label: 'Let the model choose', fields: [['question', 'Question', 'text', {required: true, max: 1000, rows: 2}],
            ['options', 'Choices', 'list', {required: true, rows: 3, hint: 'One per line; the first is used if the model gives no answer'}], ['about', 'As This NPC', 'who', {}], INTO]},
        ask: {group: 'AI', label: 'Ask the model for text', fields: [['prompt', 'What To Write', 'text', {required: true, max: 1000, rows: 2}], number('max_words', 'At Most (Words)', 200, {hint: '40'}), INTO]},
        remember: {group: 'AI', label: 'Give an NPC a memory', fields: [['npc', 'NPC', 'who', {required: true}], ['text', 'What They Remember', 'text', {required: true, rows: 2}]]},
        narrate: {group: 'AI', label: 'Let the narrator speak', fields: [['mode', 'How', 'select', {choices: {'': 'These exact words', improvise: 'In their own words, about this'}}],
            ['text', 'Words', 'text', {required: true, max: 500, rows: 2}]]},
        state: {group: 'AI', label: 'Tell an NPC something for a while', fields: [['npc', 'NPC', 'who', {required: true}], ['key', 'Name', 'name', {required: true, hint: 'Such as mood'}],
            ['value', 'Value', 'text', {required: true, max: 160}], number('minutes', 'Real Minutes', 60, {hint: 'As long as the server allows'})]},
        set: {group: 'Values', label: 'Keep a value', fields: [['var', 'Name', 'name', {required: true}]],
            either: {label: 'Change', keys: {value: ['Set to', ['value', 'Value', 'value', {}], ''], add: ['Add', number('add', 'Number', null, {required: true}), 1]}}},
        event: {group: 'Values', label: 'Record an event', fields: [['event_type', 'Event', 'name', {required: true, pick: 'events', hint: 'npc.action, player.action or plugin.<id>.<name>'}],
            ['text', 'What Happened', 'text', {rows: 2}], ['fields', 'Details', 'pairs', {rows: 2, hint: 'One per line, such as\naction = trade'}],
            ['actors', 'People In It', 'people', {rows: 2, hint: 'One per line, such as\nPiper Wright = actor'}]]},
        log: {group: 'Values', label: 'Write a note in the run log', fields: [['text', 'Note', 'text', {required: true}]]},
    };
    // Steps the game carries out, which can be tried again and run out of time.
    const TRIED = ['travel', 'stay', 'approach', 'give', 'follow_player', 'sit', 'go_home', 'go_to_bed'];
    const FAIL = {'': 'As usual', abort: 'Stop the script', skip: 'Go on with the next step'};
    const OPS = {yes: 'is so', no: 'is not so', '==': 'is', '!=': 'is not', '<': 'is below', '<=': 'is at most', '>': 'is above', '>=': 'is at least'};
    const DEFAULTS = {string: '', place: '', actor: {role: 'nearest'}, int: 1, float: 1, bool: true};

    SynthUi.automationEditor = ({ctx, read, openDialog, confirmAction, sendForm, field, loadWords, lines, parseLines, literal, CANCEL, scripts, ready}) => {
        const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
        const scalar = value => ['string', 'number', 'boolean'].includes(typeof value);

        /** @param model {name, description, params, program} */
        const editorFor = model => {
            const names = () => model.params.map(param => param.name);
            const token = text => { const name = W.token(text); return name ? W.reference(name, names()) : null; };
            // How each kind of box shows a value (null when it cannot) and what its text stands for (undefined removes the key).
            const KINDS = {
                who: {show: W.whoText, take: text => text.trim() ? W.who(text, names()) : undefined, pick: 'who'},
                place: {show: value => value?.role ? null : W.whoText(value), take: text => text.trim() ? token(text.trim()) ?? text.trim() : undefined, pick: 'place'},
                name: {show: value => value === undefined || value === null ? '' : typeof value === 'string' ? value : null, take: text => text.trim() || undefined},
                // {{name}} inside a text is read by the server; alone, it may stand for one of the script's own inputs.
                text: {show: value => value === undefined || value === null ? '' : typeof value === 'string' ? value : isObject(value) && Object.keys(value).join() === 'param' ? `{{${value.param}}}` : null,
                    take: text => { const value = token(text.trim()); return value?.param ? value : text.trim() ? text.replace(/\s*\n\s*/g, ' ') : undefined; }},
                number: {show: value => value === undefined || value === null ? '' : typeof value === 'number' ? String(value) : isObject(value) && ('param' in value || 'var' in value) ? W.whoText(value) : null,
                    take: text => {
                        if (!text.trim()) return undefined;
                        const value = token(text.trim()) ?? literal(text.trim());
                        if (typeof value !== 'number' && !isObject(value)) throw new Error('Enter a number.');
                        return value;
                    }},
                value: {show: value => value === undefined || value === null || value.none ? '' : scalar(value) ? (typeof value === 'string' && literal(value) !== value ? null : String(value)) : KINDS.number.show(value),
                    take: text => token(text.trim()) ?? literal(text.trim())},
                select: {show: value => value ?? '', take: text => text || undefined},
                list: {show: value => value === undefined ? '' : Array.isArray(value) && value.every(item => typeof item === 'string') ? value.join('\n') : null,
                    take: text => text.split('\n').map(line => line.trim()).filter(Boolean)},
                pairs: {show: value => value === undefined ? '' : isObject(value) && Object.values(value).every(scalar) ? lines(value) : null,
                    take: text => { const value = parseLines(text); return Object.keys(value).length ? value : undefined; }},
                people: {show: value => {
                    if (value === undefined) return '';
                    const rows = Array.isArray(value) ? value.map(person => { const who = W.whoText(person?.npc); return who ? `${who} = ${person.role ?? 'actor'}` : null; }) : [null];
                    return rows.includes(null) ? null : rows.join('\n');
                }, take: text => {
                    const value = Object.entries(parseLines(text)).map(([who, role]) => ({npc: W.who(who, names()), role: String(role)}));
                    return value.length ? value : undefined;
                }},
            };

            // ---- conditions -------------------------------------------------------------------------------------

            // One comparison as the parts of its row, or null when a row cannot hold it.
            const parts = leaf => {
                if (!isObject(leaf)) return null;
                if (isObject(leaf.not) && Object.keys(leaf).length === 1) { const inner = parts(leaf.not); return inner?.op === 'yes' ? {...inner, op: 'no'} : null; }
                if (typeof leaf.read === 'string') leaf = {left: leaf};
                if (Object.keys(leaf).some(key => !['left', 'op', 'right'].includes(key)) || !isObject(leaf.left)) return null;
                const {read: fact, npc, ...rest} = leaf.left, op = leaf.op ?? 'yes';
                const right = op === 'yes' ? '' : KINDS.value.show(leaf.right);
                if (right === null || !OPS[op]) return null;
                if (typeof fact === 'string') { const who = W.whoText(npc); return W.FACTS[fact] && who !== null && !Object.keys(rest).length ? {left: fact, who, op, right} : null; }
                const name = rest.var ?? rest.param;
                return npc === undefined && Object.keys(rest).length === 1 && typeof name === 'string' ? {left: 'var', who: name, op, right} : null;
            };
            const rowsOf = cond => {
                const join = isObject(cond) && Object.keys(cond).length === 1 ? ['all', 'any'].find(key => Array.isArray(cond[key])) : null;
                const rows = (join ? cond[join] : [cond]).map(parts);
                return rows.length && !rows.includes(null) ? {join: join ?? 'all', rows} : null;
            };
            const FIRST = {left: {read: 'player.interior'}};
            const leafOf = row => {
                const left = row.left === 'var' ? W.reference(row.who.trim().toLowerCase(), names())
                    : {read: row.left, ...(row.left.startsWith('npc.') ? {npc: KINDS.who.take(row.who) ?? ''} : {})};
                return row.op === 'yes' ? {left} : row.op === 'no' ? {not: {left}} : {left, op: row.op, right: KINDS.value.take(row.right)};
            };
            const condHtml = (path, cond) => {
                const shown = rowsOf(cond);
                if (!shown) return `<div class="auto-cond" data-cond="${path}">${jsonBox(path, cond, 'This condition is more than the boxes can show. Edit it as JSON.')}</div>`;
                const facts = {...Object.fromEntries(Object.entries(W.FACTS).map(([key, fact]) => [key, fact.label])), var: 'A kept value or input'};
                const select = (name, choices, value, label) => `<select data-cond-part="${name}" aria-label="${label}">${Object.entries(choices).map(([key, text]) => `<option value="${escape(key)}"${key === value ? ' selected' : ''}>${escape(text)}</option>`).join('')}</select>`;
                return `<div class="auto-cond" data-cond="${path}">${shown.rows.length > 1 ? `<label class="auto-cond-join">When ${select('join', {all: 'all of these are true', any: 'any of these is true'}, shown.join, 'How the conditions join')}</label>` : ''}
                    ${shown.rows.map((row, index) => `<div class="auto-cond-row">${select('left', facts, row.left, 'What to check')}
                        ${row.left === 'var' ? `<input type="text" data-cond-part="who" value="${escape(row.who)}" maxlength="32" placeholder="Its name" aria-label="Its name" required>`
                            : row.left.startsWith('npc.') ? `<input type="text" data-cond-part="who" value="${escape(row.who)}" maxlength="200" placeholder="NPC" aria-label="NPC" list="auto-pick-who" data-pick="who" autocomplete="off" required>` : ''}
                        ${select('op', OPS, row.op, 'How to compare')}
                        ${['yes', 'no'].includes(row.op) ? '' : `<input type="text" data-cond-part="right" value="${escape(row.right)}" maxlength="200" placeholder="Value" aria-label="Value">`}
                        ${shown.rows.length > 1 ? `<button type="button" class="btn-linklike auto-remove" data-cond-drop="${index}" aria-label="Remove this condition">×</button>` : ''}</div>`).join('')}
                    <button type="button" class="btn-linklike" data-cond-add>Add a condition</button></div>`;
            };

            // ---- the script as boxes ----------------------------------------------------------------------------

            // A path the server also uses in its messages, such as program[2].then[0], and the value it leads to.
            const at = path => (path.match(/[A-Za-z_]+|\d+/g) ?? []).reduce((value, key) => value?.[key], model);
            const put = (path, value) => {
                const keys = path.match(/[A-Za-z_]+|\d+/g), last = keys.pop();
                const parent = keys.reduce((item, key) => item[key], model);
                if (value === undefined) delete parent[last]; else parent[last] = value;
            };
            const jsonBox = (path, value, why) => `<label class="auto-field auto-wide"><span>${why}</span><textarea class="auto-code" data-json="${path}" rows="${Math.min(14, JSON.stringify(value ?? null, null, 2).split('\n').length + 1)}" spellcheck="false">${escape(JSON.stringify(value ?? null, null, 2))}</textarea></label>`;
            const chosenKey = (spec, node) => Object.keys(spec.either.keys).find(key => key in node) ?? Object.keys(spec.either.keys)[0];
            const fieldsOf = (node, spec) => [...(spec.fields ?? []), ...(spec.either ? [spec.either.keys[chosenKey(spec, node)][1]].filter(Boolean) : []),
                ...(TRIED.includes(node.type) ? [number('retries', 'Tries Again', 3, {hint: '2', extra: true}), number('timeout_minutes', 'Gives Up After (Game Minutes)', 2880, {hint: 'As usual', extra: true})] : []),
                ...(node.type === 'wait' ? [] : [['on_fail', 'If It Cannot Be Done', 'select', {choices: TRIED.includes(node.type) ? {...FAIL, retry: 'Try again, then stop the script'} : FAIL, extra: true}]])];
            // Whether the boxes can show everything a step holds.
            const fits = node => {
                const spec = isObject(node) ? STEPS[node.type] : null;
                if (!spec) return false;
                const fields = fieldsOf(node, spec), blocks = [...Object.keys(spec.blocks ?? {}), ...(spec.tracks ? [spec.tracks] : [])];
                const known = ['type', spec.cond, ...fields.map(item => item[0]), ...blocks, ...(spec.either ? [chosenKey(spec, node)] : [])];
                return Object.keys(node).every(key => known.includes(key)) && fields.every(([key, , kind]) => KINDS[kind].show(node[key]) !== null)
                    && blocks.every(key => node[key] === undefined || Array.isArray(node[key])) && (!spec.tracks || (node[spec.tracks] ?? []).every(Array.isArray));
            };
            const boxHtml = (node, [key, label, kind, more]) => field({key, label, value: KINDS[kind].show(node[key]), pick: more.pick ?? KINDS[kind].pick, quiet: Boolean(more.extra), wide: Boolean(more.rows), max: 2000, ...more, type: undefined,
                hint: more.hint ?? (more.required && kind === 'number' ? '' : undefined)}, 'data-f');
            const typeSelect = type => {
                const groups = Object.groupBy ? Object.groupBy(Object.keys(STEPS), key => STEPS[key].group) : Object.keys(STEPS).reduce((all, key) => { (all[STEPS[key].group] ??= []).push(key); return all; }, {});
                return `<select data-type aria-label="What this step does">${STEPS[type] ? '' : '<option value="" selected>Something else</option>'}${Object.entries(groups).map(([group, types]) =>
                    `<optgroup label="${group}">${types.map(key => `<option value="${key}"${key === type ? ' selected' : ''}>${escape(STEPS[key].label)}</option>`).join('')}</optgroup>`).join('')}</select>`;
            };
            const stepHtml = (node, path, index, count) => {
                const spec = STEPS[node?.type], shown = fits(node);
                let inside;
                if (!shown) inside = jsonBox(path, node, 'This step is more than the boxes can show. Edit it as JSON.');
                else {
                    const boxes = fieldsOf(node, spec), extra = boxes.filter(item => item[3].extra), main = boxes.filter(item => !item[3].extra);
                    const key = spec.either ? chosenKey(spec, node) : '';
                    inside = `<div class="auto-new-fields">${spec.either ? field({key: 'either', label: spec.either.label, value: key, choices: Object.fromEntries(Object.entries(spec.either.keys).map(([name, [label]]) => [name, label]))}, 'data-pick-key') : ''}${main.map(item => boxHtml(node, item)).join('')}</div>
                        ${spec.cond ? condHtml(`${path}.${spec.cond}`, node[spec.cond]) : ''}${key === 'until' ? condHtml(`${path}.until`, node.until) : ''}
                        ${Object.entries(spec.blocks ?? {}).map(([name, label]) => blockHtml(node[name] ?? [], `${path}.${name}`, label)).join('')}
                        ${spec.tracks ? `${node[spec.tracks].map((track, number) => blockHtml(track, `${path}.${spec.tracks}[${number}]`, `Track ${number + 1}`, node[spec.tracks].length > 2)).join('')}${node[spec.tracks].length < 6 ? '<button type="button" class="btn-linklike" data-track-add>Add a track</button>' : ''}` : ''}
                        ${extra.length ? `<details class="auto-step-more"${extra.some(item => node[item[0]] !== undefined) ? ' open' : ''}><summary>If it goes wrong</summary><div class="auto-new-fields">${extra.map(item => boxHtml(node, item)).join('')}</div></details>` : ''}`;
                }
                return `<li class="auto-edit-step" data-path="${path}"><div class="auto-edit-head">${typeSelect(node?.type)}<span class="auto-edit-tools">
                    <button type="button" class="btn-linklike" data-move="-1" aria-label="Move this step up"${index ? '' : ' disabled'}>↑</button><button type="button" class="btn-linklike" data-move="1" aria-label="Move this step down"${index < count - 1 ? '' : ' disabled'}>↓</button><button type="button" class="btn-linklike auto-remove" data-drop aria-label="Remove this step">×</button></span></div>${inside}</li>`;
            };
            const blockHtml = (list, path, label, removable = false) => `<div class="auto-edit-block" data-block="${path}">${label ? `<span class="auto-branch-label">${label}${removable ? ' <button type="button" class="btn-linklike auto-remove" data-track-drop aria-label="Remove this track">×</button>' : ''}</span>` : ''}
                <ol class="auto-edit-list">${list.map((node, index) => stepHtml(node, `${path}[${index}]`, index, list.length)).join('')}</ol>
                <button type="button" class="btn-linklike" data-add>Add a step</button></div>`;
            const paramHtml = (param, index) => {
                const type = param.type, value = type === 'actor' ? W.whoText(param.default) : param.default;
                return `<div class="auto-edit-param" data-path="params[${index}]"><div class="auto-new-fields">${field({key: 'name', label: 'Name', value: param.name, required: true, max: 32, hint: 'Such as who'}, 'data-p')}
                    ${field({key: 'type', label: 'What It Is', value: type, choices: Object.fromEntries(Object.entries(W.PARAM_TYPES).map(([key, label]) => [key, label.replace(/^./, letter => letter.toUpperCase())]))}, 'data-p')}
                    ${type === 'bool' ? field({key: 'default', label: 'Normally', value: String(value), choices: {true: 'Yes', false: 'No'}}, 'data-p')
                        : field({key: 'default', label: 'Normally', value, required: type !== 'string', pick: type === 'actor' ? 'who' : type === 'place' ? 'place' : ''}, 'data-p')}
                    ${field({key: 'description', label: 'Shown As', value: param.description, hint: 'Such as Who goes'}, 'data-p')}</div>
                    <button type="button" class="btn-linklike auto-remove" data-param-drop="${index}" aria-label="Remove this input">×</button></div>`;
            };
            const html = () => `<section class="auto-edit-params"><h3>What It Can Be Given</h3><p class="auto-dim">A trigger or Run now fills these in. Write {{name}} in a box below to use one.</p>
                ${model.params.map(paramHtml).join('')}${model.params.length < 10 ? '<button type="button" class="btn-linklike" data-param-add>Add an input</button>' : ''}</section>
                <section><h3>Steps</h3>${blockHtml(model.program, 'program', '')}</section>`;

            // ---- changes ----------------------------------------------------------------------------------------

            const blank = (type, old = {}) => {
                const spec = STEPS[type], node = {type};
                // Boxes both steps have keep what they say.
                for (const [key, , kind] of spec.fields ?? []) {
                    const before = STEPS[old.type]?.fields?.find(item => item[0] === key && item[2] === kind);
                    if (before && old[key] !== undefined && kind !== 'select') node[key] = old[key];
                }
                if (spec.either) { const [key, choice] = Object.entries(spec.either.keys)[0]; node[key] = choice[2]; }
                if (spec.cond) node[spec.cond] = old[spec.cond] ?? structuredClone(FIRST);
                if (type === 'wait_until') node.timeout_s = 60;
                for (const name of Object.keys(spec.blocks ?? {})) node[name] = name === 'else' ? [] : [blank('wait')];
                if (spec.tracks) node[spec.tracks] = [[blank('wait')], [blank('wait')]];
                return node;
            };
            // Writes a box into the script. A box that cannot be read keeps the form from being sent.
            const write = (input, path, take) => {
                try { put(path, take(input.value)); input.setCustomValidity(''); } catch (error) { input.setCustomValidity(error.message); }
            };
            const takeDefault = (type, text) => type === 'bool' ? text === 'true' : type === 'actor' ? W.who(text) : type === 'int' || type === 'float' ? KINDS.number.take(text) ?? 0 : text.trim();
            const input = target => {
                const card = target.closest('[data-path]'), cond = target.closest('[data-cond]'), data = target.dataset;
                if (data.json) write(target, data.json, text => { try { return JSON.parse(text); } catch { throw new Error('This is not valid JSON.'); } });
                else if (data.p) {
                    const param = at(card.dataset.path);
                    if (data.p === 'type') param.default = structuredClone(DEFAULTS[target.value]);
                    write(target, `${card.dataset.path}.${data.p}`, text => data.p === 'default' ? takeDefault(param.type, text) : data.p === 'name' ? text.trim().toLowerCase() : data.p === 'description' ? text.trim() : text);
                } else if (cond && data.condPart) {
                    const rows = [...cond.querySelectorAll('.auto-cond-row')].map(row => {
                        const part = name => row.querySelector(`[data-cond-part="${name}"]`)?.value ?? '';
                        return leafOf({left: part('left'), who: part('who'), op: part('op'), right: part('right')});
                    });
                    put(cond.dataset.cond, rows.length > 1 ? {[cond.querySelector('[data-cond-part="join"]').value]: rows} : rows[0]);
                } else if (data.f) {
                    const node = at(card.dataset.path), [, , kind] = fieldsOf(node, STEPS[node.type]).find(item => item[0] === data.f);
                    write(target, `${card.dataset.path}.${data.f}`, KINDS[kind].take);
                }
            };
            // A choice that changes which boxes there are. Returns the selector to focus after the redraw, or null when nothing redraws.
            const change = target => {
                const path = target.closest('[data-path]')?.dataset.path, data = target.dataset;
                if ('type' in data) { if (!STEPS[target.value]) return null; put(path, blank(target.value, at(path))); return `[data-path="${path}"] [data-type]`; }
                if (data.pickKey) {
                    const node = at(path), {keys} = STEPS[node.type].either;
                    for (const key of Object.keys(keys)) delete node[key];
                    node[target.value] = target.value === 'until' ? structuredClone(FIRST) : keys[target.value][2];
                    return `[data-path="${path}"] [data-pick-key]`;
                }
                if (data.p === 'type') return `[data-path="${path}"] [data-p="type"]`;
                if (['left', 'op'].includes(data.condPart)) return `[data-cond="${target.closest('[data-cond]').dataset.cond}"] [data-cond-part="${data.condPart}"]`;
                return data.json && !target.validationMessage ? `[data-path="${path}"] [data-type]` : null;
            };
            const click = button => {
                const data = button.dataset, path = button.closest('[data-path]')?.dataset.path, block = button.closest('[data-block]')?.dataset.block, cond = button.closest('[data-cond]')?.dataset.cond;
                if ('add' in data) { const list = at(block) ?? []; put(block, list); list.push(blank('wait')); return `[data-path="${block}[${list.length - 1}]"] [data-type]`; }
                if ('drop' in data || data.move) {
                    const list = at(block), index = Number(path.match(/(\d+)\]$/)[1]), [node] = list.splice(index, 1);
                    if (!data.move) return `[data-block="${block}"] > [data-add]`;
                    const next = index + Number(data.move);
                    list.splice(next, 0, node);
                    return `[data-path="${block}[${next}]"] [data-type]`;
                }
                if ('trackAdd' in data) { at(path)[STEPS[at(path).type].tracks].push([blank('wait')]); return `[data-path="${path}"] [data-type]`; }
                if ('trackDrop' in data) { const [, list, index] = block.match(/^(.*)\[(\d+)\]$/); at(list).splice(Number(index), 1); return `[data-path="${path}"] [data-type]`; }
                if ('condAdd' in data || data.condDrop) {
                    const old = at(cond), join = ['all', 'any'].find(key => Array.isArray(old[key])) ?? 'all', rows = old[join] ?? [old];
                    if (data.condDrop) rows.splice(Number(data.condDrop), 1); else rows.push(structuredClone(FIRST));
                    put(cond, rows.length > 1 ? {[join]: rows} : rows[0]);
                    return `[data-cond="${cond}"] .auto-cond-row:last-of-type [data-cond-part="left"]`;
                }
                if ('paramAdd' in data) { model.params.push({name: '', type: 'actor', default: {role: 'nearest'}, description: ''}); return `[data-path="params[${model.params.length - 1}]"] [data-p="name"]`; }
                if (data.paramDrop) { model.params.splice(Number(data.paramDrop), 1); return '[data-param-add]'; }
                return null;
            };
            // The server puts an input into a box of its own, not into the middle of a text; there a kept value is read. So an
            // input used inside a longer text is first kept under its own name, as a step the player can see.
            const keepInputs = () => {
                const texts = [], kept = [];
                const walk = value => {
                    if (typeof value === 'string') texts.push(value);
                    else if (value !== null && typeof value === 'object') { if (value.type === 'set') kept.push(value.var); Object.values(value).forEach(walk); }
                };
                walk(model.program);
                const used = names().filter(name => name && !kept.includes(name) && texts.some(text => new RegExp(`\\{\\{\\s*${name}\\s*\\}\\}`, 'i').test(text)));
                model.program.unshift(...used.map(name => ({type: 'set', var: name, value: {param: name}})));
                return used.length > 0;
            };
            return {html, input, change, click, keepInputs};
        };

        const open = async ({name = null, copy = false, opener, saved = null}) => {
            if (!ready()) { ctx.toast('Load a save in Fallout 4 first, so the names in the script can be checked.', {duration: 6000, kind: 'error'}); return; }
            let model;
            try {
                await loadWords();
                const script = name ? (await read('/script?' + new URLSearchParams({name}))).script : null;
                model = script ? {name: script.name, description: script.description ?? '', params: script.params, program: script.program}
                    : {name: '', description: '', params: [], program: []};
            } catch (error) { ctx.toast(error.message, {duration: 6000, kind: 'error'}); return; }
            const replacing = name !== null && !copy;
            if (copy) {
                const base = model.name.replace(/^.*\./, '').replace(/_/g, ' ').slice(0, 32), taken = scripts().map(item => item.name.toLowerCase());
                model.name = `${base} copy`;
                for (let number = 2; taken.includes(model.name.toLowerCase()); number++) model.name = `${base} copy ${number}`;
            }
            const edit = editorFor(model);
            let dirty = false, asJson = false;
            const {form, close} = openDialog({title: replacing ? 'Edit Script' : copy ? 'Edit A Copy' : 'New Script', form: true, size: 'wide',
                buttons: `<button type="button" class="btn-linklike" data-mode>Edit as JSON</button>${CANCEL}<button type="submit" class="btn-base btn-save">Save Script</button>`,
                leave: () => !dirty || confirmAction({title: 'Leave without saving?', text: 'Your changes to this script will be lost.', confirm: 'Leave'}),
                body: `<div class="auto-new-fields">${field({key: 'name', label: 'Name', value: model.name, required: true, max: 40, hint: 'Such as evening walk'})}${field({key: 'description', label: 'What It Does', value: model.description, max: 300})}</div>
                    <div data-script></div>`}, opener);
            const area = form.querySelector('[data-script]'), mode = form.querySelector('[data-mode]');
            if (replacing) form.elements.name.readOnly = true;
            const draw = (focus = null) => {
                area.innerHTML = asJson ? `<label class="auto-field"><span>Inputs and steps</span><textarea class="auto-code" data-whole rows="22" spellcheck="false">${escape(JSON.stringify({params: model.params, program: model.program}, null, 2))}</textarea></label>` : edit.html();
                mode.textContent = asJson ? 'Edit as boxes' : 'Edit as JSON';
                if (focus) area.querySelector(focus)?.focus();
            };
            draw();
            form.elements[replacing ? 'description' : 'name'].focus();
            area.addEventListener('input', event => {
                dirty = true;
                if (!('whole' in event.target.dataset)) { edit.input(event.target); return; }
                let next = null;
                try { next = JSON.parse(event.target.value); } catch { /* Said below. */ }
                const good = isObject(next) && Array.isArray(next.program) && Array.isArray(next.params ?? []) && (next.params ?? []).every(isObject);
                event.target.setCustomValidity(good ? '' : 'This is not a script: write {"params": […], "program": […]}.');
                if (good) { model.params = next.params ?? []; model.program = next.program; }
            });
            area.addEventListener('change', event => { const focus = edit.change(event.target); if (focus) { dirty = true; draw(focus); } });
            form.addEventListener('click', event => {
                const button = event.target.closest('button');
                if (!button) return;
                if (button === mode) {
                    if (![...area.querySelectorAll('input, select, textarea')].every(item => !item.validity.customError || (item.reportValidity(), false))) return;
                    asJson = !asJson;
                    draw();
                } else if (area.contains(button)) { const focus = edit.click(button); if (focus) { dirty = true; draw(focus); } }
            });
            // A box inside a closed part has to be open for the browser to point at it.
            form.addEventListener('invalid', event => { const part = event.target.closest('details'); if (part) part.open = true; }, true);
            // Marks the step or input a refusal names, by the longest path that has a card.
            const refused = (message, error) => {
                form.querySelectorAll('.is-wrong').forEach(card => card.classList.remove('is-wrong'));
                let path = message.match(/(?:program|params)\[\d+\](?:\.?[A-Za-z_]+|\[\d+\])*/)?.[0], card = null;
                while (path && !(card = area.querySelector(`[data-path="${CSS.escape(path)}"]`))) path = path.replace(/(?:\.?[A-Za-z_]+|\[\d+\])$/, '');
                if (!card) return false;
                error.textContent = message.replace(/^With the defaults: /, '').replace(/(?:program|params)\[\d+\](?:\.?[A-Za-z_]+|\[\d+\])*:? ?/, path.startsWith('params') ? 'The marked input: ' : 'The marked step: ');
                card.classList.add('is-wrong');
                card.append(error.cloneNode(true));
                card.scrollIntoView({block: 'center'});
                return true;
            };
            form.addEventListener('submit', event => {
                event.preventDefault();
                form.querySelectorAll('[data-path] > [data-form-error]').forEach(item => item.remove());
                if (edit.keepInputs()) draw();
                sendForm(form, '/script/save', () => ({name: form.elements.name.value.trim(), description: form.elements.description.value.trim(), params: model.params, program: model.program, replace: replacing}),
                    'Script saved.', reply => { close(); saved?.(reply.name ?? form.elements.name.value.trim()); }, refused);
            });
            form.addEventListener('input', () => { dirty = true; });
        };
        return {open};
    };
})();
