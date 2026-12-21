/**
 * SYNTH Diaries (templates/roleplay-diaries.twig): a selector of every NPC with diary entries (GET /api/v1/roleplay/diaries)
 * and the open NPC's book (GET …/diaries?npc=Name), book or list, oldest first. The open NPC and page live in the
 * address (?npc=, &entry=, &view=list); the old diary_book.php link's ?person= opens the same book.
 * R13d (formerly ui/diarylog.php): Edit and Delete of the open entry (PATCH/DELETE /api/v1/roleplay/diaries/{rowid}), Delete
 * all (POST …/diaries/delete-all, typed words) and Export (GET /api/v1/roleplay/diaries.csv[?npc=]); writes send the session
 * token and X-Synth-Request: edit-api.
 */
SynthUi.page('roleplay-diaries', ctx => {
    'use strict';
    const {root, h, api, status, signal, url, toast} = ctx;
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
            if (visible.length && !visible.includes(options.open)) {
                options.open = visible[0];
                options.selectEntry(options.open);
            }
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

    const csrf = root.dataset.csrf || '';
    const line = root.querySelector('[data-status]');
    const layout = root.querySelector('[data-layout]');
    const shelf = root.querySelector('[data-shelf]');
    const title = root.querySelector('[data-book-title]');
    const bookStatus = root.querySelector('[data-book-status]');
    const page = root.querySelector('[data-page]');
    const index = root.querySelector('[data-index]');
    const tools = root.querySelector('[data-tools]');
    const printButton = root.querySelector('[data-print]');
    const views = root.querySelectorAll('[data-rd-view]');
    let journal = null;
    const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const params = new URLSearchParams(window.location.search);

    let view = params.get('view') === 'list' ? 'list' : 'book';
    let authors = [];
    let book = null;
    let at = 0;
    let reading = 0;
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
    // A Fallout "YYYY-MM-DD HH:MM" as "23 October 2287, 14:05"; entries without a game time show their local time.
    const dateOf = entry => {
        const m = /^(\d{1,4})-(\d{2})-(\d{2}) (\d{2}:\d{2})$/.exec(String(entry.date ?? ''));
        if (m) return `${Number(m[3])} ${MONTHS[Number(m[2]) - 1]} ${Number(m[1])}, ${m[4]}`;
        if (Number(entry.localts) > 0) {
            const formatted = formatLocalTime(new Date(Number(entry.localts) * 1000).toISOString());
            const split = formatted.lastIndexOf(' ');
            return split > 0 ? `${formatted.slice(0, split)}, ${formatted.slice(split + 1)}` : formatted;
        }
        return '';
    };
    const remember = () => history.replaceState(null, '', url.ui('/', {section: 'roleplay', tab: 'diaries', npc: book?.npc ?? '',
        entry: book && at != null ? at + 1 : '', view: view === 'list' ? view : ''}));


    // Keep the management target explicit, also when a spread contains several entries.
    const selectEntry = position => {
        at = position;
        index.value = String(at);
        root.querySelector('[data-target]').textContent = book.npc + ' · Entry ' + (at + 1);
        remember();
    };
    const options = () => ({
        name: book.npc, kicker: 'The diary of', noun: ['entry', 'entries'], label: title.textContent,
        open: at, selectEntry,
        entries: book.entries.map((entry, id) => {
            const [date, time] = dateOf(entry).split(', ');
            return {id, date, time: [time, entry.location].filter(Boolean).join(' · '),
                paragraphs: [entry.topic, ...String(entry.text ?? '').split(/\n{2,}/)].filter(Boolean)};
        }),
    });
    const render = () => {
        journal?.destroy();
        journal = null;
        page.replaceChildren();
        for (const button of views) button.setAttribute('aria-pressed', String(button.dataset.rdView === view));
        if (!book?.entries.length) return;
        if (view === 'book') {
            journal = mount(page, options());
            return;
        }
        const list = h('div', {class: 'rd-list', role: 'region', 'aria-label': 'Diary entries'});
        let day, date;
        for (const entry of options().entries.reverse()) {
            if (!day || date !== entry.date) {
                date = entry.date;
                day = h('section', {class: 'rd-day'}, h('h3', {text: date}));
                list.append(day);
            }
            const pick = h('button', {type: 'button', class: 'rd-src', text: 'Entry ' + (entry.id + 1)});
            pick.addEventListener('click', () => {
                if (!page.contains(pick)) return;
                selectEntry(entry.id);
                root.querySelector('[data-edit]').focus();
            });
            day.append(h('div', {class: 'rd-entry', 'data-entry': String(entry.id)},
                h('div', {class: 'rd-meta'}, h('span', {class: 'rd-time', text: entry.time}), pick),
                h('div', {class: 'rd-text'}, ...entry.paragraphs.map(text => h('p', {text})))));
        }
        page.append(list);
        list.querySelector(`[data-entry="${at}"] .rd-src`)?.scrollIntoView({block: 'nearest'});
    };
    for (const button of views) button.addEventListener('click', () => {
        view = button.dataset.rdView;
        remember();
        render();
    });
    index.addEventListener('change', () => {
        if (!book?.entries.length) return;
        selectEntry(Number(index.value));
        if (view === 'book') render();
        else page.querySelector(`[data-entry="${at}"] .rd-src`)?.scrollIntoView({block: 'center'});
    });
    printButton.addEventListener('click', () => {
        if (book?.entries.length) print({...options(), fileName: title.textContent});
    });
    shelf.addEventListener('change', () => open(shelf.value, null));
    const refresh = root.querySelector('[data-refresh]');
    refresh.addEventListener('click', () => open(book.npc, at));

    const mounted = () => root.isConnected && !signal.aborted;
    const current = sequence => mounted() && sequence === reading && !editor.open;
    // Replacing the status also retires its retry. A detached button cannot replay a later request.
    const failed = (node, sequence, message, retry) => {
        if (!current(sequence)) return;
        status(node, message, 'error');
        const button = el('button', {type: 'button', onclick: () => {
            if (current(sequence) && button.isConnected) retry();
        }}, 'Retry');
        node.append(' ', button);
    };

    // Keep only a same-author selection hint while either read is outstanding.
    const retire = (npc, entry) => {
        const selected = book?.npc === npc ? (book.entries[at]?.rowid ?? book.pendingRow) : null;
        book = {npc, entries: [], pendingRow: selected};
        at = entry;
        tools.hidden = index.disabled = printButton.disabled = true;
        root.querySelector('[data-count]').textContent = '';
        root.querySelector('[data-target]').textContent = '';
        root.querySelector('[data-export]').removeAttribute('href');
        index.replaceChildren();
        render();
    };

    const open = async (npc, entry) => {
        const sequence = ++reading;
        retire(npc, entry);
        book.loading = true;
        status(line, '');
        line.hidden = true;
        refresh.disabled = false;
        shelf.replaceChildren(...authors.map(author => h('option', {value: author.name, text: author.name + ' (' + author.entries + ')'})));
        shelf.value = npc;
        title.textContent = 'The diary of ' + npc;
        remember();
        status(bookStatus, 'Opening the diary…');
        try {
            const data = await api.json(url.root('/roleplay/diaries?' + new URLSearchParams({npc})), {signal});
            if (!current(sequence)) return;
            if (data.npc !== npc || !Array.isArray(data.entries) || !data.entries.every(item => Number.isInteger(item?.rowid))) {
                throw new Error('The diary could not be read.');
            }
            if (book.changedRow != null && data.entries.some(item => item.rowid === book.changedRow)) {
                return open(npc, entry);
            }
            const selected = book.pendingRow;
            book = {npc, entries: data.entries};
            index.replaceChildren(...book.entries.map((item, n) => h('option', {value: String(n), text: `${n + 1}. ${dateOf(item)}${item.topic ? ' · ' + item.topic : ''}`})));
            status(bookStatus, !book.entries.length ? npc + ' has not written anything yet.'
                : data.truncated ? 'Only the newest ' + book.entries.length + ' entries are shown.' : '');
            if (!book.entries.length) return;
            const retained = selected == null ? -1 : book.entries.findIndex(item => item.rowid === selected);
            const fallback = Number.isInteger(entry) ? Math.max(0, Math.min(entry, book.entries.length - 1)) : book.entries.length - 1;
            selectEntry(retained >= 0 ? retained : fallback);
            const count = book.entries.length;
            const latest = dateOf(book.entries[count - 1]).split(', ')[0];
            root.querySelector('[data-count]').textContent = count + (count === 1 ? ' entry' : ' entries') + (latest ? ' · latest ' + latest : '');
            root.querySelector('[data-export]').href = url.root('/roleplay/diaries.csv?' + new URLSearchParams({npc: book.npc}));
            tools.hidden = index.disabled = printButton.disabled = false;
            render();
        } catch (error) {
            if (!current(sequence)) return;
            retire(npc, entry);
            failed(bookStatus, sequence, error.message || 'The diary could not be read.', () => open(npc, entry));
        }
    };

    // ---- R13d: edit, delete, delete all ----
    const editor = root.querySelector('[data-editor]');
    let editing = null;
    const editorForm = root.querySelector('[data-editor-form]');
    // Upgrade edit dialog to shared .synth-dialog-head / .synth-dialog-close / .synth-dialog-foot layout.
    const editorHead = editorForm?.querySelector('.control-dialog-head');
    if (editorHead) {
        editorHead.classList.add('synth-dialog-head');
        const saveBtn = editorHead.querySelector('[value="save"]');
        const cancelBtn = editorHead.querySelector('[value="cancel"]');
        editorHead.querySelector('.control-dialog-actions')?.remove();
        const closeX = h('button', {type: 'button', class: 'synth-dialog-close', 'aria-label': 'Close', text: '×'});
        closeX.addEventListener('click', () => editor.close());
        editorHead.append(closeX);
        if (cancelBtn) {
            cancelBtn.type = 'button';
            cancelBtn.removeAttribute('formnovalidate');
            cancelBtn.addEventListener('click', () => editor.close('cancel'));
        }
        if (cancelBtn || saveBtn) {
            editorForm.append(h('div', {class: 'synth-dialog-foot'}, cancelBtn, saveBtn));
        }
    }
    const openTypedConfirm = ({title, description, word, okLabel}) => new Promise(resolve => {
        const input = h('input', {type: 'text', name: 'confirm', autocomplete: 'off', spellcheck: 'false'});
        const okBtn = h('button', {type: 'submit', class: 'danger', disabled: true, text: okLabel});
        const cancelBtn = h('button', {type: 'button', text: 'Cancel'});
        const closeBtn = h('button', {type: 'button', class: 'synth-dialog-close', 'aria-label': 'Close', text: '×'});
        const confirmDialog = h('dialog', {class: 'roleplay-confirm-dialog', 'aria-labelledby': 'diary-confirm-title'},
            h('form', {method: 'dialog'},
                h('div', {class: 'synth-dialog-head'},
                    h('h2', {id: 'diary-confirm-title', class: 'synth-keep-case', text: title}), closeBtn),
                h('p', {text: description}),
                h('label', {class: 'roleplay-confirm-label synth-keep-case'}, h('span', {}, 'Type ', h('code', {text: word}), ' to confirm'), input),
                h('div', {class: 'synth-dialog-foot'}, cancelBtn, okBtn)));
        let settled = false;
        const finish = confirmed => {
            if (settled) return;
            settled = true;
            confirmDialog.close();
            confirmDialog.remove();
            resolve(confirmed);
        };
        input.addEventListener('input', () => { okBtn.disabled = input.value.trim() !== word; });
        cancelBtn.addEventListener('click', () => finish(false));
        closeBtn.addEventListener('click', () => finish(false));
        confirmDialog.addEventListener('cancel', event => { event.preventDefault(); finish(false); });
        confirmDialog.querySelector('form').addEventListener('submit', event => {
            event.preventDefault();
            if (input.value.trim() !== word) return;
            finish(true);
        });
        root.append(confirmDialog);
        confirmDialog.showModal();
        input.focus();
    });
    // Block competing mutations, including a second editor after cancelling a pending save.
    const actions = root.querySelectorAll('[data-edit], [data-delete], [data-delete-all]');
    const write = async (path, method, body) => {
        for (const button of actions) button.disabled = true;
        try {
            return await api.json(url.root('/roleplay/diaries/' + path), {method, purpose: api.EDIT, signal, body: {...body, csrf_token: csrf}});
        } finally {
            for (const button of actions) button.disabled = false;
        }
    };
    // A row can name several NPCs. Never take a newer reading back to the original author.
    const afterWrite = (sequence, entry, message) => {
        if (!mounted() || editor.open) return;
        if (sequence === reading) {
            toast(message);
            loadAuthors();
        } else if (book?.loading) {
            book.changedRow = entry.rowid;
        } else if (book?.entries.some(item => item.rowid === entry.rowid)) {
            open(book.npc, at);
        }
    };
    root.querySelector('[data-edit]').addEventListener('click', () => {
        const entry = book?.entries[at];
        if (!entry) return;
        editing = {entry, saving: false};
        editorForm.elements.topic.readOnly = editorForm.elements.text.readOnly = false;
        editorForm.querySelector('[value=save]').disabled = false;
        editorForm.elements.topic.value = entry.topic || '';
        editorForm.elements.text.value = entry.text || '';
        status(root.querySelector('[data-editor-status]'), '');
        editor.showModal();
    });
    editorForm.addEventListener('submit', async event => {
        if (event.submitter?.value !== 'save') return;
        event.preventDefault();
        const draft = editing;
        if (!draft || draft.saving || !book?.entries.includes(draft.entry)) return;
        const sequence = reading;
        draft.saving = true;
        editorForm.elements.topic.readOnly = editorForm.elements.text.readOnly = true;
        event.submitter.disabled = true;
        try {
            await write(String(draft.entry.rowid), 'PATCH', {topic: editorForm.elements.topic.value, text: editorForm.elements.text.value});
        } catch (error) {
            if (mounted() && editing === draft && editor.open) {
                status(root.querySelector('[data-editor-status]'), error.message || 'The entry could not be saved.', 'error');
            }
            return;
        } finally {
            if (editing === draft) {
                draft.saving = false;
                editorForm.elements.topic.readOnly = editorForm.elements.text.readOnly = false;
                event.submitter.disabled = false;
            }
        }
        if (editing !== draft || !mounted()) return;
        editor.close();
        afterWrite(sequence, draft.entry, 'Entry saved.');
    });
    root.querySelector('[data-delete]').addEventListener('click', async () => {
        const entry = book?.entries[at];
        if (!entry || !window.confirm(`Delete entry ${at + 1} from ${book.npc}'s diary? This cannot be undone.`)) return;
        const sequence = reading;
        try {
            await write(String(entry.rowid), 'DELETE', {});
        } catch (error) {
            if (current(sequence)) status(bookStatus, error.message || 'The entry could not be deleted.', 'error');
            return;
        }
        afterWrite(sequence, entry, 'Entry deleted.');
    });
    root.querySelector('[data-delete-all]').addEventListener('click', async () => {
        const words = 'DELETE ALL DIARIES';
        const confirmed = await openTypedConfirm({
            title: 'Delete all diaries?',
            description: 'This deletes every diary entry, sent letter and journal note, and cannot be undone. Export first to keep a copy.',
            word: words,
            okLabel: 'Delete All Diaries',
        });
        if (!confirmed) return;
        try {
            const result = await write('delete-all', 'POST', {confirm: words});
            if (!mounted()) return;
            toast(`Deleted ${result.deleted} entries.`);
            loadAuthors();
        } catch (error) {
            if (mounted()) toast(error.message || 'The diaries could not be deleted.', {kind: 'error'});
        }
    });

    const loadAuthors = async () => {
        const sequence = ++reading;
        if (book) {
            retire(book.npc, at);
            refresh.disabled = true;
            status(bookStatus, '');
        }
        line.hidden = false;
        status(line, 'Loading diaries…');
        try {
            const data = await api.json(url.root('/roleplay/diaries'), {signal});
            if (!current(sequence)) return;
            if (!Array.isArray(data.authors)) throw new Error('Diaries could not be read.');
            authors = data.authors.filter(item => typeof item?.name === 'string' && item.name);
        } catch (error) {
            failed(line, sequence, book ? 'Could not refresh the diary list. ' + error.message : error.message || 'Diaries could not be read.', loadAuthors);
            return;
        }
        if (!authors.length) {
            layout.hidden = true;
            book = null;
            shelf.replaceChildren();
            remember();
            status(line, 'No diaries yet. NPCs write them as you travel the Commonwealth together, when diaries are on for them.');
            return;
        }
        layout.hidden = false;
        const asked = (params.get('npc') ?? params.get('person') ?? '').trim();
        const known = authors.find(author => book ? author.name === book.npc : author.name.toLowerCase() === asked.toLowerCase());
        const entry = /^[1-9][0-9]{0,5}$/.test(params.get('entry') ?? '') ? Number(params.get('entry')) - 1 : null;
        open(known ? known.name : authors[0].name, known ? (book ? at : entry) : null);
    };
    loadAuthors();
    return () => { reading++; journal?.destroy(); };
});
