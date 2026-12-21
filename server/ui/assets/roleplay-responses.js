/**
 * AI Responses (templates/roleplay-responses.twig): one page of recorded replies from GET /api/v1/roleplay/responses,
 * newest first, filtered by text and rating; filters and page live in the address. Review reads one reply afresh
 * (GET …/responses/{rowid}) with its prompt and rating. Save rating and Clear rating write PUT/DELETE
 * /api/v1/edit/reply-ratings/{rowid}. Explain (POST …/responses/{rowid}/explain) is the only provider call and runs only on
 * its button. Ratings shows GET …/responses/summary. Delete all (R13d) posts the typed words DELETE ALL REPLIES to
 * …/responses/delete-all with the session token; the server checks them again.
 */
SynthUi.page('roleplay-responses', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const pager = root.querySelector('[data-pager]');
    const dialog = root.querySelector('[data-dialog]');
    const summaryDialog = root.querySelector('[data-summary-dialog]');
    const LIMITS = [50, 100, 200];

    const params = new URLSearchParams(window.location.search);
    const whole = (name, fallback) => /^(0|[1-9][0-9]{0,8})$/.test(params.get(name) ?? '') ? Number(params.get(name)) : fallback;
    const state = {
        q: (params.get('q') ?? '').trim().slice(0, 200),
        rated: ['0', '1'].includes(params.get('rated')) ? params.get('rated') : '',
        limit: LIMITS.includes(whole('limit', 0)) ? whole('limit', 0) : 50,
        offset: whole('offset', 0),
    };
    const filtered = Boolean(state.q || state.rated);
    const pageUrl = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'responselog', ...state, limit: state.limit === 50 ? '' : state.limit, offset: '', ...changes});
    form.elements.q.value = state.q;
    form.elements.rated.value = state.rated;
    const clear = root.querySelector('[data-clear]');
    clear.href = url.ui('/', {section: 'roleplay', tab: 'responselog'});
    clear.hidden = !filtered;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        window.location.assign(pageUrl({q: String(data.get('q') ?? '').trim(), rated: String(data.get('rated') ?? '')}));
    });
    const limitSelect = root.querySelector('[data-limit]');
    limitSelect.value = String(state.limit);
    limitSelect.addEventListener('change', () => window.location.assign(pageUrl({limit: limitSelect.value === '50' ? '' : limitSelect.value})));

    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        let date = null;
        if (value instanceof Date) date = value;
        else if (typeof value === 'number' && Number.isFinite(value)) date = new Date(value > 1e12 ? value : value * 1000);
        else date = new Date(String(value));
        if (!date || Number.isNaN(date.getTime())) return String(value ?? '');
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
    const isoOfSeconds = seconds => Number(seconds) > 0 ? new Date(Number(seconds) * 1000).toISOString() : '';
    const time = seconds => Number(seconds) > 0 ? formatLocalTime(isoOfSeconds(seconds)) : '';
    // Update static "Time (UTC)" column header to "Time".
    root.querySelectorAll('thead th').forEach(th => {
        if (th.textContent.trim() === 'Time (UTC)') th.textContent = 'Time';
    });
    // Upgrade Reply and Ratings dialogs to shared .synth-dialog-head / .synth-dialog-close / .synth-dialog-foot.
    const upgradeDialog = dlg => {
        const head = dlg?.querySelector('.control-dialog-head');
        if (!head) return;
        head.classList.add('synth-dialog-head');
        const actionsBox = head.querySelector('.control-dialog-actions');
        const oldClose = actionsBox?.querySelector('[data-close]');
        actionsBox?.remove();
        head.append(h('button', {type: 'button', class: 'synth-dialog-close', 'data-close': true, 'aria-label': 'Close', text: '×'}));
        const footBtn = oldClose || h('button', {type: 'button', 'data-close': true, text: 'Close'});
        footBtn.textContent = 'Close';
        dlg.append(h('div', {class: 'synth-dialog-foot'}, footBtn));
    };
    upgradeDialog(dialog);
    upgradeDialog(summaryDialog);
    const openTypedConfirm = ({title, description, word, okLabel}) => new Promise(resolve => {
        const input = h('input', {type: 'text', name: 'confirm', autocomplete: 'off', spellcheck: 'false'});
        const okBtn = h('button', {type: 'submit', class: 'danger', disabled: true, text: okLabel});
        const cancelBtn = h('button', {type: 'button', text: 'Cancel'});
        const closeBtn = h('button', {type: 'button', class: 'synth-dialog-close', 'aria-label': 'Close', text: '×'});
        const confirmDialog = h('dialog', {class: 'roleplay-confirm-dialog', 'aria-labelledby': 'responses-confirm-title'},
            h('form', {method: 'dialog'},
                h('div', {class: 'synth-dialog-head'},
                    h('h2', {id: 'responses-confirm-title', class: 'synth-keep-case', text: title}), closeBtn),
                h('p', {text: description}),
                h('label', {class: 'roleplay-confirm-label synth-keep-case'}, h('span', {}, 'Type ', h('code', {text: word}), ' to confirm'), input),
                h('div', {class: 'synth-dialog-foot'}, cancelBtn, okBtn)));
        let settled = false;
        const finish = confirmed => {
            if (settled) return;
            settled = true;
            confirmDialog.close();
            confirmDialog.remove();
            resolve(confirmed);
        };
        input.addEventListener('input', () => { okBtn.disabled = input.value.trim() !== word; });
        cancelBtn.addEventListener('click', () => finish(false));
        closeBtn.addEventListener('click', () => finish(false));
        confirmDialog.addEventListener('cancel', event => { event.preventDefault(); finish(false); });
        confirmDialog.querySelector('form').addEventListener('submit', event => {
            event.preventDefault();
            if (input.value.trim() !== word) return;
            finish(true);
        });
        root.append(confirmDialog);
        confirmDialog.showModal();
        input.focus();
    });
    const validId = id => Number.isSafeInteger(Number(id)) && Number(id) > 0;
    const stars = score => Number.isInteger(score) && score >= 1 && score <= 5
        ? h('span', {class: 'roleplay-score', role: 'img', 'aria-label': `Rated ${score} of 5`, text: '★'.repeat(score) + '☆'.repeat(5 - score)})
        : h('span', {class: 'synth-muted', text: 'Not rated'});
    const size = chars => Number(chars) >= 1000 ? (Number(chars) / 1000).toFixed(1) + 'k chars' : Number(chars || 0) + ' chars';

    // ---- Review dialog ----
    let reading = 0;
    let record = null;
    let opener = null;
    const dialogStatus = dialog.querySelector('[data-dialog-status]');
    const body = dialog.querySelector('[data-dialog-body]');
    const ratingForm = dialog.querySelector('[data-rating-form]');
    const explainStatus = dialog.querySelector('[data-explain-status]');
    const answer = dialog.querySelector('[data-answer]');
    const remember = id => history.replaceState(null, '', pageUrl({offset: state.offset || '', reply: id || ''}));
    const fill = item => {
        record = item;
        const serviceNode = dialog.querySelector('[data-service]');
        const rawIso = isoOfSeconds(item.localts);
        serviceNode.textContent = [time(item.localts), item.url].filter(Boolean).join(' · ');
        serviceNode.title = rawIso || '';
        dialog.querySelector('[data-reply]').textContent = item.response ?? '';
        dialog.querySelector('[data-prompt]').textContent = item.prompt ?? '';
        dialog.querySelector('[data-prompt-label]').textContent = 'Prompt (' + size(String(item.prompt ?? '').length) + ')';
        ratingForm.querySelectorAll('input[name="score"]').forEach(input => { input.checked = Number(input.value) === item.score; });
        ratingForm.elements.note.value = item.note ?? '';
        dialog.querySelector('[data-clear-rating]').disabled = !item.score;
    };
    const open = async (id, from) => {
        if (!validId(id)) return;
        opener = from ?? null;
        record = null;
        const sequence = ++reading;
        dialog.querySelector('[data-dialog-title]').textContent = 'Reply ' + Number(id);
        body.hidden = true;
        answer.hidden = true;
        status(explainStatus, '');
        dialog.querySelector('[data-question]').value = '';
        status(dialogStatus, 'Loading the reply…');
        remember(id);
        if (!dialog.open) dialog.showModal();
        try {
            const item = (await api.json(url.root('/roleplay/responses/' + Number(id)), {signal})).item;
            if (sequence !== reading) return;
            if (Number(item?.rowid) !== Number(id)) throw new Error('The returned reply does not match this row.');
            fill(item);
            body.hidden = false;
            status(dialogStatus, '');
        } catch (error) {
            if (error?.name === 'AbortError' || sequence !== reading) return;
            status(dialogStatus, error.message || 'The reply could not be read.', 'error');
        }
    };
    const close = () => {
        reading++;
        record = null;
        dialog.close();
        remember(null);
        (opener?.isConnected ? opener : form.elements.rated).focus();
    };
    dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', close));
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });

    const rate = async (method, payload) => {
        if (!record || !dialog.open) return;
        const sequence = reading;
        const id = Number(record.rowid);
        try {
            const item = (await api.json(url.edit('/reply-ratings/' + id), {method, body: payload, purpose: api.EDIT, signal})).item;
            if (Number(item?.rowid) !== id) throw new Error('The returned rating does not match this reply.');
            // A completed rating changes the list even if another reply now owns the dialog.
            load();
            if (sequence !== reading || Number(record?.rowid) !== id) return;
            fill(item);
            toast(method === 'PUT' ? 'Rating saved.' : 'Rating cleared.');
        } catch (error) {
            if (sequence === reading && error?.name !== 'AbortError') toast(error.message || 'The rating could not be saved.', {kind: 'error'});
        }
    };
    ratingForm.addEventListener('submit', event => {
        event.preventDefault();
        const score = Number(new FormData(ratingForm).get('score'));
        if (!score) {
            toast('Choose 1 to 5 stars first.', {kind: 'error'});
            return;
        }
        rate('PUT', {score, note: ratingForm.elements.note.value});
    });
    dialog.querySelector('[data-clear-rating]').addEventListener('click', () => rate('DELETE'));

    // Explain: one provider call, only on this button.
    const explainButton = dialog.querySelector('[data-explain]');
    explainButton.addEventListener('click', async () => {
        if (!record) return;
        const id = record.rowid;
        explainButton.disabled = true;
        answer.hidden = true;
        status(explainStatus, 'Asking the model… this can take a minute.');
        try {
            const result = await api.json(url.root('/roleplay/responses/' + id + '/explain'), {method: 'POST', purpose: 'explain',
                body: {question: dialog.querySelector('[data-question]').value.trim()}, signal});
            if (record?.rowid !== id) return;
            answer.textContent = result.answer ?? '';
            answer.hidden = false;
            status(explainStatus, 'Answered by ' + [result.connector?.label, result.connector?.model].filter(Boolean).join(' · ') + '.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(explainStatus, error.message || 'Explain did not answer.', 'error');
        } finally {
            explainButton.disabled = false;
        }
    });

    // ---- Ratings summary ----
    root.querySelector('[data-summary-open]').addEventListener('click', async () => {
        summaryDialog.showModal();
        const summaryStatus = summaryDialog.querySelector('[data-summary-status]');
        status(summaryStatus, 'Loading ratings…');
        try {
            const summary = await api.json(url.root('/roleplay/responses/summary'), {signal});
            summaryDialog.querySelector('[data-scores]').replaceChildren(...[5, 4, 3, 2, 1].map(score =>
                h('div', {}, h('dt', {}, stars(score)), h('dd', {text: String(summary.scores?.[score] ?? 0)}))));
            summaryDialog.querySelector('[data-by-url]').replaceChildren(...(summary.by_url ?? []).map(item => h('tr', {},
                h('td', {class: 'synth-mono', text: item.url || '(none recorded)'}),
                h('td', {text: String(item.replies)}), h('td', {text: String(item.rated)}),
                h('td', {text: item.average === null ? '—' : Number(item.average).toFixed(2)}))));
            const explainBy = summary.explain ? [summary.explain.label, summary.explain.model].filter(Boolean).join(' · ') : null;
            status(summaryStatus, explainBy ? 'Explain uses ' + explainBy + '.' : 'Explain needs a Summaries connector (Settings > AI & Voice).');
        } catch (error) {
            if (error?.name !== 'AbortError') status(summaryStatus, error.message || 'Ratings could not be read.', 'error');
        }
    });
    summaryDialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => summaryDialog.close()));
    summaryDialog.addEventListener('click', event => { if (event.target === summaryDialog) summaryDialog.close(); });

    // ---- List ----
    const render = list => {
        const focusedId = rows.contains(document.activeElement) ? document.activeElement.dataset.open : null;
        rows.replaceChildren(...list.items.map(item => {
            const rawIso = isoOfSeconds(item.localts);
            const stamp = time(item.localts);
            const split = stamp.lastIndexOf(' ');
            const datePart = split > 0 ? stamp.slice(0, split) : stamp;
            const clockPart = split > 0 ? stamp.slice(split + 1) : '';
            const valid = validId(item.rowid);
            const row = h('tr', {tabindex: valid ? '0' : null, 'data-open': valid ? item.rowid : null,
                title: valid ? 'Review reply #' + item.rowid : null},
                h('td', {}, h('time', {class: 'control-time', datetime: rawIso, title: rawIso || null},
                    clockPart ? h('strong', {text: clockPart}) : null,
                    h('small', {text: datePart}))),
                h('td', {}, h('span', {class: 'response-preview', text: (item.response ?? '') +
                    (Number(item.response_chars) > String(item.response ?? '').length ? ' …' : '')})),
                h('td', {}, item.url ?? '', h('small', {text: 'Prompt · ' + size(item.prompt_chars)})),
                h('td', {title: item.note || null}, h('span', {class: 'response-rating'}, stars(item.score))));
            if (valid) {
                row.setAttribute('aria-haspopup', 'dialog');
                row.addEventListener('click', () => { if (!String(window.getSelection())) open(row.dataset.open, row); });
                row.addEventListener('keydown', event => {
                    if (event.target !== row || !['Enter', ' '].includes(event.key)) return;
                    event.preventDefault();
                    open(row.dataset.open, row);
                });
            }
            return row;
        }));
        // Refresh replaces the original focus target, including while its dialog is open.
        const currentRows = [...rows.querySelectorAll('[data-open]')];
        if (opener) opener = currentRows.find(row => row.dataset.open === opener.dataset.open) ?? null;
        region.hidden = list.items.length === 0;
        if (focusedId) (currentRows.find(row => row.dataset.open === focusedId) ?? form.elements.rated).focus();
        const first = list.items.length ? state.offset + 1 : 0;
        status(line, list.items.length === 0
            ? (state.offset > 0 ? 'No replies on this page.' : filtered ? 'No replies match these filters.' : 'No replies recorded yet.')
            : `Showing ${first}–${state.offset + list.items.length} of ${list.total} ${filtered ? 'matching ' : ''}replies.`);
        pager.hidden = list.total <= LIMITS[0] && state.offset === 0;
        const previous = pager.querySelector('[data-previous]');
        const next = pager.querySelector('[data-next]');
        previous.hidden = state.offset === 0;
        previous.href = pageUrl({offset: Math.max(0, state.offset - state.limit) || ''});
        next.hidden = state.offset + list.items.length >= list.total;
        next.href = pageUrl({offset: state.offset + state.limit});
        pager.querySelector('[data-range]').textContent = 'Page ' + (Math.floor(state.offset / state.limit) + 1) + ' of ' + Math.max(1, Math.ceil(list.total / state.limit));
    };
    let listVersion = 0;
    const load = async () => {
        const version = ++listVersion;
        const query = new URLSearchParams({limit: String(state.limit), offset: String(state.offset)});
        if (state.q) query.set('q', state.q);
        if (state.rated) query.set('rated', state.rated);
        try {
            const list = await api.json(url.root('/roleplay/responses?' + query), {signal});
            if (version !== listVersion) return;
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Replies could not be read.');
            render(list);
        } catch (error) {
            if (version === listVersion && error?.name !== 'AbortError') status(line, error.message || 'Replies could not be read.', 'error');
        }
    };

    // ---- Delete all replies: typed words, checked again by the server; not undoable. ----
    root.querySelector('[data-delete-all]').addEventListener('click', async () => {
        const words = 'DELETE ALL REPLIES';
        const confirmed = await openTypedConfirm({
            title: 'Delete all replies?',
            description: 'This deletes every recorded reply with its prompt and rating, and cannot be undone. Export first to keep a copy.',
            word: words,
            okLabel: 'Delete All Replies',
        });
        if (!confirmed) return;
        try {
            const result = await api.json(url.root('/roleplay/responses/delete-all'), {method: 'POST', purpose: api.EDIT, signal,
                body: {confirm: words, csrf_token: root.dataset.csrf || ''}});
            toast(`Deleted ${result.deleted} replies.`);
            await load();
        } catch (error) {
            if (error?.name !== 'AbortError') toast(error.message || 'The replies could not be deleted.', {kind: 'error'});
        }
    });

    load().then(() => { if (validId(params.get('reply'))) open(params.get('reply')); });
    return () => { reading++; };
});
