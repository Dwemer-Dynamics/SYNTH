/**
 * Fallout 4 World State Dashboard (mounted on view=dynamic inside templates/worldknowledge.twig).
 *
 * Calls:
 * - GET  /api/v1/edit/worldknowledge-updates/world-state
 * - POST /api/v1/edit/worldknowledge-updates/reapply  (X-Synth-Request: edit-api, body {})
 *
 * Renders, as CHIM 4's World State panel:
 * - a status line: whether a save is loaded, the furthest Main Quest milestone, the endgame faction and notable deaths
 * - one chip per Commonwealth faction
 * - World Events, closed: a card per section, reached events with their game day and the text they added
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
        const {playerText, badge} = WkList;
        const notice = wsCard.querySelector('[data-ws-notice]');
        const summaryHost = wsCard.querySelector('[data-ws-summary]');
        const factionsHost = wsCard.querySelector('[data-ws-factions]');
        const events = wsCard.querySelector('[data-ws-events]');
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

        const progressBar = (done, total) => {
            const pct = total > 0 ? Math.min(100, Math.round((done / total) * 100)) : 0;
            return h('span', {class: 'wk-ws-bar', 'aria-hidden': 'true'},
                h('span', {class: 'wk-ws-bar-fill', style: `width:${pct}%`})
            );
        };

        const eventItem = event => h('li', {class: event.reached ? 'is-reached' : null, title: event.reached || !event.text ? null : String(event.text).replaceAll('{{player}}', 'the Sole Survivor')},
            h('span', {class: 'wk-ws-dot', 'aria-hidden': 'true'}),
            h('span', {class: 'wk-ws-label', text: event.label || event.topic || event.rule_id}),
            event.reached && event.gamets ? h('span', {class: 'wk-ws-day', text: dayLabel(event.gamets)}) : null,
            event.reached && event.text ? h('p', {}, playerText(event.text)) : null);
        const eventCard = (id, title, reached, list) => h('article', {class: `wk-ws-card${reached ? ' has-reached' : ''}`, 'data-section-id': id},
            h('h3', {}, h('span', {text: title}), h('span', {text: `${reached}/${list.length}`})),
            progressBar(reached, list.length),
            list.length ? h('ul', {}, list.map(eventItem)) : h('p', {class: 'wk-none', text: 'Nothing tracked yet.'}));

        const render = data => {
            const sum = data.summary || {};
            const reached = Number(sum.reached || 0);
            const total = Number(sum.total || 0);
            const fact = (label, value) => h('span', {}, h('span', {class: 'wk-none', text: label + ' '}), value);
            summaryHost.replaceChildren(...(data.playthrough_id ? [
                badge('Save loaded', 'on'),
                fact('Main Quest', sum.furthest_main_quest?.label || 'Not started'),
                fact('Endgame', sum.endgame_faction ? (FACTION_LABELS[sum.endgame_faction] || sum.endgame_faction) : 'Undecided'),
                fact('Notable deaths', String(sum.notable_deaths_count || 0)),
            ] : [h('em', {text: 'No active save. Load a save in the game first.'})]));
            if (data.playthrough_id) summaryHost.firstChild.title = `Save: ${data.playthrough_id}`;

            const factions = sum.factions && typeof sum.factions === 'object' ? sum.factions : {};
            factionsHost.replaceChildren(...Object.entries(FACTION_LABELS).map(([key, label]) => {
                const standing = String(factions[key] || 'active');
                return h('li', {class: `is-${standing}`}, h('strong', {text: label}), h('span', {text: WkList.words(standing)}));
            }));

            const sections = Array.isArray(data.sections) ? data.sections : [];
            const cards = sections.map(section => {
                const states = Array.isArray(section.states) ? section.states : [];
                return eventCard(section.id, section.title || section.id, Number(section.reached || 0), states);
            });
            // The server may already send notable deaths as a section.
            if (!sections.some(section => section.id === 'notable_deaths')) {
                const deaths = Array.isArray(data.notable_deaths) ? data.notable_deaths : [];
                cards.push(eventCard('notable_deaths', 'Notable Deaths', deaths.filter(death => death.reached).length, deaths));
            }
            events.hidden = false;
            eventsSummary.replaceChildren(h('span', {text: 'World Events'}), progressBar(reached, total), h('span', {class: 'wk-none', text: `${reached} of ${total} happened`}));
            sectionsHost.replaceChildren(...cards);
            const version = root.querySelector('[data-rules-version]');
            if (version) version.textContent = data.rules_version || 'unknown';
        };

        const load = async () => {
            refreshBtn.disabled = true;
            status(notice, 'Loading world state…');
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/world-state'), {signal});
                render(res);
                status(notice, '');
            } catch (err) {
                if (err?.name === 'AbortError') return;
                status(notice, err?.message || 'Could not load world state.', 'error');
            } finally {
                refreshBtn.disabled = false;
            }
        };

        reapplyBtn.addEventListener('click', async () => {
            reapplyBtn.disabled = true;
            status(notice, 'Reapplying rules to this save…');
            try {
                const res = await api.json(url.edit('/worldknowledge-updates/reapply'), {
                    method: 'POST',
                    body: {},
                    purpose: api.EDIT,
                    signal,
                });
                await load();
                const msg = `Rules reapplied: ${res.added || 0} added, ${res.updated || 0} updated, ${res.removed || 0} removed.`;
                status(notice, msg);
                toast(msg);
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
