/**
 * SynthUi.page(key, init, options): the page-module bootstrap. Load it last of the ui/assets/lib files.
 *
 * 1. Finds the page root: options.root (a selector) or [data-page="<key>"]. No root: nothing runs.
 * 2. Calls init(ctx) once. ctx: {key, root, data (a copy of root.dataset), signal, url, api, guard, status, toast, h,
 *    escape}.
 * 3. On a real page exit (pagehide that is not a back/forward-cache entry), aborts ctx.signal and calls the dispose
 *    function init returned, if any.
 *
 * chevo's legacyRedirect option (#entity/ bookmarks of its old single-page editor) has no SYNTH counterpart: SYNTH's
 * old URLs are .php pages, which the server redirects ($legacyRedirect in ui/public/index.php).
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    const page = (key, init, options = {}) => {
        const root = document.querySelector(options.root || '[data-page="' + key + '"]');
        if (!root) return null;
        const controller = new AbortController();
        const ctx = Object.freeze({
            key, root, data: {...root.dataset}, signal: controller.signal,
            url: SynthUi.url.for(root), api: SynthUi.api, guard: SynthUi.guard,
            status: SynthUi.status, toast: SynthUi.toast, h: SynthUi.dom.h, escape: SynthUi.dom.escape,
        });
        const dispose = init(ctx);
        window.addEventListener('pagehide', event => {
            if (event.persisted) return;
            controller.abort();
            if (typeof dispose === 'function') dispose();
        });
        return ctx;
    };

    SynthUi.page = page;
})();
