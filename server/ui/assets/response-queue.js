/**
 * Response Queue (templates/control-response-queue.twig): the response log's totals and newest lines
 * (GET /api/v1/control/response-queue) and filtered pages of the durable speech message queue
 * (GET /api/v1/edit/message-queue). Read-only; the log limit and queue filters live in the address.
 */
SynthUi.page('response-queue', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LIMITS = [50, 100, 200, 500];
    const params = new URLSearchParams(window.location.search);
    const limit = LIMITS.includes(Number(params.get('limit'))) ? Number(params.get('limit')) : 100;
    const select = root.querySelector('[data-limit]');
    select.value = String(limit);
    const meanings = {
        pending: 'Work is pending.',
        completed: 'Ready for retrieval by the game.',
        delivered: 'Retrieved by the game. Speech may still be playing.',
        cancelled: 'Cancelled before delivery.',
        expired: 'The delivery window has closed.',
    };
    const text = name => (params.get(name) ?? '').trim().slice(0, 200);
    const filters = {
        status: Object.hasOwn(meanings, text('status')) ? text('status') : '',
        q: text('q'), request: text('request'), order: text('order') === 'oldest' ? 'oldest' : 'newest',
    };
    const filtered = Boolean(filters.status || filters.q || filters.request);
    // Keep the existing log limit independent of the speech queue's original 50-row default.
    const size = [50, 100, 200].includes(Number(params.get('size'))) ? Number(params.get('size')) : 50;
    const offset = /^[0-9]{1,9}$/.test(params.get('offset') ?? '') ? Number(params.get('offset')) : 0;
    const pageUrl = changes => url.ui('/', {section: 'control', tab: 'responses', limit, size, ...filters, ...changes});
    select.addEventListener('change', () => window.location.assign(pageUrl({limit: select.value, offset})));
    const form = root.querySelector('[data-filters]');
    const capitalised = value => { const s = String(value ?? ''); return s ? s.charAt(0).toUpperCase() + s.slice(1).replace(/_/g, ' ') : s; };
    for (const [state, meaning] of Object.entries(meanings)) {
        form.elements.status.append(h('option', {value: state, text: capitalised(state)}));
        root.querySelector('[data-states]').append(h('dt', {text: capitalised(state)}), h('dd', {text: meaning}));
    }
    for (const [key, value] of Object.entries(filters)) form.elements[key].value = value;
    form.addEventListener('submit', event => {
        event.preventDefault();
        const data = new FormData(form);
        window.location.assign(pageUrl({status: data.get('status'), order: data.get('order'),
            q: data.get('q').trim(), request: data.get('request').trim()}));
    });
    const clear = root.querySelector('[data-clear]');
    clear.hidden = !filtered;
    clear.href = pageUrl({status: '', q: '', request: ''});
    root.querySelectorAll('[data-size]').forEach(link => {
        link.href = pageUrl({size: link.dataset.size});
        if (Number(link.dataset.size) === size) link.setAttribute('aria-current', 'true');
    });
    const previous = root.querySelector('[data-previous]');
    previous.hidden = offset === 0;
    previous.href = pageUrl({offset: Math.max(0, offset - size)});
    const next = root.querySelector('[data-next]');
    next.href = pageUrl({offset: offset + size});

    const formatLocalTimeFallback = value => {
        if (value === null || value === undefined || value === '') return '';
        let date = null;
        if (value instanceof Date) date = value;
        else if (typeof value === 'number' && Number.isFinite(value)) date = new Date(value > 1e12 ? value : value * 1000);
        else {
            const text = String(value).trim();
            if (!text) return '';
            const iso = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/.exec(text);
            date = iso ? new Date(/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text) ? text.replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00') : `${iso[1]}T${iso[2]}Z`) : new Date(text);
        }
        if (!date || Number.isNaN(date.getTime())) return String(value ?? '');
        const d = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0');
        const t = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0');
        return `${d} ${t}`;
    };
    const formatLocalTime = value => window.SynthUi?.formatLocalTime?.(value) ?? formatLocalTimeFallback(value);
    const localTime = seconds => (!Number.isSafeInteger(seconds) || seconds <= 0) ? '' : formatLocalTime(new Date(seconds * 1000).toISOString());
    const isoOfSeconds = seconds => (!Number.isSafeInteger(seconds) || seconds <= 0) ? '' : new Date(seconds * 1000).toISOString();
    const recordTime = value => (value === null || value === undefined || value === '') ? '' : formatLocalTime(value);
    const short = (value, size = 220) => {
        const text = String(value ?? '').replace(/\s+/g, ' ').trim();
        return text.length > size ? text.slice(0, size - 1) + '…' : text;
    };
    const stat = (label, value) => h('div', {class: 'synth-card'}, h('p', {class: 'synth-stat-label', text: label}), h('div', {class: 'synth-stat-value', text: value}));

    const loadLog = async () => {
        const line = root.querySelector('[data-status]');
        try {
            const data = await api.json(url.root('/control/response-queue?limit=' + limit), {signal});
            const s = data.summary ?? {};
            root.querySelector('[data-stats]').replaceChildren(stat('Total lines', String(s.total ?? 0)), stat('Pending', String(s.pending ?? 0)),
                stat('Delivered', String(s.delivered ?? 0)), stat('Latest', localTime(s.latest_localts) || '—'));
            const items = Array.isArray(data.items) ? data.items : [];
            root.querySelector('[data-rows]').replaceChildren(...items.map(item => {
                const rawIso = isoOfSeconds(item.localts);
                return h('tr', {title: 'Row #' + item.rowid},
                    h('td', {}, h('span', {class: 'synth-pill' + (item.sent ? ' is-ok' : ' is-warning'), text: item.sent ? 'Delivered' : 'Pending'})),
                    h('td', {class: 'control-nowrap'}, h('time', {class: 'control-time', datetime: rawIso, title: rawIso || null, text: localTime(item.localts)})),
                    h('td', {text: item.actor ?? ''}), h('td', {class: 'synth-mono', text: item.action ?? ''}), h('td', {text: item.tag ?? ''}),
                    h('td', {title: item.text ?? '', text: short(item.text)}));
            }));
            root.querySelector('[data-region]').hidden = items.length === 0;
            status(line, items.length ? `The newest ${items.length} of ${s.total ?? items.length} lines.` : 'The response log is empty.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The response log could not be read.', 'error');
        }
    };

    // Inspect one stored message through the read-only editor without claiming delivery.
    const dialog = root.querySelector('[data-dialog]');
    const payload = dialog.querySelector('[data-payload]');
    const summary = dialog.querySelector('[data-summary]');
    const notice = dialog.querySelector('[data-dialog-status]');
    let reading = 0;
    const validId = id => /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));
    const inspect = async id => {
        history.replaceState(null, '', pageUrl({offset, record: id}));
        const sequence = ++reading;
        dialog.querySelector('h2').textContent = 'Stored Message #' + id;
        status(notice, 'Loading message…');
        payload.textContent = '';
        summary.replaceChildren();
        dialog.showModal();
        try {
            const {item} = await api.json(url.edit('/message-queue/' + id), {signal});
            if (sequence !== reading || !dialog.open) return;
            if (String(item?.id) !== id) throw new Error('The returned message does not match this row.');
            status(notice, '');
            for (const [key, value, raw] of [
                ['Message ID', '#' + item.id, null],
                ['State', capitalised(item.status), null],
                ['Type', item.message_type, null],
                ['Request ID', item.request_id, null],
                ['Created', recordTime(item.created_at), item.created_at],
                ['Completed', recordTime(item.completed_at), item.completed_at],
                ['Delivered', recordTime(item.delivered_at), item.delivered_at],
                ['Cancelled', recordTime(item.cancelled_at), item.cancelled_at],
                ['Notification attempts', item.notify_attempts, null],
                ['Error', item.last_error, null],
            ]) {
                // A queue request ID need not match the log correlation ID.
                summary.append(h('div', {}, h('dt', {text: key}), h('dd', {title: raw || null, text: String(value ?? '') || '—'})));
            }
            payload.textContent = JSON.stringify(item.payload ?? null, null, 2);
        } catch (error) {
            if (sequence === reading && dialog.open && error?.name !== 'AbortError') status(notice, error.message || 'Cannot read message.', 'error');
        }
    };
    dialog.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        reading++;
        history.replaceState(null, '', pageUrl({offset}));
        payload.textContent = '';
        summary.replaceChildren();
    });

    const loadQueue = async () => {
        const line = root.querySelector('[data-queue-status]');
        const query = new URLSearchParams({limit: size, offset, order: filters.order === 'newest' ? '-id' : 'id'});
        if (filters.status) query.set('filter[status]', filters.status);
        if (filters.request) query.set('filter[request_id]', filters.request);
        if (filters.q) query.set('q', filters.q);
        try {
            const list = await api.json(url.edit('/message-queue?' + query), {signal});
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Cannot read message queue.');
            const rows = root.querySelector('[data-queue-rows]');
            rows.replaceChildren(...list.items.map(item => {
                const id = String(item.id);
                const valid = validId(id);
                const view = h('button', {type: 'button', class: 'record-view', text: 'View', 'aria-label': 'View message ' + id});
                if (valid) view.addEventListener('click', () => inspect(id));
                const rowTitle = ['Message #' + id, item.request_id ? 'Request ' + item.request_id : ''].filter(Boolean).join(' · ');
                return h('tr', {title: rowTitle},
                    h('td', {}, h('time', {class: 'control-time', datetime: String(item.created_at ?? ''), title: String(item.created_at ?? ''), text: recordTime(item.created_at)})),
                    h('td', {text: item.message_type ?? ''}), h('td', {text: capitalised(item.status ?? '')}),
                    h('td', {}, item.delivered_at ? h('time', {class: 'control-time', datetime: String(item.delivered_at), title: String(item.delivered_at), text: recordTime(item.delivered_at)}) : '—'),
                    h('td', {text: item.notify_attempts ?? ''}),
                    h('td', {class: 'control-error', text: item.last_error ?? ''}), h('td', {}, valid ? view : ''));
            }));
            next.hidden = offset + list.items.length >= list.total;
            root.querySelector('[data-queue-region]').hidden = !list.items.length;
            status(line, list.items.length
                ? `Showing ${list.items.length} of ${list.total} ${filtered ? 'matching ' : ''}messages. Page ${Math.floor(offset / size) + 1} / ${Math.max(1, Math.ceil(list.total / size))}. ${filters.order === 'newest' ? 'Highest' : 'Lowest'} ID first.`
                : offset ? 'No messages on this page. Use Previous to return.' : filtered ? 'No messages match these filters.' : 'The speech message queue is empty.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The speech message queue could not be read.', 'error');
        }
    };

    const refreshButton = root.querySelector('[data-refresh]');
    const refresh = async () => {
        refreshButton.disabled = true;
        await Promise.all([loadQueue(), loadLog()]);
        refreshButton.disabled = false;
    };
    refreshButton.addEventListener('click', refresh);
    refresh();
    if (validId(params.get('record'))) inspect(params.get('record'));
    return () => { reading++; };
});
