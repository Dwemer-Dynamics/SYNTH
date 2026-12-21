/**
 * Fallout 4 World State Dashboard (mounted on view=dynamic inside templates/worldknowledge.twig).
 *
 * Calls:
 * - GET  /api/v1/edit/worldknowledge-updates/world-state
 * - POST /api/v1/edit/worldknowledge-updates/reapply  (X-Synth-Request: edit-api, body {})
 *
 * Renders:
 * - Summary strip: reached/total progress bar, furthest Main Quest milestone, endgame faction, notable deaths count
 * - Commonwealth Factions standing cards (Minutemen, Brotherhood of Steel, Railroad, Institute)
 * - Collapsible World Events cards: Main Quest, Commonwealth Factions, DLC Campaigns, Settlements & Player, Notable Deaths
 */
(() => {
    'use strict';

    const GAME_DAY = 10000000;
    const FACTION_LABELS = {
        minutemen: 'Minutemen',
        brotherhood: 'Brotherhood of Steel',
        railroad: 'Railroad',
        institute: 'Institute',
    };

    const boot = () => {
        const root = document.querySelector('[data-page="worldknowledge-dynamic"]');
        const wsCard = root?.querySelector('[data-wk-world-state]');
        if (!root || !wsCard || !window.SynthUi) return;

        const {h, api, status, toast} = SynthUi;
        const url = SynthUi.url.for(root);
        const notice = wsCard.querySelector('[data-ws-notice]');
        const summaryHost = wsCard.querySelector('[data-ws-summary]');
        const factionsHost = wsCard.querySelector('[data-ws-factions]');
        const eventsSummary = wsCard.querySelector('[data-ws-events-summary]');
        const sectionsHost = wsCard.querySelector('[data-ws-sections]');
        const refreshBtn = wsCard.querySelector('[data-ws-refresh]');
        const reapplyBtn = wsCard.querySelector('[data-ws-reapply]');

        const controller = new AbortController();
        const signal = controller.signal;
        window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });

        const dayLabel = gamets => Number.isSafeInteger(gamets) && gamets > 0
            ? `Day ${Math.floor(gamets / GAME_DAY).toLocaleString()}`
            : '';

        const renderPlayerText = text => {
            const parts = String(text || '').split('{{player}}');
            return parts.flatMap((part, i) => i === 0 ? [part] : [
                h('em', {class: 'wk-ws-player', text: /(^|[.!?])\s*$/.test(parts[i - 1]) ? 'The Sole Survivor' : 'the Sole Survivor'}),
                part,
            ]);
        };

        const progressBar = (done, total) => {
            const pct = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;
            return h('span', {class: 'wk-ws-bar', 'aria-hidden': 'true'},
                h('span', {class: 'wk-ws-bar-fill', style: `width:${pct}%`})
            );
        };

        const render = data => {
            const sum = data.summary || {};
            const reached = Number(sum.reached || 0);
            const total = Number(sum.total || 0);
            const furthest = sum.furthest_main_quest?.label || 'Not started';
            const endgame = sum.endgame_faction ? (FACTION_LABELS[sum.endgame_faction] || sum.endgame_faction) : 'Undecided';
            const deathsCount = Number(sum.notable_deaths_count || 0);

            summaryHost.replaceChildren(
                h('div', {class: 'wk-ws-chip'},
                    h('small', {text: 'Playthrough'}),
                    h('strong', {class: 'synth-mono', text: data.playthrough_id || 'No active save'})
                ),
                h('div', {class: 'wk-ws-chip'},
                    h('small', {text: 'Main Quest'}),
                    h('strong', {text: furthest})
                ),
                h('div', {class: 'wk-ws-chip'},
                    h('small', {text: 'Endgame Faction'}),
                    h('strong', {text: endgame})
                ),
                h('div', {class: 'wk-ws-chip'},
                    h('small', {text: 'Milestones Reached'}),
                    h('strong', {text: `${reached} / ${total}`}),
                    progressBar(reached, total)
                ),
                h('div', {class: 'wk-ws-chip'},
                    h('small', {text: 'Notable Deaths'}),
                    h('strong', {text: String(deathsCount)})
                )
            );

            // Faction standing pills
            const fMap = sum.factions && typeof sum.factions === 'object' ? sum.factions : {};
            factionsHost.replaceChildren(...Object.entries(FACTION_LABELS).map(([key, label]) => {
                const rawState = String(fMap[key] || 'active');
                const tone = rawState === 'victorious' ? 'is-ok' : rawState === 'destroyed' ? 'is-danger' : '';
                return h('div', {class: 'wk-ws-faction ' + tone},
                    h('span', {class: 'wk-ws-faction-name', text: label}),
                    h('span', {class: 'synth-pill ' + tone, text: rawState.replace(/_/g, ' ')})
                );
            }));

            eventsSummary.textContent = `World Events Progress (${reached} / ${total} milestones reached)`;

            const cards = [];
            const sections = Array.isArray(data.sections) ? data.sections : [];
            for (const sec of sections) {
                const states = Array.isArray(sec.states) ? sec.states : [];
                const secReached = Number(sec.reached || 0);
                const secTotal = Number(sec.total || states.length);
                cards.push(h('article', {class: 'wk-ws-section-card', 'data-section-id': sec.id},
                    h('header', {class: 'wk-ws-section-head'},
                        h('h3', {text: sec.title || sec.id}),
                        h('span', {class: 'wk-ws-section-count', text: `${secReached} / ${secTotal}`}),
                        progressBar(secReached, secTotal)
                    ),
                    h('ul', {class: 'wk-ws-state-list'}, states.map(st => {
                        const isReached = !!st.reached;
                        return h('li', {
                            class: 'wk-ws-state-item' + (isReached ? ' is-reached' : ' is-unreached'),
                            title: st.text ? String(st.text).replace(/\{\{player\}\}/g, 'the Sole Survivor') : '',
                        },
                            h('div', {class: 'wk-ws-state-row'},
                                h('span', {class: 'wk-ws-state-dot', 'aria-hidden': 'true'}),
                                h('strong', {text: st.label || st.rule_id}),
                                isReached && st.gamets ? h('span', {class: 'wk-ws-day', text: dayLabel(st.gamets)}) : null
                            ),
                            isReached && st.text ? h('p', {class: 'wk-ws-state-text'}, ...renderPlayerText(st.text)) : null
                        );
                    }))
                ));
            }

            // Notable Deaths card (only append if backend sections did not already include notable_deaths)
            const deaths = Array.isArray(data.notable_deaths) ? data.notable_deaths : [];
            const reachedDeaths = deaths.filter(d => d.reached);
            if (!sections.some(sec => sec.id === 'notable_deaths')) cards.push(h('article', {class: 'wk-ws-section-card', 'data-section-id': 'notable_deaths'},
                h('header', {class: 'wk-ws-section-head'},
                    h('h3', {text: 'Notable Deaths'}),
                    h('span', {class: 'wk-ws-section-count', text: `${reachedDeaths.length} / ${deaths.length}`}),
                    progressBar(reachedDeaths.length, deaths.length)
                ),
                deaths.length
                    ? h('ul', {class: 'wk-ws-state-list'}, deaths.map(d =>
                        h('li', {class: 'wk-ws-state-item' + (d.reached ? ' is-reached' : ' is-unreached')},
                            h('div', {class: 'wk-ws-state-row'},
                                h('span', {class: 'wk-ws-state-dot', 'aria-hidden': 'true'}),
                                h('strong', {text: d.label || d.topic || d.rule_id}),
                                d.reached && d.gamets ? h('span', {class: 'wk-ws-day', text: dayLabel(d.gamets)}) : null
                            ),
                            d.reached && d.text ? h('p', {class: 'wk-ws-state-text'}, ...renderPlayerText(d.text)) : null
                        )
                    ))
                    : h('p', {class: 'synth-muted', text: 'No notable deaths tracked or recorded yet.'})
            ));

            sectionsHost.replaceChildren(...cards);
        };

        const load = async () => {
            refreshBtn.disabled = true;
            status(notice, 'Loading Fallout 4 world state…');
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/world-state'), {signal});
                render(res);
                status(notice, res.playthrough_id
                    ? `World state loaded for ${res.playthrough_id} (${res.rules_version || 'fallout-4'}).`
                    : 'No active playthrough found yet; showing unreached Fallout 4 world state milestones.');
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(notice, err?.message || 'Could not load world state.', 'error');
            } finally {
                refreshBtn.disabled = false;
            }
        };

        reapplyBtn.addEventListener('click', async () => {
            reapplyBtn.disabled = true;
            status(notice, 'Reapplying dynamic rules against reached playthrough milestones…');
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/reapply'), {
                    method: 'POST',
                    body: {},
                    purpose: api.EDIT,
                    signal,
                });
                const msg = `Reapplied rules: +${res.added || 0} added, ${res.updated || 0} updated, ${res.removed || 0} removed (${res.total_rule_updates || 0} active rule updates).`;
                status(notice, msg);
                toast(msg);
                await load();
                window.dispatchEvent(new CustomEvent('wk:dynamic-changed'));
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(notice, err?.message || 'Reapply failed.', 'error');
            } finally {
                reapplyBtn.disabled = false;
            }
        });

        refreshBtn.addEventListener('click', load);
        window.addEventListener('wk:rules-changed', load);
        load();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    else boot();
})();
