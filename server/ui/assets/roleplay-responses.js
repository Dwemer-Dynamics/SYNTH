/**
 * AI Responses (templates/roleplay-responses.twig): the Save / Show / Per Page bar (the shared Save picker in
 * roleplay-events.js), then one page of recorded replies from GET /api/v1/roleplay/responses, newest first; save, size and
 * page live in the address. Each row exposes Compare (GET/POST /api/v1/edit/llm-request-log/{id}/comparison & /replay) and
 * Explain (POST /api/v1/roleplay/responses/{rowid}/explain), or opens the full reply with its prompt and rating
 * (PUT/DELETE /api/v1/edit/reply-ratings/{rowid}). Provider calls run only when their buttons are pressed.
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
    const compareDialog = root.querySelector('[data-compare-dialog]');
    const csrfToken = root.dataset.csrf || '';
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
    root.querySelectorAll('thead th').forEach(th => {
        if (th.textContent.trim() === 'Time (UTC)') th.textContent = 'Time';
    });

    const upgradeDialog = (dlg, closeSelector) => {
        const head = dlg?.querySelector('.control-dialog-head');
        if (!head) return;
        head.classList.add('synth-dialog-head');
        const actionsBox = head.querySelector('.control-dialog-actions');
        const oldClose = actionsBox?.querySelector(closeSelector);
        actionsBox?.remove();
        const attr = closeSelector.replace(/^\[|\]$/g, '');
        head.append(h('button', {type: 'button', class: 'synth-dialog-close', [attr]: true, 'aria-label': 'Close', text: '×'}));
        const footBtn = oldClose || h('button', {type: 'button', [attr]: true, text: 'Close'});
        footBtn.textContent = 'Close';
        dlg.append(h('div', {class: 'synth-dialog-foot'}, footBtn));
    };
    upgradeDialog(dialog, '[data-close]');
    upgradeDialog(compareDialog, '[data-compare-close]');

    const validId = id => Number.isSafeInteger(Number(id)) && Number(id) > 0;
    const stars = score => Number.isInteger(score) && score >= 1 && score <= 5
        ? h('span', {class: 'roleplay-score', role: 'img', 'aria-label': `Rated ${score} of 5`, text: '★'.repeat(score) + '☆'.repeat(5 - score)})
        : h('span', {class: 'synth-muted', text: 'Not rated'});
    const size = chars => Number(chars) >= 1000 ? (Number(chars) / 1000).toFixed(1) + 'k chars' : Number(chars || 0) + ' chars';

    // ---- Compare dialog ----
    let compareSeq = 0;
    let compareOpener = null;
    let compareOriginalId = null;
    let compareMaxReplays = 12;
    let compareRunning = false;
    const compareTitle = compareDialog.querySelector('[data-compare-title]');
    const compareStatus = compareDialog.querySelector('[data-compare-status]');
    const compareBody = compareDialog.querySelector('[data-compare-body]');
    const compareForm = compareDialog.querySelector('[data-compare-form]');
    const compareConnectors = compareDialog.querySelector('[data-compare-connectors]');
    const compareSubmit = compareDialog.querySelector('[data-compare-submit]');
    const compareRemaining = compareDialog.querySelector('[data-compare-remaining]');
    const compareGrid = compareDialog.querySelector('[data-compare-grid]');

    const renderComparisonCards = items => {
        compareGrid.replaceChildren(...items.map(entry => {
            const isOriginal = entry.replay_of_id === null || entry.replay_of_id === undefined;
            const metaParts = [
                entry.connector_label || (entry.driver ? 'Unnamed · ' + entry.driver : 'Unnamed connector'),
                entry.model || '',
                entry.status || '',
                entry.duration_ms !== null && entry.duration_ms !== undefined ? entry.duration_ms + ' ms' : '',
                entry.total_tokens !== null && entry.total_tokens !== undefined ? entry.total_tokens + ' tokens' : '',
            ].filter(Boolean);
            return h('article', {class: 'compare-card'},
                h('h3', {text: (isOriginal ? 'Original' : 'Replay') + ' · Log #' + entry.id}),
                h('p', {class: 'compare-card-meta', text: metaParts.join(' · ')}),
                h('pre', {text: entry.response_content || 'No reply text was recorded.'}),
                entry.error_message ? h('p', {class: 'synth-status error', text: entry.error_message}) : null);
        }));
    };

    const closeCompare = () => {
        compareSeq++;
        compareRunning = false;
        compareOriginalId = null;
        if (compareDialog.open) compareDialog.close();
        (compareOpener?.isConnected ? compareOpener : form.elements.limit).focus();
    };
    compareDialog.querySelectorAll('[data-compare-close]').forEach(btn => btn.addEventListener('click', closeCompare));
    compareDialog.addEventListener('cancel', event => { event.preventDefault(); closeCompare(); });

    const openCompare = async (logId, from) => {
        if (!validId(logId)) return;
        compareOpener = from ?? null;
        compareOriginalId = null;
        const seq = ++compareSeq;
        compareTitle.textContent = 'Compare Connectors · Log #' + Number(logId);
        compareBody.hidden = true;
        compareConnectors.replaceChildren();
        compareGrid.replaceChildren();
        compareRemaining.textContent = '';
        status(compareStatus, 'Loading comparison…');
        if (!compareDialog.open) compareDialog.showModal();
        try {
            const [comparison, connectors] = await Promise.all([
                api.json(url.edit('/llm-request-log/' + Number(logId) + '/comparison'), {signal}),
                api.json(url.edit('/llm-connector?limit=200&order=id'), {signal}),
            ]);
            if (seq !== compareSeq) return;
            if (!Array.isArray(comparison.items) || !Array.isArray(connectors.items)) {
                throw new Error('Comparison data could not be read.');
            }
            compareOriginalId = Number(comparison.original_id || logId);
            compareMaxReplays = Number(comparison.max_replays || 12);
            const replayCount = comparison.items.filter(entry => entry.replay_of_id !== null && entry.replay_of_id !== undefined).length;
            const left = Math.max(0, compareMaxReplays - replayCount);
            compareRemaining.textContent = left + ' of ' + compareMaxReplays + ' replays remaining.';
            if (connectors.items.length === 0) {
                compareConnectors.replaceChildren(h('span', {class: 'synth-muted', text: 'No LLM connector is configured.'}));
            } else {
                compareConnectors.replaceChildren(...connectors.items.map(connector => h('label', {},
                    h('input', {type: 'checkbox', name: 'connector', value: String(connector.id)}),
                    (connector.label || (connector.driver ? 'Unnamed · ' + connector.driver : 'Unnamed connector'))
                        + ' · ' + (connector.model || 'no model'))));
            }
            compareSubmit.disabled = left <= 0 || connectors.items.length === 0;
            renderComparisonCards(comparison.items);
            compareBody.hidden = false;
            status(compareStatus, 'Each replay sends the recorded prompt to the chosen connector once and costs one provider call. Nothing is sent to the game.');
        } catch (error) {
            if (error?.name === 'AbortError' || seq !== compareSeq) return;
            status(compareStatus, error.message || 'The comparison could not be loaded.', 'error');
        }
    };

    compareForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (compareRunning || !validId(compareOriginalId)) return;
        const selected = [...compareForm.querySelectorAll('input[name="connector"]:checked')]
            .map(input => Number(input.value))
            .filter(id => Number.isSafeInteger(id) && id > 0);
        if (selected.length === 0) {
            status(compareStatus, 'Choose at least one connector to replay on.', 'error');
            return;
        }
        compareRunning = true;
        compareSubmit.disabled = true;
        const seq = compareSeq;
        let done = 0;
        try {
            for (const connectorId of selected) {
                if (seq !== compareSeq) return;
                status(compareStatus, 'Replaying connector ' + (done + 1) + ' of ' + selected.length + '…');
                await api.json(url.edit('/llm-request-log/' + compareOriginalId + '/replay'), {
                    method: 'POST',
                    purpose: api.EDIT,
                    body: {csrf_token: csrfToken, connector_id: connectorId},
                    signal,
                });
                done++;
                const refreshed = await api.json(url.edit('/llm-request-log/' + compareOriginalId + '/comparison'), {signal});
                if (seq !== compareSeq) return;
                if (Array.isArray(refreshed.items)) {
                    renderComparisonCards(refreshed.items);
                    const replayCount = refreshed.items.filter(entry => entry.replay_of_id !== null && entry.replay_of_id !== undefined).length;
                    const left = Math.max(0, compareMaxReplays - replayCount);
                    compareRemaining.textContent = left + ' of ' + compareMaxReplays + ' replays remaining.';
                }
            }
            if (seq === compareSeq) {
                status(compareStatus, 'Completed ' + done + (done === 1 ? ' replay.' : ' replays.'));
                toast('Comparison updated.');
            }
        } catch (error) {
            if (error?.name !== 'AbortError' && seq === compareSeq) {
                status(compareStatus, error.message || 'Replay failed.', 'error');
            }
        } finally {
            if (seq === compareSeq) {
                compareRunning = false;
                compareSubmit.disabled = false;
            }
        }
    });

    // ---- Review & Explain dialog ----
    let reading = 0;
    let record = null;
    let opener = null;
    const dialogStatus = dialog.querySelector('[data-dialog-status]');
    const body = dialog.querySelector('[data-dialog-body]');
    const ratingForm = dialog.querySelector('[data-rating-form]');
    const explainStatus = dialog.querySelector('[data-explain-status]');
    const answer = dialog.querySelector('[data-answer]');
    const dialogCompare = dialog.querySelector('[data-dialog-compare]');
    const remember = id => history.replaceState(null, '', pageUrl({offset: state.offset || '', reply: id || ''}));
    const fill = item => {
        record = item;
        const serviceNode = dialog.querySelector('[data-service]');
        const rawIso = isoOfSeconds(item.localts);
        serviceNode.textContent = [time(item.localts), item.url].filter(Boolean).join(' · ');
        serviceNode.title = rawIso || '';
        dialogCompare.hidden = !validId(item.llm_request_log_id);
        dialog.querySelector('[data-reply]').textContent = item.response ?? '';
        dialog.querySelector('[data-prompt]').textContent = item.prompt ?? '';
        dialog.querySelector('[data-prompt-label]').textContent = 'Prompt (' + size(String(item.prompt ?? '').length) + ')';
        ratingForm.querySelectorAll('input[name="score"]').forEach(input => { input.checked = Number(input.value) === item.score; });
        ratingForm.elements.note.value = item.note ?? '';
        dialog.querySelector('[data-clear-rating]').disabled = !item.score;
    };
    const open = async (id, from, focusExplain = false) => {
        if (!validId(id)) return;
        opener = from ?? null;
        record = null;
        const sequence = ++reading;
        dialog.querySelector('[data-dialog-title]').textContent = (focusExplain ? 'Explain Response · Reply #' : 'Reply ') + Number(id);
        body.hidden = true;
        answer.hidden = true;
        dialogCompare.hidden = true;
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
            if (focusExplain) {
                const question = dialog.querySelector('[data-question]');
                question.scrollIntoView({block: 'center'});
                question.focus();
            }
        } catch (error) {
            if (error?.name === 'AbortError' || sequence !== reading) return;
            status(dialogStatus, error.message || 'The reply could not be read.', 'error');
        }
    };
    const close = () => {
        reading++;
        record = null;
        if (dialog.open) dialog.close();
        remember(null);
        (opener?.isConnected ? opener : form.elements.limit).focus();
    };
    dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', close));
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    dialogCompare.addEventListener('click', () => {
        const logId = record?.llm_request_log_id;
        if (!validId(logId)) return;
        const returnTo = opener;
        close();
        openCompare(logId, returnTo);
    });

    const rate = async (method, payload) => {
        if (!record || !dialog.open) return;
        const sequence = reading;
        const id = Number(record.rowid);
        try {
            const item = (await api.json(url.edit('/reply-ratings/' + id), {method, body: payload, purpose: api.EDIT, signal})).item;
            if (Number(item?.rowid) !== id) throw new Error('The returned rating does not match this reply.');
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
            const hasLog = validId(item.llm_request_log_id);
            const compareBtn = h('button', {
                type: 'button',
                class: 'btn-sm',
                'data-response-action': 'compare',
                disabled: !hasLog,
                title: hasLog ? 'Send this request again to another connector and compare replies' : 'No replayable request log entry was recorded for this reply',
                'aria-label': 'Compare reply #' + item.rowid,
                text: 'Compare',
            });
            const explainBtn = h('button', {
                type: 'button',
                class: 'btn-sm',
                'data-response-action': 'explain',
                disabled: !valid,
                title: 'Ask the Summaries connector why this reply reads as it does',
                'aria-label': 'Explain reply #' + item.rowid,
                text: 'Explain',
            });
            compareBtn.addEventListener('click', event => {
                event.stopPropagation();
                if (hasLog) openCompare(item.llm_request_log_id, compareBtn);
            });
            explainBtn.addEventListener('click', event => {
                event.stopPropagation();
                if (valid) open(item.rowid, explainBtn, true);
            });
            const row = h('tr', {tabindex: valid ? '0' : null, 'data-open': valid ? item.rowid : null,
                title: valid ? 'Review reply #' + item.rowid : null},
                h('td', {}, h('time', {class: 'control-time', datetime: rawIso, title: rawIso || null},
                    clockPart ? h('strong', {text: clockPart}) : null,
                    h('small', {text: datePart}))),
                h('td', {}, h('span', {class: 'response-preview', text: (item.response ?? '') +
                    (Number(item.response_chars) > String(item.response ?? '').length ? ' …' : '')})),
                h('td', {}, item.url ?? '', h('small', {text: 'Prompt · ' + size(item.prompt_chars)})),
                h('td', {title: item.note || null}, h('span', {class: 'response-rating'}, stars(item.score))),
                h('td', {class: 'response-actions-cell'}, h('div', {class: 'response-actions'}, compareBtn, explainBtn)));
            if (valid) {
                row.setAttribute('aria-haspopup', 'dialog');
                row.addEventListener('click', event => {
                    if (!event.target.closest('button') && !String(window.getSelection())) open(row.dataset.open, row);
                });
                row.addEventListener('keydown', event => {
                    if (event.target !== row || !['Enter', ' '].includes(event.key)) return;
                    event.preventDefault();
                    open(row.dataset.open, row);
                });
            }
            return row;
        }));
        const currentRows = [...rows.querySelectorAll('[data-open]')];
        if (opener) opener = currentRows.find(row => row.dataset.open === opener.dataset.open) ?? null;
        region.hidden = list.items.length === 0;
        if (focusedId) (currentRows.find(row => row.dataset.open === focusedId) ?? form.elements.limit).focus();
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
    return () => { reading++; compareSeq++; };
});
