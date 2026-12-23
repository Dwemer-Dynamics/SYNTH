/**
 * SynthUi.guard: one unsaved-changes guard per document.
 * guard(isBlocked) registers a check and returns a function that removes it. While any registered check returns true,
 * leaving the page asks the browser's own "Leave site?" question (beforeunload with preventDefault). Nothing else is
 * intercepted.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    const checks = new Set();
    window.addEventListener('beforeunload', event => {
        for (const check of checks) {
            if (check()) { event.preventDefault(); return; }
        }
    });

    const guard = isBlocked => {
        // Each registration is its own entry, so the same function registered twice is removed one call at a time.
        const entry = () => isBlocked();
        checks.add(entry);
        return () => { checks.delete(entry); };
    };

    SynthUi.guard = guard;
})();
