/**
 * Response Queue (templates/control-response-queue.twig): the response log's totals and newest lines
 * (GET /api/v1/control/response-queue) and the newest entries of the durable speech message queue
 * (GET /api/v1/edit/message-queue). Read-only; the row count lives in the address (?limit=).
 */
SynthUi.page('response-queue', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const LIMITS = [50, 100, 200, 500];
    const params = new URLSearchParams(window.location.search);
    const limit = LIMITS.includes(Number(params.get('limit'))) ? Number(params.get('limit')) : 100;
    const select = root.querySelector('[data-limit]');
    select.value = String(limit);
    select.addEventListener('change', () => window.location.assign(url.ui('/', {section: 'control', tab: 'responses', limit: select.value === '100' ? '' : select.value})));

    // localts is the server's Unix time of the line, shown in the browser's own time zone.
    const localTime = seconds => {
        if (!Number.isSafeInteger(seconds) || seconds <= 0) return '';
        const d = new Date(seconds * 1000);
        const pad = n => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
    };
    const utcTime = value => { const d = new Date(String(value ?? '')); return Number.isNaN(d.getTime()) ? String(value ?? '') : d.toISOString().slice(0, 19).replace('T', ' '); };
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
            root.querySelector('[data-rows]').replaceChildren(...items.map(item => h('tr', {},
                h('td', {class: 'synth-mono', text: item.rowid}),
                h('td', {}, h('span', {class: 'synth-pill' + (item.sent ? ' is-ok' : ' is-warning'), text: item.sent ? 'Delivered' : 'Pending'})),
                h('td', {class: 'control-nowrap', text: localTime(item.localts)}),
                h('td', {text: item.actor ?? ''}), h('td', {class: 'synth-mono', text: item.action ?? ''}), h('td', {text: item.tag ?? ''}),
                h('td', {title: item.text ?? '', text: short(item.text)}))));
            root.querySelector('[data-region]').hidden = items.length === 0;
            status(line, items.length ? `The newest ${items.length} of ${s.total ?? items.length} lines.` : 'The response log is empty.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The response log could not be read.', 'error');
        }
    };

    const loadQueue = async () => {
        const line = root.querySelector('[data-queue-status]');
        try {
            const list = await api.json(url.edit('/message-queue?limit=50&order=-id'), {signal});
            const items = Array.isArray(list.items) ? list.items : [];
            const tone = value => (value === 'delivered' ? ' is-ok' : ['failed', 'expired', 'cancelled'].includes(value) ? ' is-error' : ' is-warning');
            root.querySelector('[data-queue-rows]').replaceChildren(...items.map(item => h('tr', {},
                h('td', {class: 'synth-mono', text: item.id}),
                h('td', {}, h('span', {class: 'synth-pill' + tone(item.status), text: String(item.status ?? '')})),
                h('td', {class: 'control-nowrap', text: utcTime(item.created_at)}),
                h('td', {text: item.message_type ?? ''}), h('td', {class: 'synth-mono', text: item.request_id ?? ''}),
                h('td', {class: 'control-nowrap', text: utcTime(item.delivered_at)}),
                h('td', {class: 'control-error', text: item.last_error ?? ''}))));
            root.querySelector('[data-queue-region]').hidden = items.length === 0;
            status(line, items.length ? `The newest ${items.length} of ${list.total} speech messages.` : 'The speech message queue is empty.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The speech message queue could not be read.', 'error');
        }
    };

    const refresh = () => { loadLog(); loadQueue(); };
    root.querySelector('[data-refresh]').addEventListener('click', refresh);
    refresh();
});
