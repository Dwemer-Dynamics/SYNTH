/**
 * AI Responses (templates/roleplay-responses.twig): CHIM 4's Save / Show / Per Page bar (the shared Save picker in
 * roleplay-events.js), then one page of recorded replies from GET /api/v1/roleplay/responses, newest first; save, size and
 * page live in the address. A row reads one reply afresh (GET .../responses/{rowid}) with its prompt and rating. Save rating
 * and Clear rating write PUT/DELETE /api/v1/edit/reply-ratings/{rowid}. Explain (POST .../responses/{rowid}/explain) is the
 * only provider call and runs only on its button.
 */
SynthUi.page('roleplay-responses', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
    const form = root.querySelector('[data-filters]');
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const pager = root.querySelector('[data-pager]');
    const pages = root.querySelector('[data-pages]');
    const summaryLine = root.querySelector('[data-summary]');
    const saveSelect = root.querySelector('[data-save]');
    const dialog = root.querySelector('[data-dialog]');
    let saves = null;
    const LIMITS = [50, 100, 200];

    const params = new URLSearchParams(window.location.search);
    const whole = (name, fallback) => /^(0|[1-9][0-9]{0,8})$/.test(params.get(name) ?? '') ? Number(params.get(name)) : fallback;
    const state = {
        playthrough: (params.get('playthrough') ?? '').trim().slice(0, 64),
        limit: LIMITS.includes(whole('limit', 0)) ? whole('limit', 0) : 50,
        offset: whole('offset', 0),
    };
    state.offset -= state.offset % state.limit;
    const pageUrl = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'responselog', ...state, limit: state.limit === 50 ? '' : state.limit, offset: '', ...changes});
    form.elements.limit.value = String(state.limit);
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        const limit = String(data.get('limit') ?? '50');
        window.location.assign(pageUrl({playthrough: String(data.get('playthrough') ?? ''), limit: limit === '50' ? '' : limit}));
    });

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
        (opener?.isConnected ? opener : form.elements.limit).focus();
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

    // ---- List ----
    // CHIM's numbered pages: up to ten pages all listed, longer logs the first, the last and two neighbours each side.
    const pagination = total => {
        const current = state.offset / state.limit + 1;
        const last = Math.max(1, Math.ceil(total / state.limit));
        const numbers = new Set([1, last]);
        const start = last <= 10 ? 1 : Math.max(1, current - 2);
        const end = last <= 10 ? last : Math.min(last, current + 2);
        for (let page = start; page <= end; page++) numbers.add(page);
        const sorted = [...numbers].sort((a, b) => a - b);
        const at = page => pageUrl({offset: (page - 1) * state.limit || ''});
        const parts = [];
        if (current > 1) parts.push(h('a', {href: at(current - 1), text: 'Previous'}));
        if (last > 1) {
            sorted.forEach((page, index) => {
                if (index > 0 && page > sorted[index - 1] + 1) parts.push(h('span', {'aria-hidden': 'true', text: '…'}));
                parts.push(page === current ? h('span', {'aria-current': 'page'}, h('span', {class: 'visually-hidden', text: 'Page '}), String(page))
                    : h('a', {href: at(page), 'aria-label': 'Page ' + page, text: String(page)}));
            });
            if (current < last) parts.push(h('a', {href: at(current + 1), text: 'Next'}));
            parts.push(h('span', {class: 'activity-page-count', text: 'Page ' + current + ' of ' + last}));
        }
        pages.replaceChildren(...parts, h('a', {href: at(current), text: 'Refresh'}));
    };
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
        if (focusedId) (currentRows.find(row => row.dataset.open === focusedId) ?? form.elements.limit).focus();
        // CHIM's empty states: no save at all, else no replies on this save.
        const empty = list.items.length === 0;
        line.hidden = !empty;
        line.classList.toggle('activity-empty', empty && saves?.total !== 0);
        status(line, !empty ? '' : state.offset > 0 ? 'No replies on this page.'
            : saves?.total === 0 ? 'No save has been made yet.' : 'No AI replies yet in this playthrough.');
        pager.hidden = empty && state.offset === 0;
        summaryLine.textContent = list.items.length + ' of ' + list.total + ' replies · newest first';
        pagination(list.total);
    };
    let listVersion = 0;
    const load = async () => {
        const version = ++listVersion;
        const query = new URLSearchParams({limit: String(state.limit), offset: String(state.offset)});
        try {
            const list = await api.json(url.root('/roleplay/responses?' + query), {signal});
            if (version !== listVersion) return;
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Replies could not be read.');
            render(list);
        } catch (error) {
            if (version !== listVersion || error?.name === 'AbortError') return;
            line.hidden = false;
            status(line, error.message || 'Replies could not be read.', 'error');
        }
    };

    // The save comes first: another save than the one playing now has no replies here.
    (async () => {
        try {
            saves = await window.SynthRoleplaySaves(ctx, saveSelect);
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        if (signal.aborted) return;
        if (saves?.blocked) {
            status(line, saves.blocked);
            return;
        }
        await load();
        if (validId(params.get('reply'))) open(params.get('reply'));
    })();
    return () => { reading++; };
});
