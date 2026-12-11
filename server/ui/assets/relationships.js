/**
 * Relationships (templates/control-relationships.twig), over /api/v1/edit/playthrough/{pt}/relationships:
 *   GET  .../relationships                      the playthroughs, the chosen one's NPCs, the connector and the types;
 *   GET  .../relationships/{source}             the pairs this NPC has stored;
 *   GET  .../relationships/{source}/{target}    one pair (defaults at revision 0 when none is stored);
 *   PUT  .../relationships/{source}/{target}    replaces it with expected_revision (409 stale_revision keeps the draft);
 *   GET  .../relationships/{source}/player-attitude, POST .../build-preview (only when pressed; nothing is stored).
 * The playthrough and the NPC live in the address (?playthrough=&source=).
 */
SynthUi.page('relationships', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const line = $('[data-status]');
    const ptSelect = $('[data-playthrough]');
    const sourceSelect = $('[data-source]');
    const editor = $('[data-editor]');
    const targetSelect = $('[data-target]');
    const list = $('[data-list]');
    const form = $('[data-form]');
    const notice = $('[data-notice]');
    const proposals = $('[data-proposals]');
    const previewButton = $('[data-preview]');
    const params = new URLSearchParams(window.location.search);
    const DEFAULTS = {relation_detail: '', custom_info: '', private_notes: '', automatic_updates_locked: false, baseline_affinity: 0,
        baseline_type: 'neutral', signals: {last: '', best: '', worst: '', best_delta: null, worst_delta: null}};
    let pt = '';
    let source = 0;
    let target = 0;
    let revision = 0;
    let names = new Map();

    const base = () => url.root('/edit/playthrough/' + encodeURIComponent(pt) + '/relationships');
    const go = changes => {
        const next = {section: 'control', tab: 'relationships', playthrough: pt, source: source || '', ...changes};
        window.location.assign(url.ui('/', next));
    };
    const counts = () => root.querySelectorAll('[data-count]').forEach(span => {
        const field = form.elements[span.dataset.count];
        span.textContent = Array.from(field.value).length + ' / ' + field.maxLength;
    });
    const fill = item => {
        ['relation_detail', 'custom_info', 'private_notes', 'baseline_type', 'baseline_affinity'].forEach(name => { form.elements[name].value = item[name] ?? ''; });
        form.elements.automatic_updates_locked.checked = Boolean(item.automatic_updates_locked);
        const signals = item.signals || DEFAULTS.signals;
        ['last', 'best', 'worst'].forEach(name => { form.elements['signal_' + name].value = signals[name] ?? ''; });
        ['best_delta', 'worst_delta'].forEach(name => { form.elements['signal_' + name].value = signals[name] ?? ''; });
        counts();
    };
    const delta = value => (value.trim() === '' ? null : Number(value));
    const payload = () => ({relation_detail: form.elements.relation_detail.value, custom_info: form.elements.custom_info.value,
        private_notes: form.elements.private_notes.value, automatic_updates_locked: form.elements.automatic_updates_locked.checked,
        baseline_affinity: Number(form.elements.baseline_affinity.value || 0), baseline_type: form.elements.baseline_type.value.trim(),
        signals: {last: form.elements.signal_last.value, best: form.elements.signal_best.value, worst: form.elements.signal_worst.value,
            best_delta: delta(form.elements.signal_best_delta.value), worst_delta: delta(form.elements.signal_worst_delta.value)},
        expected_revision: revision});

    const show = body => {
        revision = body.item.revision;
        $('[data-form-title]').textContent = (body.source_name || '#' + source) + ' sees ' + (body.target_name || '#' + target);
        $('[data-revision]').textContent = body.item.stored ? 'Revision ' + revision : 'Not stored yet (defaults)';
        fill(body.item);
        form.hidden = false;
        return body.automatic_lock?.locked ? 'This NPC’s automatic relationship updates are paused.' : '';
    };
    const openPair = async id => {
        target = id;
        targetSelect.value = String(id);
        list.querySelectorAll('button').forEach(button => button.setAttribute('aria-current', button.dataset.id === String(id) ? 'true' : 'false'));
        status(notice, 'Loading…');
        try {
            const lock = show(await api.json(base() + '/' + source + '/' + id, {signal}));
            status(notice, lock, lock ? 'error' : 'status');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            form.hidden = true;
            status(notice, error.message || 'The relationship could not be read.', 'error');
        }
    };
    const loadList = async () => {
        try {
            const items = (await api.json(base() + '/' + source + '?limit=200', {signal})).items ?? [];
            list.replaceChildren(...(items.length ? items.map(item => {
                const button = h('button', {type: 'button', class: 'pf-item', 'data-id': String(item.target_character_id),
                    'aria-current': item.target_character_id === target ? 'true' : 'false'},
                h('span', {class: 'pf-item-name', text: item.target_name || '#' + item.target_character_id}),
                h('span', {class: 'pf-item-meta', text: item.baseline_type + ' ' + (item.baseline_affinity > 0 ? '+' : '') + item.baseline_affinity + (item.automatic_updates_locked ? ' · locked' : '')}));
                button.addEventListener('click', () => openPair(item.target_character_id));
                return h('li', {}, button);
            }) : [h('li', {class: 'synth-muted', text: 'Nothing authored yet. Choose another NPC above.'})]));
        } catch (error) {
            if (error?.name !== 'AbortError') list.replaceChildren(h('li', {class: 'error', text: error.message || 'The list could not be read.'}));
        }
    };

    form.addEventListener('input', counts);
    targetSelect.addEventListener('change', () => { if (targetSelect.value) openPair(Number(targetSelect.value)); });
    $('[data-reload]').addEventListener('click', () => { if (target) openPair(target); });
    $('[data-defaults]').addEventListener('click', () => { fill(DEFAULTS); status(notice, 'Defaults filled in. Save to store them.'); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!target) return;
        const save = form.querySelector('button[type="submit"]');
        save.disabled = true;
        try {
            const body = await api.json(base() + '/' + source + '/' + target, {method: 'PUT', body: payload(), purpose: api.EDIT, signal});
            show(body);
            status(notice, body.changed ? 'Saved.' : 'Nothing changed.');
            loadList();
        } catch (error) {
            if (error?.name === 'AbortError') return;
            status(notice, error.code === 'stale_revision' ? 'Another edit was saved first. Your draft is still in the form; Reload shows the stored values.'
                : error.message || 'The relationship was not saved.', 'error');
        } finally {
            save.disabled = false;
        }
    });
    previewButton.addEventListener('click', async () => {
        previewButton.disabled = true;
        proposals.replaceChildren(h('p', {class: 'synth-muted', text: 'Asking the relationship connector…'}));
        try {
            const body = await api.json(base() + '/' + source + '/build-preview', {method: 'POST', body: {}, purpose: api.EDIT, signal});
            proposals.replaceChildren(...(body.proposals?.length ? body.proposals.map(proposal => {
                const use = h('button', {type: 'button', class: 'btn-sm', text: 'Use in form'});
                use.addEventListener('click', async () => {
                    if (target !== proposal.target_character_id) await openPair(proposal.target_character_id);
                    if (form.hidden) return;
                    form.elements.baseline_type.value = proposal.relation_type;
                    form.elements.baseline_affinity.value = proposal.affinity;
                    status(notice, 'Proposal filled in. Review and Save to store it.');
                });
                return h('p', {}, (proposal.target_name || '#' + proposal.target_character_id) + ': ' + proposal.relation_type + ' '
                    + (proposal.affinity > 0 ? '+' : '') + proposal.affinity + (proposal.reason ? ' — ' + proposal.reason : '') + ' ', use);
            }) : [h('p', {class: 'synth-muted', text: 'No proposals from ' + (body.event_count ?? 0) + ' lines.'})]));
        } catch (error) {
            if (error?.name !== 'AbortError') proposals.replaceChildren(h('p', {class: 'error', text: error.message || 'The preview failed.'}));
        } finally {
            previewButton.disabled = false;
        }
    });

    (async () => {
        let scope;
        try {
            const wanted = params.get('playthrough') || 'current';
            scope = await api.json(url.root('/edit/playthrough/' + encodeURIComponent(wanted) + '/relationships'), {signal});
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The relationships could not be read.', 'error');
            return;
        }
        if (!scope.playthrough_id) { status(line, 'No playthrough has characters yet. Characters appear here once the game has sent them.'); return; }
        pt = scope.playthrough_id;
        ptSelect.replaceChildren(...scope.playthroughs.map(row => h('option', {value: row.playthrough_id,
            text: row.playthrough_id + ' (' + row.characters + ')' + (row.playthrough_id === scope.loaded_playthrough_id ? ' · loaded' : '')})));
        ptSelect.value = pt;
        names = new Map(scope.characters.map(row => [row.id, row.name || '#' + row.id]));
        sourceSelect.append(...scope.characters.map(row => h('option', {value: String(row.id), text: names.get(row.id)})));
        $('[data-types]').replaceChildren(...(scope.types ?? []).map(type => h('option', {value: type})));
        const wantedSource = Number(params.get('source'));
        source = names.has(wantedSource) ? wantedSource : 0;
        sourceSelect.value = source ? String(source) : '';
        ptSelect.addEventListener('change', () => { pt = ptSelect.value; source = 0; go({}); });
        sourceSelect.addEventListener('change', () => { source = Number(sourceSelect.value) || 0; go({}); });
        previewButton.disabled = scope.connector_id === null;
        previewButton.title = scope.connector_id === null ? 'Set the relationship evaluation connector first' : '';
        const connector = 'Evaluation connector ' + (scope.connector_id === null ? 'not set' : '#' + scope.connector_id);
        if (!source) { status(line, connector + '. Choose an NPC to see and edit how it sees others.'); return; }
        targetSelect.append(...scope.characters.filter(row => row.id !== source).map(row => h('option', {value: String(row.id), text: names.get(row.id)})));
        editor.hidden = false;
        status(line, connector + '.');
        try {
            const attitude = (await api.json(base() + '/' + source + '/player-attitude', {signal})).attitude ?? {};
            status(line, connector + (attitude.status === 'not_loaded' ? ' · attitude to the player: playthrough not loaded'
                : ' · attitude to the player: ' + attitude.type + ' ' + (attitude.affinity > 0 ? '+' : '') + attitude.affinity + (attitude.status === 'neutral' ? ' (neutral, never evaluated)' : '')) + '.');
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        loadList();
    })();
});
