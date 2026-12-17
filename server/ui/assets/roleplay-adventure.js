/**
 * Adventure (templates/roleplay-adventure.twig): the playthrough as a journal. GET /api/v1/roleplay/adventure lists the game
 * days with story events and their Fallout dates; the calendar shows them month by month, and a day's chapter is read
 * from GET /api/v1/roleplay/adventure?day=N. The open day lives in the address (?day=N, the game day number). Read-only.
 */
SynthUi.page('roleplay-adventure', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const layout = root.querySelector('[data-layout]');
    const calendar = root.querySelector('[data-calendar]');
    const picker = root.querySelector('[data-picker]');
    const choose = root.querySelector('[data-choose]');
    choose.addEventListener('click', () => {
        picker.showModal();
        calendar.querySelector('[aria-current="date"]')?.focus();
    });
    picker.querySelector('[data-close]').addEventListener('click', () => picker.close());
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
    // A YYYY-MM-DD date as "23 October 2287", read as UTC so the day never shifts.
    const parts = date => /^(\d{1,4})-(\d{2})-(\d{2})$/.exec(String(date ?? ''));
    const longDate = date => { const m = parts(date); return m ? `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${Number(m[1])}` : String(date ?? ''); };

    const drawCalendar = () => {
        const months = new Map();
        for (const item of days) {
            const m = parts(item.date);
            if (!m) continue;
            const key = m[1] + '-' + m[2];
            if (!months.has(key)) months.set(key, {year: Number(m[1]), month: Number(m[2]), days: new Map()});
            months.get(key).days.set(Number(m[3]), item);
        }
        calendar.replaceChildren(...[...months.values()].reverse().map(month => {
            const lead = (new Date(Date.UTC(month.year, month.month - 1, 1)).getUTCDay() + 6) % 7;
            const length = new Date(Date.UTC(month.year, month.month, 0)).getUTCDate();
            const cells = [...Array(lead)].map(() => h('span', {class: 'adventure-blank', 'aria-hidden': 'true'}));
            for (let day = 1; day <= length; day++) {
                const item = month.days.get(day);
                cells.push(item
                    ? h('button', {type: 'button', class: 'adventure-day' + (item.day === current ? ' is-open' : ''), 'data-day': item.day,
                        'aria-current': item.day === current ? 'date' : null, 'aria-label': `${longDate(item.date)}, ${item.events} entries`, text: day})
                    : h('span', {class: 'adventure-empty', text: day}));
            }
            return h('section', {class: 'adventure-month'},
                h('h3', {text: MONTHS[month.month - 1] + ' ' + month.year}),
                h('div', {class: 'adventure-weekdays', 'aria-hidden': 'true'}, ...['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map(name => h('span', {text: name}))),
                h('div', {class: 'adventure-grid'}, ...cells));
        }));
        calendar.querySelectorAll('[data-day]').forEach(button => button.addEventListener('click', () => {
            picker.close();
            open(Number(button.dataset.day), true);
        }));
    };

    const open = async (day, focus = false) => {
        const index = days.findIndex(item => item.day === day);
        if (index < 0) return;
        current = day;
        const sequence = ++reading;
        history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'adventure', day}));
        drawCalendar();
        previous.disabled = index === 0;
        next.disabled = index === days.length - 1;
        title.textContent = 'Day ' + (day + 1) + ' · ' + longDate(days[index].date);
        entries.replaceChildren();
        status(chapterStatus, 'Loading the chapter…');
        try {
            const chapter = await api.json(url.root('/roleplay/adventure?day=' + day), {signal});
            if (sequence !== reading) return;
            entries.replaceChildren(...(chapter.events ?? []).map(event => h('li', {class: 'adventure-entry is-' + String(event.type).replace(/[^a-z_]/g, '')},
                h('span', {class: 'adventure-time', text: event.time ?? ''}),
                h('span', {class: 'roleplay-type', text: LABELS[event.type] ?? event.type}),
                h('div', {class: 'adventure-text'},
                    h('p', {text: event.text ?? ''}),
                    event.people || event.location ? h('p', {class: 'synth-muted', text: [event.location, event.people].filter(Boolean).join(' · ')}) : ''))));
            status(chapterStatus, chapter.truncated ? 'This day has more entries than one chapter shows; the first ' + chapter.events.length + ' are listed.'
                : (chapter.events ?? []).length ? '' : 'No entries for this day any more.');
            if (focus) choose.focus();
        } catch (error) {
            if (error?.name !== 'AbortError' && sequence === reading) status(chapterStatus, error.message || 'The chapter could not be read.', 'error');
        }
    };
    const step = offset => {
        const index = days.findIndex(item => item.day === current) + offset;
        if (days[index]) open(days[index].day, true);
    };
    previous.addEventListener('click', () => step(-1));
    next.addEventListener('click', () => step(1));

    (async () => {
        try {
            days = ((await api.json(url.root('/roleplay/adventure'), {signal})).days ?? []).filter(item => Number.isSafeInteger(item?.day));
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The journal could not be read.', 'error');
            return;
        }
        if (!days.length) {
            status(line, 'The journal is empty. Chapters appear once the game reports dialogue, quests and finds with an in-game time.');
            return;
        }
        status(line, days.length + (days.length === 1 ? ' day' : ' days') + ' in the Commonwealth so far.');
        chapterStatus.before(line);
        layout.hidden = false;
        const asked = Number(new URLSearchParams(window.location.search).get('day'));
        open(days.some(item => item.day === asked) && /^\d+$/.test(new URLSearchParams(window.location.search).get('day') ?? '') ? asked : days[days.length - 1].day);
    })();
    return () => { reading++; };
});
