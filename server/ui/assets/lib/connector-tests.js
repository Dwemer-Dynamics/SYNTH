/**
 * SynthUi.connectorTests: the connector test of the Settings and Profiles pages, over the classic test endpoint
 * (ui/api/profile_connector_tests.php). It reads the plan (scope 'global', or 'profiles' narrowed to one profile), then
 * sends one test per connector, one after another, so a connector chosen in several slots is tested once. Call it only
 * from a button press: every test reaches a provider. Loaded by the pages that use it, after the shared library.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    /*
     * run({endpoint, scope, profileId, rows, line, signal}) fills rows (a <tbody>) with Task | Connector | Result and
     * writes progress and the outcome to line. Resolves {tested, failed}.
     */
    const run = async ({endpoint, scope, profileId, rows, line, signal}) => {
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
