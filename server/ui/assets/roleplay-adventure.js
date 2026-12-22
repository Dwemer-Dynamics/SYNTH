/**
 * Events > Adventure (templates/roleplay-adventure.twig): the playthrough as a journal. The Save bar comes first
 * (window.SynthRoleplaySaves, roleplay-events.js); choosing a save opens it at once, as CHIM 4's. GET /api/v1/roleplay/adventure lists the game
 * days with story events and their Fallout dates; the calendar shows them month by month, and a day's chapter is read
 * from GET /api/v1/roleplay/adventure?day=N. The open day lives in the address (?day=N, the game day number). Read-only.
 */
SynthUi.page('roleplay-adventure', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const saveSelect = root.querySelector('[data-save]');
    let saves = null;
    // The address keeps the chosen save; the Adventure journal is the Events page's ?view=adventure.
    const asked = new URLSearchParams(window.location.search).get('playthrough') || '';
    const here = (changes = {}) => url.ui('/', {section: 'roleplay', tab: 'eventlog', view: 'adventure', playthrough: asked, ...changes});
    saveSelect.addEventListener('change', () => window.location.assign(here({playthrough: saveSelect.value, day: ''})));
    const layout = root.querySelector('[data-layout]');
    const calendar = root.querySelector('[data-calendar]');
    const picker = root.querySelector('[data-picker]');
    const choose = root.querySelector('[data-choose]');
    choose.addEventListener('click', () => {
        drawCalendar(months.findIndex(month => month.key === selectedMonth));
        picker.showModal();
        calendar.querySelector('[aria-current="date"]')?.focus();
    });
    const pickerHead = picker.querySelector('header');
    if (pickerHead) {
        pickerHead.classList.add('synth-dialog-head');
        const heading = pickerHead.querySelector('h2');
        if (heading) heading.textContent = 'Choose A Day';
    }
    const pickerClose = picker.querySelector('[data-close]');
    if (pickerClose) pickerClose.classList.add('synth-dialog-close');
    const pickerFootClose = h('button', {type: 'button', text: 'Close'});
    pickerFootClose.addEventListener('click', () => picker.close());
    picker.append(h('div', {class: 'synth-dialog-foot'}, pickerFootClose));
    pickerClose?.addEventListener('click', () => picker.close());
    picker.addEventListener('click', event => { if (event.target === picker) picker.close(); });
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
    const title = root.querySelector('[data-chapter-title]');
    const chapterStatus = root.querySelector('[data-chapter-status]');
    const entries = root.querySelector('[data-entries]');
    const previous = root.querySelector('[data-previous]');
    const next = root.querySelector('[data-next]');
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    // How a story event reads in the journal; any other type shows its own name.
    const LABELS = {
        chat: 'Dialogue', rechat: 'Dialogue', inputtext: 'You', quest: 'Quest', itemfound: 'Found', infoaction: 'Action',
        rpg_lvlup: 'Level up', death: 'Death', combatend: 'Combat', combatendmighty: 'Combat', lockpicked: 'Lock picked',
        goodnight: 'Rest', goodmorning: 'Woke up', im_alive: 'Arrived',
    };

    let days = [];
    let current = null;
    let reading = 0;
    // A journal date as "23 October 2287", read as UTC so the day never shifts.
    const parts = date => /^(\d{1,7})-(\d{2})-(\d{2})$/.exec(String(date ?? ''));
    const longDate = date => { const m = parts(date); return m ? `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${Number(m[1])}` : String(date ?? ''); };

    const retry = h('button', {type: 'button', text: 'Retry This Day', hidden: true});
    chapterStatus.after(retry);
    const recover = h('button', {type: 'button', hidden: true});
    line.after(recover);

    // The index is oldest first. Skip unrecorded months without changing the open chapter.
    let months = [];
    let selectedMonth;
    const groupMonths = () => {
        const grouped = new Map();
        for (const item of days) {
            const m = parts(item.date);
            if (!m) throw new Error('The journal date could not be read.');
            const key = m[1] + '-' + m[2];
            if (!grouped.has(key)) grouped.set(key, {key, year: Number(m[1]), month: Number(m[2]), days: new Map(), events: 0});
            const month = grouped.get(key);
            month.days.set(Number(m[3]), item);
            month.events += item.events;
        }
        return [...grouped.values()];
    };
    const monthName = month => MONTHS[month.month - 1] + ' ' + month.year;
    const drawCalendar = index => {
        const month = months[index];
        const jump = (offset, label, arrow) => {
            const target = months[index + offset];
            const name = target ? label + ' recorded month, ' + monthName(target) : label + ' recorded month';
            const button = h('button', {type: 'button', disabled: !target, 'aria-label': name, title: name, text: arrow});
            button.addEventListener('click', () => drawCalendar(index + offset));
            return button;
        };
        const heading = h('h3', {tabindex: '-1'}, monthName(month),
            h('small', {text: month.events + (month.events === 1 ? ' entry' : ' entries')}));
        // Gregorian weekdays repeat every 400 years. Keep extended journal years within the Date range.
        const calendarYear = 2000 + month.year % 400;
        const lead = (new Date(Date.UTC(calendarYear, month.month - 1, 1)).getUTCDay() + 6) % 7;
        const length = new Date(Date.UTC(calendarYear, month.month, 0)).getUTCDate();
        const cells = [...Array(lead)].map(() => h('span', {class: 'adventure-blank', 'aria-hidden': 'true'}));
        for (let day = 1; day <= length; day++) {
            const item = month.days.get(day);
            cells.push(item
                ? h('button', {type: 'button', class: 'adventure-day' + (item.day === current ? ' is-open' : ''), 'data-day': item.day,
                    'aria-current': item.day === current ? 'date' : null, 'aria-label': `${longDate(item.date)}, ${item.events} ${item.events === 1 ? 'entry' : 'entries'}`, text: day})
                : h('span', {class: 'adventure-empty', text: day}));
        }
        calendar.replaceChildren(h('section', {class: 'adventure-month'},
            h('div', {class: 'adventure-month-head'}, jump(-1, 'Earlier', '‹'), heading, jump(1, 'Later', '›')),
            h('div', {class: 'adventure-weekdays', 'aria-hidden': 'true'}, ...['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map(name => h('span', {text: name}))),
            h('div', {class: 'adventure-grid'}, ...cells)));
        if (picker.open) heading.focus();
        calendar.querySelectorAll('[data-day]').forEach(button => button.addEventListener('click', () => {
            picker.close();
            open(Number(button.dataset.day), true);
        }));
    };

    const open = async (day, focus = false) => {
        const index = days.findIndex(item => item.day === day);
        if (index < 0) return;
        current = day;
        selectedMonth = days[index].date.slice(0, -3);
        const sequence = ++reading;
        history.replaceState(null, '', here({day}));
        retry.hidden = true;
        previous.disabled = index === 0;
        next.disabled = index === days.length - 1;
        title.textContent = 'Day ' + (day + 1) + ' · ' + longDate(days[index].date);
        if (focus) choose.focus();
        entries.replaceChildren();
        status(chapterStatus, 'Loading the chapter…');
        try {
            const chapter = await api.json(url.root('/roleplay/adventure?day=' + day), {signal});
            if (signal.aborted || sequence !== reading) return;
            if (chapter.day !== day || !Array.isArray(chapter.events)) throw new Error('The chapter could not be read.');
            entries.replaceChildren(...chapter.events.map(event => {
                const rawLocal = event.recorded_at || (Number(event.localts) > 0 ? new Date(Number(event.localts) * 1000).toISOString() : '');
                const timeTitle = rawLocal ? formatLocalTime(rawLocal) + ' (' + rawLocal + ')' : null;
                return h('li', {class: 'adventure-entry is-' + String(event.type).replace(/[^a-z_]/g, '')},
                h('span', {class: 'adventure-time', title: timeTitle, text: event.time ?? ''}),
                h('span', {class: 'roleplay-type', text: LABELS[event.type] ?? event.type}),
                h('div', {class: 'adventure-text'},
                    h('p', {text: event.text ?? ''}),
                    event.people || event.location ? h('p', {class: 'synth-muted', text: [event.location, event.people].filter(Boolean).join(' · ')}) : ''));
            }));
            status(chapterStatus, chapter.truncated ? 'This day has more entries than one chapter shows; the first ' + chapter.events.length + ' are listed.'
                : chapter.events.length ? '' : 'No entries for this day any more.');
        } catch (error) {
            if (signal.aborted || sequence !== reading) return;
            retry.hidden = false;
            status(chapterStatus, error.message || 'The chapter could not be read.', 'error');
        }
    };
    const step = offset => {
        const index = days.findIndex(item => item.day === current) + offset;
        if (days[index]) open(days[index].day, true);
    };
    previous.addEventListener('click', () => step(-1));
    next.addEventListener('click', () => step(1));

    retry.addEventListener('click', () => open(current, true));

    const showJournal = (day, focus) => {
        recover.hidden = true;
        status(line, days.length + (days.length === 1 ? ' day' : ' days') + ' in the Commonwealth so far.');
        chapterStatus.before(line);
        layout.hidden = false;
        open(day, focus);
    };
    const load = async (focus = false) => {
        const sequence = ++reading;
        recover.hidden = true;
        status(line, 'Loading the journal…');
        if (focus) {
            line.tabIndex = -1;
            line.focus();
        }
        try {
            const result = await api.json(url.root('/roleplay/adventure'), {signal});
            if (signal.aborted || sequence !== reading) return;
            if (!Array.isArray(result.days) || result.days.some(item => !Number.isSafeInteger(item?.day)
                || item.day < 0 || !Number.isSafeInteger(item.events))) throw new Error('The journal could not be read.');
            days = result.days;
            months = groupMonths();
        } catch (error) {
            if (signal.aborted || sequence !== reading) return;
            status(line, error.message || 'The journal could not be read.', 'error');
            recover.textContent = 'Retry Journal';
            recover.hidden = false;
            return;
        }
        // CHIM's empty states: no save at all, else an empty story.
        if (!days.length) {
            line.classList.toggle('activity-empty', saves?.total !== 0);
            line.classList.toggle('adventure-plain', saves?.total === 0);
            status(line, saves?.total === 0 ? 'No save has been made yet.' : 'Nothing has happened in this playthrough yet. Its story starts with the first recorded event.');
            return;
        }
        const asked = new URLSearchParams(window.location.search).getAll('day');
        if (asked.length && (asked.length !== 1 || !/^\d+$/.test(asked[0]) || !days.some(item => item.day === Number(asked[0])))) {
            status(line, 'The requested day is unavailable in this journal.');
            recover.textContent = 'Open Newest Day';
            recover.hidden = false;
            return;
        }
        showJournal(asked.length ? Number(asked[0]) : days[days.length - 1].day, focus);
    };
    recover.addEventListener('click', () => {
        if (months.length) showJournal(days[days.length - 1].day, true);
        else load(true);
    });
    // The save comes first: another save than the one playing now has no journal here.
    (async () => {
        try {
            saves = await window.SynthRoleplaySaves(ctx, saveSelect);
        } catch (error) {
            if (error?.name === 'AbortError') return;
        }
        if (signal.aborted) return;
        if (saves?.blocked) {
            line.classList.add('adventure-plain');
            status(line, saves.blocked);
            return;
        }
        load();
    })();
    return () => { reading++; };
});
