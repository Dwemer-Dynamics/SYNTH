/**
 * Cost Breakdown (templates/control-cost-breakdown.twig): recorded LLM cost of one UTC day or ISO week (Monday to
 * Sunday, UTC) from GET /api/v1/control/cost-breakdown?period=day|week&date=YYYY-MM-DD, as totals and a table by
 * purpose with each purpose's share. Read-only. Amounts arrive as decimal strings; a missing total means no cost was
 * recorded and is never shown as $0.00. The period lives in the address (?period=&date=).
 */
SynthUi.page('cost-breakdown', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const DATE = /^(?!0000)\d{4}-\d{2}-\d{2}$/;
    const params = new URLSearchParams(window.location.search);
    const period = params.get('period') === 'week' ? 'week' : 'day';
    const date = DATE.test(params.get('date') ?? '') ? params.get('date') : '';
    const pageUrl = (p, d) => url.ui('/', {section: 'control', tab: 'audit', period: p === 'day' ? '' : p, date: d});

    // ISO weeks, in UTC: week 1 holds 4 January; a week starts on Monday.
    const pad = (value, size = 2) => String(value).padStart(size, '0');
    const isoDate = d => `${pad(d.getUTCFullYear(), 4)}-${pad(d.getUTCMonth() + 1)}-${pad(d.getUTCDate())}`;
    const mondayOfWeek = value => {
        const match = /^(\d{4})-W(\d{2})$/.exec(value);
        if (!match) return '';
        const jan4 = new Date(Date.UTC(Number(match[1]), 0, 4));
        const monday = new Date(jan4.getTime() - ((jan4.getUTCDay() + 6) % 7) * 86400000 + (Number(match[2]) - 1) * 7 * 86400000);
        return isoDate(monday);
    };
    const weekOf = value => {
        const d = new Date(value + 'T00:00:00Z');
        const thursday = new Date(d.getTime() + (3 - ((d.getUTCDay() + 6) % 7)) * 86400000);
        const jan1 = new Date(Date.UTC(thursday.getUTCFullYear(), 0, 1));
        return `${thursday.getUTCFullYear()}-W${pad(Math.ceil(((thursday - jan1) / 86400000 + 1) / 7))}`;
    };
    const today = isoDate(new Date());
    const dayForm = root.querySelector('[data-day-form]');
    const weekForm = root.querySelector('[data-week-form]');
    dayForm.elements.date.value = date || today;
    weekForm.elements.week.value = weekOf(date || today);
    dayForm.addEventListener('submit', event => { event.preventDefault(); window.location.assign(pageUrl('day', dayForm.elements.date.value)); });
    weekForm.addEventListener('submit', event => {
        event.preventDefault();
        const monday = mondayOfWeek(weekForm.elements.week.value);
        if (monday) window.location.assign(pageUrl('week', monday));
    });
    root.querySelector('[data-today]').href = pageUrl('day', '');

    // Dollars for display: cents, or the exact value when it is below a cent.
    const money = amount => {
        if (amount === null || amount === undefined) return 'No cost recorded';
        const n = Number(amount);
        if (!Number.isFinite(n)) return String(amount);
        return Math.abs(n) > 0 && Math.abs(n) < 0.01 ? '$' + String(amount) + ' (under a cent)' : '$' + n.toFixed(2);
    };
    const stat = (label, value) => h('div', {class: 'synth-card'}, h('p', {class: 'synth-stat-label', text: label}), h('div', {class: 'synth-stat-value', text: value}));

    const load = async () => {
        try {
            const data = await api.json(url.root('/control/cost-breakdown?' + new URLSearchParams({period, ...(date ? {date} : {})})), {signal});
            const range = data.period === 'week' ? `${data.start} to ${data.end_exclusive} (exclusive), UTC` : `${data.start}, UTC`;
            const stats = root.querySelector('[data-stats]');
            stats.replaceChildren(stat('Total', money(data.total_amount)), stat('Requests', String(data.request_count ?? 0)),
                stat('Without a cost figure', String(data.missing_cost_count ?? 0)), stat('Zero cost', String(data.zero_cost_count ?? 0)));
            stats.hidden = false;
            const totals = Array.isArray(data.totals) ? data.totals : [];
            const positive = totals.reduce((sum, row) => sum + Math.max(0, Number(row.amount) || 0), 0);
            root.querySelector('[data-caption]').textContent = 'Cost by purpose · ' + range;
            root.querySelector('[data-rows]').replaceChildren(...totals.map(row => {
                const share = positive > 0 ? Math.max(0, Number(row.amount) || 0) / positive : 0;
                return h('tr', {}, h('td', {text: row.purpose ?? 'Not labelled'}), h('td', {text: String(row.request_count ?? 0)}),
                    h('td', {class: 'synth-mono', title: row.amount ?? '', text: money(row.amount)}),
                    h('td', {class: 'control-share'}, h('span', {class: 'control-bar', style: `--share:${(share * 100).toFixed(1)}%`}), h('span', {text: (share * 100).toFixed(1) + '%'})));
            }));
            root.querySelector('[data-region]').hidden = totals.length === 0;
            status(line, totals.length ? (data.period === 'week' ? 'Week of ' : 'Day ') + range + '.'
                : `No cost was recorded for ${range}.` + (data.request_count ? ` ${data.request_count} request(s) carried no cost figure.` : ''));
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'Costs could not be read.', 'error');
        }
    };
    load();
});
