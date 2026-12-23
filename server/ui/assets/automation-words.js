/**
 * Automations in plain words: SynthUi.automationWords gives the page and its script editor one set of sentences for
 * steps, conditions and triggers. Everything returned as a sentence is escaped HTML.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};
    const escape = SynthUi.dom.escape;

    // Live facts a condition can read. yes/no are for facts that are true or false; say is the noun for the others.
    const FACTS = {
        'player.in_combat': {label: 'You are in a fight', yes: 'you are in a fight', no: 'you are not in a fight'},
        'player.interior': {label: 'You are indoors', yes: 'you are indoors', no: 'you are outdoors'},
        'player.location': {label: 'Where you are', say: 'your location'},
        'game.hour': {label: 'Hour of the day (0 to 23)', say: 'the hour'},
        'game.day': {label: 'Day number', say: 'the day'},
        'npc.loaded': {label: 'An NPC is around', yes: 'NPC is around', no: 'NPC is not around'},
        'npc.alive': {label: 'An NPC is alive', yes: 'NPC is alive', no: 'NPC is dead'},
        'npc.in_combat': {label: 'An NPC is fighting', yes: 'NPC is fighting', no: 'NPC is not fighting'},
        'npc.hostile': {label: 'An NPC is hostile to you', yes: 'NPC is hostile to you', no: 'NPC is not hostile to you'},
        'npc.follower': {label: 'An NPC follows you', yes: 'NPC follows you', no: 'NPC does not follow you'},
        'npc.distance': {label: 'How far an NPC is from you (game units)', say: "NPC's distance from you"},
        'npc.sees_player': {label: 'An NPC sees you', yes: 'NPC sees you', no: 'NPC does not see you'},
        'npc.location': {label: 'Where an NPC is', say: "NPC's location"},
    };
    const PARAM_TYPES = {string: 'text', int: 'whole number', float: 'number', bool: 'yes or no', actor: 'NPC', place: 'place'};
    const ROLES = {nearest: 'whoever is nearest', follower: 'your follower'};
    const ENDS = {completed: 'finishes', failed: 'fails', cancelled: 'is stopped', rewound: 'is undone by a load'};

    const b = text => `<b>${escape(text)}</b>`;
    const words = text => String(text ?? '').replace(/^plugin\./, '').replace(/[._]+/g, ' ').trim();
    const placeType = type => type === 'inn' ? 'bar or inn' : words(type).toLowerCase();
    const clip = (text, max = 60) => { const value = String(text ?? ''); return value.length > max ? value.slice(0, max - 1) + '…' : value; };
    const isPlayer = value => typeof value === 'string' && value.trim().toLowerCase() === 'player';
    const FIELD = /\{\{\s*([A-Za-z_][\w.]*)\s*\}\}/g;
    // Any value a filter, argument or step holds, as short text: names for NPCs and places, "the <name>" for a parameter
    // or a whole {{field}}, ‹name› for a variable or a {{field}} inside text, "you" for the player; never JSON.
    const val = value => {
        if (value === null || value === undefined) return 'nothing';
        if (typeof value === 'boolean') return value ? 'yes' : 'no';
        if (typeof value !== 'object') {
            const text = String(value);
            const token = text.match(/^\{\{\s*([A-Za-z_][\w.]*)\s*\}\}$/);
            return token ? `the ${words(token[1])}` : isPlayer(text) ? 'you' : text.replace(FIELD, '‹$1›');
        }
        if (Array.isArray(value)) return value.map(val).join(', ');
        // A running step holds its values the way the server stores them.
        if ('lit' in value) return val(value.lit);
        if (Array.isArray(value.list)) return val(value.list);
        if (value.ref === 'player' || isPlayer(value.actor) || isPlayer(value.name)) return 'you';
        if (typeof value.read === 'string') {
            const fact = FACTS[value.read];
            return (fact?.say ?? fact?.yes ?? words(value.read)).replace('NPC', value.npc ? val(value.npc) : 'the NPC');
        }
        for (const key of ['actor', 'label', 'name', 'npc', 'place']) if (typeof value[key] === 'string') return value[key];
        if (typeof value.var === 'string') return `‹${value.var}›`;
        if (typeof value.role === 'string') return ROLES[value.role] ?? `the ${words(value.role)}`;
        if (typeof value.param === 'string') return `the ${words(value.param)}`;
        if (value.none) return 'nothing';
        if (value.actor && typeof value.actor === 'object') return val(value.actor);
        return Object.entries(value).slice(0, 3).map(([key, item]) => `${words(key)} ${typeof item === 'object' ? '…' : item}`).join(', ');
    };
    const bv = value => b(clip(val(value)));
    const quote = text => `“${escape(clip(typeof text === 'string' ? text.replace(FIELD, '‹$1›') : val(text), 140))}”`;

    const OPS = {'==': 'is', '!=': 'is not', '<': 'is below', '<=': 'is at most', '>': 'is above', '>=': 'is at least'};
    // A reading that is true or false, as a clause; null for anything else.
    const clause = (value, answer) => {
        const fact = value && typeof value === 'object' ? FACTS[value.read] : null;
        return fact?.yes ? escape(fact[answer ? 'yes' : 'no']).replace('NPC', value.npc ? bv(value.npc) : 'the NPC') : null;
    };
    const cond = (c, depth = 0) => {
        if (!c || typeof c !== 'object' || depth > 4) return 'a condition';
        if (Array.isArray(c.all)) return c.all.map(item => cond(item, depth + 1)).join(' and ');
        if (Array.isArray(c.any)) return c.any.map(item => cond(item, depth + 1)).join(' or ');
        if (c.not) return clause(c.not.left ?? c.not, false) ?? `not (${cond(c.not, depth + 1)})`;
        const left = 'left' in c ? c.left : c;
        if (!c.op) return clause(left, true) ?? `${bv(left)} is set`;
        const right = c.right?.lit ?? c.right;
        const answer = typeof right === 'boolean' && ['==', '!='].includes(c.op) ? clause(left, (c.op === '==') === right) : null;
        return answer ?? `${bv(left)} ${OPS[c.op] ?? escape(c.op)} ${bv(c.right)}`;
    };
    const count = (number, unit) => `${escape(val(number))} ${unit}${number === 1 ? '' : 's'}`;
    const into = node => node.into ? ` → remember as ‹${escape(node.into)}›` : '';

    // One script step as a sentence. Blocks return their nested lists through step().
    const sentence = node => {
        const who = bv(node.actor);
        switch (node.type) {
            case 'travel': return `${who} walks to ${bv(node.place)}`;
            case 'stay': return `${who} stays at ${bv(node.place)} for ${count(node.minutes, 'game minute')}`;
            case 'say': return node.mode === 'improvise' ? `${who} says something in their own words about ${quote(node.text)}` : `${who} says ${quote(node.text)}`;
            case 'approach': return `${who} walks up to ${bv(node.target)}`;
            case 'give': return `${who} gives ${escape(val(node.count ?? 1))} × ${bv(node.item)} to ${bv(node.target)}`;
            case 'follow_player': return `${who} follows you`;
            case 'sit': return `${who} takes a seat`;
            case 'go_home': return `${who} goes home`;
            case 'go_to_bed': return `${who} goes to bed`;
            case 'stand': return `${who} is free to go`;
            case 'wait': return `Wait ${(node.seconds ?? null) !== null ? count(node.seconds, 'second') : count(node.minutes, 'game minute')}`;
            case 'wait_until': return `Wait until ${cond(node.cond)} (gives up after ${escape(node.timeout_s ?? 60)} seconds)`;
            case 'if': return `If ${cond(node.cond)}`;
            case 'repeat': return node.until ? `Repeat until ${cond(node.until)}` : `Repeat ${count(node.times, 'time')}`;
            case 'parallel': return `Do ${node.branches ? node.branches.length : 'several'} things at the same time${node.join === 'any' ? ', until the first one finishes' : ''}`;
            case 'decide': return `Decide: ${quote(node.question)} (${(node.options ?? []).map(option => escape(clip(option, 30))).join(' / ')})${into(node)}`;
            case 'ask': return `Ask the dialogue model ${quote(node.prompt)}${into(node)}`;
            case 'remember': return `${bv(node.npc)} remembers ${quote(node.text)}`;
            case 'event': return `Let the game's history know: ${node.text ?? node.fields?.text ? quote(node.text ?? node.fields.text) : `a ${b(words(node.event_type))} happened`}`;
            case 'state': return (node.value ?? '') === '' ? `Clear ${bv(node.npc)}'s ${b(words(node.key))}`
                : `Note that ${bv(node.npc)}'s ${b(words(node.key))} is ${quote(node.value)}${node.minutes ? ` for ${count(node.minutes, 'minute')}` : ''}`;
            case 'narrate': return node.mode === 'improvise' ? `The narrator says something in their own words about ${quote(node.text)}` : `The narrator says ${quote(node.text)}`;
            case 'set': return (node.add ?? null) !== null ? `Add ${bv(node.add)} to ‹${escape(node.var)}›` : `Set ‹${escape(node.var)}› to ${bv(node.value)}`;
            case 'log': return `Write in the script's log: ${quote(node.text)}`;
            case 'end': return 'Finishing';
            default: return b(words(node.type ?? 'step'));
        }
    };
    // A step and the lists it holds, as list items.
    const step = (node, depth = 0) => {
        if (!node || typeof node !== 'object') return '';
        const nested = (label, list) => Array.isArray(list) && list.length && depth < 7 ? `<div class="auto-branch">${label ? `<span class="auto-branch-label">${label}</span>` : ''}<ol class="auto-steps">${list.map(item => step(item, depth + 1)).join('')}</ol></div>` : '';
        let inner = '';
        if (node.type === 'if') inner = nested('Then', node.then) + nested('Otherwise', node.else);
        else if (node.type === 'repeat') inner = nested('', node.body);
        else if (node.type === 'parallel') inner = (node.branches ?? []).map((branch, index) => nested(`Track ${index + 1}`, branch)).join('');
        const skip = node.on_fail === 'skip' ? ' <span class="auto-dim" title="If this step fails, the script goes on">(may be skipped)</span>' : '';
        return `<li><span class="auto-step-text">${sentence(node)}${skip}</span>${inner}</li>`;
    };

    const DIARY = {npc: "an NPC's own", narrator: "the narrator's", player: 'yours'};
    // What starts a trigger, as the first half of its sentence.
    const when = (event, f) => {
        f = f && typeof f === 'object' ? f : {};
        switch (event) {
            case 'enter': return f.place_type ? `When you enter any ${b(placeType(f.place_type))}` : `When you enter ${bv(f.place ?? 'a place')}`;
            case 'time': return `Every day at ${b(new Date(2000, 0, 1, f.hour ?? 0, f.minute ?? 0).toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'}))}`;
            case 'combat_start': return 'When you get into a fight';
            case 'combat_end': return 'When your fight ends';
            case 'sees': return `When ${bv(f.npc ?? 'an NPC')} sees you`;
            case 'dialogue': return `When you say something with ${b(`“${f.text ?? ''}”`)} in it`;
            case 'memory': return `When ${f.npc ? bv(f.npc) : 'any NPC'} makes a new memory`;
            case 'diary': return `When ${isPlayer(f.npc) ? 'your diary gets an entry' : `${f.npc ? bv(f.npc) : 'anyone'} writes in a diary`}${f.source ? ` (${escape(DIARY[f.source] ?? f.source)})` : ''}`;
            case 'relationship': return `When ${f.npc ? `${bv(f.npc)}'s` : "an NPC's"} feelings toward someone ${f.direction === 'up' ? 'improve' : f.direction === 'down' ? 'worsen' : 'change'}`;
            case 'script_finished': return `When ${f.script ? `the script ${bv(f.script)}` : 'another script'} ${ENDS[f.status] ?? 'ends'}`;
            case 'event': {
                const type = String(f.type ?? '');
                const plugin = type.match(/^plugin\.([^.]+)\.(.+)$/);
                const where = Object.entries(f.where && typeof f.where === 'object' ? f.where : {}).map(([key, item]) => `${escape(words(key))} is ${bv(item)}`);
                return `${plugin ? `When plugin ${b(plugin[1])} reports ${b(words(plugin[2]))}` : `When a ${b(words(type) || 'game')} event happens`}${where.length ? ` where ${where.join(' and ')}` : ''}${f.actor ? ` involving ${bv(f.actor)}` : ''}`;
            }
            default: return `When ${b(words(event) || 'something')} happens`;
        }
    };
    // A sentence's text without its markup: the arrow drops out, so it reads as words.
    const plain = html => {
        const holder = document.createElement('template');
        holder.innerHTML = html;
        holder.content.querySelectorAll('.auto-arrow').forEach(node => node.remove());
        return holder.content.textContent.replace(/\s+/g, ' ').replace(/ ,/g, ',').trim();
    };

    // Who a text box names: an NPC's name, "player", a role in words, or {{name}} for a parameter or variable. params lists the
    // script's parameter names; the way back gives the text for a value, or null when the box cannot show it.
    const token = text => text.match(/^\{\{\s*([A-Za-z_]\w{0,31})\s*\}\}$/)?.[1].toLowerCase();
    const reference = (name, params) => params.includes(name) ? {param: name} : {var: name};
    const who = (text, params = []) => {
        const value = text.trim(), name = token(value);
        if (name) return reference(name, params);
        const role = Object.keys(ROLES).find(key => ROLES[key].toLowerCase() === value.toLowerCase());
        return role ? {role} : isPlayer(value) || /^(you|me)$/i.test(value) ? 'player' : value;
    };
    const whoText = value => {
        if (value === undefined || value === null) return '';
        if (typeof value !== 'object') return String(value);
        const [key, ...more] = Object.keys(value);
        if (more.length) return null;
        return key === 'actor' ? whoText(value.actor) : key === 'ref' ? 'player' : key === 'role' ? ROLES[value.role] ?? null
            : key === 'param' || key === 'var' ? `{{${value[key]}}}` : null;
    };

    SynthUi.automationWords = Object.freeze({FACTS, PARAM_TYPES, ROLES, ENDS, OPS, b, bv, words, placeType, clip, isPlayer, val, sentence, step, when, plain, token, reference, who, whoText});
})();
