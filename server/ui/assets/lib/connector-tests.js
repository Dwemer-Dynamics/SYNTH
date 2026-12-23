/**
 * SynthUi.connectorTests: the connector test of the Settings and Profiles pages, over the classic test endpoint
 * (ui/api/profile_connector_tests.php). It reads the plan (scope 'global', or 'profiles' narrowed to one profile), then
 * sends one test per connector, one after another, so a connector chosen in several slots is tested once. Call it only
 * from a button press: every test reaches a provider. Loaded by the pages that use it, after the shared library.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    // Preview the saved snapshot first. Only the explicit run button may start provider work.
    const saved = async ({endpoint, rows, line, signal}) => {
        const {h, status, api} = SynthUi;
        const dialog = rows.closest('dialog');
        const start = dialog.querySelector('[data-run-saved]');
        const owner = new AbortController();
        const stop = () => owner.abort();
        dialog.addEventListener('close', stop, {once: true});
        signal.addEventListener('abort', stop, {once: true});
        start.disabled = true;
        rows.replaceChildren();
        status(line, 'Reading saved settings…');
        try {
            signal.throwIfAborted();
            const {plan} = await api.json(endpoint + '?action=saved_plan&scope=global', {signal: owner.signal});
            owner.signal.throwIfAborted();
            const cells = new Map();
            rows.replaceChildren(...plan.slots.map(slot => {
                const result = h('td', {text: slot.job_key ? 'Ready' : 'Skipped · ' + slot.message});
                if (slot.job_key) {
                    if (!cells.has(slot.job_key)) cells.set(slot.job_key, []);
                    cells.get(slot.job_key).push(result);
                }
                return h('tr', {}, h('td', {text: slot.label}),
                    h('td', {class: 'synth-mono', text: slot.connector_id ? '#' + slot.connector_id : '—'}), result);
            }));
            const jobs = new Map(plan.jobs.map(job => [job.job_key, job]));
            if (jobs.size !== cells.size || [...jobs.keys()].some(key => !cells.has(key))) throw new Error();
            if (!jobs.size) {
                status(line, 'No saved connectors are ready.');
                return;
            }
            status(line, jobs.size + ' tests ready. Shared requests run once.');
            start.disabled = false;
            await new Promise(resolve => {
                start.addEventListener('click', resolve, {once: true, signal: owner.signal});
                owner.signal.addEventListener('abort', resolve, {once: true});
            });
            start.disabled = true;
            let passed = 0;
            let tested = 0;
            for (const [key, job] of jobs) {
                owner.signal.throwIfAborted();
                if (!dialog.open) return;
                const group = cells.get(key);
                status(line, 'Testing ' + (tested + 1) + ' of ' + jobs.size + '…');
                group.forEach(cell => { cell.textContent = 'Testing…'; });
                const response = await fetch(endpoint, {method: 'POST', cache: 'no-store', credentials: 'same-origin', redirect: 'error',
                    signal: owner.signal, headers: {Accept: 'application/json', 'X-Synth-Test': 'saved'},
                    body: new URLSearchParams({action: 'saved_test', scope: 'global', job: key, revision: job.revision})});
                const data = await response.json();
                owner.signal.throwIfAborted();
                if (response.status === 409) {
                    group.forEach(cell => { cell.textContent = 'Settings changed'; });
                    status(line, 'Stopped. Reopen the test to review the new saved settings.', 'error');
                    return;
                }
                const result = data?.result;
                if (!response.ok || data?.ok !== true || !['pass', 'fail'].includes(result?.status)) throw new Error();
                tested++;
                const good = result.status === 'pass';
                if (good) passed++;
                group.forEach(cell => {
                    cell.className = good ? '' : 'error';
                    cell.textContent = result.message + ' · ' + result.elapsed_ms + ' ms';
                });
            }
            status(line, passed + ' of ' + tested + ' tests passed. Skipped tasks were excluded.',
                passed === tested ? 'status' : 'error');
        } catch {
            if (!owner.signal.aborted) status(line, 'Test stopped. No confirmed result. Reopen to try again.', 'error');
        } finally {
            stop();
            start.disabled = true;
            dialog.removeEventListener('close', stop);
            signal.removeEventListener('abort', stop);
        }
    };


    /*
     * run({endpoint, scope, profileId, rows, line, signal}) fills rows (a <tbody>) with Task | Connector | Result and
     * writes progress and the outcome to line. Resolves {tested, failed}.
     */
    const run = async ({endpoint, scope, profileId, rows, line, signal}) => {
        if (scope === 'global') return saved({endpoint, rows, line, signal});
        const {h, status, api} = SynthUi;
        rows.replaceChildren();
        status(line, 'Reading the connectors…');
        const plan = (await api.json(endpoint + '?action=plan&scope=' + encodeURIComponent(scope), {signal})).plan ?? {};
        const profile = (plan.profiles ?? []).find(item => profileId === undefined || String(item.id) === String(profileId));
        if (!profile) {
            status(line, 'This profile was not found. Reload the page.', 'error');
            return {tested: 0, failed: 0};
        }
        const cells = new Map();
        rows.replaceChildren(...(profile.slots ?? []).map(slot => {
            const result = h('td', {text: slot.status === 'skipped' ? 'Skipped: ' + (slot.message || '') : slot.connector_id ? 'Waiting…' : (slot.message || 'No connector chosen')});
            if (slot.job_key) {
                if (!cells.has(slot.job_key)) cells.set(slot.job_key, []);
                cells.get(slot.job_key).push(result);
            }
            return h('tr', {}, h('td', {text: slot.label}), h('td', {class: 'synth-mono', text: slot.connector_id ? '#' + slot.connector_id : '—'}), result);
        }));
        const jobs = (plan.jobs ?? []).filter(job => cells.has(job.job_key));
        let failed = 0;
        for (const [index, job] of jobs.entries()) {
            status(line, `Testing ${index + 1} of ${jobs.length}…`);
            const response = await fetch(endpoint, {method: 'POST', cache: 'no-store', credentials: 'same-origin', signal,
                headers: {Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({action: 'test', type: job.type, id: String(job.id)})});
            const result = (await response.json().catch(() => null))?.result;
            const good = Boolean(result) && ['pass', 'warn'].includes(result.status);
            if (!good) failed += 1;
            const text = good ? `${result.status === 'pass' ? 'Answered' : 'Answered with a warning'} in ${result.elapsed_ms} ms${result.message ? ': ' + result.message : ''}`
                : 'Failed: ' + (result?.message || 'no answer');
            cells.get(job.job_key).forEach(cell => { cell.textContent = text; cell.className = good ? '' : 'error'; });
        }
        status(line, jobs.length ? (failed ? `${failed} of ${jobs.length} connectors failed.` : `All ${jobs.length} connectors answered.`)
            : 'No connector is chosen.', failed ? 'error' : 'status');
        return {tested: jobs.length, failed};
    };

    SynthUi.connectorTests = Object.freeze({run});
})();
