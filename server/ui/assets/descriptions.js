/**
 * Descriptions (templates/descriptions.twig): supplied item descriptions (item-description, read-only) and yours
 * (item-description-custom) merged by base ID and plugin, yours first, through SynthUi.library.
 *
 * A base ID in a FormID form (XX000001, FEXXX801 or eight hex digits) is stored in upper case, as the classic page does.
 * A plugin is required: the edit API names a record by its key segments, so a stored row with an empty plugin is shown
 * read-only here. Delete removes yours and offers Undo. An automatic description (origin auto) shows an Auto pill; Edit saves
 * it as yours and Delete removes it (library/items/auto-delete), and it is not written again.
 */
SynthUi.page('descriptions', ctx => {
    'use strict';
    const {h} = ctx;
    const CUSTOM = '/item-description-custom';
    const FIELDS = [
        {name: 'baseid', label: 'Base ID', required: true, maxlength: 128, help: 'The FormID of the base object, such as 00004822 or XX000001.'},
        {name: 'plugin', label: 'Plugin', required: true, maxlength: 255, help: 'The file that defines it, such as Fallout4.esm.'},
        {name: 'name', label: 'Name', maxlength: 255},
        {name: 'description', label: 'Description', kind: 'textarea', rows: 6},
    ];
    const key = item => item.baseid + '\u0000' + item.plugin;
    const normalizeId = id => (/^(XX[0-9A-Fa-f]{6}|FEXXX[0-9A-Fa-f]{3}|[0-9A-Fa-f]{8})$/.test(id) ? id.toUpperCase() : id);
    const pick = item => ({baseid: item.baseid, plugin: item.plugin, name: item.name ?? '', description: item.description ?? ''});

    const library = SynthUi.library.mount(ctx, {
        collection: CUSTOM, keys: ['baseid', 'plugin'],
        noun: 'descriptions',
        stockLabel: 'Supplied',
        stockHint: 'Read-only descriptions from stock, game text or pictures, and automatic ones.',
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
            {label: 'Base ID', class: 'library-small synth-mono', cell: row => row.item.baseid},
            {label: 'Plugin', class: 'library-small', cell: row => row.item.plugin || '—'},
            {label: 'Name', class: 'library-key', cell: row => row.item.name || '—'},
            {label: 'Description', class: 'library-text', cell: row => h('span', {class: 'library-clamp', text: row.item.description || ''})},
            {label: 'Origin', class: 'library-small', cell: row => (row.item.origin === 'auto'
                ? h('span', {class: 'synth-pill', title: 'Written automatically from the game\'s item text', text: 'Auto'}) : row.item.origin)},
        ],
        actions: row => {
            const locked = [row.item.baseid, row.item.plugin].some(part => !part || /[\x00-\x1f\x7f]/.test(part) || new TextEncoder().encode(part).length > 512)
                ? 'This item key is read-only here.' : '';
            if (row.source === 'stock' && row.item.origin === 'auto') {
                return [{label: 'Edit', disabled: Boolean(locked), title: locked || 'Save this description as yours', run: () => save('Edit ' + (row.item.name || row.item.baseid), row.item, true)},
                    {label: 'Delete', danger: true, disabled: Boolean(locked), title: locked, run: () => removeAuto(row)}];
            }
            if (row.source === 'stock') {
                return [{label: 'Edit copy', disabled: Boolean(locked), title: locked || 'Save your own description of this item', run: () => save('Edit a copy of ' + (row.item.name || row.item.baseid), row.item, true)}];
            }
            return [{label: 'Edit', disabled: Boolean(locked), title: locked, run: () => save('Edit ' + (row.item.name || row.item.baseid), row.item, false)},
                {label: 'Delete', danger: true, disabled: Boolean(locked), title: locked, run: () => remove(row)}];
        },
    });

    // existing: the row being edited; copy: it is a supplied row, so the save creates yours under the same key.
    const save = (title, existing, copy) => {
        const fields = FIELDS.map(field => (existing && (field.name === 'baseid' || field.name === 'plugin') ? {...field, readonly: true} : field));
        return library.authored(title, fields, existing ? pick(existing) : {}, values => {
            const record = existing ? {...values, baseid: existing.baseid, plugin: existing.plugin}
                : {...values, baseid: normalizeId(values.baseid)};
            const label = record.name || record.baseid;
            return {record, editing: copy ? null : existing,
                done: copy ? 'Your description of ' + label + ' saved.' : label + (existing ? ' saved.' : ' added.')};
        });
    };

    const remove = async row => {
        const label = row.item.name || row.item.baseid;
        if (!window.confirm('Delete your description of ' + label + '?' + (row.replaces ? ' The supplied description shows again.' : ''))) return;
        const {baseid, plugin, name, description} = row.item;
        const snapshot = {baseid, plugin, name, description};
        await library.removeAuthored(row.item, snapshot, label);
    };

    // An automatic description is not an edit API record: delete it through the library route.
    const removeAuto = row => {
        const label = row.item.name || row.item.baseid;
        if (!window.confirm('Delete the automatic description of ' + label + '? It is not written again.')) return;
        return library.write(() => ctx.api.json(ctx.url.root('/library/items/auto-delete'), {method: 'POST', purpose: ctx.api.EDIT,
            body: {plugin: row.item.plugin, baseid: row.item.baseid, csrf_token: ctx.root.dataset.csrf || ''}, signal: ctx.signal}),
            'Automatic description of ' + label + ' deleted.');
    };

    ctx.root.querySelector('[data-library-add]').addEventListener('click', () => save('Add a description', null, false));
    return () => library.dispose();
});
