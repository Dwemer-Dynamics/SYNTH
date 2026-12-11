/**
 * Diary Calendar (templates/roleplay-diary-calendar.twig, R13e; the classic ui/diarylog.php's Fallout calendar view): GET
 * /api/v1/roleplay/diary-calendar lists the Fallout days with diary entries; the page draws one month (Fallout dates are
 * calendar dates from 23 October 2287) and marks those days. A marked day lists its entries (…?date=YYYY-MM-DD). The month
 * and day live in the address (&month=YYYY-MM&date=YYYY-MM-DD). Read-only.
 */
SynthUi.page('roleplay-diary-calendar', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const $ = selector => root.querySelector(selector);
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const line = $('[data-status]');
    const dayLine = $('[data-day-status]');
    const monthSelect = $('[data-month-select]');
    const params = new URLSearchParams(window.location.search);

    let counts = new Map();
    let months = [];
    let view = null;
    let chosen = '';
    let reading = 0;
    const monthKey = (year, month) => `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}`;
    const monthName = key => `${MONTHS[Number(key.slice(5, 7)) - 1]} ${Number(key.slice(0, 4))}`;
    const dayName = date => `${Number(date.slice(8, 10))} ${monthName(date.slice(0, 7))}`;
    const remember = () => history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'diarycalendar', month: view ?? '', date: chosen}));

    const draw = key => {
        view = key;
        const year = Number(key.slice(0, 4));
        const month = Number(key.slice(5, 7));
        const first = new Date(Date.UTC(year, month - 1, 1)).getUTCDay();
        const length = new Date(Date.UTC(year, month, 0)).getUTCDate();
        $('[data-month-title]').textContent = monthName(key);
        $('[data-month-caption]').textContent = 'Diary entries in ' + monthName(key);
        const cells = [...Array(first).fill(null), ...Array.from({length}, (_, n) => n + 1)];
        while (cells.length % 7) cells.push(null);
        const weeks = [];
        for (let n = 0; n < cells.length; n += 7) weeks.push(cells.slice(n, n + 7));
        $('[data-weeks]').replaceChildren(...weeks.map(week => h('tr', {}, ...week.map(day => {
            if (day === null) return h('td', {});
            const date = key + '-' + String(day).padStart(2, '0');
            const count = counts.get(date) ?? 0;
            if (!count) return h('td', {}, h('span', {text: String(day)}));
            const button = h('button', {type: 'button', class: 'diary-calendar-mark', 'aria-pressed': date === chosen ? 'true' : 'false',
                'aria-label': `${dayName(date)}: ${count} ${count === 1 ? 'entry' : 'entries'}`},
                h('span', {text: String(day)}), h('small', {text: String(count)}));
            button.addEventListener('click', () => openDay(date, true));
            return h('td', {class: 'has-entries'}, button);
        }))));
        monthSelect.value = months.includes(key) ? key : '';
        $('[data-month-previous]').disabled = !months.length || key <= months[0];
        $('[data-month-next]').disabled = !months.length || key >= months[months.length - 1];
        remember();
    };
    // ‹ and › step one calendar month, within the months that have entries.
    const step = delta => {
        const year = Number(view.slice(0, 4));
        const month = Number(view.slice(5, 7)) - 1 + delta;
        draw(monthKey(year + Math.floor(month / 12), ((month % 12) + 12) % 12 + 1));
    };
    $('[data-month-previous]').addEventListener('click', () => step(-1));
    $('[data-month-next]').addEventListener('click', () => step(1));
    monthSelect.addEventListener('change', () => { if (monthSelect.value) draw(monthSelect.value); });

    const openDay = async (date, focus = false) => {
        const sequence = ++reading;
        chosen = date;
        draw(date.slice(0, 7));
        $('[data-day-title]').textContent = dayName(date);
        $('[data-day-entries]').replaceChildren();
        status(dayLine, 'Reading the entries…');
        if (focus) $('[data-day-title]').focus();
        try {
            const data = await api.json(url.root('/roleplay/diary-calendar?' + new URLSearchParams({date})), {signal});
            if (sequence !== reading) return;
            const entries = Array.isArray(data.entries) ? data.entries : [];
            status(dayLine, !entries.length ? 'No entries on this day.' : data.truncated ? `The first ${entries.length} entries.` : `${entries.length} ${entries.length === 1 ? 'entry' : 'entries'}.`);
            $('[data-day-entries]').replaceChildren(...entries.map((entry, index) => h('details', {class: 'synth-card diary-archive-entry', open: index === 0},
                h('summary', {}, h('strong', {text: entry.topic || 'Untitled'}),
                    h('span', {class: 'synth-muted', text: ' · ' + [String(entry.people ?? '').split('|').map(name => name.trim()).filter(Boolean).join(', '), String(entry.date ?? '').slice(11)].filter(Boolean).join(' · ')})),
                entry.location ? h('p', {class: 'synth-muted', text: entry.location}) : null,
                h('div', {class: 'diary-text'}, ...String(entry.text ?? '').split(/\n{2,}/).map(part => h('p', {text: part}))))));
        } catch (error) {
            if (error?.name !== 'AbortError' && sequence === reading) status(dayLine, error.message || 'The entries could not be read.', 'error');
        }
    };

    (async () => {
        let days;
        try {
            days = (await api.json(url.root('/roleplay/diary-calendar'), {signal})).days ?? [];
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The calendar could not be read.', 'error');
            return;
        }
        counts = new Map(days.filter(day => /^\d{4}-\d{2}-\d{2}$/.test(day?.date ?? '')).map(day => [day.date, Number(day.entries) || 0]));
        if (!counts.size) {
            status(line, 'No diary entries with a game date yet. NPCs write them as you travel the Commonwealth together, when diaries are on for them.');
            return;
        }
        months = [...new Set([...counts.keys()].map(date => date.slice(0, 7)))].sort();
        monthSelect.replaceChildren(h('option', {value: '', text: 'Choose…'}), ...months.map(key => {
            const total = [...counts].filter(([date]) => date.startsWith(key)).reduce((sum, [, count]) => sum + count, 0);
            return h('option', {value: key, text: `${monthName(key)} (${total})`});
        }));
        line.hidden = true;
        $('[data-layout]').hidden = false;
        const askedDate = /^\d{4}-\d{2}-\d{2}$/.test(params.get('date') ?? '') ? params.get('date') : '';
        const askedMonth = /^\d{4}-(0[1-9]|1[0-2])$/.test(params.get('month') ?? '') ? params.get('month') : '';
        if (askedDate && counts.has(askedDate)) openDay(askedDate);
        else draw(askedMonth || months[months.length - 1]);
    })();
    return () => { reading++; };
});
