/**
 * NPC Biographies (templates/biographies.twig): stock templates (npc-biography-template, read-only) and yours
 * (npc-biography-template-custom) merged by NPC name, yours first, through SynthUi.library.
 *
 * Names are stored in lower case, as the classic page does, and Relationships must be a JSON object seed (or empty).
 * Edit copy on a stock row creates your template under the same name; Delete removes yours (the stock one shows again)
 * and offers Undo, which stores the deleted template again.
 */
SynthUi.page('biographies', ctx => {
    'use strict';
    const {h, api, signal, url} = ctx;
    const CUSTOM = '/npc-biography-template-custom';
    const FIELDS = [
        {name: 'npc_name', label: 'NPC name', required: true, maxlength: 128, help: 'Stored in lower case; the template applies to new NPCs with this name.'},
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
    const pick = item => Object.fromEntries(NAMES.map(name => [name, item[name] ?? '']));
    const path = name => url.edit(CUSTOM + '/' + encodeURIComponent(name));

    // Empty text is stored as null and the name in lower case, as the classic page does; Relationships is checked.
    const toRecord = values => {
        const record = Object.fromEntries(NAMES.map(name => [name, values[name] === '' ? null : values[name]]));
        record.npc_name = values.npc_name.toLowerCase();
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
        noun: 'biographies',
        sources: ['stock', 'custom'],
        load: async ({listAll}) => {
            const [stock, custom] = await Promise.all([listAll('/npc-biography-template'), listAll(CUSTOM)]);
            const stockNames = new Set(stock.map(item => item.npc_name));
            const customNames = new Set(custom.map(item => item.npc_name));
            return [
                ...custom.map(item => ({source: 'custom', replaces: stockNames.has(item.npc_name), item})),
                ...stock.filter(item => !customNames.has(item.npc_name)).map(item => ({source: 'stock', replaces: false, item})),
            ].map(row => ({...row, id: row.item.npc_name, name: row.item.npc_name,
                text: [row.item.npc_name, row.item.core, row.item.worldknowledge_tags, row.item.occupation].join(' ')}))
                .sort((a, b) => a.name.localeCompare(b.name));
        },
        columns: [
            {label: 'Name', class: 'library-key', cell: row => row.item.npc_name},
            {label: 'Summary bio', class: 'library-text', cell: row => h('span', {class: 'library-clamp', text: row.item.core || ''})},
            {label: 'Voice', class: 'library-small', cell: row => [row.item.voiceid, row.item.gender, row.item.race].filter(Boolean).join(' · ') || '—'},
            {label: 'Knowledge tags', class: 'library-small', cell: row => row.item.worldknowledge_tags || '—'},
        ],
        actions: row => (row.source === 'stock'
            ? [{label: 'Edit copy', title: 'Save your own copy of this stock template', run: () => save('Edit a copy of ' + row.item.npc_name, row.item, true)}]
            : [{label: 'Edit', run: () => save('Edit ' + row.item.npc_name, row.item, false)},
                {label: 'Delete', danger: true, run: () => remove(row)}]),
    });

    // existing: the row being edited; copy: it is a stock row, so the save creates yours under the same name.
    const save = async (title, existing, copy) => {
        const fields = FIELDS.map(field => (field.name === 'npc_name' && existing ? {...field, readonly: true} : field));
        let values = await library.edit(title, fields, existing ? pick(existing) : {});
        let record = values && toRecord(values);
        while (values && !record) {
            ctx.toast('Relationships must be a JSON object, such as {"preston garvey": "trusted ally"}, or empty.', {kind: 'error'});
            values = await library.edit(title, fields, values);
            record = values && toRecord(values);
        }
        if (!record) return;
        const name = record.npc_name;
        if (existing && !copy) {
            delete record.npc_name;
            await library.write(() => api.json(path(name), {method: 'PATCH', body: record, purpose: api.EDIT, signal}), name + ' saved.');
        } else {
            await library.write(() => api.json(url.edit(CUSTOM), {method: 'POST', body: record, purpose: api.EDIT, signal}),
                copy ? 'Your copy of ' + name + ' now replaces the stock template.' : name + ' added.');
        }
    };

    const remove = async row => {
        const name = row.item.npc_name;
        if (!window.confirm('Delete your template ' + name + '?' + (row.replaces ? ' The stock template shows again.' : ''))) return;
        const snapshot = pick(row.item);
        const done = await library.write(() => api.json(path(name), {method: 'DELETE', purpose: api.EDIT, signal}), name + ' deleted.');
        if (done) {
            library.offerUndo('Deleted ' + name + '.', () => api.json(url.edit(CUSTOM), {method: 'POST', body: snapshot, purpose: api.EDIT, signal}));
        }
    };

    ctx.root.querySelector('[data-library-add]').addEventListener('click', () => save('Add a biography template', null, false));
    return () => library.dispose();
});
