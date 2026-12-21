/**
 * System Health (templates/control-health.twig): the readiness answer of /api/v1/health as cards and its granular
 * checks (/api/v1/health?check=all) as a table, refreshed every 10 seconds while the page is open. Read-only.
 * A degraded server answers 503 with the same JSON, so the answers are read with SynthUi.api.send, not json.
 */
SynthUi.page('system-health', ctx => {
    'use strict';
    const {root, h, api, status, signal, url} = ctx;
    const summary = root.querySelector('[data-health-summary]');
    const grid = root.querySelector('[data-health-grid]');
    const failure = root.querySelector('[data-health-error]');
    const checks = root.querySelector('[data-health-checks]');
    const endpoint = url.root('/health');

    const labels = {
        service: 'Service', status: 'Overall status', version: 'Version', build: 'Build',
        database: 'Database', database_encoding: 'Database encoding',
        database_encoding_supported: 'Encoding supported', schema: 'Schema current', catalog: 'Catalog content',
        background_processor: 'Background worker', background_port: 'Background port',
        timestamp: 'Checked at',
    };
    const checkNames = {db: 'Database', 'api-keys': 'API keys', npcs: 'NPCs', catalog: 'Catalog content', llm: 'LLM provider'};

    const tone = value => {
        if (value === true || value === 'ok') return 'synth-good';
        if (value === false || value === 'unhealthy' || value === 'degraded' || value === 'empty') return 'synth-bad';
        return '';
    };
    const shown = value => (typeof value === 'boolean' ? (value ? 'Ready' : 'Unavailable') : String(value ?? 'Unknown'));

    const checkDetail = (name, c) => {
        if (c.skipped) return 'Skipped: the database check failed.';
        if (c.error) return String(c.error);
        if (name === 'db') return c.database_encoding_supported ? 'Connected, UTF-8 encoding.' : 'Connected.';
        if (name === 'api-keys') return c.api_keys_configured + ' key(s) saved' + (c.api_keys_configured ? '.' : '; fine for local providers, add one for hosted ones.');
        if (name === 'npcs') return c.npcs_available + ' NPC profile(s)' + (c.npcs_available ? '.' : '; none yet, register one in game or import one.');
        if (name === 'catalog') return c.catalog_counts.bio_templates + ' biographies, ' + c.catalog_counts.worldknowledge_articles
            + ' World Knowledge articles, ' + c.catalog_counts.item_descriptions + ' item descriptions.';
        if (name === 'llm') return c.llm_connectors_configured + ' connector(s); ' + c.llm_endpoints_reachable + ' of ' + c.llm_endpoints_checked
            + ' local endpoint(s) accept a connection' + (c.llm_hosted_unchecked ? '; ' + c.llm_hosted_unchecked + ' hosted not probed.' : '.');
        return '';
    };

    const renderSummary = (data, ok) => {
        grid.replaceChildren(...Object.entries(labels).map(([key, label]) => h('div', {class: 'synth-card'},
            h('p', {class: 'synth-stat-label', text: label}),
            h('div', {class: ('synth-stat-value ' + tone(data[key])).trim(), text: shown(data[key])}))));
        status(summary, ok ? 'Live status from the health endpoint.' : 'The health endpoint reported a degraded state.', ok ? 'status' : 'error');
        failure.hidden = !data.error;
        failure.textContent = data.error ? String(data.error) : '';
    };

    const renderChecks = data => {
        const rows = Object.entries(checkNames).filter(([name]) => data?.checks?.[name]).map(([name, label]) => {
            const c = data.checks[name];
            const state = ['ok', 'warning', 'error'].includes(c.status) ? c.status : '';
            return h('tr', {}, h('td', {text: label}),
                h('td', {}, h('span', {class: 'synth-pill' + (state ? ' is-' + state : ''), text: String(c.status || 'unknown')})),
                h('td', {text: checkDetail(name, c)}));
        });
        checks.replaceChildren(...rows);
    };

    const unreachable = () => checks.replaceChildren(h('tr', {}, h('td', {text: 'Checks'}),
        h('td', {}, h('span', {class: 'synth-pill is-error', text: 'unreachable'})),
        h('td', {text: 'The server did not answer the granular health request.'})));

    let running = false;
    const refresh = async () => {
        if (running) return;
        running = true;
        try {
            const [overall, granular] = await Promise.allSettled([
                api.send(endpoint, {signal}),
                api.send(endpoint + '?check=all', {signal}),
            ]);
            if (overall.status === 'fulfilled' && overall.value.readable && overall.value.data) {
                renderSummary(overall.value.data, overall.value.ok);
            } else if (overall.reason?.name !== 'AbortError') {
                status(summary, 'Health check failed.', 'error');
                failure.hidden = false;
                failure.textContent = overall.reason?.message || 'The health endpoint sent an answer this page cannot read.';
            }
            if (granular.status === 'fulfilled' && granular.value.readable) renderChecks(granular.value.data);
            else if (granular.reason?.name !== 'AbortError') unreachable();
        } finally {
            running = false;
        }
    };

    root.querySelector('[data-health-refresh]').addEventListener('click', refresh);
    refresh();
    const timer = window.setInterval(refresh, 10000);
    return () => window.clearInterval(timer);
});
