/**
 * World Knowledge (templates/worldknowledge.twig): every article of core_worldknowledge_article, read through the edit
 * API entity worldknowledge-article and shown as the runtime sees it (synth.worldknowledge_effective): per canonical
 * topic, your active article wins over the stock one. Your inactive articles are listed under Removed.
 *
 * Writes go through /api/v1/edit/worldknowledge-library (WorldKnowledgeLibrary): save (a new article, an edit of yours,
 * or Edit copy of a stock article, which the server keeps under the stock topic), remove (recoverable; offers Undo) and
 * recover. Delete for good is the generic DELETE of a removed article. The server normalises the topic, drops aliases
 * another article owns (reported here) and refuses a knowledge class used in both levels.
 */
SynthUi.page('worldknowledge', ctx => {
    'use strict';
    const {h, api, signal, url} = ctx;
    const LIBRARY = url.edit('/worldknowledge-library');
    const FIELDS = [
        {name: 'topic', label: 'Topic', required: true, maxlength: 128, help: 'Stored as lower case with underscores, such as diamond_city.'},
        {name: 'aliases', label: 'Aliases', help: 'Other names, comma-separated. An alias another article owns is skipped.'},
        {name: 'category', label: 'Category'},
        {name: 'tags', label: 'Tags', help: 'Comma-separated search tags.'},
        {name: 'topic_desc_basic', label: 'Basic description', kind: 'textarea', rows: 6, help: 'What most people know. At least one description is required.'},
        {name: 'knowledge_class_basic', label: 'Who knows the basic level', help: 'Knowledge classes, comma-separated; !class excludes one; empty is everyone.'},
        {name: 'topic_desc', label: 'Advanced description', kind: 'textarea', rows: 6},
        {name: 'knowledge_class', label: 'Who knows the advanced level', help: 'Same form as the basic level; a class belongs to one level only.'},
    ];
    const truthy = value => value === true || value === 't' || value === 'true' || value === 1;
    const pick = item => Object.fromEntries(FIELDS.map(field => [field.name, item[field.name] ?? '']));

    // A knowledge-class list as chips: "except x" for a denied class, Everyone for an empty list.
    const access = rule => {
        const classes = String(rule || '').split(',').map(part => part.trim()).filter(Boolean);
        return h('div', {class: 'library-chips'},
            classes.length ? classes.map(name => (name.startsWith('!')
                ? h('span', {class: 'library-chip is-deny', text: 'except ' + name.slice(1)})
                : h('span', {class: 'library-chip', text: name})))
                : h('span', {class: 'library-chip', text: 'Everyone'}));
    };

    const library = SynthUi.library.mount(ctx, {
        noun: 'articles',
        sources: ['stock', 'custom', 'removed'],
        load: async ({listAll}) => {
            const items = await listAll('/worldknowledge-article');
            const activeCustom = new Set(items.filter(item => item.source_kind === 'custom' && truthy(item.is_active)).map(item => item.canonical_topic));
            const activeStock = new Set(items.filter(item => item.source_kind === 'factory' && truthy(item.is_active)).map(item => item.canonical_topic));
            return items.map(item => {
                const active = truthy(item.is_active);
                if (item.source_kind === 'custom') return {source: active ? 'custom' : 'removed', replaces: active && activeStock.has(item.canonical_topic), item};
                return active && !activeCustom.has(item.canonical_topic) ? {source: 'stock', replaces: false, item} : null;
            }).filter(Boolean).map(row => ({...row, id: String(row.item.entry_id), name: row.item.topic, category: row.item.category,
                text: [row.item.topic, row.item.aliases, row.item.tags, row.item.category, row.item.topic_desc_basic, row.item.topic_desc].join(' ')}))
                .sort((a, b) => a.name.localeCompare(b.name) || a.id.localeCompare(b.id));
        },
        columns: [
            {label: 'Topic', cell: row => row.item.topic},
            {label: 'Aliases', cell: row => row.item.aliases || '—'},
            {label: 'Topic Description (Advanced)', cell: row => row.item.topic_desc || '—'},
            {label: 'Knowledge Class (Advanced)', cell: row => access(row.item.knowledge_class)},
            {label: 'Topic Description (Basic)', cell: row => row.item.topic_desc_basic || '—'},
            {label: 'Knowledge Class (Basic)', cell: row => access(row.item.knowledge_class_basic)},
            {label: 'Tags', cell: row => row.item.tags || '—'},
            {label: 'Category', cell: row => row.item.category || '—'},
        ],
        actions: row => {
            if (row.source === 'stock') {
                return [{label: 'Edit copy', title: 'Save your own article that replaces this stock one', run: () => save('Edit a copy of ' + row.item.topic, row.item, true)}];
            }
            if (row.source === 'custom') {
                return [{label: 'Edit', run: () => save('Edit ' + row.item.topic, row.item, false)},
                    {label: 'Remove', danger: true, title: 'Take it out of use; it can be recovered', run: () => remove(row)}];
            }
            return [{label: 'Recover', run: () => library.write(() => post('/' + row.item.entry_id + '/recover', {}), row.item.topic + ' is back in use.')},
                {label: 'Delete for good', danger: true, run: () => purge(row)}];
        },
    });

    const post = (path, body) => api.json(LIBRARY + path, {method: 'POST', body, purpose: api.EDIT, signal});

    // copy: a stock row, so the server keeps its topic and stores yours beside it.
    const save = async (title, existing, copy) => {
        const fields = FIELDS.map(field => (field.name === 'topic' && copy ? {...field, readonly: true, help: 'Your copy keeps the stock topic.'} : field));
        const message = h('p', {role: 'alert', tabindex: '-1'});
        const layout = box => {
            const [topic, aliases, category, tags, basic, basicClass, advanced, advancedClass] = box.children;
            const section = (legend, ...controls) => h('fieldset', {}, h('legend', {text: legend}), controls);
            const intro = copy ? 'Your copy replaces the stock article. Removing your copy restores the original.'
                : 'Enter basic or advanced text. Use Article details to edit aliases, tags and category.';
            box.replaceChildren(message, h('p', {class: 'knowledge-intro', text: intro}), section('Topic', topic), section('Basic knowledge', basic, basicClass),
                section('Advanced knowledge', advanced, advancedClass),
                h('details', {}, h('summary', {text: 'Article details'}), aliases, tags, category));
        };
        const submit = async values => {
            if (!values.topic || (!values.topic_desc && !values.topic_desc_basic)) {
                message.textContent = 'Enter a topic and at least one description (basic or advanced).';
                message.focus();
                return false;
            }
            const body = existing ? {...values, origin: existing.entry_id} : values;
            const saved = await library.write(() => post('', body), answer => {
                const skipped = (answer.rejected_aliases || []).map(entry => entry.alias + ' (' + entry.reason + ')');
                const done = answer.mode === 'replaced' ? 'Your copy of ' + values.topic + ' now replaces the stock article.'
                    : answer.mode === 'created' ? 'Article added.' : 'Article saved.';
                return done + (skipped.length ? ' Aliases skipped: ' + skipped.join('; ') + '.' : '');
            });
            if (!saved) {
                message.textContent = ctx.root.querySelector('[data-library-status]').textContent;
                message.focus();
            }
            return saved;
        };
        await library.edit(title, fields, existing ? pick(existing) : {}, {layout, save: submit});
    };

    const remove = async row => {
        const done = await library.write(() => post('/' + row.item.entry_id + '/remove', {}),
            row.item.topic + ' removed.' + (row.replaces ? ' The stock article is back in use.' : ''));
        if (done) library.offerUndo('Removed ' + row.item.topic + '.', () => post('/' + row.item.entry_id + '/recover', {}));
    };

    const purge = async row => {
        if (!window.confirm('Delete ' + row.item.topic + ' for good? It cannot be recovered.')) return;
        await library.write(() => api.json(url.edit('/worldknowledge-article/' + encodeURIComponent(row.item.entry_id)), {method: 'DELETE', purpose: api.EDIT, signal}),
            row.item.topic + ' deleted.');
    };

    ctx.root.querySelector('[data-library-add]').addEventListener('click', () => save('Add an article', null, false));
    return () => library.dispose();
});
