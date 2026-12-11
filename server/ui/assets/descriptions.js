/**
 * Descriptions (templates/descriptions.twig): stock item descriptions (item-description, read-only) and yours
 * (item-description-custom) merged by base ID and plugin, yours first, through SynthUi.library.
 *
 * A base ID in a FormID form (XX000001, FEXXX801 or eight hex digits) is stored in upper case, as the classic page does.
 * A plugin is required: the edit API names a record by its key segments, so a stored row with an empty plugin is shown
 * read-only here (the classic page still edits it). Delete removes yours and offers Undo.
 */
SynthUi.page('descriptions', ctx => {
    'use strict';
    const {h, api, signal, url} = ctx;
    const CUSTOM = '/item-description-custom';
    const FIELDS = [
        {name: 'baseid', label: 'Base ID', required: true, maxlength: 128, help: 'The FormID of the base object, such as 00004822 or XX000001.'},
        {name: 'plugin', label: 'Plugin', required: true, maxlength: 255, help: 'The file that defines it, such as Fallout4.esm.'},
        {name: 'name', label: 'Name', maxlength: 255},
        {name: 'description', label: 'Description', kind: 'textarea', rows: 6},
    ];
    const key = item => item.baseid + '\u0000' + item.plugin;
    const path = item => url.edit(CUSTOM + '/' + encodeURIComponent(item.baseid) + '/' + encodeURIComponent(item.plugin));
    const normalizeId = id => (/^(XX[0-9A-Fa-f]{6}|FEXXX[0-9A-Fa-f]{3}|[0-9A-Fa-f]{8})$/.test(id) ? id.toUpperCase() : id);
    const pick = item => ({baseid: item.baseid, plugin: item.plugin, name: item.name ?? '', description: item.description ?? ''});

    const library = SynthUi.library.mount(ctx, {
        noun: 'descriptions',
        sources: ['stock', 'custom'],
        load: async ({listAll}) => {
            const [stock, custom] = await Promise.all([listAll('/item-description'), listAll(CUSTOM)]);
            const stockKeys = new Set(stock.map(key));
            const customKeys = new Set(custom.map(key));
            return [
                ...custom.map(item => ({source: 'custom', replaces: stockKeys.has(key(item)), item})),
                ...stock.filter(item => !customKeys.has(key(item))).map(item => ({source: 'stock', replaces: false, item})),
            ].map(row => ({...row, id: key(row.item), name: row.item.name || row.item.baseid,
                text: [row.item.baseid, row.item.plugin, row.item.name, row.item.description].join(' ')}))
                .sort((a, b) => a.name.localeCompare(b.name) || a.id.localeCompare(b.id));
        },
        columns: [
            {label: 'Name', class: 'library-key', cell: row => row.item.name || '—'},
            {label: 'Base ID', class: 'library-small synth-mono', cell: row => row.item.baseid},
            {label: 'Plugin', class: 'library-small', cell: row => row.item.plugin || '—'},
            {label: 'Description', class: 'library-text', cell: row => h('span', {class: 'library-clamp', text: row.item.description || ''})},
        ],
        actions: row => {
            if (row.source === 'stock') {
                return [{label: 'Edit copy', title: 'Save your own description of this item', run: () => save('Edit a copy of ' + (row.item.name || row.item.baseid), row.item, true)}];
            }
            const locked = row.item.plugin === '' ? 'A description without a plugin is edited on the classic page.' : '';
            return [{label: 'Edit', disabled: Boolean(locked), title: locked, run: () => save('Edit ' + (row.item.name || row.item.baseid), row.item, false)},
                {label: 'Delete', danger: true, disabled: Boolean(locked), title: locked, run: () => remove(row)}];
        },
    });

    // existing: the row being edited; copy: it is a stock row, so the save creates yours under the same key.
    const save = async (title, existing, copy) => {
        const fields = FIELDS.map(field => (existing && (field.name === 'baseid' || field.name === 'plugin') ? {...field, readonly: true} : field));
        const values = await library.edit(title, fields, existing ? pick(existing) : {});
        if (!values) return;
        const label = values.name || values.baseid;
        if (existing && !copy) {
            await library.write(() => api.json(path(existing), {method: 'PATCH', body: {name: values.name, description: values.description}, purpose: api.EDIT, signal}), label + ' saved.');
            return;
        }
        const record = {...values, baseid: normalizeId(values.baseid)};
        await library.write(() => api.json(url.edit(CUSTOM), {method: 'POST', body: record, purpose: api.EDIT, signal}),
            copy ? 'Your description of ' + label + ' now replaces the stock one.' : label + ' added.');
    };

    const remove = async row => {
        const label = row.item.name || row.item.baseid;
        if (!window.confirm('Delete your description of ' + label + '?' + (row.replaces ? ' The stock description shows again.' : ''))) return;
        const snapshot = pick(row.item);
        const done = await library.write(() => api.json(path(row.item), {method: 'DELETE', purpose: api.EDIT, signal}), label + ' deleted.');
        if (done) {
            library.offerUndo('Deleted ' + label + '.', () => api.json(url.edit(CUSTOM), {method: 'POST', body: snapshot, purpose: api.EDIT, signal}));
        }
    };

    ctx.root.querySelector('[data-library-add]').addEventListener('click', () => save('Add a description', null, false));
    return () => library.dispose();
});
