/**
 * Home's World, Story & Chronicle cards:
 * - Interactive Background Life board (SynthBglMap readOnly embed + clickable Roster + 5 newest Recent entries)
 * - 3-Column Story Row: The Tale So Far (latest 40 Adventure Log moments), NPC Diaries (paged), Latest Player Diary Entry
 * - World Cards Grid: Whispers in the Commonwealth (rumors), Commonwealth State (factions), A Letter Came, PipVision, Last Song
 * - 11 Dynamic Chronicle playthrough count tiles (hiding zeros except the first 3)
 *
 * Every request is a read-only GET; empty cards stay hidden automatically.
 */
(() => {
    'use strict';

    const root = document.querySelector('.home-page');
    if (!root) return;
    const apiRoot = root.dataset.apiRoot;
    const uiBase = root.dataset.uiBase;
    const appBase = String(uiBase ?? '').replace(/\/ui\/?$/, '');
    const toAppUrl = raw => {
        if (!raw) return '';
        const text = String(raw);
        return /^(?:https?:)?\//i.test(text) ? text : (appBase + '/' + text.replace(/^\/+/, ''));
    };
    const controller = new AbortController();
    let embeddedMap = null;
    window.addEventListener('pagehide', () => {
        controller.abort();
        embeddedMap?.destroy();
    }, {once: true});

    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[c]));
    const query = values => new URLSearchParams(values).toString();
    const block = name => root.querySelector(`[data-home-${name}]`);
    const ignore = () => {};

    const get = async url => {
        const response = await fetch(url, {
            signal: controller.signal,
            cache: 'no-store',
            credentials: 'same-origin',
            headers: {Accept: 'application/json'},
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || 'The request failed.');
        return data;
    };

    const fill = (name, html) => {
        const section = block(name);
        if (!section) return null;
        section.querySelector('[data-body]').innerHTML = html;
        section.hidden = false;
        return section;
    };

    // ---- Chronicle dynamic tile counter registry ----
    const counts = {};
    const counted = (key, value) => {
        if (value !== null && value !== undefined && value !== '' && Number.isSafeInteger(Number(value))) {
            counts[key] = Number(value);
        }
    };

    // ---- 1. Background Life board + A Letter Came ----
    const KINDS = {
        thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move',
        conversation: 'Conversation', encounter: 'Encounter', meeting: 'Meeting', inception: 'Inception',
    };
    const STAY_WORDS = {work: 'working at', sell: 'selling at', buy: 'buying at', socialize: 'with others at', rest: 'resting at'};
    const lastDone = npc => (npc.rules?.drive !== 'none'
        ? (npc.activity || []).find(row => row.status === 'done' && row.action !== 'plan')
        : null);
    const npcStateOf = npc => {
        const done = lastDone(npc);
        if (!done || done.action === 'rest') return 'own';
        return done.action === 'travel' ? 'travel' : 'stay';
    };
    const npcDoing = npc => {
        const done = lastDone(npc);
        if (!done || done.action === 'rest') return 'on its own routine';
        const place = done.place || 'an unknown place';
        return (done.action === 'travel' ? 'travelling to' : STAY_WORDS[done.action] || 'staying at') + ' ' + place;
    };

    const showBoard = async scope => {
        const [mapBody, historyBody, playerBody] = await Promise.all([
            get(apiRoot + '/edit/bgl/' + encodeURIComponent(scope || 'current') + '/map'),
            get(apiRoot + '/edit/bgl/' + encodeURIComponent(scope || 'current') + '/history').catch(() => ({entries: []})),
            get(apiRoot + '/edit/bgl/' + encodeURIComponent(scope || 'current') + '/player').catch(() => ({player: null})),
        ]);
        const roster = (mapBody.roster?.npcs || []).filter(n => n.state === 'enrolled');
        const entries = Array.isArray(historyBody.entries) ? historyBody.entries : [];
        const maps = Array.isArray(mapBody.maps) ? mapBody.maps : [];
        const markers = Array.isArray(mapBody.markers) ? mapBody.markers : [];
        const places = Array.isArray(mapBody.places) ? mapBody.places : [];

        // Show "A Letter Came" card if a letter exists.
        const letter = entries.find(e => e.kind === 'letter');
        if (letter) {
            const title = letter.title || '';
            const text = String(letter.text ?? '');
            fill('letter', `<div class="hd-letter">${title ? `<p class="hd-letter-title">${escape(title)}</p>` : ''}`
                + `<p class="hd-letter-text">${escape(text.slice(0, 600))}${text.length > 600 ? '…' : ''}</p>`
                + `<p class="hd-letter-sign">— ${escape(letter.name || 'Someone')}${letter.status ? ` · ${escape(letter.status)}` : ''}<span>${escape(letter.date || '')}</span></p></div>`);
        }

        if (!maps.length || !window.SynthBglMap) return;
        const mapCounts = new Map();
        for (const m of markers) {
            if (m.position?.map) mapCounts.set(m.position.map, (mapCounts.get(m.position.map) || 0) + 1);
        }
        const chosenMap = maps.slice().sort((a, b) => (mapCounts.get(b.id) || 0) - (mapCounts.get(a.id) || 0))[0];
        const mapId = chosenMap.id;
        const quiet = roster.length === 0 && entries.length === 0;

        const rosterHtml = `<h2>Roster</h2>`
            + (roster.length === 0
                ? '<p class="bgl-muted">No NPC is on the Background Life roster yet. An NPC joins when its own Background Life setting is on in the NPC editor.</p>'
                : `<ul class="bgl-roster">${roster.map(npc => {
                    const marker = markers.find(m => m.form_id === npc.form_id);
                    const placeLabel = marker?.position?.place || npc.seen?.location?.name || 'Not on the map';
                    return `<li><button type="button" class="bgl-row" data-npc="${escape(npc.form_id)}">`
                        + `<span class="bgl-dot bgl-${npcStateOf(npc)}" aria-hidden="true"></span>`
                        + `<span class="bgl-row-name">${escape(npc.name)}</span>`
                        + `<span class="bgl-row-where">${escape(placeLabel)} · ${escape(npcDoing(npc))}</span></button></li>`;
                }).join('')}</ul>`)
            + `<h3>Recent</h3>`
            + (entries.length === 0
                ? '<p class="bgl-muted">Nothing written yet.</p>'
                : `<ul class="bgl-feed">${entries.slice(0, 5).map(e => `<li><span class="bgl-feed-kind">${escape(KINDS[e.kind] || e.kind)}</span>`
                    + `${e.name ? `<strong>${escape(e.name)}</strong>: ` : ''}`
                    + `${escape(String(e.kind === 'letter' && e.title ? e.title : e.text ?? '').slice(0, 200))} `
                    + `<span class="bgl-muted">${escape(e.date || '')}</span></li>`).join('')}</ul>`);

        const section = fill('bgl', quiet
            ? '<div class="bgl-board hd-bgl-solo"><section class="bgl-map" aria-label="Background Life map"></section></div>'
                + '<p class="bgl-muted hd-bgl-note">No NPC is on the Background Life roster yet. An NPC joins when its own Background Life setting is on in the NPC editor.</p>'
            : `<div class="bgl-board"><section class="bgl-map" aria-label="Background Life map"></section>`
                + `<aside class="bgl-panel" aria-label="Background Life roster">${rosterHtml}</aside></div>`);
        if (!section) return;

        embeddedMap?.destroy();
        embeddedMap = window.SynthBglMap.create(section.querySelector('.bgl-map'), {
            readOnly: true,
            map: chosenMap,
            maps: [{id: chosenMap.id, name: chosenMap.name}],
            places: places.filter(p => p.map === mapId),
            terrain: mapBody.terrain?.[mapId] || [],
            tileUrl: name => apiRoot + '/bgl/map-tile/' + encodeURIComponent(mapId) + '/' + encodeURIComponent(name),
            imageUrl: chosenMap.image ? apiRoot + '/edit/bgl/map-image/' + encodeURIComponent(mapId) : null,
            onSelect: ignore,
        });
        embeddedMap.setNpcs(roster.map(npc => {
            const marker = markers.find(m => m.form_id === npc.form_id);
            const pos = marker?.position?.map === mapId ? marker.position : null;
            const tripTo = marker?.trip?.position?.map === mapId ? marker.trip.position : null;
            return {
                id: npc.form_id,
                name: npc.name,
                state: npcStateOf(npc),
                dead: Boolean(marker?.dead),
                doing: npcDoing(npc),
                x: pos ? pos.x : null,
                y: pos ? pos.y : null,
                locationId: pos && Number.isInteger(marker?.place_id) ? marker.place_id : null,
                tripTo: tripTo ? {x: tripTo.x, y: tripTo.y} : null,
            };
        }));
        const pPos = playerBody?.player?.position?.map === mapId ? playerBody.player.position : null;
        if (pPos) embeddedMap.setPlayer({x: pPos.x, y: pPos.y});

        section.querySelector('.bgl-panel')?.addEventListener('click', event => {
            const row = event.target.closest('[data-npc]');
            if (row) embeddedMap.focusNpc(row.dataset.npc, true);
        });
    };

    // ---- 2. The Tale So Far (latest 40 Adventure Log moments of newest day) ----
    const showTale = async () => {
        const daysRes = await get(apiRoot + '/roleplay/adventure');
        const days = Array.isArray(daysRes.days) ? daysRes.days : [];
        if (!days.length) return;
        const latestDay = days[days.length - 1];
        const chapterRes = await get(apiRoot + '/roleplay/adventure?' + query({day: latestDay.day}));
        const events = Array.isArray(chapterRes.events) ? chapterRes.events.slice(-40) : [];
        if (!events.length) return;

        let html = '';
        let currentPlace = '';
        for (const ev of events) {
            const loc = String(ev.location || '').trim();
            if (loc && loc !== currentPlace) {
                currentPlace = loc;
                html += `<h4 class="hd-journal-place">${escape(loc)}${ev.time ? ` <time>${escape(ev.time)}</time>` : ''}</h4>`;
            }
            const text = String(ev.text || '').trim();
            if (!text) continue;
            if (['chat', 'inputtext', 'rechat', 'backgroundchat'].includes(ev.type)) {
                const isYou = ev.type === 'inputtext';
                html += `<p class="hd-journal-say${isYou ? ' is-you' : ''}">${escape(text)}</p>`;
            } else if (ev.type === 'quest') {
                html += `<aside class="hd-journal-aside"><b>Quest</b><span>${escape(text)}</span></aside>`;
            } else {
                html += `<p class="hd-journal-note">${escape(text)}</p>`;
            }
        }
        if (!html) return;
        const section = fill('tale', `<div class="hd-journal"><div class="hd-journal-head">`
            + `<span class="hd-journal-title">${escape(chapterRes.date || latestDay.date || 'Day ' + latestDay.day)}</span>`
            + `<p class="hd-journal-sub">The latest moments of the day</p></div>`
            + `<div class="hd-journal-body">${html}</div></div>`);
        if (!section) return;
        const link = section.querySelector('[data-tale-link]');
        if (link) link.href = uiBase + '/?' + query({section: 'roleplay', tab: 'events', view: 'adventure', day: latestDay.day});
        const scroller = section.querySelector('.hd-journal');
        if (scroller) scroller.scrollTop = scroller.scrollHeight;
    };

    // ---- 3. NPC Diaries (paged newest entry per diarist) ----
    const showNpcDiary = async () => {
        const res = await get(apiRoot + '/roleplay/diaries');
        const authors = Array.isArray(res.authors) ? res.authors.filter(a => a && a.name && Number(a.entries) > 0) : [];
        if (!authors.length) return;

        const section = fill('npc-diary', '<div class="hd-npc-diary">'
            + '<div class="hd-npc-diary-page" data-page></div>'
            + '<div class="hd-npc-diary-nav">'
            + '<button type="button" class="hd-btn hd-btn-small" data-step="-1" aria-label="Previous diarist">‹</button>'
            + '<span data-where></span>'
            + '<button type="button" class="hd-btn hd-btn-small" data-step="1" aria-label="Next diarist">›</button>'
            + '</div></div>');
        if (!section) return;

        const pageEl = section.querySelector('[data-page]');
        const whereEl = section.querySelector('[data-where]');
        const linkEl = section.querySelector('[data-npc-diary-link]');
        const cache = new Map();
        let idx = 0;

        const render = async () => {
            const author = authors[idx];
            whereEl.textContent = `${idx + 1} of ${authors.length}`;
            section.querySelector('[data-step="-1"]').disabled = idx === 0;
            section.querySelector('[data-step="1"]').disabled = idx === authors.length - 1;
            if (linkEl) linkEl.href = uiBase + '/?' + query({section: 'roleplay', tab: 'diaries', npc: author.name});
            if (!cache.has(author.name)) {
                const book = await get(apiRoot + '/roleplay/diaries?' + query({npc: author.name}));
                const list = Array.isArray(book.entries) ? book.entries : [];
                cache.set(author.name, list[list.length - 1] ?? null);
            }
            if (authors[idx] !== author) return;
            const entry = cache.get(author.name);
            const paragraphs = String(entry?.text ?? '').split(/\n\s*\n/).map(p => p.trim()).filter(Boolean);
            pageEl.innerHTML = `<p class="hd-npc-diary-name">${escape(author.name)}</p>`
                + `<p class="hd-npc-diary-date">${escape([entry?.date, entry?.location].filter(Boolean).join(' · '))}</p>`
                + `<div class="hd-npc-diary-text">${paragraphs.map(p => `<p>${escape(p)}</p>`).join('') || '<p class="synth-muted">No entry text.</p>'}</div>`;
        };

        section.querySelectorAll('[data-step]').forEach(btn => btn.addEventListener('click', () => {
            const next = idx + Number(btn.dataset.step);
            if (next < 0 || next >= authors.length) return;
            idx = next;
            render().catch(ignore);
        }));
        await render();
    };

    // ---- 4. Latest Player Diary Entry ----
    const showPlayerDiary = entry => {
        const body = entry ? String(entry.content ?? entry.text ?? '').trim() : '';
        if (!body) return;
        const section = block('diary');
        if (!section) return;
        const dateEl = section.querySelector('[data-home-diary-date]');
        const textEl = section.querySelector('[data-home-diary-text]');
        const rawDate = entry.written_at ?? entry.date ?? '';
        const shownDate = rawDate ? (window.SynthUi?.formatLocalTime?.(rawDate) || String(rawDate)) : '';
        if (dateEl) dateEl.textContent = [shownDate, entry.location].filter(Boolean).join(' · ');
        if (textEl) textEl.textContent = body.length > 420 ? body.slice(0, 420) + '…' : body;
        section.hidden = false;
    };

    // ---- 5. Whispers in the Commonwealth (Rumors) ----
    const showRumors = async scope => {
        const params = {limit: '4', offset: '0', status: 'live,pending'};
        if (scope) params.playthrough = scope;
        const data = await get(apiRoot + '/edit/worldknowledge/rumor?' + query(params));
        counted('rumors', data.summary?.live ?? data.summary?.states?.live ?? data.total ?? 0);
        const items = Array.isArray(data.items) ? data.items : [];
        if (!items.length) return;
        fill('rumors', `<ul class="hd-rumors">${items.slice(0, 4).map(item => {
            const meta = [item.where || item.place || item.region, item.severity, item.state || item.status].filter(Boolean);
            return `<li><span class="hd-rumor-text">${escape(item.text || item.summary || '')}</span>`
                + (meta.length ? `<span class="hd-rumor-meta">${escape(meta.join(' · '))}</span>` : '')
                + '</li>';
        }).join('')}</ul>`);
    };

    // ---- 6. Commonwealth State (Fallout 4 faction & world-state chips) ----
    const showCommonwealthState = async scope => {
        const qs = scope ? '?' + query({playthrough_id: scope}) : '';
        const data = await get(apiRoot + '/edit/worldknowledge-updates/world-state' + qs);
        const summary = data.summary || {};
        const factions = summary.factions && typeof summary.factions === 'object' ? Object.entries(summary.factions) : [];
        const reached = Number(summary.reached || 0);
        const total = Number(summary.total || 0);
        const furthest = summary.furthest_main_quest?.label || '';
        if (!factions.length && reached === 0) return;

        const chips = factions.map(([name, info]) => {
            const label = typeof info === 'string' ? info : (info?.status || info?.label || 'Active');
            const statusClass = /destroyed|eliminated|defeated|hostile/i.test(label)
                ? 'is-fallen'
                : /allied|victory|general|director|knight|sentinel|joined|active/i.test(label)
                    ? 'is-allied'
                    : '';
            return `<li class="hd-ws-chip ${statusClass}">`
                + `<span class="hd-ws-name">${escape(name.replace(/_/g, ' '))}</span>`
                + `<span class="hd-ws-status">${escape(label)}</span></li>`;
        }).join('');

        fill('state', `<div class="hd-state-wrap">`
            + (furthest ? `<p class="hd-state-lead"><strong>Main story:</strong> ${escape(furthest)}</p>` : '')
            + `<p class="hd-state-meta">${reached} of ${total} world milestones reached`
            + (summary.notable_deaths_count ? ` · ${summary.notable_deaths_count} notable deaths` : '') + `</p>`
            + (chips ? `<ul class="hd-ws-grid">${chips}</ul>` : '')
            + '</div>');
    };

    // ---- 7. PipVision (newest non-portrait 16:9 capture) ----
    const showPipVision = async () => {
        const data = await get(apiRoot + '/roleplay/pipvision');
        const items = Array.isArray(data.items) ? data.items : [];
        counted('pipvision', items.length);
        const capture = items.find(item => item
            && item.subject_type !== 'player_portrait'
            && !item.is_portrait
            && item.kind !== 'portrait'
            && (item.image || item.url || item.image_url || item.path));
        if (!capture) return;
        const src = toAppUrl(capture.image || capture.url || capture.image_url || capture.path);
        const locationLabel = capture.location_name || capture.location || '';
        const title = capture.subject_name || capture.subject || locationLabel || capture.title || 'PipVision capture';
        const caption = capture.description || capture.caption || '';
        fill('pipvision', `<figure class="hd-pipvision"><img src="${escape(src)}" alt="${escape(caption || title)}" loading="lazy">`
            + `<figcaption><b>${escape(title)}</b>`
            + (locationLabel && locationLabel !== title ? ` · ${escape(locationLabel)}` : '')
            + (caption ? `<span>${escape(String(caption).slice(0, 160))}</span>` : '')
            + '</figcaption></figure>');
    };

    // ---- 8. Last Song (title, performer, lyrics + audio player) ----
    const showSong = async scope => {
        const qs = scope ? query({offset: '0', playthrough_id: scope}) : query({offset: '0'});
        const data = await get(apiRoot + '/roleplay/songs?' + qs);
        counted('songs', data.total ?? 0);
        const song = Array.isArray(data.items) ? data.items[0] : null;
        if (!song) return;
        const lines = String(song.lyrics ?? '').split('\n').map(l => l.trim()).filter(Boolean).slice(0, 3);
        const facts = [song.performer, song.provider, song.recorded].filter(Boolean);
        fill('song', `<div class="hd-song"><p class="hd-song-title">${escape(song.title || 'Untitled song')}</p>`
            + (facts.length ? `<p class="hd-song-meta">${escape(facts.join(' · '))}</p>` : '')
            + (lines.length ? `<p class="hd-song-lyrics">${lines.map(escape).join('<br>')}</p>` : '')
            + `<audio controls preload="none" src="${escape(apiRoot + '/roleplay/songs?' + query({audio: song.id}))}"></audio></div>`);
    };

    // ---- 9. Chronicle: 11 dynamic playthrough count tiles ----
    const CHRONICLE_TILES = [
        ['days', 'Days in the Commonwealth', '/?section=roleplay&tab=events&view=adventure'],
        ['npcs', 'SYNTH NPCs', '/configuration?tab=npc'],
        ['lines', 'Conversation lines', '/?section=roleplay&tab=events'],
        ['player_words', 'Your words', '/?section=roleplay&tab=events'],
        ['memories', 'Memories', '/?section=roleplay&tab=memory'],
        ['player_diary', 'Player diary pages', '/configuration?tab=player'],
        ['readables', 'Notes & tapes read', '/configuration?tab=player'],
        ['deaths', 'Deaths seen', '/?section=roleplay&tab=events'],
        ['rumors', 'Rumors spreading', '/configuration?tab=worldknowledge&view=gameplay&list=rumors'],
        ['pipvision', 'PipVision captures', '/?section=roleplay&tab=pipvision'],
        ['songs', 'Songs sung', '/?section=roleplay&tab=bardsongs'],
    ];

    const renderChronicleTiles = () => {
        const container = root.querySelector('[data-chronicle]');
        if (!container) return;
        for (const old of container.querySelectorAll('.hd-chronicle-tile')) old.remove();
        const always = new Set(['days', 'npcs', 'lines']);
        const visible = CHRONICLE_TILES.filter(([key]) => Object.hasOwn(counts, key) && (counts[key] > 0 || always.has(key)));
        if (!visible.length) return;
        container.insertAdjacentHTML('beforeend', visible.map(([key, label, href]) =>
            `<a class="hd-chronicle-tile" href="${escape(uiBase + href)}">`
            + `<span class="hd-chronicle-value">${escape(counts[key].toLocaleString())}</span>`
            + `<span class="hd-chronicle-label">${escape(label)}</span></a>`).join(''));
    };

    let summaryDetail = null;
    const summaryReady = new Promise(resolve => {
        root.addEventListener('synthhome:summary', event => {
            summaryDetail = event.detail || null;
            resolve(summaryDetail);
        }, {once: true});
        window.setTimeout(() => resolve(summaryDetail), 12000);
    });

    root.addEventListener('synthhome:playthrough', async event => {
        if (controller.signal.aborted) return;
        const summary = await summaryReady;
        if (controller.signal.aborted) return;
        const rawScope = event.detail?.scope || summary?.active_playthrough_id || null;
        const runtimeScope = typeof rawScope === 'string' && rawScope.trim() !== '' && rawScope !== 'current'
            ? rawScope.trim()
            : null;

        showBoard(runtimeScope || 'current').catch(ignore);
        showTale().catch(ignore);
        showNpcDiary().catch(ignore);
        showCommonwealthState(runtimeScope).catch(ignore);

        if (summary) {
            const c = summary.chronicle || {};
            for (const key of ['days', 'npcs', 'lines', 'player_words', 'memories', 'player_diary', 'readables', 'deaths']) {
                counted(key, c[key]);
            }
            showPlayerDiary(summary.latest_player_diary);
        }

        const cardPromises = [
            showRumors(runtimeScope).catch(ignore),
            showPipVision().catch(ignore),
            showSong(runtimeScope).catch(ignore),
        ];

        Promise.allSettled(cardPromises).then(() => {
            if (!controller.signal.aborted) renderChronicleTiles();
        });
    }, {once: true});
})();
