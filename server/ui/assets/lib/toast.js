/**
 * SynthUi.status and SynthUi.toast: the two ways SYNTH pages report progress.
 * - status(node, text, kind): writes a status line in place. kind 'error' makes it role="alert", anything else
 *   role="status". The kind is also written as data-kind, so app.css can colour it (.synth-status[data-kind]).
 * - toast(text, {scope, duration, kind}): fills #toast .message inside scope (default: the document), adds 'show', and
 *   removes it after duration milliseconds (default 5000). A newer toast restarts the timer. It does nothing when the
 *   page has no #toast (components/ui.twig toast() writes one).
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    const status = (node, text, kind = 'status') => {
        if (!node) return node;
        node.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        node.dataset.kind = kind;
        node.textContent = text;
        return node;
    };

    const timers = new WeakMap();
    const toast = (text, {scope = document, duration = 5000, kind = 'status'} = {}) => {
        const box = scope.querySelector('#toast');
        if (!box) return;
        box.querySelector('.message').textContent = text;
        box.dataset.kind = kind;
        box.classList.add('show');
        clearTimeout(timers.get(box));
        timers.set(box, setTimeout(() => box.classList.remove('show'), duration));
    };

    SynthUi.status = status;
    SynthUi.toast = toast;
})();
