/**
 * Modular, DOM-safe Sentiments panel for the SYNTH NPC editor.
 *
 * Renders the 17-feeling NPC -> player vector, derived sentiment labels (without evidence text),
 * Feelings Toward Others (Seeded) from bio seeds, effective settings summary, background recalculation
 * controls, and the Detailed Report button.
 *
 * Mount manually via:
 *   window.SynthNpcSentiments.mount(host, { playthroughId, sourceId, npcName, apiBase })
 * Or declare a container with data attributes for automatic bootstrapping:
 *   <div data-npc-sentiments data-playthrough-id="..." data-source-id="..." data-npc-name="..."></div>
 *
 * Strictly DOM-safe: all text is written through textContent / replaceChildren; HTML reports are opened
 * in a new tab via a Blob URL with a popup-blocker fallback link.
 */
(() => {
    'use strict';

    const DIMENSIONS = [
        'Love', 'Affection', 'Desire', 'Trust', 'Respect', 'Gratitude', 'Loyalty', 'Protectiveness', 'Admiration',
        'Submission', 'Rivalry', 'Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy',
    ];
    const HOSTILE = new Set(['Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy']);
    const DEFAULT_RECALC_MARKER = 'sentiments-recalculation';
    const DEFAULT_REPORT_MARKER = 'sentiments-report';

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

    const safeMessage = (error, fallback) => {
        if (error && error.name === 'TimeoutError') return 'no answer in time';
        if (error && (error.name === 'AbortError' || error instanceof TypeError)) return 'the connection failed';
        const text = String(error && error.message ? error.message : '').replace(/\s+/g, ' ').trim();
        return text ? text.slice(0, 200) : fallback;
    };

    const defaultApiBase = () => {
        const base = document.body?.dataset?.apiBase || '';
        if (base) return base.replace(/\/+$/, '') + '/edit';
        const path = window.location.pathname || '';
        const idx = path.indexOf('/ui');
        const prefix = idx >= 0 ? path.slice(0, idx) : '';
        return `${prefix}/api/v1/edit`;
    };

    const mounted = new WeakSet();

    function mount(host, options) {
        if (!host || !options) return null;
        mounted.add(host);
        const playthroughId = String(options.playthroughId || '').trim();
        const sourceId = Number(options.sourceId || 0);
        const npcName = String(options.npcName || `NPC #${sourceId}`);
        const apiBase = String(options.apiBase || defaultApiBase()).replace(/\/+$/, '');
        if (!playthroughId || !Number.isInteger(sourceId) || sourceId <= 0) {
            host.replaceChildren(el('p', { class: 'synth-muted', text: 'No active playthrough binding for sentiments.' }));
            return null;
        }

        const basePath = `${apiBase}/playthrough/${encodeURIComponent(playthroughId)}/sentiments/${encodeURIComponent(String(sourceId))}`;
        const sentimentsUrl = `${basePath}/player`;
        const recalcUrl = `${basePath}/player-recalculation`;
        const reportUrl = `${basePath}/player-report`;

        const title = el('h3', { text: 'Feelings Toward The Player' });
        const stateBadge = el('span', { class: 'synth-badge', text: 'Loading…' });
        const header = el('div', { class: 'synth-sentiments-head' }, title, stateBadge);
        const statusLine = el('p', { class: 'synth-status', role: 'status', text: 'Loading sentiments…' });
        const settingsLine = el('p', { class: 'synth-muted', hidden: true });
        const labelsRow = el('div', { class: 'synth-sentiments-labels', 'aria-label': 'Sentiment labels' });
        const vectorList = el('div', { class: 'synth-sentiments-vector', 'aria-label': 'Sentiment feelings', hidden: true });
        const zeroList = el('div', { class: 'synth-sentiments-zero-list' });
        const zeroSummary = el('summary', { text: 'Zero Feelings (0)' });
        const zeroDetails = el('details', { class: 'synth-sentiments-zero', hidden: true }, zeroSummary, zeroList);
        const fadeLine = el('p', { class: 'synth-sentiments-fade', hidden: true });
        const historyDetails = el('details', { class: 'synth-sentiments-history', hidden: true },
            el('summary', { text: 'Recent snapshots' }),
            el('ul', { class: 'synth-sentiments-history-list' })
        );

        const recalcBtn = el('button', { type: 'button', class: 'btn-sm', 'data-sent-recalc': '', text: 'Recalculate' });
        const cancelBtn = el('button', { type: 'button', class: 'btn-sm', 'data-sent-recalc-cancel': '', text: 'Cancel Recalculation', hidden: true });
        const reportBtn = el('button', { type: 'button', class: 'btn-sm', 'data-sent-report': '', text: 'Detailed Report' });
        const refreshBtn = el('button', { type: 'button', class: 'btn-sm', 'data-sent-refresh': '', text: 'Refresh' });
        const actionsRow = el('div', { class: 'synth-sentiments-actions' }, recalcBtn, cancelBtn, reportBtn, refreshBtn);
        const recalcStatus = el('p', { class: 'synth-status', role: 'status', 'data-sent-recalc-status': '' });
        const reportStatus = el('p', { class: 'synth-status', role: 'status', 'data-sent-report-status': '' });

        const othersList = el('ul', { class: 'synth-sentiments-others-list', 'data-sent-others-list': '' });
        const othersSection = el('section', { class: 'synth-sentiments-others', 'data-sent-others': '', hidden: true },
            el('h3', { text: 'Feelings Toward Others (Seeded)' }),
            el('p', {
                class: 'synth-muted',
                text: `The feelings ${npcName} starts with toward other NPCs in this save, from its biography's sentiments. Learning between NPCs comes later, so they do not change or fade yet. Read-only.`,
            }),
            othersList
        );

        const box = el('section', { class: 'synth-sentiments-box', 'aria-label': `Feelings of ${npcName} toward the player` },
            header,
            statusLine,
            settingsLine,
            labelsRow,
            vectorList,
            zeroDetails,
            fadeLine,
            actionsRow,
            recalcStatus,
            reportStatus,
            historyDetails,
            othersSection
        );
        host.replaceChildren(box);

        let disposed = false;
        let recalcBusy = false;
        let reportBusy = false;
        let recalcMarker = DEFAULT_RECALC_MARKER;
        let reportMarker = DEFAULT_REPORT_MARKER;
        let reportMaxRequests = 60;

        const requestJson = async (url, init = {}) => {
            const response = await fetch(url, { cache: 'no-store', credentials: 'same-origin', ...init });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw new Error(payload.error || `The API returned HTTP ${response.status}.`);
            }
            return payload;
        };

        const cleanText = (value, maxLen) => {
            if (typeof value !== 'string') return null;
            const trimmed = value.replace(/\s+/g, ' ').trim();
            return trimmed ? trimmed.slice(0, maxLen) : null;
        };

        const renderSeededOthers = (others) => {
            const rows = Array.isArray(others)
                ? others.filter(row => Number.isSafeInteger(row?.target_npc_id ?? row?.target_character_id)
                    && row.vector && typeof row.vector === 'object'
                    && DIMENSIONS.every(name => Number.isSafeInteger(row.vector[name]) && row.vector[name] >= 0 && row.vector[name] <= 100))
                : [];
            othersList.replaceChildren(...rows.map(row => {
                const targetId = row.target_npc_id ?? row.target_character_id;
                const name = el('strong', { text: cleanText(row.target_name, 128) ?? `NPC #${targetId}` });
                const feelings = DIMENSIONS
                    .filter(feeling => row.vector[feeling] > 0)
                    .sort((left, right) => row.vector[right] - row.vector[left])
                    .slice(0, 3)
                    .map(feeling => `${feeling} ${row.vector[feeling]}`);
                const labels = (Array.isArray(row.labels) ? row.labels : [])
                    .map(label => (typeof label?.displayName === 'string' && label.displayName ? label.displayName : null))
                    .filter(Boolean);
                const parts = [
                    cleanText(row.relation, 200),
                    feelings.length ? feelings.join(', ') : 'no feelings above 0',
                    labels.join(', '),
                ].filter(Boolean);
                return el('li', {}, name, ` · ${parts.join(' · ')}`);
            }));
            othersSection.hidden = rows.length === 0;
        };

        const render = (data) => {
            if (disposed) return;
            const caps = data?.capabilities || {};
            if (typeof caps.recalculation_marker === 'string' && caps.recalculation_marker) recalcMarker = caps.recalculation_marker;
            if (typeof caps.report_marker === 'string' && caps.report_marker) reportMarker = caps.report_marker;
            if (Number.isSafeInteger(caps.report_max_requests)) reportMaxRequests = caps.report_max_requests;

            renderSeededOthers(data.toward_npcs);

            stateBadge.textContent = data.enabled ? 'Enabled' : 'Disabled';
            if (data.status === 'learned') {
                const count = Number(data.evaluations || 0);
                statusLine.textContent = `${count} ${count === 1 ? 'evaluation' : 'evaluations'} recorded.`;
            } else {
                statusLine.textContent = data.enabled
                    ? 'No sentiment snapshot learned yet for this playthrough.'
                    : 'Sentiments are off for this NPC.';
            }

            if (data.settings && typeof data.settings === 'object') {
                const s = data.settings;
                const fade = Number(s.fade_days) === 0 ? 'never fades' : `fades over ${s.fade_days} game days`;
                settingsLine.textContent = `Effective settings: reaction ${s.reaction_strength} (floor ${s.min_reaction}), ${fade}, prompt shows up to ${s.prompt_feelings} feelings at or above ${s.prompt_min_feeling}.`;
                settingsLine.hidden = false;
            } else {
                settingsLine.hidden = true;
            }

            labelsRow.replaceChildren();
            const labels = Array.isArray(data.labels) ? data.labels : [];
            if (labels.length === 0) {
                labelsRow.append(el('span', { class: 'synth-muted', text: 'No sentiment label yet.' }));
            } else {
                for (const label of labels) {
                    const name = String(label?.displayName || label?.type || '');
                    if (!name) continue;
                    labelsRow.append(el('span', { class: 'synth-chip', text: name }));
                }
            }

            vectorList.replaceChildren();
            zeroList.replaceChildren();
            const fadeRaw = data.fade;
            const validFade = fadeRaw && typeof fadeRaw === 'object'
                && fadeRaw.last && typeof fadeRaw.last.vector === 'object' && Array.isArray(fadeRaw.last.labels)
                && Number.isSafeInteger(fadeRaw.elapsed_gamets) && typeof fadeRaw.elapsed === 'string'
                && Number.isSafeInteger(fadeRaw.faded_percent) && typeof fadeRaw.fade_days === 'number';
            const faded = validFade ? fadeRaw : null;
            const wasValue = (dimension, currentValue) => {
                if (!faded) return null;
                const prev = Math.max(0, Math.min(100, Number(faded.last.vector[dimension]) || 0));
                return prev > currentValue ? prev : null;
            };
            const drawRow = (dimension, value) => {
                const before = wasValue(dimension, value);
                const bar = el('span', {
                    class: HOSTILE.has(dimension) ? 'synth-sentiment-bar is-hostile' : 'synth-sentiment-bar',
                });
                bar.style.width = `${value}%`;
                const track = el('span', { class: 'synth-sentiment-track' });
                if (before !== null) {
                    const ghost = el('span', {
                        class: HOSTILE.has(dimension) ? 'synth-sentiment-was is-hostile' : 'synth-sentiment-was',
                    });
                    ghost.style.width = `${before}%`;
                    track.append(ghost);
                }
                track.append(bar);
                return el('div', {
                    class: before !== null ? 'synth-sentiment-row is-faded' : 'synth-sentiment-row',
                    role: 'img',
                    'aria-label': before === null
                        ? `${dimension} ${value} of 100`
                        : `${dimension} ${value} of 100, ${before} at the last interaction`,
                },
                    el('span', { class: 'synth-sentiment-name', text: dimension }),
                    track,
                    el('span', { class: 'synth-sentiment-value', text: before === null ? String(value) : `${before}→${value}` })
                );
            };
            if (data.status === 'learned' && data.vector && typeof data.vector === 'object') {
                const entries = Object.entries(data.vector)
                    .map(([k, v]) => [k, Math.max(0, Math.min(100, Number(v) || 0))])
                    .sort((a, b) => (b[1] - a[1]) || ((wasValue(b[0], b[1]) || 0) - (wasValue(a[0], a[1]) || 0)));
                const visible = entries.filter(([dimension, value]) => value > 0 || wasValue(dimension, value) !== null);
                const zero = entries.filter(([dimension, value]) => value === 0 && wasValue(dimension, value) === null);
                for (const [dimension, value] of visible) {
                    vectorList.append(drawRow(dimension, value));
                }
                for (const [dimension, value] of zero) {
                    zeroList.append(drawRow(dimension, value));
                }
                vectorList.hidden = visible.length === 0;
                zeroSummary.textContent = `Zero Feelings (${zero.length})`;
                zeroDetails.hidden = zero.length === 0;
                if (faded) {
                    const labelNames = items => items.map(item => typeof item?.displayName === 'string' ? item.displayName : String(item?.type ?? '')).filter(Boolean);
                    const thenLabels = labelNames(faded.last.labels);
                    const nowLabels = labelNames(labels);
                    const changed = thenLabels.join('|') !== nowLabels.join('|')
                        ? ` Labels at the last interaction: ${thenLabels.length ? thenLabels.join(', ') : 'none'}.`
                        : '';
                    const days = `${faded.fade_days} game ${faded.fade_days === 1 ? 'day' : 'days'}`;
                    fadeLine.textContent = faded.elapsed_gamets === 0
                        ? 'Last interaction with the player: just now; nothing has faded yet.'
                        : `Last interaction with the player: ${faded.elapsed} of game time ago. `
                            + (faded.fade_days === 0
                                ? 'Fade Time is off, so nothing fades.'
                                : `Since then the feelings have faded ${faded.faded_percent}% of the way to zero (Fade Time ${days}); pale bars show the values at that interaction.`)
                            + changed;
                    fadeLine.hidden = false;
                } else {
                    fadeLine.hidden = true;
                }
            } else {
                vectorList.hidden = true;
                zeroDetails.hidden = true;
                fadeLine.hidden = true;
            }

            const history = Array.isArray(data.history) ? data.history : [];
            const historyList = historyDetails.querySelector('.synth-sentiments-history-list');
            historyList.replaceChildren();
            if (history.length > 0) {
                for (const snap of history) {
                    const top = Object.entries(snap.vector || {})
                        .filter(([, v]) => Number(v) > 0)
                        .sort((a, b) => Number(b[1]) - Number(a[1]))
                        .slice(0, 4)
                        .map(([k, v]) => `${k} ${v}`)
                        .join(', ');
                    historyList.append(el('li', {
                        text: `Evaluations ${snap.evaluations}: ${top || 'all 0'}`,
                    }));
                }
                historyDetails.hidden = false;
            } else {
                historyDetails.hidden = true;
            }

            const job = data.recalculation;
            recalcBtn.hidden = !data.enabled && !job;
            cancelBtn.hidden = !job;
            if (job && Number.isSafeInteger(job.evaluations)) {
                const total = Number.isSafeInteger(job.estimated_evaluations) ? ` of about ${job.estimated_evaluations}` : '';
                recalcStatus.textContent = `Recalculating in the background: ${job.evaluations}${total} evaluations done, ${job.requests ?? 0} model requests. Current feelings remain active until it finishes.`;
            } else if (!recalcBusy) {
                recalcStatus.textContent = '';
            }
        };

        const load = async () => {
            try {
                const data = await requestJson(sentimentsUrl, { signal: AbortSignal.timeout(30000) });
                render(data);
            } catch (error) {
                if (disposed) return;
                vectorList.hidden = true;
                zeroDetails.hidden = true;
                fadeLine.hidden = true;
                renderSeededOthers(null);
                stateBadge.textContent = 'Unavailable';
                statusLine.textContent = `Could not load sentiments (${safeMessage(error, 'request failed')}).`;
            }
        };

        const runRecalc = async (work) => {
            if (recalcBusy || disposed) return;
            recalcBusy = true;
            try {
                await work();
            } catch (error) {
                recalcStatus.textContent = `Recalculation could not be handled (${safeMessage(error, 'request failed')}).`;
            } finally {
                try {
                    await load();
                } finally {
                    recalcBusy = false;
                }
            }
        };

        recalcBtn.addEventListener('click', () => runRecalc(async () => {
            recalcStatus.textContent = 'Counting items to evaluate…';
            const estimate = await requestJson(recalcUrl, { signal: AbortSignal.timeout(60000) });
            const count = Number.isSafeInteger(estimate?.estimated_evaluations) ? estimate.estimated_evaluations : null;
            if (count === null) throw new Error('the estimate could not be read');
            const budget = Number.isSafeInteger(estimate.hourly_budget_left) && estimate.hourly_budget_left < count
                ? ` The worker may make ${estimate.hourly_budget_left} more requests this hour, so uncached answers will spread across hours.`
                : '';
            const amount = `${estimate.complete ? '' : 'at least '}${count} ${count === 1 ? 'evaluation' : 'evaluations'}`;
            const ok = window.confirm(
                `Recalculate ${npcName}'s feelings toward the player from the start of their history using the current settings?\n\n`
                + `This replays ${amount} (at most that many model requests). Cached answers are free, so replays after parameter edits cost almost nothing.${budget}\n\n`
                + 'It runs in the background while current feelings remain active.'
            );
            if (!ok) {
                recalcStatus.textContent = 'Nothing was queued.';
                return;
            }
            await requestJson(recalcUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Synth-Request': recalcMarker },
                body: JSON.stringify({ confirm: true }),
                signal: AbortSignal.timeout(60000),
            });
            recalcStatus.textContent = 'Recalculation queued.';
        }));

        cancelBtn.addEventListener('click', () => runRecalc(async () => {
            if (!window.confirm(`Cancel the pending recalculation for ${npcName}? Current feelings will remain unchanged.`)) {
                return;
            }
            await requestJson(recalcUrl, {
                method: 'DELETE',
                headers: { 'X-Synth-Request': recalcMarker },
                signal: AbortSignal.timeout(15000),
            });
            recalcStatus.textContent = 'Recalculation cancelled.';
        }));

        reportBtn.addEventListener('click', async () => {
            if (reportBusy || disposed) return;
            const tab = window.open('', '_blank');
            if (tab) {
                try { tab.document.title = 'Sentiment Report'; } catch { /* ignore cross-origin */ }
            }
            const fetchReport = async (init) => {
                const response = await fetch(reportUrl, { cache: 'no-store', credentials: 'same-origin', ...init });
                if (!response.ok) {
                    const errBody = await response.json().catch(() => ({}));
                    throw new Error(errBody.error || `The API returned HTTP ${response.status}.`);
                }
                return {
                    html: await response.text(),
                    uncached: response.headers.get('X-Synth-Sentiment-Uncached') ?? '0',
                };
            };

            reportBusy = true;
            reportStatus.textContent = 'Building the detailed report from the cache…';
            try {
                let report = await fetchReport({ signal: AbortSignal.timeout(120000) });
                const missing = Number.parseInt(report.uncached, 10) || 0;
                if (missing > 0) {
                    const most = Math.min(missing, reportMaxRequests);
                    const ask = window.confirm(
                        `The cache does not hold every answer: ${report.uncached} ${missing === 1 ? 'evaluation is' : 'evaluations are'} not cached yet, so the free report stops there.\n\n`
                        + `Ask the decision model for them now? That makes up to ${most} model ${most === 1 ? 'request' : 'requests'} (within the hourly budget). Cancel opens the free cache-only report.`
                    );
                    if (ask) {
                        reportStatus.textContent = 'Asking the decision model for missing answers…';
                        report = await fetchReport({
                            method: 'POST',
                            headers: {
                                Accept: 'text/html',
                                'Content-Type': 'application/json',
                                'X-Synth-Request': reportMarker,
                            },
                            body: JSON.stringify({ confirm: true }),
                            signal: AbortSignal.timeout(660000),
                        });
                    }
                }
                const blobUrl = URL.createObjectURL(new Blob([report.html], { type: 'text/html' }));
                setTimeout(() => URL.revokeObjectURL(blobUrl), 600000);
                if (tab && !tab.closed) {
                    tab.location.href = blobUrl;
                    reportStatus.textContent = 'Detailed report opened in a new tab.';
                } else {
                    const link = el('a', { href: blobUrl, target: '_blank', rel: 'noopener', text: 'Open the report' });
                    reportStatus.replaceChildren('The browser blocked the new tab. ', link);
                }
            } catch (error) {
                if (tab && !tab.closed) tab.close();
                reportStatus.textContent = `The report could not be built (${safeMessage(error, 'request failed')}).`;
            } finally {
                reportBusy = false;
            }
        });

        refreshBtn.addEventListener('click', () => {
            void load();
        });

        void load();

        return {
            reload: load,
            dispose() {
                disposed = true;
            },
        };
    }

    const scan = (root = document) => {
        const nodes = root.querySelectorAll ? root.querySelectorAll('[data-npc-sentiments]') : [];
        for (const node of nodes) {
            if (mounted.has(node)) continue;
            const playthroughId = node.dataset.playthroughId || '';
            const sourceId = Number(node.dataset.sourceId || 0);
            if (!playthroughId || !Number.isInteger(sourceId) || sourceId <= 0) continue;
            mounted.add(node);
            mount(node, {
                playthroughId,
                sourceId,
                npcName: node.dataset.npcName || '',
                apiBase: node.dataset.apiBase || '',
            });
        }
    };

    window.SynthNpcSentiments = { mount, scan };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => scan());
    } else {
        scan();
    }
    if (typeof MutationObserver === 'function' && document.body) {
        new MutationObserver(() => scan()).observe(document.body, { childList: true, subtree: true });
    }
})();
