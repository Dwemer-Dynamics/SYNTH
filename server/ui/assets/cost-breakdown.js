// Read-only UTC day or ISO week. Keep amounts as decimal strings until calculating chart proportions.
SynthUi.page('cost-breakdown', ctx => {
    'use strict';
    const {root, h: el, api, signal, url} = ctx;
    const content = root.querySelector('#control-content');
    const dateForm = root.querySelector('[data-cost-date-form]');
    const weekForm = root.querySelector('[data-cost-week-form]');
    const todayLink = root.querySelector('[data-cost-today]');

    const DATE = /^(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}$/;
    const WEEK = /^([0-9]{4})-W([0-9]{2})$/;
    const DECIMAL = /^(-?)(\d+)(?:\.(\d+))?$/;
    const DAY = 86400000;
    const PERIOD_NAMES = {day:'Day', week:'Week'};
    const COLOURS = ['var(--synth-accent)', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#14b8a6', '#6366f1', '#f97316', '#22c55e'];
    const FAILURES = {
        400: 'That period or date was not accepted. Choose a valid date or week, then select Apply Date or Apply Week.',
        403: 'You are not allowed to read cost totals from this browser.',
        503: 'Cost totals are unavailable right now. Try again in a moment.',
    };

    // ---- Dates and ISO weeks, all in UTC. Years 1 to 9999 (setUTCFullYear, so years below 100 are not 19xx). ----
    const utc = (year, month, day) => { const d = new Date(0); d.setUTCFullYear(year, month - 1, day); d.setUTCHours(0, 0, 0, 0); return d; };
    const pad = (value, size) => String(value).padStart(size, '0');
    const isoDate = date => `${pad(date.getUTCFullYear(), 4)}-${pad(date.getUTCMonth() + 1, 2)}-${pad(date.getUTCDate(), 2)}`;
    const addDays = (date, days) => new Date(date.getTime() + days * DAY);
    // A real calendar date (YYYY-MM-DD) as a UTC midnight Date, or null.
    const parseDate = value => {
        if (typeof value !== 'string' || !DATE.test(value)) return null;
        const [y, m, d] = value.split('-').map(Number);
        const date = utc(y, m, d);
        return isoDate(date) === value ? date : null;
    };
    const mondayOf = date => addDays(date, -((date.getUTCDay() + 6) % 7));
    // ISO week-year and week of a date: the week belongs to the year that holds its Thursday.
    const isoWeekOf = date => {
        const thursday = addDays(mondayOf(date), 3);
        const year = thursday.getUTCFullYear();
        return {year, week: 1 + Math.floor((thursday - utc(year, 1, 1)) / (7 * DAY))};
    };
    const weeksInYear = year => isoWeekOf(utc(year, 12, 28)).week;
    // Monday of ISO week `week` of week-year `year` (4 January is always in week 1), or null when out of range.
    const weekMonday = (year, week) => {
        if (!Number.isInteger(year) || !Number.isInteger(week) || year < 1 || year > 9999 || week < 1 || week > weeksInYear(year)) return null;
        const monday = addDays(mondayOf(utc(year, 1, 4)), (week - 1) * 7);
        return monday.getUTCFullYear() >= 1 ? monday : null;
    };
    const weekValue = date => { const {year, week} = isoWeekOf(date); return `${pad(year, 4)}-W${pad(week, 2)}`; };
    const parseWeek = value => { const m = WEEK.exec(value ?? ''); return m ? weekMonday(Number(m[1]), Number(m[2])) : null; };
    const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const dayText = date => `${WEEKDAYS[date.getUTCDay()]}, ${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC'}).replace(/\s/g, '\u00a0')}`;
    const todayUtc = () => parseDate(new Date().toISOString().slice(0, 10));

    // ---- Money: decimal strings rounded half away from zero to cents, as text. ----
    const groupDigits = digits => digits.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const money = value => {
        const [, sign, whole, fraction = ''] = DECIMAL.exec(value);
        const nonzero = /[1-9]/.test(whole + fraction);
        const negative = sign === '-' && nonzero;
        const cents = BigInt(whole + (fraction + '00').slice(0, 2)) + ((fraction[2] ?? '0') >= '5' ? 1n : 0n);
        const digits = pad(cents.toString(), 3);
        const rounded = `${negative ? '−' : ''}$${groupDigits(digits.slice(0, -2))}.${digits.slice(-2)}`;
        const exactFraction = fraction.replace(/0+$/, '');
        const exact = `${negative ? '−' : ''}$${groupDigits(whole.replace(/^0+(?=\d)/, ''))}${exactFraction ? '.' + exactFraction : ''}`;
        const subcent = nonzero && !/[1-9]/.test(whole + fraction.slice(0, 2));
        // Below a cent the exact amount is the only useful figure ("$0.0004", not "< $0.01").
        return {text: subcent ? exact : rounded, exact, subcent, precise: exactFraction.length > 2, negative, nonzero, value: Number(value)};
    };
    // A money cell: the cent amount, or the exact amount when it is below a cent (and as a tooltip when it has more digits).
    const amountNode = (amount, extraClass = '') => {
        const m = money(amount);
        return el('span', {class:`cost-amount ${extraClass}`.trim(), title: m.precise ? `Exact: ${m.exact}` : null}, m.text);
    };
    const shareText = share => share <= 0 ? '0%' : share < 0.001 ? '< 0.1%' : `${(share * 100).toFixed(1)}%`;
    const purposeName = purpose => {
        if (purpose === null) return 'No purpose recorded';
        if (purpose.trim() === '') return '(blank purpose)';
        return purpose.charAt(0).toUpperCase() + purpose.slice(1);
    };

    const SVG = 'http://www.w3.org/2000/svg';
    const svgEl = (tag, attributes = {}) => {
        const node = document.createElementNS(SVG, tag);
        Object.entries(attributes).forEach(([key, value]) => node.setAttribute(key, String(value)));
        return node;
    };

    // ---- The address decides what is shown; anything unusable falls back to the server default (today). ----
    const address = new URLSearchParams(window.location.search);
    const period = address.get('period') === 'week' ? 'week' : 'day';
    const requestedDate = parseDate(address.get('date')) ? address.get('date') : '';
    const pageUrl = values => url.ui('/', {section:'control', tab:'audit', ...values});
    // ---- Week picker: native <input type="week"> where supported, else an ISO week-year and week number pair. ----
    const weekNative = weekForm?.querySelector('input[name="week"]');
    const weekError = weekForm?.querySelector('[data-cost-week-error]');
    const nativeWeek = !!weekNative && weekNative.type === 'week';
    let fallbackYear = null;
    let fallbackWeek = null;
    if (weekForm && weekNative && !nativeWeek) {
        fallbackYear = el('input', {type:'number', name:'week_year', inputmode:'numeric', min:1, max:9999, step:1, required:true, class:'cost-week-year', 'aria-describedby':'cost-week-hint cost-week-error'});
        fallbackWeek = el('input', {type:'number', name:'week_number', inputmode:'numeric', min:1, max:53, step:1, required:true, class:'cost-week-number', 'aria-describedby':'cost-week-hint cost-week-error'});
        const group = el('fieldset', {class:'cost-week-fallback', 'aria-describedby':'cost-week-hint'},
            el('legend', {}, 'Week'),
            el('div', {class:'cost-week-pair'},
                el('label', {}, 'Week year', fallbackYear),
                el('label', {}, 'Week', fallbackWeek)),
            el('span', {class:'cost-week-hint', id:'cost-week-hint'}, 'ISO week 1 holds the year’s first Thursday.'));
        weekNative.closest('label').replaceWith(group);
        fallbackYear.addEventListener('input', () => {
            const year = Number(fallbackYear.value);
            if (Number.isInteger(year) && year >= 1 && year <= 9999) fallbackWeek.max = String(weeksInYear(year));
        });
    }
    if (nativeWeek) weekNative.max = weekValue(utc(9999, 12, 31));
    const setWeekPicker = date => {
        if (nativeWeek) { weekNative.value = weekValue(date); return; }
        if (!fallbackYear) return;
        const {year, week} = isoWeekOf(date);
        fallbackYear.value = String(year);
        fallbackWeek.value = String(week);
        fallbackWeek.max = String(weeksInYear(year));
    };
    const setWeekError = (message, field) => {
        if (!weekError) return;
        weekError.textContent = message;
        weekError.hidden = !message;
        weekForm.querySelectorAll('input:not([type="hidden"])').forEach(input => input.removeAttribute('aria-invalid'));
        if (message && field) { field.setAttribute('aria-invalid', 'true'); field.focus(); }
    };
    weekForm?.addEventListener('submit', event => {
        event.preventDefault();
        let monday;
        if (nativeWeek) {
            monday = parseWeek(weekNative.value);
            if (!monday) return setWeekError('Choose a week, then select Apply Week.', weekNative);
        } else if (fallbackYear) {
            const year = fallbackYear.value.trim() === '' ? NaN : Number(fallbackYear.value);
            const week = fallbackWeek.value.trim() === '' ? NaN : Number(fallbackWeek.value);
            if (!Number.isInteger(year) || year < 1 || year > 9999) return setWeekError('Enter an ISO week year from 1 to 9999.', fallbackYear);
            const last = weeksInYear(year);
            if (!Number.isInteger(week) || week < 1 || week > last) return setWeekError(`Enter a week from 1 to ${last} for ${year}.`, fallbackWeek);
            monday = weekMonday(year, week);
            if (!monday) return setWeekError('That week is outside the supported dates.', fallbackWeek);
        }
        if (!monday) return;
        setWeekError('');
        window.location.assign(pageUrl({period:'week', date: isoDate(monday)}));
    });
    weekForm?.addEventListener('input', () => { if (weekError && !weekError.hidden) setWeekError(''); });

    // The pickers show the address before the answer arrives; render() replaces them with the period actually shown.
    const initialAnchor = parseDate(requestedDate) ?? todayUtc();
    if (dateForm) dateForm.elements.date.value = isoDate(initialAnchor);
    setWeekPicker(initialAnchor);
    const markToday = isToday => { if (todayLink) { if (isToday) todayLink.setAttribute('aria-current', 'date'); else todayLink.removeAttribute('aria-current'); } };
    markToday(period === 'day' && (!requestedDate || requestedDate === isoDate(todayUtc())));

    // ---- Reading and checking the answer. ----
    class CostReadError extends Error {
        constructor(message, status) { super(message); this.status = status; }
    }
    const count = value => Number.isSafeInteger(value) && value >= 0;
    const decimal = value => typeof value === 'string' && DECIMAL.test(value) && Number.isFinite(Number(value));
    const validTotal = item => item !== null && typeof item === 'object' && !Array.isArray(item)
        && (item.purpose === null || typeof item.purpose === 'string')
        && decimal(item.amount) && count(item.request_count);
    const verify = (data, anchor) => {
        if (data === null || typeof data !== 'object' || data.period !== period || data.timezone !== 'UTC' || data.currency !== 'USD') return false;
        const start = parseDate(data.start);
        if (!start) return false;
        const end = addDays(start, period === 'week' ? 7 : 1);
        if (isoDate(end) !== data.end_exclusive || anchor < start || anchor >= end) return false;
        if (period === 'week' && start.getUTCDay() !== 1) return false;
        if (!['request_count', 'missing_cost_count', 'zero_cost_count'].every(key => count(data[key]))) return false;
        if (!(data.total_amount === null || decimal(data.total_amount))) return false;
        return Array.isArray(data.totals) && data.totals.every(validTotal);
    };

    const read = async () => {
        // Pin Today for this request even if the response crosses midnight.
        const anchor = parseDate(requestedDate) ?? todayUtc();
        const query = new URLSearchParams({period, date: isoDate(anchor)});
        const reply = await api.send(url.root('/control/cost-breakdown?' + query), {signal});
        if (!reply.ok) throw new CostReadError(FAILURES[reply.status] ?? `Cost totals could not be loaded (HTTP ${reply.status}).`, reply.status);
        if (!verify(reply.data, anchor)) throw new CostReadError('The cost totals answer could not be verified.', reply.status);
        return reply.data;
    };

    // ---- Pie: positive purposes only, with a hide/show legend and a readout for hover and keyboard focus. ----
    const CENTRE = 100;
    const RADIUS = 96;
    const point = angle => `${CENTRE + RADIUS * Math.cos(angle)} ${CENTRE + RADIUS * Math.sin(angle)}`;
    const pie = (groups, labelId) => {
        const svg = svgEl('svg', {viewBox:'0 0 200 200', class:'cost-pie', role:'img', 'aria-labelledby': labelId, focusable:'false'});
        const readout = el('p', {class:'cost-readout', 'data-cost-readout':''});
        const legend = el('ul', {class:'cost-legend', 'aria-label':'Purposes in the chart. Select one to hide or show it.'});
        const shown = new Set(groups.map(group => group.key));
        let active = null;

        const visibleTotal = () => groups.reduce((sum, group) => shown.has(group.key) ? sum + group.money.value : sum, 0);
        const shareOf = group => { const total = visibleTotal(); return shown.has(group.key) && total > 0 ? group.money.value / total : 0; };
        const describe = group => shown.has(group.key)
            ? `${group.name}: ${group.money.text}, ${shareText(shareOf(group))} of the shown cost, ${group.requests} ${group.requests === 1 ? 'request' : 'requests'}`
            : `${group.name}: ${group.money.text}, hidden from the chart, ${group.requests} ${group.requests === 1 ? 'request' : 'requests'}`;
        const summary = () => {
            const visible = groups.filter(group => shown.has(group.key)).length;
            return visible === 0 ? 'All purposes are hidden. Select a purpose below to show it again.'
                : `Showing ${visible} of ${groups.length} ${groups.length === 1 ? 'purpose' : 'purposes'}.`;
        };
        const setReadout = group => {
            active = group;
            readout.textContent = group && shown.size ? describe(group) : summary();
            svg.querySelectorAll('[data-slice]').forEach(path => path.classList.toggle('is-active', !!group && path.dataset.slice === group.key));
            svg.classList.toggle('has-active', !!group && shown.has(group.key));
        };

        const draw = () => {
            svg.replaceChildren();
            const total = visibleTotal();
            const visible = groups.filter(group => shown.has(group.key));
            if (visible.length === 0 || total <= 0) {
                svg.append(svgEl('circle', {cx:CENTRE, cy:CENTRE, r:RADIUS, class:'cost-pie-empty'}));
            } else {
                let angle = -Math.PI / 2;
                visible.forEach(group => {
                    const sweep = (group.money.value / total) * Math.PI * 2;
                    // Split the arc so a nearly full slice survives coincident endpoints.
                    const arc = `A ${RADIUS} ${RADIUS} 0 0 1`;
                    const shape = visible.length === 1
                        ? svgEl('circle', {cx:CENTRE, cy:CENTRE, r:RADIUS})
                        : svgEl('path', {d:`M ${CENTRE} ${CENTRE} L ${point(angle)} ${arc} ${point(angle + sweep / 2)} ${arc} ${point(angle + sweep)} Z`});
                    shape.setAttribute('fill', group.colour);
                    shape.setAttribute('class', 'cost-slice');
                    shape.dataset.slice = group.key;
                    shape.addEventListener('pointerenter', () => setReadout(group));
                    shape.addEventListener('pointerleave', () => { if (active === group) setReadout(null); });
                    svg.append(shape);
                    angle += sweep;
                });
            }
            legend.querySelectorAll('button').forEach(button => {
                const group = groups.find(item => item.key === button.dataset.key);
                button.setAttribute('aria-pressed', String(shown.has(group.key)));
                button.querySelector('.cost-legend-share').textContent = shown.has(group.key) ? shareText(shareOf(group)) : 'hidden';
            });
            setReadout(active);
        };

        groups.forEach(group => {
            const button = el('button', {type:'button', class:'cost-legend-button', 'data-key': group.key, 'aria-pressed':'true'},
                el('span', {class:'cost-swatch', 'aria-hidden':'true', style:`background:${group.colour}`}),
                el('span', {class:'cost-legend-name'}, group.name),
                el('span', {class:'cost-legend-amount'}, group.money.text),
                el('span', {class:'cost-legend-share'}, ''));
            button.addEventListener('click', () => {
                if (shown.has(group.key)) shown.delete(group.key); else shown.add(group.key);
                active = group;
                draw();
            });
            button.addEventListener('pointerenter', () => setReadout(group));
            button.addEventListener('pointerleave', () => { if (active === group && document.activeElement !== button) setReadout(null); });
            button.addEventListener('focus', () => setReadout(group));
            button.addEventListener('blur', () => { if (active === group) setReadout(null); });
            legend.append(el('li', {}, button));
        });
        draw();
        return {svg, legend, readout};
    };

    // ---- Rendering. ----
    const summaryItem = (label, value, note) => el('div', {}, el('dt', {}, label), el('dd', {}, value, note ? [' ', el('span', {class:'muted'}, note)] : []));

    const render = data => {
        const start = parseDate(data.start);
        const last = addDays(start, period === 'week' ? 6 : 0);
        // The day the pickers and Previous/Next move from: the address date, else today (UTC) when in range, else the start.
        const today = todayUtc();
        const anchor = parseDate(requestedDate) ?? (today >= start && today <= last ? today : start);
        if (dateForm) dateForm.elements.date.value = isoDate(anchor);
        setWeekPicker(period === 'week' ? start : anchor);
        markToday(period === 'day' && isoDate(start) === isoDate(today));

        const step = period === 'week' ? 7 : 1;
        const unit = period === 'week' ? 'week' : 'day';
        const unitLabel = period === 'week' ? 'Week' : 'Day';
        const weekLabel = period === 'week' ? ` · ISO week ${weekValue(start)}` : '';
        const range = period === 'week' && last > start ? `${dayText(start)} to ${dayText(last)}` : dayText(start);
        const previous = isoDate(addDays(anchor, -step));
        const next = isoDate(addDays(anchor, step));
        const navigation = el('nav', {class:'btn-row cost-steps', 'aria-label':'Previous or next period'},
            DATE.test(previous) && el('a', {class:'button', href: pageUrl({period, date: previous})}, `‹ Previous ${unitLabel}`),
            DATE.test(next) && el('a', {class:'button', href: pageUrl({period, date: next})}, `Next ${unitLabel} ›`));
        const heading = el('h2', {class:'cost-range', id:'cost-range', tabindex:'-1'}, `${PERIOD_NAMES[period]}: ${range} (UTC)${weekLabel}`);

        // The period's one USD total; "no cost recorded" is not $0.00.
        const total = el('div', {class:'cost-total'},
            el('span', {class:'cost-total-label'}, 'Total Cost'),
            data.total_amount === null
                ? el('span', {class:'cost-total-value is-missing'}, 'No cost recorded')
                : amountNode(data.total_amount, 'cost-total-value'));
        const facts = el('dl', {class:'cost-facts', 'aria-label':'Recorded requests'},
            summaryItem('Requests', Number(data.request_count).toLocaleString('en-US')),
            summaryItem('Free Requests', Number(data.zero_cost_count).toLocaleString('en-US')),
            summaryItem('Unpriced Requests', Number(data.missing_cost_count).toLocaleString('en-US'), data.missing_cost_count ? 'not in the total' : null));

        const parts = [navigation, heading, el('div', {class:'cost-overview'}, total, facts)];

        if (data.request_count === 0) {
            parts.push(el('p', {class:'empty-state'}, `No LLM requests were recorded in this ${unit} (UTC).`));
        } else if (data.totals.length === 0) {
            parts.push(el('p', {class:'empty-state'}, data.missing_cost_count === data.request_count
                ? `None of this ${unit}'s requests recorded a cost.`
                : 'No cost by purpose was recorded in this period.'));
        } else {
            const groups = data.totals
                .map((item, index) => ({key: String(index), name: purposeName(item.purpose), blank: item.purpose === null, amount: item.amount, money: money(item.amount), requests: item.request_count}))
                .sort((a, b) => b.money.value - a.money.value);
            const positive = groups.filter(group => group.money.value > 0);
            positive.forEach((group, index) => { group.colour = COLOURS[index % COLOURS.length]; });

            const chartTitle = el('h3', {class:'cost-section-title', id:'cost-chart-title'}, 'Cost By Purpose');
            if (positive.length) {
                const chart = pie(positive, 'cost-chart-title');
                parts.push(el('section', {class:'cost-chart', 'aria-labelledby':'cost-chart-title'},
                    chartTitle,
                    el('div', {class:'cost-chart-body'},
                        el('div', {class:'cost-pie-frame'}, chart.svg),
                        el('div', {class:'cost-chart-side'}, chart.readout, chart.legend))));
            } else {
                parts.push(chartTitle, el('p', {class:'empty-state'}, 'No purpose has a positive cost, so there is nothing to chart. The detail table lists every purpose.'));
            }

            const positiveTotal = positive.reduce((sum, group) => sum + group.money.value, 0);
            const rows = groups.map(group => el('tr', {},
                el('th', {scope:'row', class: group.blank ? 'cost-purpose muted synth-keep-case' : 'cost-purpose synth-keep-case'},
                    group.colour ? el('span', {class:'cost-swatch', 'aria-hidden':'true', style:`background:${group.colour}`}) : null,
                    el('span', {}, group.name)),
                el('td', {class:'synth-mono cost-cell-amount'}, amountNode(group.amount)),
                el('td', {class:'cost-cell-share'}, group.money.value > 0 && positiveTotal > 0 ? shareText(group.money.value / positiveTotal)
                    : el('span', {class:'muted'}, group.money.negative ? 'credit, not charted' : 'zero, not charted')),
                el('td', {class:'cost-cell-count'}, String(group.requests))));
            parts.push(el('h3', {class:'cost-section-title', id:'cost-detail-title'}, 'Purpose Detail'),
                el('div', {class:'synth-table-scroll cost-detail', tabindex:'0', role:'region', 'aria-labelledby':'cost-detail-title'},
                    el('table', {class:'synth-table cost-totals'},
                        el('caption', {class:'visually-hidden'}, 'Recorded cost by purpose in US dollars, including zero and negative amounts. Share is of the positive cost.'),
                        el('thead', {}, el('tr', {}, el('th', {scope:'col'}, 'Purpose'), el('th', {scope:'col'}, 'Cost'), el('th', {scope:'col'}, 'Share'), el('th', {scope:'col'}, 'Requests'))),
                        el('tbody', {}, rows))));
        }
        content.replaceChildren(...parts);
    };

    const failure = error => {
        const retry = el('button', {type:'button', class:'button', 'data-cost-retry':''}, 'Try again');
        retry.addEventListener('click', () => load(true));
        const message = el('p', {class:'synth-status error', role:'alert'}, error.message);
        content.replaceChildren(message, el('div', {class:'btn-row'}, retry, error.status === 400 ? el('a', {class:'button', href: pageUrl({period:'day'})}, 'Today') : null));
        return retry;
    };

    let sequence = 0;
    const load = async (fromRetry = false) => {
        const mine = ++sequence;
        content.setAttribute('aria-busy', 'true');
        const status = el('p', {role:'status', tabindex:'-1'}, 'Loading cost totals…');
        content.replaceChildren(status);
        // Retry removes the focused button; keep focus inside the panel while the read runs.
        if (fromRetry) status.focus();
        try {
            const data = await read();
            if (mine !== sequence) return;
            render(data);
            if (fromRetry) content.querySelector('#cost-range')?.focus();
        } catch (error) {
            if (error.name === 'AbortError' || mine !== sequence) return;
            const retry = failure(error);
            if (fromRetry) retry.focus();
        } finally {
            if (mine === sequence) content.removeAttribute('aria-busy');
        }
    };

    signal.addEventListener('abort', () => { sequence++; }, {once:true});
    load();
});
