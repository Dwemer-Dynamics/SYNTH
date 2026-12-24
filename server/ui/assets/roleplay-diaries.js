/**
 * Diaries (templates/roleplay-diaries.twig), as CHIM's Diaries tab: one NPC's diary at a time, read only. The page first
 * reads the active playthrough (edit API playthrough-profile, filter is_active): none shows "No active playthrough", an
 * unreadable database shows "Diaries cannot be read now". Otherwise the diarist select lists everyone with entries
 * (GET /api/v1/roleplay/diaries) and the chosen NPC's diary (GET …/diaries?npc=Name, oldest first) shows as a book with
 * page turns (opened at the newest entry) or as a list (newest first, under game dates). The open NPC and view live in
 * the address (?npc=, &view=list); the old diary_book.php link's ?person= opens the same diary. Export PDF prints the
 * open diary as A5 journal pages through the browser's print dialog. Entry text is always set as text.
 */
SynthUi.page('roleplay-diaries', ctx => {
    'use strict';
    const {root, h, api, signal, url} = ctx;
    // Diary pagination, page turns and A5 printing, adapted from journal-book.js.
    // Below this width the book shows one page at a time.
    const SPREAD_MIN_WIDTH = 760;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    // Wait for page fonts before measuring lines.
    const fontsReady = document.fonts.ready;

    // Bind page turns as listeners, keeping text and attributes in the dashboard DOM builder.
    const el = (tag, {onclick, ...attrs} = {}, ...children) => {
        const node = h(tag, attrs, ...children);
        if (onclick) node.addEventListener('click', onclick);
        return node;
    };
    // A short ink flourish between entries.
    const flourish = () => el('div', {class: 'rd-page-rule', 'aria-hidden': 'true'});
    const blankPage = () => el('div', {class: 'rd-page rd-page-blank'}, el('div', {class: 'rd-page-body'}));
    const count = (options, n) => `${n} ${n === 1 ? options.noun[0] : options.noun[1]}`;
    const dateSpan = entries => {
        const first = entries[0].date, last = entries[entries.length - 1].date;
        return first === last ? first : `${first} to ${last}`;
    };
    const titlePage = options => el('div', {class: 'rd-page rd-title-page'},
        el('div', {class: 'rd-page-body'},
            el('p', {class: 'rd-title-kicker'}, options.kicker),
            el('h2', {class: 'rd-title-name'}, options.name),
            flourish(),
            el('p', {class: 'rd-title-span'}, dateSpan(options.entries)),
            el('p', {class: 'rd-title-count'}, count(options, options.entries.length))));

    // Lays the entries out on pages of the stage's size; a paragraph that does not fit splits between words. Each page
    // records the entries on it (ids) and the entries that begin on it (starts).
    const paginate = (options, stage) => {
        const pages = [{node: titlePage(options), ids: [], starts: []}];
        let page = null;
        const body = () => page.node.firstChild;
        const fits = () => body().scrollHeight <= body().clientHeight + 1;
        const fresh = () => {
            page = {node: el('div', {class: 'rd-page'}, el('div', {class: 'rd-page-body'}), el('div', {class: 'rd-page-no'}, String(pages.length))), ids: [], starts: []};
            pages.push(page);
            stage.replaceChildren(page.node);
        };
        const mark = id => { if (!page.ids.includes(id)) page.ids.push(id); };
        // Places nodes that must stay together, on a new page when they do not fit on this one.
        const place = (nodes, id) => {
            if (!page) fresh();
            body().append(...nodes);
            if (!fits() && body().childElementCount > nodes.length) {
                nodes.forEach(node => node.remove());
                fresh();
                body().append(...nodes);
            }
            mark(id);
            page.starts.push(id);
        };
        // The date and time of the entry being placed, moved along when not even its first words fit under them.
        let head = null;
        const placeText = (text, id) => {
            if (!page) fresh();
            let words = text.split(/\s+/);
            while (words.length) {
                const p = el('p', {text: words.join(' ')});
                body().append(p);
                if (fits()) { mark(id); head = null; return; }
                // The most words that fit here, found by halving.
                let low = 0, high = words.length;
                while (low < high) {
                    const mid = Math.ceil((low + high) / 2);
                    p.textContent = words.slice(0, mid).join(' ');
                    if (fits()) low = mid; else high = mid - 1;
                }
                if (low === 0 && head && head.every(node => node.parentNode === body()) && body().childElementCount > head.length + 1) {
                    p.remove();
                    head.forEach(node => node.remove());
                    page.ids = page.ids.filter(entry => entry !== id);
                    page.starts = page.starts.filter(start => start !== id);
                    fresh();
                    body().append(...head);
                    mark(id);
                    page.starts.push(id);
                    head = null;
                    continue;
                }
                if (low === 0 && body().childElementCount === 1) {
                    // Split a word longer than a full page without cutting a surrogate pair.
                    const chars = Array.from(words[0]);
                    high = chars.length;
                    while (low < high) {
                        const mid = Math.ceil((low + high) / 2);
                        p.textContent = chars.slice(0, mid).join('');
                        if (fits()) low = mid; else high = mid - 1;
                    }
                    const take = Math.max(1, low);
                    p.textContent = chars.slice(0, take).join('');
                    mark(id);
                    words[0] = chars.slice(take).join('');
                    if (!words[0]) words.shift();
                } else if (low === 0) {
                    p.remove();
                } else {
                    p.textContent = words.slice(0, low).join(' ');
                    mark(id);
                    words = words.slice(low);
                }
                head = null;
                if (!words.length) return;
                fresh();
            }
        };
        let date = null;
        for (const entry of options.entries) {
            const nodes = [];
            if (entry.date !== date) {
                date = entry.date;
                nodes.push(el('h3', {class: 'rd-page-date'}, date));
            }
            if (entry.time) nodes.push(el('p', {class: 'rd-page-time'}, entry.time));
            if (options.entryAction) nodes.push(options.entryAction(entry.id));
            place(nodes, entry.id);
            head = nodes;
            for (const part of entry.paragraphs) placeText(part, entry.id);
            if (page) body().append(flourish());
            if (page && !fits()) body().lastChild.remove();
        }
        return pages;
    };

    const mount = (container, options) => {
        const book = {pages: [], at: 0, wide: false, width: 0, height: 0, turning: false, render: 0, destroyed: false};
        const announce = options.announce ?? (() => {});
        let view = null;
        const pageAt = index => (book.pages[index] ? book.pages[index].node.cloneNode(true) : blankPage());
        const step = () => (book.wide ? 2 : 1);
        const lastStart = () => (book.wide ? Math.floor((book.pages.length - 1) / 2) * 2 : book.pages.length - 1);
        // Where the reader is: the title page, or the numbered pages on show, out of the numbered pages.
        const spreadLabel = () => {
            const total = book.pages.length - 1;
            const first = book.at;
            const last = book.wide ? Math.min(book.at + 1, total) : book.at;
            if (first === 0 && last === 0) return 'Title page';
            if (first === 0) return `Title page and page 1 of ${total}`;
            return first === last ? `Page ${first} of ${total}` : `Pages ${first}–${last} of ${total}`;
        };

        // Shows the pages from book.at, without animation, with the page-edge turn zones on top.
        const showSpread = () => {
            if (!view || book.destroyed) return;
            // Home and End can replace an animated leaf before its completion event.
            book.turning = false;
            const visible = book.pages.slice(book.at, book.at + step()).flatMap(page => page.ids);
            if (visible.length && !visible.includes(options.open)) options.open = visible[0];
            const spread = view.querySelector('.rd-spread');
            const slots = book.wide ? [pageAt(book.at), pageAt(book.at + 1)] : [pageAt(book.at)];
            slots[0].classList.add('rd-left');
            if (slots[1]) slots[1].classList.add('rd-right');
            const edges = [];
            if (book.at > 0) edges.push(el('div', {class: 'rd-edge is-prev', title: 'Previous page', 'aria-hidden': 'true', onclick: () => turn(-1)}));
            if (book.at < lastStart()) edges.push(el('div', {class: 'rd-edge is-next', title: 'Next page', 'aria-hidden': 'true', onclick: () => turn(1)}));
            spread.replaceChildren(...slots, ...edges);
            view.querySelector('[data-rd-counter]').textContent = spreadLabel();
            view.querySelector('[data-rd-prev]').disabled = book.at <= 0;
            view.querySelector('[data-rd-next]').disabled = book.at >= lastStart();
            view.querySelector('.rd-book-nav').hidden = lastStart() === 0;
        };

        // Turns the page forward (1) or back (-1): a leaf with the old page on its front and the new one on its back folds over.
        const turn = direction => {
            const target = book.at + direction * step();
            if (book.turning || target < 0 || target > lastStart()) return;
            options.onLeavePage?.();
            const spread = view?.querySelector('.rd-spread');
            if (!spread || reducedMotion.matches) {
                book.at = target;
                showSpread();
                announce(`${spreadLabel()}.`);
                return;
            }
            book.turning = true;
            spread.querySelectorAll('.rd-edge').forEach(edge => edge.remove());
            const forward = direction > 0;
            let front, back;
            if (book.wide) {
                // The page under the turning leaf already shows what will be there when it has turned.
                const under = forward ? spread.querySelector('.rd-right') : spread.querySelector('.rd-left');
                const next = pageAt(forward ? target + 1 : target);
                next.classList.add(forward ? 'rd-right' : 'rd-left');
                under.replaceWith(next);
                front = pageAt(forward ? book.at + 1 : book.at);
                back = pageAt(forward ? target : target + 1);
            } else {
                const next = pageAt(target);
                next.classList.add('rd-left');
                spread.querySelector('.rd-left').replaceWith(next);
                front = pageAt(book.at);
                back = blankPage();
            }
            back.classList.add('rd-leaf-back');
            const leaf = el('div', {class: `rd-leaf ${forward ? 'is-forward' : 'is-back'}${book.wide ? '' : ' is-single'}`, 'aria-hidden': 'true'}, front, back);
            spread.append(leaf);
            leaf.getBoundingClientRect();
            leaf.classList.add('is-turning');
            let finished = false;
            const finish = () => {
                if (finished || book.destroyed || !view.contains(leaf)) return;
                finished = true;
                book.turning = false;
                book.at = target;
                showSpread();
                announce(`${spreadLabel()}.`);
            };
            leaf.addEventListener('transitionend', finish, {once: true});
            setTimeout(finish, 900);
        };

        // Lays the book out for the container width and window height. It opens where options.open begins, or, when
        // laid out again, where the reader was.
        const layout = async (keepPlace = false) => {
            options.onLeavePage?.();
            const current = book.pages[book.at];
            const anchor = keepPlace && current && book.at === 0 && !book.wide ? null : options.open;
            const render = ++book.render;
            await fontsReady;
            if (render !== book.render || book.destroyed) return;
            const width = container.clientWidth;
            if (!width) return;
            const focused = view?.contains(document.activeElement);
            book.wide = width >= SPREAD_MIN_WIDTH;
            book.width = width;
            book.height = window.innerHeight;
            const spread = el('div', {class: `rd-spread${book.wide ? ' is-wide' : ''}`});
            view = el('div', {class: 'rd-bookview', tabindex: '0', role: 'region', 'aria-label': `${options.label}. Use the arrow keys to turn the pages.`},
                spread,
                el('div', {class: 'rd-book-nav'},
                    el('button', {type: 'button', class: 'secondary-button', 'data-rd-prev': '', 'aria-label': 'Previous page', onclick: () => turn(-1)}, '‹'),
                    el('span', {class: 'rd-counter', 'data-rd-counter': ''}),
                    el('button', {type: 'button', class: 'secondary-button', 'data-rd-next': '', 'aria-label': 'Next page', onclick: () => turn(1)}, '›')));
            container.replaceChildren(view);
            // The spread and its page buttons fit the window below the toolbar when there is room; a page stays taller than wide.
            const top = view.getBoundingClientRect().top + window.scrollY;
            const room = Math.max(440, window.innerHeight - top - 76);
            let pageWidth = book.wide ? Math.min(440, Math.floor((width - 24) / 2)) : Math.min(460, width - 28);
            let pageHeight = Math.min(Math.round(pageWidth * 1.4), room);
            if (book.wide && pageHeight < pageWidth * 1.25) pageWidth = Math.round(pageHeight / 1.25);
            if (!book.wide) pageHeight = Math.round(pageWidth * 1.4);
            view.style.setProperty('--rd-page-w', `${pageWidth}px`);
            view.style.setProperty('--rd-page-h', `${pageHeight}px`);
            // Pages are measured in a hidden copy of one page slot, then shown as copies.
            const stage = el('div', {class: 'rd-spread rd-measure', 'aria-hidden': 'true'});
            view.append(stage);
            book.pages = paginate(options, stage);
            stage.remove();
            let index = anchor === null ? -1 : book.pages.findIndex(page => page.starts.includes(anchor));
            if (index < 0 && anchor !== null) index = book.pages.findIndex(page => page.ids.includes(anchor));
            if (index < 0) index = 0;
            book.at = book.wide ? Math.floor(index / 2) * 2 : index;
            book.turning = false;
            showSpread();
            if (focused) view.focus({preventScroll: true});
            // A horizontal swipe turns the page on touch screens.
            let swipe = null;
            spread.addEventListener('pointerdown', event => { if (event.pointerType !== 'mouse') swipe = {x: event.clientX, y: event.clientY}; });
            spread.addEventListener('pointerup', event => {
                if (!swipe) return;
                const dx = event.clientX - swipe.x, dy = event.clientY - swipe.y;
                swipe = null;
                if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.5) turn(dx < 0 ? 1 : -1);
            });
            spread.addEventListener('pointercancel', () => { swipe = null; });
            view.addEventListener('keydown', event => {
                if (event.key === 'ArrowRight' || event.key === 'PageDown') { event.preventDefault(); turn(1); }
                else if (event.key === 'ArrowLeft' || event.key === 'PageUp') { event.preventDefault(); turn(-1); }
                else if (event.key === 'Home') { event.preventDefault(); book.at = 0; showSpread(); }
                else if (event.key === 'End') { event.preventDefault(); book.at = lastStart(); showSpread(); }
            });
        };

        // The book is laid out again when its width or the window height changes enough to change the page size.
        let resizeTimer = 0;
        const relayout = () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                if (book.destroyed || !container.clientWidth || (view && !container.contains(view))) return;
                if (Math.abs(container.clientWidth - book.width) > 8 || Math.abs(window.innerHeight - book.height) > 24) layout(true);
            }, 150);
        };
        const observer = new ResizeObserver(relayout);
        observer.observe(container);
        window.addEventListener('resize', relayout);
        layout();
        return {
            destroy: () => {
                book.destroyed = true;
                clearTimeout(resizeTimer);
                observer.disconnect();
                window.removeEventListener('resize', relayout);
            },
        };
    };

    // Lays the book's pages out at A5 in an off-screen print copy, opens the print dialog and removes the copy afterwards.
    const print = async options => {
        await fontsReady;
        const stage = el('div', {class: 'rd-spread rd-measure', 'aria-hidden': 'true'});
        const root = el('div', {class: 'rd-print', style: '--rd-page-w: 148mm; --rd-page-h: 210mm'}, stage);
        document.body.append(root);
        const pages = paginate(options, stage);
        stage.remove();
        root.append(...pages.map(page => page.node));
        const previousTitle = document.title;
        const cleanUp = () => {
            root.remove();
            document.documentElement.classList.remove('rd-printing');
            document.title = previousTitle;
            window.removeEventListener('afterprint', cleanUp);
            options.done?.();
        };
        document.documentElement.classList.add('rd-printing');
        // The browser offers the document title as the PDF's file name.
        document.title = options.fileName ?? options.name;
        window.addEventListener('afterprint', cleanUp);
        window.print();
    };

    const find = name => root.querySelector(`[data-rd-${name}]`);
    const mountNode = root.querySelector('[data-requested-diary]');
    const apiRoot = mountNode?.dataset.apiRoot || root.dataset.apiRoot || '/api/v1';
    const status = find('status'), alertBox = find('alert'), book = find('book'), title = find('title');
    const pickButton = find('pick'), filterSelect = find('filter'), sub = find('sub');
    const entriesBody = find('entries'), refreshButton = find('refresh'), exportButton = find('export');
    const viewButtons = [...root.querySelectorAll('[data-rd-view]')];
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const params = new URLSearchParams(window.location.search);

    const announce = message => { status.textContent = message; };
    const showAlert = message => { alertBox.replaceChildren(...(message ? [h('p', {class: 'error', text: message})] : [])); };
    const entryCount = n => `${n} ${n === 1 ? 'entry' : 'entries'}`;
    const localTime = seconds => {
        const date = Number(seconds) > 0 ? new Date(Number(seconds) * 1000) : null;
        return date ? h('time', {datetime: date.toISOString(), title: 'Local time'},
            date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' '
            + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'})) : 'time unknown';
    };
    // A Fallout "YYYY-MM-DD HH:MM" as ["23 October 2287", "14:05"]; entries without a game time are dated by their local time.
    const gameDate = entry => {
        const m = /^(\d{1,4})-(\d{2})-(\d{2}) (\d{2}:\d{2})$/.exec(String(entry.date ?? ''));
        if (m) return [`${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${Number(m[1])}`, m[4]];
        if (Number(entry.localts) > 0) return [new Date(Number(entry.localts) * 1000).toLocaleDateString('en-GB', {day: 'numeric', month: 'long', year: 'numeric'}), null];
        return ['Undated', null];
    };

    const state = {
        npc: null,
        view: params.get('view') === 'list' ? 'list' : 'book',
        diarists: [], diaristsLoaded: false, diaristsRead: 0,
        // The chosen NPC's diary, newest first, and whether the server cut it at its limit.
        entries: [], truncated: false, entriesLoaded: false, entriesRead: 0,
        // The entries the open book was laid out for, so a refresh with the same entries keeps the reader's place.
        bookKey: null,
    };
    const live = current => root.isConnected && !signal.aborted && current;

    // On-demand WAV playback for NPC diary entries (book and list views); stops on navigation or stale load.
    const playback = window.SynthDiaryAudio
        ? window.SynthDiaryAudio.create(apiRoot, message => showAlert(message))
        : {toggle() {}, stop() {}};
    const playButton = id => el('button', {
        type: 'button',
        class: 'rd-play',
        'data-rd-play': String(id),
        'aria-pressed': 'false',
        title: 'Read this entry aloud using the author’s voice service',
    }, 'Play');
    let audioScopePromise = null;
    const resolveAudioScope = async () => {
        if (mountNode.dataset.playthroughId && mountNode.dataset.sessionId) {
            return {playthrough_id: mountNode.dataset.playthroughId, session_id: mountNode.dataset.sessionId};
        }
        if (!audioScopePromise) {
            audioScopePromise = fetch(apiRoot + '/narrator-diary/book', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                signal,
                headers: {'Content-Type': 'application/json', 'X-Synth-Request': 'narrator-diary'},
                body: '{}',
            }).then(async response => {
                if (!response.ok) return null;
                const data = await response.json().catch(() => null);
                if (data?.playthrough_id && data?.session_id) {
                    mountNode.dataset.playthroughId = data.playthrough_id;
                    mountNode.dataset.sessionId = data.session_id;
                    return {playthrough_id: data.playthrough_id, session_id: data.session_id};
                }
                return null;
            }).catch(() => null).finally(() => { audioScopePromise = null; });
        }
        return audioScopePromise;
    };
    entriesBody.addEventListener('click', async event => {
        const button = event.target.closest('[data-rd-play]');
        if (!button || !state.entriesLoaded || !state.npc || button.closest('.rd-leaf')) return;
        showAlert('');
        const activeScope = await resolveAudioScope();
        if (!live(true)) return;
        if (!activeScope) {
            showAlert('Load a save in Fallout 4 before playing diary audio.');
            return;
        }
        playback.toggle(button, {
            author_kind: 'npc',
            npc_name: state.npc,
            entry_id: button.dataset.rdPlay,
            playthrough_id: activeScope.playthrough_id,
            session_id: activeScope.session_id,
        });
    });

    const setControls = () => {
        pickButton.disabled = !state.diaristsLoaded || state.diarists.length === 0;
        refreshButton.disabled = !state.diaristsLoaded;
        exportButton.disabled = !state.entriesLoaded || state.entries.length === 0;
        for (const button of viewButtons) button.setAttribute('aria-pressed', String(button.dataset.rdView === state.view));
    };
    const setUrl = () => history.replaceState(history.state, '', url.ui('/', {section: 'roleplay', tab: 'diaries',
        npc: state.npc ?? '', view: state.view === 'list' ? 'list' : ''}));

    // The diarist select: everyone who has written, most entries first.
    const renderDiaristSelect = () => {
        const options = state.diarists.map(item => h('option', {value: item.name, text: `${item.name} (${item.entries})`}));
        if (state.npc === null) options.unshift(h('option', {value: '', text: state.diaristsLoaded ? 'No diaries yet' : 'Loading diarists…'}));
        pickButton.replaceChildren(...options);
        pickButton.value = state.npc ?? '';
        title.textContent = state.npc === null ? 'Diaries' : `${state.npc}’s diary`;
    };

    // The diary as the book's journal entries, oldest first. A topic opens its entry as the first paragraph.
    const journalOptions = () => ({
        name: state.npc, kicker: 'The diary of', noun: ['entry', 'entries'], label: `Diary of ${state.npc}`, announce,
        entries: [...state.entries].reverse().map(entry => {
            const [date, time] = gameDate(entry);
            return {id: entry.rowid, date, time, localts: entry.localts,
                paragraphs: [entry.topic, ...String(entry.text ?? '').split(/\n\s*\n/)].map(part => String(part ?? '').trim()).filter(Boolean)};
        }),
    });

    // ---- List view: newest first, grouped under game dates ----
    const renderList = () => {
        const list = h('div', {class: 'rd-list', role: 'region', 'aria-label': 'Diary entries'});
        let day = null;
        for (const entry of journalOptions().entries.reverse()) {
            if (!day || day.date !== entry.date) {
                day = {date: entry.date, node: h('section', {class: 'rd-day'}, h('h3', {text: entry.date}))};
                list.append(day.node);
            }
            day.node.append(h('div', {class: 'rd-entry'},
                h('div', {class: 'rd-meta'}, entry.time ? h('span', {class: 'rd-time', text: entry.time}) : null, h('span', {}, 'Written ', localTime(entry.localts)), playButton(entry.id)),
                h('div', {class: 'rd-text'}, ...entry.paragraphs.map(text => h('p', {text})))));
        }
        entriesBody.replaceChildren(list);
    };

    // ---- Book view ----
    let journal = null;
    const closeBook = () => { journal?.destroy(); journal = null; state.bookKey = null; };
    // Opens the book at the newest entry. Laid out again for the same entries (a refresh) it keeps its place.
    const renderBookView = ({keepPlace = false} = {}) => {
        const key = `${state.npc}|${state.entries.map(entry => entry.rowid).join(',')}`;
        if (keepPlace && journal && state.bookKey === key && entriesBody.querySelector('.rd-bookview')) return;
        closeBook();
        state.bookKey = key;
        journal = mount(entriesBody, {...journalOptions(), open: state.entries[0].rowid, entryAction: playButton, onLeavePage: playback.stop});
    };

    const renderEntries = ({keepPlace = false} = {}) => {
        playback.stop();
        const {entries} = state;
        // The diary data carries no source, so the source filter keeps its place with the one choice it can offer.
        filterSelect.hidden = entries.length === 0;
        filterSelect.replaceChildren(h('option', {value: 'all', text: 'All entries'}));
        filterSelect.disabled = true;
        const known = state.diarists.find(item => item.name === state.npc);
        const total = known && !state.truncated ? known.entries : entries.length;
        sub.textContent = entries.length === 0 ? '' : `${entryCount(total)}${state.truncated ? '+' : ''} · latest ${gameDate(entries[0])[0]}`;
        setControls();
        if (entries.length === 0) {
            closeBook();
            entriesBody.replaceChildren(h('p', {class: 'activity-empty', text: `${state.npc} has not written anything in this playthrough yet.`}));
        } else if (state.view === 'book') {
            renderBookView({keepPlace});
        } else {
            closeBook();
            renderList();
        }
    };

    // Reads the chosen NPC's whole diary (oldest first from the server, at most its limit) and keeps it newest first.
    const loadEntries = async ({keepPlace = false} = {}) => {
        if (state.npc === null) return;
        playback.stop();
        const read = ++state.entriesRead;
        const npc = state.npc;
        book.setAttribute('aria-busy', 'true');
        if (!keepPlace) {
            closeBook();
            entriesBody.replaceChildren(h('p', {class: 'activity-empty', role: 'status', text: 'Loading entries…'}));
        }
        announce('Loading entries…');
        try {
            const data = await api.json(url.root('/roleplay/diaries?' + new URLSearchParams({npc})), {signal});
            if (!live(read === state.entriesRead && npc === state.npc)) return;
            if (data.npc !== npc || !Array.isArray(data.entries) || !data.entries.every(item => Number.isInteger(item?.rowid))) {
                throw new Error('The server returned an invalid diary page.');
            }
            state.entries = [...data.entries].reverse();
            state.truncated = data.truncated === true;
            state.entriesLoaded = true;
            renderEntries({keepPlace});
            announce(`Entries loaded: ${state.entries.length}.`);
        } catch (error) {
            if (error?.name === 'AbortError' || !live(read === state.entriesRead && npc === state.npc)) return;
            closeBook();
            const retry = h('button', {type: 'button', text: 'Try again'});
            retry.addEventListener('click', () => loadEntries());
            entriesBody.replaceChildren(h('p', {class: 'error', role: 'alert', text: error.status ? error.message : 'No answer from the server; the entries could not be loaded.'}), retry);
            announce('');
        } finally {
            if (read === state.entriesRead) {
                book.setAttribute('aria-busy', 'false');
                setControls();
            }
        }
    };

    const chooseAuthor = (npc, {updateUrl = true} = {}) => {
        playback.stop();
        state.npc = npc;
        state.entries = [];
        state.truncated = false;
        state.entriesLoaded = false;
        showAlert('');
        if (updateUrl) setUrl();
        renderDiaristSelect();
        setControls();
        loadEntries();
        announce(`Showing the diary of ${npc}.`);
    };

    // Shows one of the page's states: the diary, no active playthrough or an unreadable database.
    const show = which => {
        find('loading').hidden = true;
        find('unavailable').hidden = which !== 'unavailable';
        find('inactive').hidden = which !== 'inactive';
        mountNode.hidden = which !== 'diary';
    };

    // ---- Diarists: the NPCs who have written, most entries first ----
    const loadDiarists = async () => {
        const read = ++state.diaristsRead;
        try {
            const data = await api.json(url.root('/roleplay/diaries'), {signal});
            if (!live(read === state.diaristsRead)) return;
            if (!Array.isArray(data.authors)) throw new Error('The server returned an invalid diarist list.');
            state.diarists = data.authors.filter(item => typeof item?.name === 'string' && item.name && Number.isInteger(item.entries));
        } catch (error) {
            if (error?.name === 'AbortError' || !live(read === state.diaristsRead)) return;
            // The first read failing on the database is the page's "cannot be read" state, as CHIM decides it up front.
            if (!state.diaristsLoaded && error.code === 'unavailable') { show('unavailable'); return; }
            state.diarists = [];
            showAlert(`The list of diarists could not be read: ${error.status ? error.message : 'no answer from the server'}`);
        }
        state.diaristsLoaded = true;
        const asked = state.npc ?? (params.get('npc') ?? params.get('person') ?? '').trim();
        const known = state.diarists.find(item => item.name.toLowerCase() === asked.toLowerCase());
        if (known && known.name === state.npc) {
            renderDiaristSelect();
            setControls();
            loadEntries({keepPlace: true});
        } else if (known || state.diarists.length) {
            chooseAuthor((known ?? state.diarists[0]).name, {updateUrl: Boolean(known)});
        } else {
            state.npc = null;
            state.entries = [];
            state.entriesLoaded = false;
            closeBook();
            sub.textContent = '';
            filterSelect.hidden = true;
            entriesBody.replaceChildren(h('p', {class: 'activity-empty', text: 'No NPC has written a diary entry in this playthrough yet.'}));
            renderDiaristSelect();
            setControls();
        }
    };

    // ---- Wiring ----
    pickButton.addEventListener('change', () => { if (pickButton.value && pickButton.value !== state.npc) chooseAuthor(pickButton.value); });
    for (const button of viewButtons) {
        button.addEventListener('click', () => {
            if (button.dataset.rdView === state.view) return;
            state.view = button.dataset.rdView;
            setUrl();
            if (state.entriesLoaded) renderEntries();
            setControls();
        });
    }
    refreshButton.addEventListener('click', loadDiarists);
    exportButton.addEventListener('click', () => {
        if (!state.entries.length) return;
        exportButton.disabled = true;
        announce('The print dialog is open; choose Save as PDF.');
        print({...journalOptions(), fileName: `Diary of ${state.npc}`, done: setControls});
    });

    (async () => {
        if (mountNode.classList.contains('nd-embedded') || location.hash.startsWith('#narrator/')) {
            show('diary');
            return;
        }
        try {
            const answer = await api.send(url.edit('/playthrough-profile?limit=1&filter[is_active]=true'), {signal});
            if (!live(true)) return;
            if (!answer.ok || !answer.readable || !Array.isArray(answer.data?.items)) { show('unavailable'); return; }
            if (!answer.data.items.length) { show('inactive'); return; }
        } catch (error) {
            if (error?.name !== 'AbortError' && live(true)) show('unavailable');
            return;
        }
        show('diary');
        loadDiarists();
    })();
    return () => { state.entriesRead++; state.diaristsRead++; playback.stop(); closeBook(); };
});
