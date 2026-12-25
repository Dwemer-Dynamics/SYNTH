/**
 * NPC Biographies (templates/biographies.twig): stock templates (npc-biography-template, read-only) and yours
 * (npc-biography-template-custom) merged by NPC name, yours first, through SynthUi.library.
 *
 * New names use lower case unless matching a stock name, and Sentiments must be a valid synth-sentiment-seed-1 JSON
 * document (or empty). Edit copy on a stock row creates your template under the same name; Delete removes yours (the
 * stock one shows again) and offers Undo; it stays in Recently Deleted until it is restored. Templates typed or copied
 * here are Manual, uploaded ones Custom.
 */
SynthUi.page('biographies', ctx => {
    'use strict';
    const {h} = ctx;
    const CUSTOM = '/npc-biography-template-custom';
    const SEED_FORMAT = 'synth-sentiment-seed-1';
    const SEED_KINDS = new Set(['npc']);
    const SEED_SOURCES = new Set(['Context', 'History']);
    const SEED_TEXTS = ['relation', 'note', 'best', 'worst'];
    const SEED_KEYS = new Set(['kind', 'vector', 'evidence', ...SEED_TEXTS]);
    const DIMENSIONS = [
        'Love', 'Affection', 'Desire', 'Trust', 'Respect', 'Gratitude', 'Loyalty', 'Protectiveness', 'Admiration',
        'Submission', 'Rivalry', 'Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy',
    ];
    const FIELDS = [
        {name: 'npc_name', label: 'NPC name', required: true, maxlength: 128, help: 'Uses stock spelling or lower case; the template applies to new NPCs with this name.'},
        {name: 'worldknowledge_tags', label: 'World Knowledge tags', help: 'Comma-separated knowledge classes, such as minutemen,diamond_city.'},
        {name: 'core', label: 'Summary bio', kind: 'textarea', required: true},
        {name: 'npc_static_bio', label: 'Background', kind: 'textarea'},
        {name: 'personality', label: 'Personality', kind: 'textarea'},
        {name: 'appearance', label: 'Appearance', kind: 'textarea'},
        {name: 'sentiments', label: 'Sentiments', kind: 'textarea', help: 'Starting feelings toward other NPCs, as synth-sentiment-seed-1 JSON (or empty). Stored with the NPC; in each save they start its feelings toward those NPCs. Learning between NPCs comes later.'},
        {name: 'occupation', label: 'Occupation', kind: 'textarea', rows: 2},
        {name: 'skills', label: 'Skills', kind: 'textarea', rows: 2},
        {name: 'speechstyle', label: 'Speech style', kind: 'textarea', rows: 2},
        {name: 'goals', label: 'Goals', kind: 'textarea', rows: 2},
        {name: 'voiceid', label: 'Voice ID'},
        {name: 'gender', label: 'Gender'},
        {name: 'race', label: 'Race'},
        {name: 'refid', label: 'Ref ID'},
    ];
    const NAMES = FIELDS.map(field => field.name);
    // The profile fields the Details column counts.
    const PROFILE = ['npc_static_bio', 'personality', 'appearance', 'sentiments', 'occupation', 'skills', 'speechstyle', 'goals'];
    const isPlainObject = value => Boolean(value) && typeof value === 'object' && !Array.isArray(value);
    const validateSeed = seed => {
        if (!isPlainObject(seed)) return 'Sentiments must be a ' + SEED_FORMAT + ' JSON object.';
        const topKeys = Object.keys(seed);
        if (topKeys.length !== 2 || !Object.hasOwn(seed, 'format') || !Object.hasOwn(seed, 'targets') || seed.format !== SEED_FORMAT) {
            return 'Sentiments must have format "' + SEED_FORMAT + '" and an object of targets.';
        }
        if (!isPlainObject(seed.targets)) return 'Sentiments targets must be a JSON object, not a list.';
        for (const [name, target] of Object.entries(seed.targets)) {
            const trimmed = name.trim();
            if (!trimmed || [...name].length > 128 || trimmed.toLowerCase() === 'player') {
                return 'Each sentiment target needs a name of at most 128 characters, never the player.';
            }
            if (!isPlainObject(target) || Object.keys(target).some(key => !SEED_KEYS.has(key))
                || !SEED_KINDS.has(target.kind) || !isPlainObject(target.vector) || !Array.isArray(target.evidence)) {
                return 'Sentiment target "' + name + '" needs kind "npc", a 17-feeling vector object and an evidence list.';
            }
            const vecKeys = Object.keys(target.vector);
            if (vecKeys.length !== DIMENSIONS.length || DIMENSIONS.some(dim => {
                const score = target.vector[dim];
                return !Number.isInteger(score) || score < 0 || score > 100;
            })) {
                return 'Sentiment target "' + name + '" vector needs integer scores 0..100 for all 17 feelings.';
            }
            for (const item of target.evidence) {
                if (!isPlainObject(item) || !SEED_SOURCES.has(item.source)) {
                    return 'Sentiment target "' + name + '" evidence must use a Context or History source.';
                }
            }
            for (const key of SEED_TEXTS) {
                if (Object.hasOwn(target, key) && (typeof target[key] !== 'string' || [...target[key]].length > 2000)) {
                    return 'Sentiment target "' + name + '" has an invalid ' + key + ' field.';
                }
            }
        }
        return null;
    };
    const hasSeedTargets = value => {
        let data = value;
        if (typeof data === 'string') {
            if (!data.trim()) return false;
            try { data = JSON.parse(data); } catch { return false; }
        }
        return isPlainObject(data) && isPlainObject(data.targets) && Object.keys(data.targets).length > 0;
    };
    const pick = item => {
        const record = Object.fromEntries(NAMES.map(name => [name, item[name]]));
        if (record.sentiments && typeof record.sentiments === 'object') {
            record.sentiments = JSON.stringify(record.sentiments, null, 2);
        }
        return record;
    };
    const nameRow = item => ({id: item.npc_name, name: item.npc_name,
        text: [item.npc_name, item.core, item.worldknowledge_tags, item.occupation].join(' ')});
    // Empty text is stored as null and the name in lower case; Sentiments is parsed and checked as synth-sentiment-seed-1.
    const toRecord = values => {
        const record = Object.fromEntries(NAMES.map(name => [name, values[name] === '' ? null : values[name]]));
        record.npc_name = values.npc_name;
        record.worldknowledge_tags = values.worldknowledge_tags;
        if (record.sentiments !== null) {
            let seed = null;
            try { seed = JSON.parse(record.sentiments); } catch { return {error: 'Sentiments must be valid JSON or empty.'}; }
            const err = validateSeed(seed);
            if (err) return {error: err};
            record.sentiments = seed;
        }
        return {record};
    };

    const library = SynthUi.library.mount(ctx, {
        collection: CUSTOM, keys: ['npc_name'],
        noun: 'biographies',
        sources: ['stock', 'custom', 'manual'],
        load: async ({listAll}) => {
            const [stock, custom] = await Promise.all([listAll('/npc-biography-template'), listAll(CUSTOM)]);
            // The combined database view replaces stock only on an exact spelling match.
            const exactStock = new Set(stock.map(item => item.npc_name));
            const stockNames = new Set(stock.map(item => item.biography_alias?.trim()).filter(Boolean));
            const customNames = new Set(custom.map(item => item.npc_name));
            return [
                ...custom.map(item => ({source: item.origin === 'manual' ? 'manual' : 'custom', replaces: exactStock.has(item.npc_name),
                    alias: !exactStock.has(item.npc_name) && stockNames.has(item.biography_alias?.trim()), item})),
                ...stock.filter(item => !customNames.has(item.npc_name)).map(item => ({source: 'stock', replaces: false, item})),
            ].map(row => ({...row, ...nameRow(row.item)}))
                .sort((a, b) => a.name.localeCompare(b.name));
        },
        removed: item => ({...nameRow(item), deleted: true}),
        columns: [
            {label: 'Name', class: 'library-name', cell: row => row.item.npc_name + (row.alias ? ' (different stock spelling)' : '')},
            {label: 'Summary', class: 'library-text', cell: row => h('span', {class: 'library-clamp', text: row.item.core || ''})},
            // Details box: how many of the eight profile fields are filled, opening the template.
            {label: 'Details', class: 'library-small', cell: row => {
                if (row.deleted) return '—';
                const filled = PROFILE.filter(name => (name === 'sentiments'
                    ? hasSeedTargets(row.item[name])
                    : String(row.item[name] ?? '').trim() !== '')).length;
                const button = h('button', {type: 'button', class: 'bio-details', 'aria-label': 'View biography of ' + row.item.npc_name},
                    h('span', {text: filled + ' of ' + PROFILE.length + ' fields completed'}), h('small', {text: 'View'}));
                button.addEventListener('click', () => (row.source === 'stock'
                    ? save('Edit a copy of ' + row.item.npc_name, row.item, true) : save('Edit ' + row.item.npc_name, row.item, false)));
                return button;
            }},
            {label: 'World Knowledge Tags', class: 'library-small', cell: row => {
                const tags = String(row.item.worldknowledge_tags || '').split(',').map(tag => tag.trim()).filter(Boolean);
                return tags.length ? h('span', {class: 'library-chips'}, tags.map(tag => h('span', {class: 'library-chip', text: tag}))) : '—';
            }},
        ],
        actions: row => (row.source === 'stock'
            ? [{label: 'Edit Copy', title: 'Save your own copy of this stock template', run: () => save('Edit a copy of ' + row.item.npc_name, row.item, true)}]
            : [{label: 'Edit', run: () => save('Edit ' + row.item.npc_name, row.item, false)},
                {label: 'Delete', danger: true, run: () => remove(row)}]),
    });

    // existing: the row being edited; copy: it is a stock row, so the save creates yours under the same name.
    const save = (title, existing, copy) => {
        const fields = FIELDS.map(field => (field.name === 'npc_name' && existing ? {...field, readonly: true} : field));
        return library.authored(title, fields, existing ? pick(existing) : {}, values => {
            const parsed = toRecord(values);
            if (parsed.error) return {field: 'sentiments', error: parsed.error};
            const record = parsed.record;
            if (existing && !copy) record.npc_name = existing.npc_name;
            const name = record.npc_name;
            return {record, editing: copy ? null : existing,
                done: copy ? 'Your copy of ' + name + ' now replaces the stock template.' : name + (existing ? ' saved.' : ' added.')};
        });
    };

    const remove = async row => {
        const name = row.item.npc_name;
        if (!window.confirm('Delete your template ' + name + '? It moves to Recently Deleted.' + (row.replaces ? ' The stock template shows again.' : ''))) return;
        await library.removeAuthored(row.item, name);
    };

    ctx.root.querySelector('[data-library-add]').addEventListener('click', () => save('Add a biography template', null, false));
    return () => library.dispose();
});
