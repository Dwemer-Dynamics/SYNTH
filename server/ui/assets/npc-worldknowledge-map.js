/**
 * Interactive, keyboard-accessible SVG spider-web World Knowledge Map for the NPC editor.
 * Reads full-catalog knowledge from GET /api/v1/edit/npc/{id}/worldknowledge-map
 * (?common=1 to include common/unrestricted articles, ?topic=<slug> for exact reader preview).
 *
 * Mount via window.SynthNpcKnowledgeMap.mount(host, {npcId, npcName, portraitUrl, apiBase, onClose}).
 */
(() => {
    'use strict';

    const TAU = Math.PI * 2;
    const SVG_NS = 'http://www.w3.org/2000/svg';
    const CLOSED_FAN = 10;
    const SQUEEZED_FAN = 3;
    const HIT_R = 14;
    const SEARCH_DELAY_MS = 100;

    const KIND_LABELS = {
        play: 'Learned In Play',
        name: 'Knows Personally',
        region: 'Region / Era',
        faction: 'Faction',
        tag: 'Tag / Role',
        knowall: 'Knows All',
        common: 'Common Knowledge',
    };

    const CATEGORY_LABELS = {
        person: 'People',
        people: 'People',
        npcs: 'People',
        faction: 'Factions',
        factions: 'Factions',
        location: 'Locations',
        locations: 'Locations',
        settlement: 'Settlements',
        lore: 'Lore',
        creature: 'Creatures',
        creatures: 'Creatures',
        item: 'Items & Tech',
        technology: 'Technology',
        quest: 'Quests & Events',
        '': 'General',
    };

    const SOURCE_LABELS = {
        factory: 'Stock',
        'factory+custom': 'Stock + Custom',
        custom: 'Custom',
        'factory+dynamic': 'Stock + Dynamic',
        'factory+custom+dynamic': 'Stock + Custom + Dynamic',
        'custom+dynamic': 'Custom + Dynamic',
    };

    const el = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') node.className = String(v);
            else if (k === 'text') node.textContent = String(v);
            else node.setAttribute(k, v === true ? '' : String(v));
        }
        for (const child of children) {
            if (child !== null && child !== undefined && child !== false) node.append(child);
        }
        return node;
    };

    const svgEl = (tag, attrs = {}, ...children) => {
        const node = document.createElementNS(SVG_NS, tag);
        for (const [k, v] of Object.entries(attrs)) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'text') node.textContent = String(v);
            else node.setAttribute(k, typeof v === 'number' ? String(Math.round(v * 10) / 10) : String(v));
        }
        for (const child of children) {
            if (child !== null && child !== undefined && child !== false) node.append(child);
        }
        return node;
    };

    const formatTitle = slug => String(slug || '')
        .split('_')
        .filter(Boolean)
        .map(w => w.charAt(0).toUpperCase() + w.slice(1))
        .join(' ');

    const formatCategory = cat => {
        const key = String(cat || '').toLowerCase().trim();
        return key in CATEGORY_LABELS ? CATEGORY_LABELS[key] : formatTitle(key);
    };

    const formatSource = src => SOURCE_LABELS[src] || String(src || 'Stock');

    const initialsOf = name => String(name || '?')
        .trim()
        .split(/[\s-]+/)
        .filter(Boolean)
        .slice(0, 2)
        .map(w => Array.from(w)[0])
        .join('')
        .toUpperCase() || '?';

    const num = value => Number(value || 0).toLocaleString();

    // Off-screen canvas text width measurement for crisp SVG label clipping.
    let measureCtx = null;
    try {
        measureCtx = document.createElement('canvas').getContext('2d');
    } catch {
        measureCtx = null;
    }
    const widthCache = new Map();
    const textWidth = (text, size, weight = 500) => {
        const key = `${weight}|${size}|${text}`;
        const hit = widthCache.get(key);
        if (hit !== undefined) return hit;
        let w;
        if (measureCtx) {
            measureCtx.font = `${weight} ${size}px system-ui, -apple-system, sans-serif`;
            w = measureCtx.measureText(text).width;
        } else {
            w = String(text).length * size * 0.58;
        }
        widthCache.set(key, w);
        return w;
    };

    const fitText = (text, maxPx, size, weight = 500) => {
        if (textWidth(text, size, weight) <= maxPx) return text;
        let lo = 0;
        let hi = text.length;
        while (lo < hi) {
            const mid = (lo + hi + 1) >> 1;
            if (textWidth(text.slice(0, mid) + '…', size, weight) <= maxPx) lo = mid;
            else hi = mid - 1;
        }
        return text.slice(0, Math.max(1, lo)).trimEnd() + '…';
    };

    function mount(host, options) {
        const npcId = Number(options.npcId);
        const npcName = String(options.npcName || ('NPC ' + npcId));
        const portraitUrl = options.portraitUrl || '';
        const base = String(options.apiBase || '').replace(/\/+$/, '') + '/npc/' + encodeURIComponent(String(npcId)) + '/worldknowledge-map';

        const controller = new AbortController();
        let disposed = false;
        let data = null;
        let commonLoaded = false;
        let openGroupKey = null;
        let focusCategory = null;
        let pageIndex = 0;
        let selectedTopic = null;
        let focusedNodeId = 'centre';
        let loadSeq = 0;
        let articleSeq = 0;
        let drawnSize = '';
        let navOrder = [];
        let navLookup = new Map();
        let searchTimer = 0;

        // Controls
        const search = el('input', {
            type: 'search',
            class: 'wk-map-search',
            placeholder: 'Search topics, categories or reasons…',
            'aria-label': 'Search NPC World Knowledge',
            autocomplete: 'off',
        });
        const commonBox = el('input', {type: 'checkbox', 'data-wk-common': ''});
        const playOnlyBox = el('input', {type: 'checkbox', 'data-wk-play-only': ''});
        const advancedOnlyBox = el('input', {type: 'checkbox', 'data-wk-advanced-only': ''});
        const summary = el('span', {class: 'wk-map-summary', role: 'status'});
        const refreshBtn = el('button', {type: 'button', class: 'btn-sm', 'data-wk-refresh': '', text: 'Refresh'});

        const toolbar = el('div', {class: 'wk-map-tools', title: 'Every World Knowledge article this NPC can read in the active save, grouped by why.'},
            search,
            el('div', {class: 'wk-map-filters'},
                el('label', {class: 'wk-map-toggle'}, commonBox, 'Include Common'),
                el('label', {class: 'wk-map-toggle'}, playOnlyBox, 'Learned In Play'),
                el('label', {class: 'wk-map-toggle'}, advancedOnlyBox, 'Advanced Only')
            ),
            el('div', {class: 'wk-map-meta'}, summary, refreshBtn)
        );

        const noticesList = el('ul', {class: 'wk-map-notices', hidden: true});
        const statusLine = el('p', {class: 'wk-map-status', role: 'status', text: 'Loading World Knowledge map…'});

        // SVG Spider-Web Stage
        const trail = el('nav', {class: 'wk-map-trail', 'aria-label': 'Knowledge map path'});
        const moreHint = el('p', {class: 'wk-map-more', hidden: true});
        const emptyPill = el('p', {class: 'wk-map-void', hidden: true});
        const webSvg = svgEl('svg', {
            class: 'wk-map-web',
            role: 'application',
            'aria-label': `World Knowledge spider web for ${npcName}. Use Tab to enter, arrow keys to move between nodes, Enter or Space to open, Escape to go back.`,
        });
        const legend = el('div', {class: 'wk-map-legend', 'aria-hidden': 'true'},
            el('span', {class: 'wk-map-key kind-play'},
                svgEl('svg', {width: 10, height: 10, viewBox: '0 0 10 10'}, svgEl('circle', {cx: 5, cy: 5, r: 4, class: 'wk-map-key-gain'})),
                'Learned in play'
            ),
            el('span', {class: 'wk-map-key kind-region'},
                svgEl('svg', {width: 10, height: 10, viewBox: '0 0 10 10'}, svgEl('circle', {cx: 5, cy: 5, r: 4, class: 'wk-map-key-kind'})),
                'Region / Era'
            ),
            el('span', {class: 'wk-map-key kind-faction'},
                svgEl('svg', {width: 10, height: 10, viewBox: '0 0 10 10'}, svgEl('circle', {cx: 5, cy: 5, r: 4, class: 'wk-map-key-kind'})),
                'Faction'
            ),
            el('span', {class: 'wk-map-key kind-tag'},
                svgEl('svg', {width: 10, height: 10, viewBox: '0 0 10 10'}, svgEl('circle', {cx: 5, cy: 5, r: 4, class: 'wk-map-key-kind'})),
                'Tag'
            ),
            el('span', {class: 'wk-map-key'},
                svgEl('svg', {width: 10, height: 10, viewBox: '0 0 10 10'}, svgEl('circle', {cx: 5, cy: 5, r: 3.5, class: 'wk-map-key-advanced'})),
                'Advanced tier'
            )
        );
        const stage = el('div', {class: 'wk-map-stage'},
            el('div', {class: 'wk-map-backdrop', 'aria-hidden': 'true'}),
            trail,
            moreHint,
            webSvg,
            emptyPill,
            legend
        );

        // Side reader + synced list
        const reader = el('section', {class: 'wk-map-details', 'aria-label': 'Article reader preview', 'aria-live': 'polite'},
            el('p', {class: 'wk-map-loading', text: 'Select any topic orb or list item to preview the exact knowledge as this NPC reads it.'})
        );
        const listHeading = el('h3', {class: 'wk-map-list-title synth-keep-case'});
        const listEl = el('ul', {class: 'wk-map-list'});
        const side = el('div', {class: 'wk-map-side'}, reader, listHeading, listEl);

        const bodyGrid = el('div', {class: 'wk-map-body'}, stage, side);
        const wrapper = el('div', {class: 'wk-map', 'data-wk-map-root': ''}, toolbar, noticesList, statusLine, bodyGrid);
        host.replaceChildren(wrapper);

        const groupByKey = key => (data?.groups || []).find(g => g.key === key) || null;
        const kindOfGroup = key => groupByKey(key)?.kind || 'tag';

        const filteredState = () => {
            if (!data) return {groups: [], items: []};
            const q = search.value.trim().toLowerCase();
            const playOnly = playOnlyBox.checked;
            const advOnly = advancedOnlyBox.checked;

            const items = (data.items || []).filter(item => {
                if (playOnly && !item.gain && item.group_kind !== 'play') return false;
                if (advOnly && item.access !== 'advanced') return false;
                if (q) {
                    const hay = `${item.topic} ${formatTitle(item.topic)} ${item.category} ${formatCategory(item.category)} ${item.reason || ''} ${item.group || ''}`.toLowerCase();
                    if (!hay.includes(q)) return false;
                }
                return true;
            });

            const itemsByGroup = new Map();
            for (const item of items) {
                if (!itemsByGroup.has(item.group)) itemsByGroup.set(item.group, []);
                itemsByGroup.get(item.group).push(item);
            }

            const groups = [];
            for (const g of (data.groups || [])) {
                const members = itemsByGroup.get(g.key) || [];
                const collapsedCommon = g.kind === 'common' && !commonLoaded;
                if (collapsedCommon) {
                    if (!playOnly && !q && (!advOnly || g.advanced > 0)) {
                        groups.push({...g, collapsed: true, items: [], shownCount: g.count});
                    }
                    continue;
                }
                if (members.length === 0) continue;
                groups.push({
                    ...g,
                    collapsed: false,
                    items: members,
                    shownCount: members.length,
                    gainCount: members.filter(m => m.gain !== null).length,
                    recentCount: members.filter(m => m.gain?.recent).length,
                });
            }
            return {groups, items};
        };

        const announceStatus = text => { statusLine.textContent = text; };

        const renderNotices = () => {
            const list = Array.isArray(data?.notices) ? data.notices : [];
            if (!list.length) {
                noticesList.hidden = true;
                noticesList.replaceChildren();
                return;
            }
            noticesList.hidden = false;
            noticesList.replaceChildren(...list.map(msg => el('li', {text: msg})));
        };

        const renderSummary = () => {
            if (!data) {
                summary.textContent = '';
                return;
            }
            const c = data.counts || {};
            const parts = [
                `${num(c.total)} readable`,
                `${num(c.advanced)} advanced`,
                `${num(c.basic)} basic`,
            ];
            if (c.dynamic > 0) parts.push(`${num(c.dynamic)} learned in play`);
            if (!commonLoaded && c.common > 0) parts.push(`${num(c.common)} common collapsed`);
            summary.textContent = parts.join(' · ');
            summary.title = `Scanned ${num(c.catalog_scanned)} catalog + custom articles`;
        };

        const traceNode = id => {
            webSvg.classList.add('is-tracing');
            for (const n of webSvg.querySelectorAll('.is-lit')) n.classList.remove('is-lit');
            const target = navLookup.get(id);
            if (!target) return;
            const light = sel => {
                for (const node of webSvg.querySelectorAll(sel)) node.classList.add('is-lit');
            };
            light(`[data-id="${CSS.escape(id)}"]`);
            light(`[data-edge="${CSS.escape(id)}"]`);
            if (target.groupKey) {
                const gid = 'g:' + target.groupKey;
                light(`[data-id="${CSS.escape(gid)}"]`);
                light(`[data-edge="${CSS.escape(gid)}"]`);
            }
            for (const row of listEl.querySelectorAll('.wk-map-row')) {
                row.classList.toggle('is-hot', row.dataset.id === id);
            }
        };

        const untrace = () => {
            webSvg.classList.remove('is-tracing');
            for (const n of webSvg.querySelectorAll('.is-lit')) n.classList.remove('is-lit');
            for (const row of listEl.querySelectorAll('.is-hot')) row.classList.remove('is-hot');
        };

        const markSelected = topic => {
            selectedTopic = topic;
            for (const n of wrapper.querySelectorAll('.is-selected')) {
                n.classList.remove('is-selected');
                if (n.hasAttribute('aria-pressed')) n.setAttribute('aria-pressed', 'false');
            }
            if (!topic) return;
            for (const n of wrapper.querySelectorAll(`[data-topic="${CSS.escape(topic)}"]`)) {
                n.classList.add('is-selected');
                if (n.hasAttribute('aria-pressed')) n.setAttribute('aria-pressed', 'true');
            }
        };

        const showArticlePreview = async item => {
            markSelected(item.topic);
            const seq = ++articleSeq;
            const kind = kindOfGroup(item.group);
            const header = el('div', {class: 'wk-map-detail-head'},
                el('h4', {class: 'kind-' + kind, text: formatTitle(item.topic)}),
                el('div', {class: 'wk-map-detail-pills'},
                    el('span', {class: 'synth-pill' + (item.access === 'advanced' ? ' is-ok' : ''), text: item.access === 'advanced' ? 'Advanced' : 'Basic'}),
                    el('span', {class: 'synth-pill', text: formatSource(item.source)}),
                    el('span', {class: 'synth-pill', text: formatCategory(item.category)})
                )
            );
            const why = el('p', {class: 'wk-map-facts' + (item.gain ? ' is-gain' : ''), text: item.reason || (KIND_LABELS[kind] || 'Matched tag')});
            reader.replaceChildren(header, why, el('p', {class: 'wk-map-loading', text: 'Loading reader preview…'}));

            try {
                const resp = await fetch(base + '?topic=' + encodeURIComponent(item.topic), {
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: {Accept: 'application/json'},
                    signal: controller.signal,
                });
                const body = await resp.json().catch(() => null);
                if (disposed || seq !== articleSeq) return;
                if (!resp.ok || !body || body.ok !== true || !body.item) {
                    const msg = typeof body?.error === 'string' ? body.error : 'Could not load reader preview for this article.';
                    reader.replaceChildren(header, why, el('p', {class: 'wk-map-loading', text: msg}));
                    return;
                }
                const detail = body.item;
                const blocks = [
                    header,
                    el('p', {
                        class: 'wk-map-facts' + (detail.gain ? ' is-gain' : ''),
                        text: `Why known: ${detail.reason || item.reason || 'Matched'} · Group: ${detail.group_label || formatTitle(detail.group)}`,
                    }),
                ];
                if (detail.gain) {
                    blocks.push(el('p', {
                        class: 'wk-map-facts is-gain',
                        text: detail.gain.kind === 'knows'
                            ? '✦ Learned in play: personal acquaintance / knowledge unlock'
                            : '✦ Learned in play: witnessed or heard gameplay fact / rumor',
                    }));
                }
                blocks.push(el('div', {class: 'wk-map-content', text: detail.content || '(No text)'}));
                if (Array.isArray(detail.dynamic_appends) && detail.dynamic_appends.length > 0) {
                    const dynList = el('ul', {class: 'wk-map-dyn-list'},
                        ...detail.dynamic_appends.map(a => el('li', {text: a.text}))
                    );
                    blocks.push(el('div', {class: 'wk-map-dyn-box'},
                        el('strong', {text: `Dynamic appends (${detail.dynamic_appends.length})`}),
                        dynList
                    ));
                }
                reader.replaceChildren(...blocks);
            } catch (err) {
                if (err?.name === 'AbortError' || disposed || seq !== articleSeq) return;
                reader.replaceChildren(header, why, el('p', {class: 'wk-map-loading', text: 'Failed to read article preview.'}));
            }
        };

        const setRovingFocus = (nodeId, shouldFocus = false) => {
            const ids = navOrder;
            if (!ids.length) return;
            const resolved = navLookup.has(nodeId) ? nodeId : ids[0];
            focusedNodeId = resolved;
            for (const node of webSvg.querySelectorAll('[tabindex]')) {
                const isTarget = node.getAttribute('data-id') === resolved;
                node.setAttribute('tabindex', isTarget ? '0' : '-1');
                if (isTarget && shouldFocus) {
                    node.focus({preventScroll: true});
                    traceNode(resolved);
                }
            }
        };

        const goBackOneLevel = (focusAfter = true) => {
            if (focusCategory !== null) {
                focusCategory = null;
                pageIndex = 0;
                draw(focusAfter ? ('g:' + openGroupKey) : null);
                return true;
            }
            if (openGroupKey !== null) {
                const prev = 'g:' + openGroupKey;
                openGroupKey = null;
                pageIndex = 0;
                draw(focusAfter ? prev : null);
                return true;
            }
            return false;
        };

        const activateNode = id => {
            const info = navLookup.get(id);
            if (!info) return;
            if (info.type === 'centre') {
                goBackOneLevel(true);
                return;
            }
            if (info.type === 'group') {
                if (info.group.collapsed) {
                    commonBox.checked = true;
                    openGroupKey = info.group.key;
                    focusCategory = null;
                    pageIndex = 0;
                    load(true, 'g:' + info.group.key);
                    return;
                }
                if (openGroupKey === info.group.key && focusCategory === null) {
                    openGroupKey = null;
                    pageIndex = 0;
                } else {
                    openGroupKey = info.group.key;
                    focusCategory = null;
                    pageIndex = 0;
                }
                draw('g:' + info.group.key);
                return;
            }
            if (info.type === 'category') {
                focusCategory = focusCategory === info.category ? null : info.category;
                pageIndex = 0;
                draw('g:' + openGroupKey);
                return;
            }
            if (info.type === 'more') {
                if (info.paging) {
                    pageIndex++;
                    draw('g:' + info.groupKey);
                } else if (info.category !== undefined) {
                    openGroupKey = info.groupKey;
                    focusCategory = info.category;
                    pageIndex = 0;
                    draw('g:' + info.groupKey);
                } else {
                    openGroupKey = info.groupKey;
                    focusCategory = null;
                    pageIndex = 0;
                    draw('g:' + info.groupKey);
                }
                return;
            }
            if (info.type === 'article') {
                showArticlePreview(info.item);
            }
        };

        const renderTrail = state => {
            const nodes = [];
            const activeGroup = openGroupKey ? state.groups.find(g => g.key === openGroupKey) : null;
            if (!activeGroup) {
                nodes.push(el('span', {class: 'wk-map-step', text: `${npcName} (${num(state.items.length)} shown)`}));
            } else {
                const allBtn = el('button', {type: 'button', class: 'wk-map-crumb', text: npcName});
                allBtn.addEventListener('click', () => { openGroupKey = null; focusCategory = null; pageIndex = 0; draw('centre'); });
                nodes.push(allBtn, el('span', {class: 'wk-map-sep', text: '/'}));
                if (focusCategory !== null) {
                    const grpBtn = el('button', {type: 'button', class: 'wk-map-crumb', text: activeGroup.label});
                    grpBtn.addEventListener('click', () => { focusCategory = null; pageIndex = 0; draw('g:' + activeGroup.key); });
                    nodes.push(grpBtn, el('span', {class: 'wk-map-sep', text: '/'}), el('span', {class: 'wk-map-step', text: formatCategory(focusCategory)}));
                } else {
                    nodes.push(el('span', {class: 'wk-map-step', text: `${activeGroup.label} (${num(activeGroup.shownCount)})`}));
                }
            }
            trail.replaceChildren(...nodes);
        };

        const renderList = state => {
            const activeGroup = openGroupKey ? state.groups.find(g => g.key === openGroupKey) : null;
            const q = search.value.trim();

            const makeRow = ({id, kind, hub = false, gain = false, recent = false, topic = null, name, meta, onClick}) => {
                const cls = ['wk-map-row', 'kind-' + kind, hub ? 'is-hub' : 'is-article'];
                if (gain) cls.push('is-gain');
                if (recent) cls.push('is-recent');
                if (topic && topic === selectedTopic) cls.push('is-selected');
                const btn = el('button', {
                    type: 'button',
                    class: 'wk-map-row-button',
                    ...(topic ? {'aria-pressed': String(topic === selectedTopic)} : {}),
                },
                    el('span', {class: 'wk-map-row-name', text: name}),
                    el('span', {class: 'wk-map-row-meta', text: meta})
                );
                btn.addEventListener('click', onClick);
                const li = el('li', {class: cls.join(' '), 'data-id': id, 'data-topic': topic}, btn);
                li.addEventListener('mouseenter', () => { if (navLookup.has(id)) traceNode(id); });
                li.addEventListener('mouseleave', untrace);
                return li;
            };

            let rows = [];
            if (q) {
                listHeading.textContent = `Matching Articles (${num(state.items.length)})`;
                rows = state.items.slice(0, 200).map(item => makeRow({
                    id: 'a:' + item.topic,
                    kind: kindOfGroup(item.group),
                    gain: !!item.gain,
                    recent: !!item.gain?.recent,
                    topic: item.topic,
                    name: (item.gain ? '✦ ' : '') + formatTitle(item.topic),
                    meta: `${item.access} · ${formatCategory(item.category)}`,
                    onClick: () => showArticlePreview(item),
                }));
            } else if (activeGroup && !activeGroup.collapsed) {
                const pool = focusCategory !== null
                    ? activeGroup.items.filter(i => i.category === focusCategory)
                    : activeGroup.items;
                listHeading.textContent = `${activeGroup.label}${focusCategory !== null ? ' · ' + formatCategory(focusCategory) : ''} (${num(pool.length)})`;
                rows = pool.slice(0, 200).map(item => makeRow({
                    id: 'a:' + item.topic,
                    kind: activeGroup.kind,
                    gain: !!item.gain,
                    recent: !!item.gain?.recent,
                    topic: item.topic,
                    name: (item.gain ? '✦ ' : '') + formatTitle(item.topic),
                    meta: item.access,
                    onClick: () => showArticlePreview(item),
                }));
            } else {
                const count = state.groups.length;
                listHeading.textContent = count ? `${npcName} · ${num(count)} ${count === 1 ? 'group' : 'groups'}` : 'No Knowledge Groups';
                rows = state.groups.map(g => makeRow({
                    id: 'g:' + g.key,
                    kind: g.kind,
                    hub: true,
                    gain: (g.dynamic || 0) > 0,
                    recent: (g.recent || 0) > 0,
                    name: g.label + (g.collapsed ? ' (click to load)' : ''),
                    meta: num(g.shownCount),
                    onClick: () => activateNode('g:' + g.key),
                }));
            }

            if (!rows.length) {
                listEl.replaceChildren(el('li', {class: 'wk-map-empty', text: 'No articles match the current filters.'}));
            } else {
                listEl.replaceChildren(...rows);
            }
        };

        const drawWeb = (state, focusAfterId = null) => {
            const rect = webSvg.getBoundingClientRect();
            const width = Math.max(300, Math.round(rect.width || 640));
            const height = Math.max(360, Math.round(rect.height || 520));
            drawnSize = `${width}x${height}`;
            webSvg.setAttribute('viewBox', `0 0 ${width} ${height}`);

            const cx = width / 2;
            const cy = height / 2;
            const minSide = Math.min(width, height);
            const narrow = width < 520;
            const tiny = width < 380;
            const centreR = tiny ? 28 : narrow ? 34 : 40;
            const labelRoom = tiny ? 72 : narrow ? 92 : 120;
            const rx = Math.max(centreR + 68, width / 2 - labelRoom);
            const ry = Math.max(centreR + 68, height / 2 - (tiny ? 46 : 56));
            const outerR = Math.min(rx, ry);
            const innerR = Math.max(centreR + 34, outerR * 0.48);
            const stretchX = rx / outerR;
            const stretchY = ry / outerR;

            const at = (r, angle) => [
                cx + Math.cos(angle) * r * stretchX,
                cy + Math.sin(angle) * r * stretchY,
            ];

            navOrder = [];
            navLookup = new Map();

            const defs = svgEl('defs');
            const clipId = `wk-face-clip-${npcId}-${Math.floor(Math.random() * 100000)}`;
            defs.append(svgEl('clipPath', {id: clipId}, svgEl('circle', {cx, cy, r: centreR - 2})));

            const layerThreads = svgEl('g', {class: 'wk-map-layer-threads', 'aria-hidden': 'true'});
            const layerSilks = svgEl('g', {class: 'wk-map-layer-silks', 'aria-hidden': 'true'});
            const layerCats = svgEl('g', {class: 'wk-map-layer-cats'});
            const layerNodes = svgEl('g', {class: 'wk-map-layer-nodes'});
            const layerCentre = svgEl('g', {class: 'wk-map-layer-centre'});

            const groups = state.groups;
            const activeOpen = openGroupKey && groups.some(g => g.key === openGroupKey) ? openGroupKey : null;
            if (openGroupKey && !activeOpen) {
                openGroupKey = null;
                focusCategory = null;
            }

            // Concentric spider-web scaffold rings
            for (const r of [centreR + 22, innerR, (innerR + outerR) / 2, outerR - 10]) {
                layerThreads.append(svgEl('ellipse', {
                    cx, cy, rx: r * stretchX, ry: r * stretchY, class: 'wk-map-thread',
                }));
            }

            const sectors = [];
            if (groups.length === 0) {
                emptyPill.hidden = false;
                emptyPill.textContent = search.value.trim()
                    ? 'No matching articles for this search.'
                    : 'No readable articles match these filters.';
                moreHint.hidden = true;
            } else {
                emptyPill.hidden = true;
                // Compute angular sectors for each group
                if (activeOpen && groups.length > 1) {
                    const openSpan = TAU * 0.62;
                    const restSpan = (TAU - openSpan) / (groups.length - 1);
                    let cursor = -openSpan / 2;
                    // Put open group centered on the right (angle 0) or top-right
                    const openIdx = groups.findIndex(g => g.key === activeOpen);
                    const ordered = [];
                    ordered[openIdx] = {a: 0, span: openSpan};
                    let otherCursor = openSpan / 2 + restSpan / 2;
                    for (let i = 0; i < groups.length; i++) {
                        if (i === openIdx) continue;
                        ordered[i] = {a: otherCursor, span: restSpan};
                        otherCursor += restSpan;
                    }
                    sectors.push(...ordered);
                } else {
                    const span = TAU / groups.length;
                    for (let i = 0; i < groups.length; i++) {
                        sectors.push({a: -Math.PI / 2 + i * span, span});
                    }
                }

                // Radial scaffold threads
                for (const s of sectors) {
                    const [x0, y0] = at(centreR + 4, s.a);
                    const [x1, y1] = at(outerR + 8, s.a);
                    layerThreads.append(svgEl('line', {x1: x0, y1: y0, x2: x1, y2: y1, class: 'wk-map-thread'}));
                }

                const maxCount = Math.max(1, ...groups.map(g => g.shownCount));
                const orbRadius = g => {
                    const ratio = Math.log1p(g.shownCount) / Math.log1p(maxCount);
                    return (tiny ? 11 : 13) + ratio * (tiny ? 7 : 10);
                };

                let openShown = 0;
                let openTotal = 0;
                const beadFont = tiny ? 10 : narrow ? 11 : 11.5;

                groups.forEach((g, idx) => {
                    const {a, span} = sectors[idx];
                    const isOpen = activeOpen === g.key;
                    const [gx, gy] = at(innerR, a);
                    const rg = orbRadius(g);
                    const gid = 'g:' + g.key;
                    navOrder.push(gid);
                    navLookup.set(gid, {type: 'group', group: g, groupKey: g.key});

                    const [sx0, sy0] = at(centreR + 4, a);
                    layerSilks.append(svgEl('line', {
                        x1: sx0, y1: sy0, x2: gx, y2: gy,
                        class: `wk-map-spoke kind-${g.kind}`,
                        'data-edge': gid,
                    }));

                    // Choose outer article beads for this group
                    const pad = Math.min(0.08, span * 0.08);
                    const a0 = a - span / 2 + pad;
                    const a1 = a + span / 2 - pad;
                    const approxArc = Math.max(32, span * outerR * ((stretchX + stretchY) / 2));
                    const slotPx = tiny ? 15 : 17;
                    const capacity = Math.max(2, Math.floor(approxArc / slotPx));

                    let slots = [];
                    if (!g.collapsed && !isOpen) {
                        const limit = Math.min(capacity, activeOpen ? SQUEEZED_FAN : CLOSED_FAN);
                        const take = g.items.length <= limit ? g.items.length : Math.max(1, limit - 1);
                        slots = g.items.slice(0, take).map(item => ({kind: 'article', item}));
                        if (g.items.length > take) {
                            slots.push({kind: 'more', count: g.items.length - take, groupKey: g.key});
                        }
                    } else if (isOpen) {
                        const pool = focusCategory !== null
                            ? g.items.filter(i => i.category === focusCategory)
                            : g.items;
                        openTotal = pool.length;
                        const per = pool.length <= capacity ? pool.length : Math.max(1, capacity - 1);
                        const pages = Math.max(1, Math.ceil(pool.length / per));
                        const start = (pageIndex % pages) * per;
                        const slice = pool.slice(start, start + per);
                        slots = slice.map(item => ({kind: 'article', item}));
                        openShown = slice.length;
                        if (pool.length > per) {
                            slots.push({
                                kind: 'more',
                                count: pool.length - slice.length,
                                groupKey: g.key,
                                paging: true,
                                label: `Page ${(pageIndex % pages) + 1}/${pages} · Next ›`,
                            });
                        }

                        // Render category chips along the mid-ring when multiple categories exist
                        const catCounts = new Map();
                        for (const item of g.items) {
                            catCounts.set(item.category, (catCounts.get(item.category) || 0) + 1);
                        }
                        const cats = [...catCounts.entries()].sort((x, y) => y[1] - x[1]).slice(0, 6);
                        if (cats.length > 1) {
                            const midR = (innerR + outerR) / 2;
                            cats.forEach(([cat, cnt], ci) => {
                                const ca = a0 + ((ci + 0.5) / cats.length) * (a1 - a0);
                                const [cxp, cyp] = at(midR, ca);
                                const cid = `c:${g.key}:${cat}`;
                                navOrder.push(cid);
                                navLookup.set(cid, {type: 'category', category: cat, groupKey: g.key});
                                const catLabel = `${formatCategory(cat)} (${cnt})`;
                                const catNode = svgEl('g', {
                                    class: `wk-map-node wk-map-cat kind-${g.kind}${focusCategory === cat ? ' is-focus-cat' : ''}`,
                                    'data-id': cid,
                                    role: 'button',
                                    tabindex: '-1',
                                    'aria-pressed': String(focusCategory === cat),
                                    'aria-label': `Filter ${g.label} by category ${catLabel}`,
                                });
                                const tw = textWidth(catLabel, 10.5, 600) + 12;
                                catNode.append(
                                    svgEl('rect', {x: cxp - tw / 2, y: cyp - 9, width: tw, height: 18, rx: 9, class: 'wk-map-cat-pill'}),
                                    svgEl('text', {x: cxp, y: cyp, dy: '.35em', 'text-anchor': 'middle', 'font-size': 10.5, class: 'wk-map-cat-label', text: catLabel})
                                );
                                layerCats.append(catNode);
                            });
                        }
                    }

                    // Draw outer beads & silk connections
                    slots.forEach((slot, si) => {
                        const t = slots.length === 1 ? 0.5 : si / (slots.length - 1);
                        const ba = a0 + t * (a1 - a0);
                        const [bx, by] = at(outerR, ba);
                        const leftSide = bx < cx;

                        if (slot.kind === 'article') {
                            const item = slot.item;
                            const aid = 'a:' + item.topic;
                            navOrder.push(aid);
                            navLookup.set(aid, {type: 'article', item, groupKey: g.key});
                            layerSilks.append(svgEl('line', {
                                x1: gx, y1: gy, x2: bx, y2: by,
                                class: `wk-map-silk kind-${g.kind}`,
                                'data-edge': aid,
                            }));
                            const r = item.access === 'advanced' ? 5.5 : 4.5;
                            const isSel = selectedTopic === item.topic;
                            const node = svgEl('g', {
                                class: `wk-map-node wk-map-article kind-${g.kind}${item.gain ? ' is-gain' : ''}${item.access === 'advanced' ? ' is-advanced' : ''}${isSel ? ' is-selected' : ''}`,
                                'data-id': aid,
                                'data-topic': item.topic,
                                role: 'button',
                                tabindex: '-1',
                                'aria-pressed': String(isSel),
                                'aria-label': `${formatTitle(item.topic)} (${item.access}, ${formatCategory(item.category)}). ${item.reason || ''}`,
                            });
                            const textStr = fitText((item.gain ? '✦ ' : '') + formatTitle(item.topic), labelRoom - 14, beadFont, item.gain ? 700 : 500);
                            node.append(
                                svgEl('circle', {cx: bx, cy: by, r: HIT_R, class: 'wk-map-hit'}),
                                svgEl('circle', {cx: bx, cy: by, r, class: 'wk-map-dot'}),
                                svgEl('circle', {cx: bx, cy: by, r: r + 3.5, class: 'wk-map-mark'}),
                                svgEl('text', {
                                    x: bx + (leftSide ? -10 : 10),
                                    y: by,
                                    dy: '.35em',
                                    'text-anchor': leftSide ? 'end' : 'start',
                                    'font-size': beadFont,
                                    class: 'wk-map-label',
                                    text: textStr,
                                })
                            );
                            layerNodes.append(node);
                        } else {
                            const mid = `m:${g.key}:${si}`;
                            navOrder.push(mid);
                            navLookup.set(mid, {type: 'more', groupKey: g.key, paging: !!slot.paging, category: slot.category});
                            layerSilks.append(svgEl('line', {
                                x1: gx, y1: gy, x2: bx, y2: by,
                                class: `wk-map-silk kind-${g.kind}`,
                                'data-edge': mid,
                            }));
                            const textStr = slot.label || `+${num(slot.count)} more ›`;
                            const node = svgEl('g', {
                                class: `wk-map-node wk-map-more-bead kind-${g.kind}`,
                                'data-id': mid,
                                role: 'button',
                                tabindex: '-1',
                                'aria-label': slot.paging ? `Show next page of articles in ${g.label}` : `Open ${g.label} (${num(slot.count)} more articles)`,
                            });
                            node.append(
                                svgEl('circle', {cx: bx, cy: by, r: HIT_R, class: 'wk-map-hit'}),
                                svgEl('circle', {cx: bx, cy: by, r: 5, class: 'wk-map-dot'}),
                                svgEl('circle', {cx: bx, cy: by, r: 8.5, class: 'wk-map-mark'}),
                                svgEl('text', {
                                    x: bx + (leftSide ? -10 : 10),
                                    y: by,
                                    dy: '.35em',
                                    'text-anchor': leftSide ? 'end' : 'start',
                                    'font-size': beadFont,
                                    class: 'wk-map-label',
                                    text: textStr,
                                })
                            );
                            layerNodes.append(node);
                        }
                    });

                    // Draw group orb + label plate
                    const gNode = svgEl('g', {
                        class: `wk-map-node wk-map-group kind-${g.kind}${(g.dynamic || 0) > 0 ? ' is-gain' : ''}${isOpen ? ' is-open' : ''}`,
                        'data-id': gid,
                        role: 'button',
                        tabindex: '-1',
                        'aria-expanded': String(isOpen),
                        'aria-label': `${g.label}: ${num(g.shownCount)} articles${g.collapsed ? '. Press Enter to load common knowledge.' : (isOpen ? '. Strand open.' : '. Press Enter to open strand.')}`,
                    });
                    gNode.append(
                        svgEl('circle', {cx: gx, cy: gy, r: Math.max(rg + 4, HIT_R + 2), class: 'wk-map-hit'}),
                        svgEl('circle', {cx: gx, cy: gy, r: rg, class: 'wk-map-dot'}),
                        svgEl('circle', {cx: gx, cy: gy, r: rg + 4, class: 'wk-map-mark'}),
                        svgEl('text', {
                            x: gx, y: gy, dy: '.35em', 'text-anchor': 'middle',
                            'font-size': rg < 14 ? 9 : 11,
                            class: 'wk-map-count',
                            text: num(g.shownCount),
                        })
                    );
                    if ((g.dynamic || 0) > 0) {
                        const bxp = gx + rg * 0.72;
                        const byp = gy - rg * 0.72;
                        const br = g.dynamic > 99 ? 9.5 : 7.5;
                        const badge = svgEl('g', {class: 'wk-map-badge'});
                        if ((g.recent || 0) > 0) {
                            badge.append(svgEl('circle', {cx: bxp, cy: byp, r: br + 2.5, class: 'wk-map-recent'}));
                        }
                        badge.append(
                            svgEl('circle', {cx: bxp, cy: byp, r: br}),
                            svgEl('text', {x: bxp, y: byp, dy: '.35em', 'text-anchor': 'middle', 'font-size': 8.5, text: num(g.dynamic)})
                        );
                        gNode.append(badge);
                    }
                    const plateFont = narrow ? 10.5 : 11.5;
                    const plateLabel = fitText(g.label, narrow ? 96 : 128, plateFont, 700);
                    const pw = textWidth(plateLabel, plateFont, 700) + 12;
                    const py = gy + rg + 13;
                    gNode.append(
                        svgEl('rect', {x: gx - pw / 2, y: py - 9.5, width: pw, height: 19, rx: 9.5, class: 'wk-map-plate'}),
                        svgEl('text', {x: gx, y: py, dy: '.35em', 'text-anchor': 'middle', 'font-size': plateFont, class: 'wk-map-group-label', text: plateLabel})
                    );
                    layerNodes.append(gNode);
                });

                if (activeOpen && openTotal > openShown) {
                    moreHint.hidden = false;
                    moreHint.textContent = `Showing ${num(openShown)} of ${num(openTotal)} · Click Next › or use the list`;
                } else {
                    moreHint.hidden = true;
                }
            }

            // Center NPC Hub
            navOrder.unshift('centre');
            navLookup.set('centre', {type: 'centre'});
            const centreNode = svgEl('g', {
                class: 'wk-map-centre',
                'data-id': 'centre',
                role: activeOpen ? 'button' : 'img',
                tabindex: '-1',
                'aria-label': activeOpen ? `Back to all groups for ${npcName}` : `${npcName}, center of World Knowledge map`,
            });
            centreNode.append(
                svgEl('circle', {cx, cy, r: centreR + 4, class: 'wk-map-hit'}),
                svgEl('circle', {cx, cy, r: centreR, class: 'wk-map-centre-dot'}),
                svgEl('circle', {cx, cy, r: centreR + 4, class: 'wk-map-mark'})
            );
            if (portraitUrl) {
                centreNode.append(svgEl('image', {
                    href: portraitUrl,
                    x: cx - centreR,
                    y: cy - centreR,
                    width: centreR * 2,
                    height: centreR * 2,
                    preserveAspectRatio: 'xMidYMid slice',
                    'clip-path': `url(#${clipId})`,
                    class: 'wk-map-face',
                }));
            } else {
                centreNode.append(svgEl('text', {
                    x: cx, y: cy, dy: '.35em', 'text-anchor': 'middle',
                    'font-size': Math.round(centreR * 0.55),
                    class: 'wk-map-monogram',
                    text: initialsOf(npcName),
                }));
            }
            // Place the centre name above the portrait when a group orb sits directly below (e.g. odd group counts).
            const hasOrbBelow = sectors.some(s => Math.abs(Math.atan2(Math.sin(s.a - Math.PI / 2), Math.cos(s.a - Math.PI / 2))) < 0.6);
            const nameY = hasOrbBelow ? (cy - centreR - 8) : (cy + centreR + 14);
            centreNode.append(
                svgEl('circle', {cx, cy, r: centreR, class: 'wk-map-centre-rim'}),
                svgEl('text', {
                    x: cx,
                    y: nameY,
                    'text-anchor': 'middle',
                    'font-size': narrow ? 11 : 12,
                    class: activeOpen ? 'wk-map-back' : 'wk-map-centre-name',
                    text: activeOpen ? '← All Groups' : fitText(npcName, 140, 12, 700),
                })
            );
            layerCentre.append(centreNode);

            webSvg.replaceChildren(defs, layerThreads, layerSilks, layerCats, layerNodes, layerCentre);

            // Bind pointer & keyboard handlers to every interactive SVG node
            for (const node of webSvg.querySelectorAll('[data-id]')) {
                const id = node.getAttribute('data-id');
                node.addEventListener('click', event => {
                    event.stopPropagation();
                    setRovingFocus(id, false);
                    activateNode(id);
                });
                node.addEventListener('mouseenter', () => traceNode(id));
                node.addEventListener('mouseleave', untrace);
                node.addEventListener('focus', () => traceNode(id));
                node.addEventListener('blur', untrace);
            }

            setRovingFocus(focusAfterId || focusedNodeId, focusAfterId !== null);
        };

        webSvg.addEventListener('keydown', event => {
            const target = event.target?.closest?.('[data-id]');
            const currentId = target ? target.getAttribute('data-id') : focusedNodeId;
            const idx = navOrder.indexOf(currentId);
            if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                if (!navOrder.length) return;
                event.preventDefault();
                const next = navOrder[(Math.max(0, idx) + 1) % navOrder.length];
                setRovingFocus(next, true);
            } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
                if (!navOrder.length) return;
                event.preventDefault();
                const prev = navOrder[(idx <= 0 ? navOrder.length - 1 : idx - 1)];
                setRovingFocus(prev, true);
            } else if (event.key === 'Home') {
                if (!navOrder.length) return;
                event.preventDefault();
                setRovingFocus(navOrder[0], true);
            } else if (event.key === 'End') {
                if (!navOrder.length) return;
                event.preventDefault();
                setRovingFocus(navOrder[navOrder.length - 1], true);
            } else if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                activateNode(currentId);
            } else if (event.key === 'Escape') {
                if (goBackOneLevel(true)) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            }
        });

        const draw = (focusAfterId = null) => {
            if (!data) return;
            const state = filteredState();
            renderSummary();
            renderNotices();
            renderTrail(state);
            drawWeb(state, focusAfterId);
            renderList(state);
        };

        const load = async (withCommon = false, focusAfterId = null) => {
            const seq = ++loadSeq;
            refreshBtn.disabled = true;
            announceStatus(withCommon ? 'Loading full catalog including common knowledge…' : 'Loading World Knowledge map…');
            try {
                const url = base + (withCommon ? '?common=1' : '');
                const resp = await fetch(url, {
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: {Accept: 'application/json'},
                    signal: controller.signal,
                });
                const body = await resp.json().catch(() => null);
                if (disposed || seq !== loadSeq) return;
                if (!resp.ok || !body || body.ok !== true) {
                    const msg = typeof body?.error === 'string' ? body.error : `Could not load World Knowledge map (HTTP ${resp.status}).`;
                    announceStatus(msg);
                    return;
                }
                data = body;
                commonLoaded = !!body.with_common;
                commonBox.checked = commonLoaded;
                announceStatus('');
                draw(focusAfterId);
            } catch (err) {
                if (err?.name === 'AbortError' || disposed || seq !== loadSeq) return;
                announceStatus('Could not reach the server to load World Knowledge map.');
            } finally {
                if (!disposed) refreshBtn.disabled = false;
            }
        };

        commonBox.addEventListener('change', () => {
            if (commonBox.checked && !commonLoaded) {
                load(true);
            } else if (!commonBox.checked && commonLoaded) {
                if (openGroupKey === 'common') {
                    openGroupKey = null;
                    focusCategory = null;
                }
                load(false);
            }
        });

        playOnlyBox.addEventListener('change', () => { pageIndex = 0; draw(); });
        advancedOnlyBox.addEventListener('change', () => { pageIndex = 0; draw(); });
        refreshBtn.addEventListener('click', () => load(commonLoaded));
        search.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                pageIndex = 0;
                draw();
            }, SEARCH_DELAY_MS);
        });

        const resizeObserver = new ResizeObserver(() => {
            if (!data || disposed) return;
            const r = webSvg.getBoundingClientRect();
            const key = `${Math.round(r.width)}x${Math.round(r.height)}`;
            if (key !== drawnSize && r.width > 0 && r.height > 0) {
                drawWeb(filteredState(), null);
            }
        });
        resizeObserver.observe(webSvg);

        load(false);

        return {
            reload: () => load(commonLoaded),
            dispose: () => {
                disposed = true;
                clearTimeout(searchTimer);
                resizeObserver.disconnect();
                controller.abort();
            },
        };
    }

    window.SynthNpcKnowledgeMap = Object.freeze({mount});
})();
