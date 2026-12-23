/**
 * World Knowledge > Dynamic Knowledge (templates/worldknowledge-play.twig), laid out as CHIM 4's Dynamic Oghma.
 *
 * Calls:
 * - GET  /api/v1/edit/worldknowledge/rumor/status
 * - GET  /api/v1/edit/worldknowledge/rumor?view=rumors|learned&...
 * - POST /api/v1/edit/worldknowledge/rumor                      (Add Rumor: where, type, text, lifetime_days, severity)
 * - POST /api/v1/edit/worldknowledge/rumor/{id}/extend          ({days, playthrough, load_key, source_table})
 * - POST /api/v1/edit/worldknowledge/rumor/{id}/suppress|restore ({playthrough, load_key, revision, source_table})
 * - POST /api/v1/edit/worldknowledge-updates/{update_id}/suppress|restore (for Learned rows)
 * - GET  /api/v1/edit/config + /config/_schema + PATCH /api/v1/edit/config/{key} (the WORLDKNOWLEDGE_* settings)
 */
SynthUi.page('worldknowledge-gameplay', ctx => {
    'use strict';

    const {root, h, api, status, toast, signal, url} = ctx;
    const {filterRow, countBar, pager, tags, badge, words, playerText, empty, number} = WkList;
    const GAME_DAY = 10000000;
    const PAGE_SIZE = 50;
    const EXTEND_DAYS = 7;
    const $ = selector => root.querySelector(selector);

    const summaryHost = $('[data-gp-summary]');
    const addForm = $('[data-gp-add-form]');
    const addSubmit = $('[data-gp-add-submit]');
    const addStatus = $('[data-gp-add-status]');
    const otherPlace = $('[data-gp-other-place]');
    const settingsHost = $('[data-gp-settings]');
    const listTitle = $('[data-gp-list-title]');
    const viewButtons = [...root.querySelectorAll('[data-gp-view]')];
    const stateTiles = $('[data-gp-states]');
    const chipHost = $('[data-gp-chips]');
    const search = $('[data-gp-search]');
    const listStatus = $('[data-gp-list-status]');
    const listHost = $('[data-gp-list]');
    const pagerHost = $('[data-gp-pager]');

    const PLACES = {
        commonwealth: 'Commonwealth', diamond_city: 'Diamond City', goodneighbor: 'Goodneighbor', sanctuary: 'Sanctuary', concord: 'Concord',
        cambridge: 'Cambridge', bunker_hill: 'Bunker Hill', boston: 'Boston', castle: 'The Castle', quincy: 'Quincy', glowing_sea: 'Glowing Sea',
        vault_81: 'Vault 81', covenant: 'Covenant', far_harbor: 'Far Harbor', nuka_world: 'Nuka-World',
    };
    const STATES = {live: 'Live', pending: 'Pending', lore: 'Lore', suppressed: 'Suppressed', expired: 'Expired'};
    const SEVERITIES = {minor: 'Minor', notable: 'Notable', major: 'Major', legendary: 'Legendary'};
    const KINDS = {knows: 'Who Knows Whom', fact: 'Facts', spread: 'Rumors Spread'};
    const KIND_BADGES = {knows: 'Knows', fact: 'Fact', spread: 'Rumor'};
    const LEARNED_STATES = {active: 'Active', pending: 'Pending', suppressed: 'Suppressed'};
    const JUDGE = {pending: 'Waiting', score: 'By score', spread: 'Spread', none: 'Not news', unsure: 'Unsure', lore: 'Lore'};
    const RULES = {
        talk: 'Talked together', party: 'Travelled together', relationship: 'Strong relationship', heard_of: 'Heard of in a line', death: 'Death',
        crime: 'Witnessed crime', spread: 'Rumor spread', lore_heard: 'Heard about in a line', book: 'Heard a book read', follower: 'Party change',
        found: 'Place found', fight: 'Background Life fight', letter: 'Background Life letter', manual_rumor: 'Written by hand',
        manual_fact: 'Written by hand', renew: 'Repeated', group_deaths: 'Grouped deaths', legendary_kill: 'Legendary creature killed',
        stronger_kill: 'Far stronger foe killed', cleared: 'Location cleared', feat: 'Combat feat', downed: 'Badly hurt',
        resurrected: 'Back on their feet', leader_change: 'New leader', settlement_side: 'Territory changed sides', scanner: 'Daily scanner',
    };
    // How a basic "knows" entry reads for each reason; meeting is the default.
    const KNOWS_VERBS = {heard_of: 'has heard of', lore_heard: 'has heard about', book: 'has read about', letter: 'has exchanged letters with', fight: 'has fought'};
    const STEPS = {
        witnesses: 'Witnesses', witness: 'Witnesses', region: 'Local area', faction: 'Factions', neighbours: 'Neighbours', neighbour: 'Neighbours',
        common: 'All of the Commonwealth', commonwealth: 'All of the Commonwealth',
    };
    const REACHES = {witnesses: 'Witnesses', region: 'Local area', neighbours: 'Neighbouring areas', commonwealth: 'All of the Commonwealth'};

    // Settings, grouped and named as CHIM's Settings card; a WORLDKNOWLEDGE key not listed still shows under Other.
    const SETTING_GROUPS = [
        ['Switches', {GAMEPLAY: 'Dynamic Knowledge', GAMEPLAY_SHADOW: 'Shadow mode (record only)', UPDATES_ENABLED: 'World State updates',
            UPDATES_SHADOW: 'World State shadow mode', INFINIUM: 'World Knowledge'}],
        ['Who Knows Whom', {GAMEPLAY_KNOWS_ENABLED: 'Who knows whom', GAMEPLAY_KNOWS_TALK_DAYS: 'Talk days to know well',
            GAMEPLAY_KNOWS_PARTY_DAYS: 'Party days to know well', GAMEPLAY_KNOWS_RELATIONSHIP_AFFINITY: 'Relationship affinity (±)',
            GAMEPLAY_KNOWS_BGL_COUNTS: 'Background Life talks count', GAMEPLAY_KNOWS_MAX_NAMES: 'Names per article level'}],
        ['Facts', {GAMEPLAY_FACTS_DEATHS: 'Deaths', GAMEPLAY_FACTS_MURDER: 'Murder', GAMEPLAY_FACTS_ASSAULT: 'Assault', GAMEPLAY_FACTS_THEFT: 'Theft',
            GAMEPLAY_FACTS_PICKPOCKET: 'Pickpocketing', GAMEPLAY_FACTS_PLACE_ARTICLES: 'Also on the place article', GAMEPLAY_FACTS_MAX_PER_DAY: 'Facts per article per day'}],
        ['Rumors', {RUMORS_ENABLED: 'Rumors spread', RUMORS_REGION_DAYS: 'Days to the local area', RUMORS_FACTION_DAYS: 'Days to the factions',
            RUMORS_NEIGHBOUR_DAYS: 'Big news: days to neighbours', RUMORS_COMMON_DAYS: 'Big news: days to all of the Commonwealth',
            RUMORS_IN_PROMPT: 'Rumors in dialogue', RUMORS_MAX_AGE_DAYS: 'Oldest rumor told (days)', RUMOR_JUDGE: 'Decisions model judges rumors'}],
        ['Rumor Severity', {RUMOR_LIFETIME_MINOR: 'Minor: days told', RUMORS_REACH_MINOR: 'Minor: reach', RUMOR_LIFETIME_NOTABLE: 'Notable: days told',
            RUMORS_REACH_NOTABLE: 'Notable: reach', RUMOR_LIFETIME_MAJOR: 'Major: days told', RUMORS_REACH_MAJOR: 'Major: reach',
            RUMOR_LIFETIME_LEGENDARY: 'Legendary: days told', RUMORS_REACH_LEGENDARY: 'Legendary: reach', RUMORS_LEGENDARY_LORE: 'Legendary becomes lore',
            RUMOR_RETIRE_AFTER_DAYS: 'Delete ended rumors after (days)'}],
        ['Group Deaths & Daily Scanner', {GROUP_DEATHS_WINDOW_HOURS: 'Group window (hours)', GROUP_DEATHS_MIN: 'Deaths in a group', RUMOR_SCANNER: 'Daily scanner',
            RUMOR_SCAN_MAX_CHARS: 'Scanner log (characters)', RUMOR_SCAN_MAX_PER_DAY: 'Scanner rumors per day'}],
        ['Advanced: Rumor Scores', {RUMORS_THRESHOLD_NOTABLE: 'Lowest notable score', RUMORS_THRESHOLD_MAJOR: 'Lowest major score',
            RUMORS_THRESHOLD_LEGENDARY: 'Lowest legendary score', RUMORS_POINTS_DEATH: 'Death', RUMORS_POINTS_MURDER: 'Murder by you',
            RUMORS_POINTS_CRIME: 'Theft or pickpocketing', RUMORS_POINTS_ASSAULT: 'Assault', RUMORS_POINTS_FIGHT: 'Background Life fight',
            RUMORS_POINTS_FOLLOWER: 'Companion', RUMORS_POINTS_FAMOUS: 'Famous person', RUMORS_POINTS_PROFILED: 'Registered NPC',
            RUMORS_POINTS_SETTLEMENT: 'In a settlement or city', RUMORS_POINTS_WITNESSED: 'Witnessed', RUMORS_POINTS_CROWD: 'Seen by a crowd',
            RUMORS_CROWD_SIZE: 'Crowd (witnesses)', RUMORS_POINTS_BOUNTY: 'Bounty', RUMORS_POINTS_BIG_BOUNTY: 'Big bounty', RUMORS_BOUNTY: 'Bounty (caps)',
            RUMORS_BIG_BOUNTY: 'Big bounty (caps)', RUMORS_POINTS_EXTRA_DEATH: 'Extra death in a group', RUMORS_POINTS_LEGENDARY_KILL: 'Legendary creature killed',
            RUMORS_POINTS_STRONGER_KILL: 'Stronger foe killed', RUMORS_POINTS_CLEARED: 'Location cleared', RUMORS_POINTS_FEAT: 'Combat feat',
            RUMORS_POINTS_GROUP: 'Group deaths', RUMORS_POINTS_DOWNED: 'Badly hurt', RUMORS_POINTS_PARTY: 'Party change', RUMORS_POINTS_RUMOR: 'Scanned rumor',
            RUMORS_POINTS_LEADER_CHANGE: 'New leader', RUMORS_POINTS_SETTLEMENT_SIDE: 'Territory changes sides'}],
        ['Lore, Books & Places', {GAMEPLAY_LORE_ENABLED: 'Learn places and lore from lines', GAMEPLAY_LORE_PER_LINE: 'Topics learned per line',
            GAMEPLAY_BOOKS_ENABLED: 'Companions learn from books', GAMEPLAY_BOOKS_TOPICS_PER_BOOK: 'Topics per book',
            GAMEPLAY_PLACES_DISCOVERED: 'Places you find', GAMEPLAY_FOLLOWERS_ENABLED: 'Companions joining or leaving'}],
        ['Background Life', {GAMEPLAY_BGL_ENABLED: 'Fights and letters count as meeting', GAMEPLAY_BGL_FACTS: 'Fight facts', GAMEPLAY_BGL_LETTERS: 'Letter facts'}],
        ['Per NPC & Worker', {GAMEPLAY_NPC_LEARNS: 'NPCs learn from play', GAMEPLAY_NPC_TRACKED: 'Others learn about NPCs', GAMEPLAY_WORKER_BATCH: 'Events per worker batch'}],
        ['Other', {WORLDKNOWLEDGE: 'Default knowledge classes', RESULT_LIMIT: 'Articles per prompt', AMOUNT: 'Topics per turn', EXTRACTOR_FALLBACK: 'Extractor fallback',
            EXTRACTOR_TIMEOUT_MS: 'Extractor timeout (ms)', CUSTOM: 'Custom topic extractor (legacy)'}],
    ];

    let viewMode = root.dataset.list === 'rumors' ? 'rumors' : 'learned';
    let offset = 0;
    let filters = {};
    let nowGamets = null;
    let scope = {playthrough_id: null, load_key: null};

    const resetFilters = values => {
        filters = {status: viewMode === 'rumors' ? 'live,pending' : '', kind: '', severity: '', ...values};
        search.reset();
        offset = 0;
    };
    // A knowledge tag as people read it: a known place by its name, "piper_wright" as "Piper Wright".
    const tagName = tag => PLACES[tag] || (tag === 'common' || tag === 'everywhere' ? 'Everyone' : words(tag));
    const tagList = value => (Array.isArray(value) ? value : String(value ?? '').split(',')).map(tag => String(tag).trim()).filter(Boolean);
    const dayOf = gamets => Math.floor(Number(gamets) / GAME_DAY);
    const dayText = gamets => `day ${number(dayOf(gamets))}`;
    const muted = text => h('td', {class: 'wk-none', text});

    // How long before the save's newest event something happened, in game days.
    const whenCell = gamets => {
        const days = nowGamets === null ? null : dayOf(nowGamets) - dayOf(gamets);
        let text = `Day ${number(dayOf(gamets))}`;
        if (days !== null) text = days <= 0 ? 'Today' : (days === 1 ? 'Yesterday' : `${number(days)} days ago`);
        return h('td', {title: `Game day ${number(dayOf(gamets))}`, text});
    };
    // When a rumor stops being told; a legendary one then stays in its articles as lore.
    const expiresCell = (until, legendaryLore) => {
        if (!Number.isSafeInteger(until)) return muted('—');
        const days = nowGamets === null ? null : Math.ceil((until - nowGamets) / GAME_DAY);
        let text = `Day ${number(dayOf(until))}`;
        if (days !== null) text = days <= 0 ? 'Expired' : (days === 1 ? 'in 1 day' : `in ${number(days)} days`);
        if (legendaryLore) text = days !== null && days <= 0 ? 'Lore (for good)' : `News ${text}, then lore`;
        return h('td', {title: `Told as news until game day ${number(dayOf(until))}`, text});
    };
    const severityCell = (severity, score) => (SEVERITIES[severity]
        ? h('td', {}, badge(SEVERITIES[severity], severity), score === null || score === undefined ? null : h('div', {class: 'wk-gp-sub', text: `score ${score}`}))
        : muted('—'));
    const judgeCell = (judge, confidence) => (judge ? h('td', {}, badge(JUDGE[judge] || words(judge), {score: 'off'}[judge] || judge),
        typeof confidence === 'number' ? h('div', {class: 'wk-gp-sub', text: `${Math.round(confidence * 100)}% sure`}) : null) : muted('—'));
    const sourceName = type => (type === 'manual' ? 'Written by hand' : (RULES[type] || words(type) || 'From play'));

    const guard = (err, node, fallback) => {
        if (err?.name === 'AbortError') return;
        status(node, err?.message || fallback, 'error');
    };

    // Summary strip: state badges, the worker's last and next pass and five counts that open the matching list.
    const showList = (mode, values) => {
        viewMode = mode;
        resetFilters(values);
        renderControls();
        return loadList();
    };
    const tile = (value, label, onClick, current = null) => {
        const node = h('button', {type: 'button', class: 'wk-gp-tile', 'aria-pressed': current === null ? null : String(current)},
            h('span', {class: 'wk-gp-tile-value', text: number(value)}), h('span', {class: 'wk-gp-tile-label', text: label}));
        node.addEventListener('click', onClick);
        return node;
    };
    const loadStatus = async () => {
        try {
            const res = await api.json(url.edit('/worldknowledge/rumor/status'), {signal});
            const save = res.playthrough || {};
            const counts = save.counts || {};
            nowGamets = Number(save.gamets) > 0 ? Number(save.gamets) : null;
            const state = !res.enabled ? ['off', 'Off'] : (res.shadow ? ['shadow', 'Shadow mode'] : ['on', 'Running']);
            const worker = res.worker || {};
            const clock = value => SynthUi.formatLocalTime(value) || value;
            const last = (worker.last_run ? `Last checked ${clock(worker.last_run)}` : 'Waiting for the first check')
                + (worker.next_run_at ? ` · next ${clock(worker.next_run_at)}` : '') + (worker.failed ? ` · ${number(worker.failed)} failed` : '');
            const days = Number(counts.contact_days || 0);
            const pill = (tone, text) => h('span', {class: `wk-gp-pill is-${tone}`, text});
            summaryHost.replaceChildren(
                h('div', {class: 'wk-gp-state'},
                    pill(state[0], state[1]),
                    pill(res.reaches_prompts ? 'on' : 'off', res.reaches_prompts ? 'Used in NPC prompts' : 'Not used in prompts'),
                    h('span', {class: 'wk-gp-worker', title: save.playthrough_id ? `Save: ${save.playthrough_id}` : null, text: save.playthrough_id
                        ? `${last}${days ? ` · ${number(days)} contact ${days === 1 ? 'day' : 'days'} tracked` : ''}`
                        : 'No save is active. Load a save in the game first.'})),
                h('div', {class: 'wk-gp-tiles'},
                    tile(counts.knows, 'Names Known', () => showList('learned', {kind: 'knows'})),
                    tile(counts.active_facts, 'Facts', () => showList('learned', {kind: 'fact'})),
                    tile(counts.rumors_spread, 'Rumors Spread', () => showList('learned', {kind: 'spread'})),
                    tile(counts.live_rumors, 'Live Rumors', () => showList('rumors', {status: 'live'})),
                    tile(counts.suppressed_rumors, 'Suppressed', () => showList('rumors', {status: 'suppressed'}))));
        } catch (err) {
            if (err?.name === 'AbortError') return;
            summaryHost.replaceChildren(h('p', {role: 'alert', text: err?.message || 'Dynamic Knowledge could not be loaded.'}));
        }
    };

    // Title, list switch, filter chips and search row for the current list.
    function renderControls() {
        const rumors = viewMode === 'rumors';
        listTitle.textContent = rumors ? 'Rumors' : 'Learned This Save';
        viewButtons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.gpView === viewMode)));
        stateTiles.hidden = !rumors;
        search.classList.toggle('is-wide', rumors);
        search.querySelectorAll('[data-gp-rumors-only]').forEach(select => { select.hidden = !rumors; });
        search.elements.q.placeholder = rumors ? 'Search rumors, articles or names...' : 'Search articles, names or text...';
        const row = (label, key, options) => filterRow({label, options, value: filters[key], onPick: value => {
            filters[key] = value;
            offset = 0;
            renderControls();
            loadList();
        }});
        chipHost.replaceChildren(...(rumors ? [
            row('Status', 'status', [['live,pending', 'Live & Pending'], ...Object.entries(STATES), ['', 'All']]),
            row('Severity', 'severity', [['', 'All'], ...Object.entries(SEVERITIES)]),
        ] : [
            row('Kind', 'kind', [['', 'All'], ...Object.entries(KINDS)]),
            row('Status', 'status', [['', 'All'], ...Object.entries(LEARNED_STATES)]),
        ]));
        const address = new URL(window.location.href);
        address.searchParams.set('view', 'gameplay');
        address.searchParams.set('list', viewMode);
        window.history.replaceState(window.history.state, '', address);
    }

    // One write from a list row: the button waits, a stale save or revision reloads both parts, and the list refreshes.
    const act = async (button, path, body, message) => {
        button.disabled = true;
        try {
            await api.json(url.edit(path), {method: 'POST', body, purpose: api.EDIT, signal});
            toast(message);
            await Promise.all([loadStatus(), loadList()]);
        } catch (err) {
            button.disabled = false;
            if (err?.code === 'load_changed' || err?.code === 'rumor_changed') await Promise.all([loadStatus(), loadList()]);
            guard(err, listStatus, 'The change was not saved.');
        }
    };
    const scopeOf = item => ({
        playthrough: item.playthrough_id || scope.playthrough_id,
        load_key: item.load_key || scope.load_key,
        source_table: item.source_table || 'update',
    });
    const actionButton = (text, label, onClick) => {
        const button = h('button', {type: 'button', text, 'aria-label': label});
        button.addEventListener('click', () => onClick(button));
        return button;
    };

    // Reach so far: each step with its game day, then the next step due (its day, or after the verdict).
    const reachCell = item => {
        const line = (text, when, due) => h('div', {class: `wk-gp-reach${due ? ' is-due' : ''}`}, h('span', {text}), h('span', {text: when}));
        const steps = (Array.isArray(item.reach) ? item.reach : []).filter(step => step.reached)
            .map(step => line(STEPS[step.step] || words(step.step), Number.isSafeInteger(step.gamets) ? dayText(step.gamets) : ''));
        const next = item.next;
        return h('td', {}, steps.length ? steps : h('div', {class: 'wk-none', text: 'nobody yet'}),
            next ? line(`Next: ${(STEPS[next.step] || words(next.step)).replace(/^[A-Z](?=[a-z])/, letter => letter.toLowerCase())}`,
                Number.isSafeInteger(next.due_gamets) ? dayText(next.due_gamets) : 'after the verdict', true) : null);
    };
    // Who knows: the named witnesses (four, then a count) and the places and factions the rumor reached.
    const whoCell = item => {
        const names = tagList(item.witnesses).map(tagName);
        const places = (Array.isArray(item.reach) ? item.reach : []).filter(step => step.reached && !/^witness/.test(step.step)).flatMap(step => tagList(step.tags));
        return h('td', {},
            names.length ? h('div', {title: names.join(', '), text: names.slice(0, 4).join(', ') + (names.length > 4 ? ` +${names.length - 4} more` : '')}) : null,
            places.length ? tags([...new Set(places)].map(tagName)) : null,
            !names.length && !places.length ? h('div', {class: 'wk-none', text: 'nobody yet'}) : null);
    };
    const rumorRow = item => {
        const off = item.state === 'suppressed';
        const label = String(item.text || '').replaceAll('{{player}}', 'the Sole Survivor').slice(0, 60);
        const detail = item.by_hand ? [item.rumor_type, item.where === 'everywhere' ? 'everywhere' : (item.where ? tagName(item.where) : '')].filter(Boolean) : [];
        if (item.renewals > 0) detail.push(`renewed ${item.renewals}×`);
        const renewals = (Array.isArray(item.renewal_history) ? item.renewal_history : []).filter(entry => entry.gamets).map(entry => dayText(entry.gamets));
        return h('tr', {class: off || item.state === 'expired' ? 'is-off' : null, 'data-happening-id': item.id},
            h('td', {}, h('div', {}, playerText(item.text)), h('div', {class: 'wk-gp-articles', title: 'Filed under'}, tags((item.topics || []).map(tagName), ''))),
            h('td', {}, h('div', {text: sourceName(item.by_hand ? 'manual' : item.rumor_type)}),
                detail.length ? h('div', {class: 'wk-gp-sub', title: renewals.length ? `Renewed: ${renewals.join(', ')}` : null, text: detail.join(' · ')}) : null),
            severityCell(item.severity, item.score),
            judgeCell(item.judge, item.judge_confidence),
            h('td', {}, badge(STATES[item.state] || words(item.state), item.state)),
            reachCell(item),
            whoCell(item),
            whenCell(item.gamets),
            expiresCell(item.expires_gamets, item.state === 'lore'),
            h('td', {}, h('div', {class: 'wk-row-actions'},
                actionButton(off ? 'Restore' : 'Suppress', `${off ? 'Restore' : 'Suppress'} the rumor "${label}"`, button => act(button,
                    `/worldknowledge/rumor/${item.id}/${off ? 'restore' : 'suppress'}`, {...scopeOf(item), revision: item.revision}, off ? 'Rumor restored.' : 'Rumor suppressed.')),
                item.state === 'live' ? actionButton(`+${EXTEND_DAYS} days`, `Tell the rumor "${label}" for ${EXTEND_DAYS} more game days`, button => act(button,
                    `/worldknowledge/rumor/${item.id}/extend`, {...scopeOf(item), days: EXTEND_DAYS}, `Rumor told for ${EXTEND_DAYS} more game days.`)) : null)));
    };

    // What was learned, as a sentence: "Piper Wright knows Nick Valentine well", or the fact itself.
    const learnedCell = (item, rule) => {
        if (item.gameplay_kind === 'spread') {
            return h('td', {}, `The rumor about ${tagName(item.topic)} reached `, h('strong', {text: tagList(item.audience_tags).map(tagName).join(', ')}));
        }
        if (item.gameplay_kind !== 'knows') return h('td', {}, playerText(item.basic_text || item.advanced_text));
        const reader = h('strong', {text: tagList(item.advanced_tags || item.basic_tags).map(tagName).join(', ')});
        return h('td', {}, reader, tagList(item.advanced_tags).length ? ` knows ${tagName(item.topic)} well` : ` ${KNOWS_VERBS[rule] || 'has met'} ${tagName(item.topic)}`);
    };
    const learnedRow = item => {
        const off = item.status === 'suppressed';
        const why = item.provenance && typeof item.provenance === 'object' ? item.provenance : {};
        const rule = String(why.rule || (item.gameplay_kind === 'spread' ? 'spread' : ''));
        const known = tagList(item.audience_tags || item.advanced_tags || item.basic_tags).map(tagName);
        const detail = [Number(why.days) > 0 ? `${why.days} game ${Number(why.days) === 1 ? 'day' : 'days'}` : '', why.crime ? words(why.crime) : '', why.rumor_type || '',
            why.step ? `to ${(STEPS[why.step] || words(why.step)).replace(/^[A-Z](?=[a-z])/, letter => letter.toLowerCase())}` : ''].filter(Boolean);
        return h('tr', {class: off ? 'is-off' : null},
            h('td', {}, h('div', {class: 'wk-gp-article', text: tagName(item.topic || '')}), h('div', {class: 'wk-gp-topic', text: item.topic || ''}),
                h('div', {class: 'wk-gp-badges'}, badge(KIND_BADGES[item.gameplay_kind] || 'Fact', item.gameplay_kind === 'spread' ? 'on' : item.gameplay_kind),
                    item.source === 'manual' || why.by_hand ? badge('By hand', 'on') : null, off ? badge('Suppressed', 'off') : null,
                    item.status === 'pending' ? h('span', {title: 'Nobody has heard it yet; it waits for the rumor judge'}, badge('Pending', 'pending')) : null)),
            learnedCell(item, rule),
            h('td', {}, known.length ? tags(known) : h('span', {class: 'wk-none', text: 'no named witnesses'})),
            h('td', {}, h('div', {text: RULES[rule] || words(rule) || '—'}), detail.length ? h('div', {class: 'wk-gp-sub', text: detail.join(' · ')}) : null),
            severityCell(why.severity, why.score),
            judgeCell(why.judge),
            whenCell(item.gamets),
            expiresCell(item.expires_gamets, false),
            h('td', {}, h('div', {class: 'wk-row-actions'},
                actionButton(off ? 'Restore' : 'Suppress', `${off ? 'Restore' : 'Suppress'} the entry on ${item.topic}`, button => act(button,
                    `/worldknowledge-updates/${item.update_id}/${off ? 'restore' : 'suppress'}`, {}, off ? 'Entry restored.' : 'Entry suppressed.')))));
    };

    const emptyList = (hasSave, filtered) => {
        const rumors = viewMode === 'rumors';
        if (!hasSave) return empty('No save is active.', h('p', {text: 'Load a save in the game and this list fills in as you play.'}));
        if (filtered) {
            const clear = h('button', {type: 'button', text: rumors ? 'Show every rumor' : 'Clear search and filters'});
            clear.addEventListener('click', () => showList(viewMode, {status: ''}));
            return empty(rumors ? 'No rumors match.' : 'No entries match.', clear);
        }
        if (rumors) return empty('No rumors yet.', h('p', {text: 'Deaths, witnessed crimes, fights and other news become rumors here within a minute; the daily scanner adds more.'}));
        return empty('Nothing learned from play yet.',
            h('p', {text: 'Entries appear here within a minute of these happening in game:'}),
            h('ul', {},
                h('li', {text: 'Two named NPCs talk to each other, or travel together in your party.'}),
                h('li', {text: 'Someone names an NPC in a line, such as "Have you seen Piper?"'}),
                h('li', {text: 'A named NPC dies, or someone sees you steal, pickpocket or attack.'}),
                h('li', {text: 'A game day passes after a fact: the rumor spreads.'})));
    };

    const COLUMNS = {
        learned: ['Article', 'Learned', 'Known To', 'Why', 'Severity', 'Judge', 'When', 'Expires', 'Actions'],
        rumors: ['Rumor', 'Source', 'Severity', 'Judge', 'Status', 'Reach so far', 'Who knows', 'When', 'Expires', 'Actions'],
    };
    let request = 0;
    async function loadList() {
        const mine = ++request;
        const mode = viewMode;
        const rumors = mode === 'rumors';
        const field = name => search.elements[name].value.trim();
        const query = {
            view: mode, q: field('q'), status: filters.status, limit: PAGE_SIZE, offset,
            source: rumors ? field('source') : '', region: rumors ? field('region') : '',
            severity: rumors ? filters.severity : '', kind: rumors ? '' : filters.kind,
        };
        status(listStatus, rumors ? 'Loading rumors…' : 'Loading what was learned…');
        try {
            const res = await api.json(url.edit('/worldknowledge/rumor') + '?' + SynthUi.url.query(query), {signal});
            if (mine !== request) return;
            const items = Array.isArray(res.items) ? res.items : [];
            const total = Number(res.total || 0);
            // A page emptied by an action steps back to the previous page.
            if (!items.length && offset > 0) {
                offset = Math.max(0, offset - PAGE_SIZE);
                await loadList();
                return;
            }
            status(listStatus, '');
            if (rumors) {
                scope = {playthrough_id: res.playthrough_id || null, load_key: res.load_key || null};
                nowGamets = Number(res.gamets) > 0 ? Number(res.gamets) : nowGamets;
                stateTiles.replaceChildren(...Object.entries(STATES).map(([state, text]) => tile(res.summary?.[state], text,
                    () => showList('rumors', {status: state}), filters.status === state)));
                const today = Object.entries(res.summary?.today || {}).sort((a, b) => b[1] - a[1]);
                stateTiles.append(h('p', {class: 'wk-gp-today', text: today.length
                    ? `Made today: ${today.map(([source, count]) => `${sourceName(source)} ${number(count)}`).join(' · ')}` : 'No rumors made today.'}));
            }
            const filtered = rumors ? Number(res.summary?.total || 0) > 0 : Boolean(query.q || query.status || query.kind);
            listHost.replaceChildren(...(items.length ? [
                countBar({offset, shown: items.length, total, size: PAGE_SIZE, noun: rumors ? (total === 1 ? 'rumor' : 'rumors') : (total === 1 ? 'entry' : 'entries')}),
                h('div', {class: 'wk-pane', tabindex: '0', role: 'region', 'aria-label': rumors ? 'Rumors' : 'Learned entries'},
                    h('table', {class: `synth-table wk-gp-table is-${mode}`},
                        h('thead', {}, h('tr', {}, COLUMNS[mode].map(text => h('th', {scope: 'col', text})))),
                        h('tbody', {}, items.map(rumors ? rumorRow : learnedRow)))),
            ] : [emptyList(Boolean(res.playthrough_id), filtered)]));
            pagerHost.replaceChildren(...(items.length ? pager({offset, total, size: PAGE_SIZE, onGo: value => { offset = value; loadList(); }}) : []));
        } catch (err) {
            if (mine === request) guard(err, listStatus, 'The list could not be loaded.');
        }
    }

    // Add Rumor: the chosen place (or a typed place tag), then the Rumors list shows it.
    const placeOptions = () => Object.entries(PLACES).map(([value, text]) => h('option', {value, text}));
    $('[data-gp-places]').append(h('option', {value: 'everywhere', text: 'Everywhere'}), ...placeOptions(), h('option', {value: '', text: 'Other place…'}));
    search.elements.region.append(h('option', {value: '', text: 'Any place'}), ...placeOptions());
    addForm.elements.where.addEventListener('change', () => {
        otherPlace.hidden = addForm.elements.where.value !== '';
        addForm.elements.where_other.required = !otherPlace.hidden;
    });
    addForm.addEventListener('submit', async event => {
        event.preventDefault();
        const f = addForm.elements;
        const body = {
            where: f.where.value || f.where_other.value.trim(),
            type: f.type.value.trim(),
            text: f.text.value.trim(),
            lifetime_days: Number.parseInt(f.lifetime_days.value, 10),
            severity: f.severity.value,
        };
        if (scope.playthrough_id) body.playthrough = scope.playthrough_id;
        if (scope.load_key) body.load_key = scope.load_key;
        addSubmit.disabled = true;
        status(addStatus, 'Adding…');
        try {
            await api.json(url.edit('/worldknowledge/rumor'), {method: 'POST', body, purpose: api.EDIT, signal});
            f.text.value = '';
            status(addStatus, 'Rumor added.');
            await Promise.all([loadStatus(), showList('rumors')]);
        } catch (err) {
            guard(err, addStatus, 'The rumor was not added.');
        } finally {
            addSubmit.disabled = false;
        }
    });

    // Settings: label and value lines; a click opens that setting's control in place.
    const settingText = (item, value) => {
        if (typeof value === 'boolean') return value ? 'On' : 'Off';
        return (item.type === 'select' && REACHES[value]) || String(value ?? '') || '—';
    };
    const settingRow = (item, label) => {
        const row = h('div', {class: 'wk-set', 'data-setting-key': item.key});
        const show = () => {
            const changed = JSON.stringify(item.value) !== JSON.stringify(item.default);
            const open = h('button', {type: 'button', class: 'wk-set-line', title: item.description || null},
                h('span', {text: label}),
                h('span', {class: `wk-set-value${changed ? ' is-changed' : ''}`, title: changed ? `Default: ${settingText(item, item.default)}` : null, text: settingText(item, item.value)}));
            open.addEventListener('click', edit);
            row.replaceChildren(open);
            return open;
        };
        const edit = () => {
            const choices = item.type === 'boolean' ? [['true', 'On'], ['false', 'Off']] : (item.options || []).map(value => [String(value), settingText(item, value)]);
            const control = choices.length
                ? h('select', {name: 'value', 'aria-label': label}, choices.map(([value, text]) => h('option', {value, text, selected: String(item.value) === value})))
                : h('input', {name: 'value', 'aria-label': label, type: item.type === 'integer' ? 'number' : 'text', value: String(item.value ?? ''),
                    min: item.min, max: item.max, required: item.type === 'integer'});
            const note = h('p', {class: 'synth-status', role: 'status', text: item.description || ''});
            const cancel = h('button', {type: 'button', text: 'Cancel'});
            const form = h('form', {class: 'wk-set-edit'}, h('strong', {text: label}), h('div', {}, control, h('button', {type: 'submit', class: 'btn-save', text: 'Save'}), cancel), note);
            cancel.addEventListener('click', () => show().focus());
            form.addEventListener('submit', async event => {
                event.preventDefault();
                const raw = control.value;
                const value = item.type === 'boolean' ? raw === 'true' : (item.type === 'integer' ? Number.parseInt(raw, 10) : raw);
                status(note, 'Saving…');
                try {
                    const res = await api.json(url.edit('/config/' + encodeURIComponent(item.key)), {
                        method: 'PATCH', body: {value, expected_revision: item.revision}, purpose: api.EDIT, signal,
                    });
                    item.value = value;
                    if (res.item?.revision) item.revision = res.item.revision;
                    toast(`${label} saved.`);
                    show().focus();
                    loadStatus();
                } catch (err) {
                    guard(err, note, 'The setting was not saved.');
                }
            });
            row.replaceChildren(form);
            control.focus();
        };
        show();
        return row;
    };
    const loadSettings = async () => {
        try {
            const [schema, values] = await Promise.all([
                api.json(url.edit('/config/_schema'), {signal}),
                api.json(url.edit('/config'), {signal}),
            ]);
            const defined = new Map((schema.entity?.settings || []).map(entry => [entry.key, entry]));
            const items = new Map((values.items || []).filter(item => /^WORLDKNOWLEDGE(_|$)/.test(item.key))
                .map(item => [item.key.replace('WORLDKNOWLEDGE_', ''), {...defined.get(item.key), ...item, type: defined.get(item.key)?.type || item.type}]));
            settingsHost.replaceChildren(h('div', {class: 'wk-sets'}, SETTING_GROUPS.map(([title, labels]) => {
                const rows = Object.entries(labels).filter(([key]) => items.has(key));
                const found = rows.map(([key, label]) => settingRow(items.get(key), label));
                rows.forEach(([key]) => items.delete(key));
                if (title === 'Other') found.push(...[...items].map(([key, item]) => settingRow(item, words(key.toLowerCase()))));
                return found.length ? h('div', {}, h('h3', {text: title}), found) : null;
            })));
        } catch (err) {
            if (err?.name === 'AbortError') return;
            settingsHost.replaceChildren(h('p', {role: 'alert', text: err?.message || 'The settings could not be loaded.'}));
        }
    };

    viewButtons.forEach(button => button.addEventListener('click', () => showList(button.dataset.gpView)));
    search.addEventListener('submit', event => { event.preventDefault(); offset = 0; loadList(); });
    search.addEventListener('change', event => { if (event.target.matches('select')) { offset = 0; loadList(); } });
    $('[data-gp-refresh]').addEventListener('click', () => { loadStatus(); loadList(); });

    resetFilters();
    renderControls();
    loadStatus().then(loadList);
    loadSettings();
});
