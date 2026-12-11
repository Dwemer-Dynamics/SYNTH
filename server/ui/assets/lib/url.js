/**
 * SynthUi.url: page and API URL builders from the data-ui-base, data-api-base and data-api-root attributes that
 * layouts/page.twig writes on every page root (.synth-page-root).
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    // Query values that are '', null or undefined are left out, so optional filters never appear as empty parameters.
    const query = (params = {}) => {
        const search = new URLSearchParams();
        Object.entries(params).forEach(([key, value]) => {
            if (value !== '' && value !== null && value !== undefined) search.set(key, String(value));
        });
        return search.toString();
    };

    /*
     * for(root) binds the builders to one page root:
     * - ui(path, params): data-ui-base + path, plus '?' and the query when any parameter is left.
     *   ui('/', {section: 'control', tab: 'health'}) gives '<ui-base>/?section=control&tab=health'.
     * - edit(path): data-api-base + path. data-api-base is <app>/api/v1/edit (the generic edit API).
     * - root(path): data-api-root + path, the API root <app>/api/v1, for routes outside /edit (/health, /editing/...).
     */
    const bind = root => {
        const data = root?.dataset || {};
        return Object.freeze({
            ui: (path = '/', params = {}) => {
                const search = query(params);
                return (data.uiBase || '') + path + (search ? '?' + search : '');
            },
            edit: (path = '') => (data.apiBase || '') + path,
            root: (path = '') => (data.apiRoot || '') + path,
        });
    };

    SynthUi.url = Object.freeze({query, for: bind});
})();
