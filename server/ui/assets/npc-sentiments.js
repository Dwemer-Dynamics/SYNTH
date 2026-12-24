/**
 * Modular, DOM-safe Sentiments Relationships panel for the SYNTH NPC editor.
 *
 * Renders the 17-feeling NPC -> player vector, derived relationship labels (without evidence text),
 * effective settings summary, background recalculation controls, and the Detailed Report button.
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

    const HOSTILE = new Set(['Fear', 'Distrust', 'Resentment', 'Hate', 'Contempt', 'Jealousy']);
    const DEFAULT_RECALC_MARKER = 'relationship-sentiments-recalculation';
    const DEFAULT_REPORT_MARKER = 'relationship-sentiments-report';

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
            host.replaceChildren(el('p', { class: 'synth-muted', text: 'No active playthrough binding for sentiment relationships.' }));
            return null;
        }

        const basePath = `${apiBase}/playthrough/${encodeURIComponent(playthroughId)}/relationships/${encodeURIComponent(String(sourceId))}`;
        const sentimentsUrl = `${basePath}/player-sentiments`;
        const recalcUrl = `${basePath}/player-sentiments-recalculation`;
        const reportUrl = `${basePath}/player-sentiments-report`;

        const title = el('h3', { text: 'Feelings Toward The Player' });
        const stateBadge = el('span', { class: 'synth-badge', text: 'Loading…' });
        const header = el('div', { class: 'synth-sentiments-head' }, title, stateBadge);
        const statusLine = el('p', { class: 'synth-status', role: 'status', text: 'Loading sentiment relationships…' });
        const settingsLine = el('p', { class: 'synth-muted', hidden: true });
        const labelsRow = el('div', { class: 'synth-sentiments-labels', 'aria-label': 'Relationship labels' });
        const vectorList = el('div', { class: 'synth-sentiments-vector', 'aria-label': 'Sentiment feelings', hidden: true });
        const zeroList = el('div', { class: 'synth-sentiments-zero-list' });
        const zeroSummary = el('summary', { text: 'Zero Feelings (0)' });
        const zeroDetails = el('details', { class: 'synth-sentiments-zero', hidden: true }, zeroSummary, zeroList);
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

        const box = el('section', { class: 'synth-sentiments-box', 'aria-label': `Feelings of ${npcName} toward the player` },
            header,
            statusLine,
            settingsLine,
            labelsRow,
            vectorList,
            zeroDetails,
            actionsRow,
            recalcStatus,
            reportStatus,
            historyDetails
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

        const render = (data) => {
            if (disposed) return;
            const caps = data?.capabilities || {};
            if (typeof caps.recalculation_marker === 'string' && caps.recalculation_marker) recalcMarker = caps.recalculation_marker;
            if (typeof caps.report_marker === 'string' && caps.report_marker) reportMarker = caps.report_marker;
            if (Number.isSafeInteger(caps.report_max_requests)) reportMaxRequests = caps.report_max_requests;

            stateBadge.textContent = data.enabled ? 'Enabled' : 'Disabled';
            if (data.status === 'learned') {
                const count = Number(data.evaluations || 0);
                statusLine.textContent = `${count} ${count === 1 ? 'evaluation' : 'evaluations'} recorded.`;
            } else {
                statusLine.textContent = data.enabled
                    ? 'No sentiment snapshot learned yet for this playthrough.'
                    : 'Sentiment Relationships are off for this NPC.';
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
                labelsRow.append(el('span', { class: 'synth-muted', text: 'No relationship label yet.' }));
            } else {
                for (const label of labels) {
                    const name = String(label?.displayName || label?.type || '');
                    if (!name) continue;
                    labelsRow.append(el('span', { class: 'synth-chip', text: name }));
                }
            }

            vectorList.replaceChildren();
            zeroList.replaceChildren();
            const drawRow = (dimension, value) => {
                const bar = el('span', {
                    class: HOSTILE.has(dimension) ? 'synth-sentiment-bar is-hostile' : 'synth-sentiment-bar',
                });
                bar.style.width = `${value}%`;
                return el('div', {
                    class: 'synth-sentiment-row',
                    role: 'img',
                    'aria-label': `${dimension} ${value} of 100`,
                },
                    el('span', { class: 'synth-sentiment-name', text: dimension }),
                    el('span', { class: 'synth-sentiment-track' }, bar),
                    el('span', { class: 'synth-sentiment-value', text: String(value) })
                );
            };
            if (data.vector && typeof data.vector === 'object') {
                const entries = Object.entries(data.vector)
                    .map(([k, v]) => [k, Math.max(0, Math.min(100, Number(v) || 0))])
                    .sort((a, b) => b[1] - a[1]);
                const nonZero = entries.filter(([, value]) => value > 0);
                const zero = entries.filter(([, value]) => value === 0);
                for (const [dimension, value] of nonZero) {
                    vectorList.append(drawRow(dimension, value));
                }
                for (const [dimension, value] of zero) {
                    zeroList.append(drawRow(dimension, value));
                }
                vectorList.hidden = nonZero.length === 0;
                zeroSummary.textContent = `Zero Feelings (${zero.length})`;
                zeroDetails.hidden = zero.length === 0;
            } else {
                vectorList.hidden = true;
                zeroDetails.hidden = true;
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
                stateBadge.textContent = 'Unavailable';
                statusLine.textContent = `Could not load sentiment relationships (${safeMessage(error, 'request failed')}).`;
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
