/**
 * NPC Biographies (templates/biographies.twig): stock templates (npc-biography-template, read-only) and yours
 * (npc-biography-template-custom) merged by NPC name, yours first, through SynthUi.library.
 *
 * New names use lower case unless matching a stock name, and Relationships must be a JSON object seed (or empty).
 * Edit copy on a stock row creates your template under the same name; Delete removes yours (the stock one shows again)
 * and offers Undo, which stores the deleted template again.
 */
SynthUi.page('biographies', ctx => {
    'use strict';
    const {h} = ctx;
    const CUSTOM = '/npc-biography-template-custom';
    const FIELDS = [
        {name: 'npc_name', label: 'NPC name', required: true, maxlength: 128, help: 'Uses stock spelling or lower case; the template applies to new NPCs with this name.'},
        {name: 'worldknowledge_tags', label: 'World Knowledge tags', help: 'Comma-separated knowledge classes, such as minutemen,diamond_city.'},
        {name: 'core', label: 'Summary bio', kind: 'textarea', required: true},
        {name: 'npc_static_bio', label: 'Background', kind: 'textarea'},
        {name: 'personality', label: 'Personality', kind: 'textarea'},
        {name: 'appearance', label: 'Appearance', kind: 'textarea'},
        {name: 'relationships', label: 'Relationships', kind: 'textarea', help: 'A JSON object of seed notes per target, or empty. It does not create relationships.'},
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
    // The profile fields CHIM's Details column counts.
    const PROFILE = ['npc_static_bio', 'personality', 'appearance', 'relationships', 'occupation', 'skills', 'speechstyle', 'goals'];
    // Older CSV imports encoded an empty Relationships object as an empty array.
    const pick = item => {
        const record = Object.fromEntries(NAMES.map(name => [name, item[name]]));
        if (/^\s*\[\s*\]\s*$/.test(record.relationships)) record.relationships = '{}';
        return record;
    };
    let stockNames = new Map();
    const ambiguous = new Set();
    // Empty text is stored as null and the name in lower case, as the classic page does; Relationships is checked.
    const toRecord = values => {
        const record = Object.fromEntries(NAMES.map(name => [name, values[name] === '' ? null : values[name]]));
        record.npc_name = values.npc_name;
        record.worldknowledge_tags = values.worldknowledge_tags;
        if (record.relationships !== null) {
            let seed = null;
            try { seed = JSON.parse(record.relationships); } catch { seed = null; }
            if (!seed || typeof seed !== 'object' || Array.isArray(seed)) return null;
            record.relationships = JSON.stringify(seed);
        }
        return record;
    };

    const library = SynthUi.library.mount(ctx, {
        collection: CUSTOM, keys: ['npc_name'],
        noun: 'biographies',
        sources: ['stock', 'custom', 'manual'],
        load: async ({listAll}) => {
            const [stock, custom] = await Promise.all([listAll('/npc-biography-template'), listAll(CUSTOM)]);
            // The combined database view replaces stock only on an exact spelling match.
            stockNames = new Map();
            ambiguous.clear();
            const exactStock = new Set(stock.map(item => item.npc_name));
            for (const {npc_name: name, biography_alias} of stock) {
                const key = biography_alias?.trim();
                if (!key) continue;
                if (stockNames.has(key)) ambiguous.add(key);
                stockNames.set(key, name);
            }
            const customNames = new Set(custom.map(item => item.npc_name));
            return [
                ...custom.map(item => ({source: 'custom', replaces: exactStock.has(item.npc_name),
                    alias: !exactStock.has(item.npc_name) && stockNames.has(item.biography_alias?.trim()), item})),
                ...stock.filter(item => !customNames.has(item.npc_name)).map(item => ({source: 'stock', replaces: false, item})),
            ].map(row => ({...row, id: row.item.npc_name, name: row.item.npc_name,
                text: [row.item.npc_name, row.item.core, row.item.worldknowledge_tags, row.item.occupation].join(' ')}))
                .sort((a, b) => a.name.localeCompare(b.name));
        },
        columns: [
            {label: 'Name', class: 'library-name', cell: row => row.item.npc_name + (row.alias ? ' (different stock spelling)' : '')},
            {label: 'Summary', class: 'library-text', cell: row => h('span', {class: 'library-clamp', text: row.item.core || ''})},
            // CHIM's Details box: how many of the eight profile fields are filled, opening the template.
            {label: 'Details', class: 'library-small', cell: row => {
                const filled = PROFILE.filter(name => String(row.item[name] ?? '').trim() !== '').length;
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
            const record = toRecord(values);
            if (!record) return {field: 'relationships', error: 'Relationships must be a JSON object or empty.'};
            if (existing && !copy) record.npc_name = existing.npc_name;
            const name = record.npc_name;
            return {record, editing: copy ? null : existing,
                done: copy ? 'Your copy of ' + name + ' now replaces the stock template.' : name + (existing ? ' saved.' : ' added.')};
        });
    };

    const remove = async row => {
        const name = row.item.npc_name;
        const snapshot = pick(row.item);
        if (snapshot.relationships?.trim() === '') snapshot.relationships = null;
        const key = row.item.biography_alias?.trim();
        const target = stockNames.get(key) ?? name;
        if (!target.trim() || /[\x00-\x1f\x7f]/.test(target) || new Blob([target]).size > 512
            || !snapshot.core?.trim() || !key || ambiguous.has(key) || !toRecord(snapshot)) {
            ctx.toast('Cannot safely undo this deletion. Check the summary, relationships and name first.', {kind: 'error'});
            return;
        }
        const detail = row.alias ? ' Undo will use the stock spelling and replace that template.'
            : row.replaces ? ' The stock template shows again.' : '';
        if (!window.confirm('Delete your template ' + name + '?' + detail)) return;
        await library.removeAuthored(row.item, snapshot, name);
    };

    ctx.root.querySelector('[data-library-add]').addEventListener('click', () => save('Add a biography template', null, false));
    return () => library.dispose();
});
