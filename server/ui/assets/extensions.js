/**
 * Extensions (templates/extensions.twig): GET /api/v1/extensions lists them; Enable and Disable send
 * POST /api/v1/extensions/{id}/enable|disable and read the list again. An invalid manifest cannot be enabled.
 */
SynthUi.page('extensions', ctx => {
    'use strict';
    const {root, h, api, status, toast, signal, url} = ctx;
    const line = root.querySelector('[data-status]');
    const region = root.querySelector('[data-region]');
    const rows = root.querySelector('[data-rows]');
    const LABELS = {enabled: ['Enabled', 'is-ok'], disabled: ['Disabled', ''], invalid: ['Invalid manifest', 'is-error'],
        load_failed: ['Failed to load', 'is-error'], auto_disabled: ['Switched off after failures', 'is-warning']};

    const load = async () => {
        try {
            const items = (await api.json(url.root('/extensions'), {signal})).extensions ?? [];
            rows.replaceChildren(...items.map(item => {
                const [label, kind] = LABELS[item.status] ?? ['Unknown', ''];
                const button = h('button', {type: 'button', class: 'btn-sm' + (item.enabled ? '' : ' btn-primary'), text: item.enabled ? 'Disable' : 'Enable',
                    disabled: item.status === 'invalid'});
                button.addEventListener('click', async () => {
                    button.disabled = true;
                    try {
                        await api.json(url.root('/extensions/' + encodeURIComponent(item.id) + '/' + (item.enabled ? 'disable' : 'enable')),
                            {method: 'POST', purpose: api.EDIT, signal});
                        toast((item.name || item.id) + (item.enabled ? ' disabled.' : ' enabled.'));
                        await load();
                    } catch (error) {
                        if (error?.name === 'AbortError') return;
                        button.disabled = false;
                        toast(error.message || 'That change could not be applied.', {kind: 'error'});
                    }
                });
                return h('tr', {},
                    h('td', {}, h('strong', {text: item.name || item.id}), item.description ? h('div', {class: 'synth-muted', text: item.description}) : ''),
                    h('td', {class: 'synth-mono', text: item.version ? 'v' + item.version : ''}),
                    h('td', {}, h('span', {class: 'synth-pill ' + kind, text: label})),
                    h('td', {}, button));
            }));
            region.hidden = items.length === 0;
            status(line, items.length ? '' : 'No extensions are installed.');
        } catch (error) {
            if (error?.name !== 'AbortError') status(line, error.message || 'The extension list could not be read.', 'error');
        }
    };
    load();
});
