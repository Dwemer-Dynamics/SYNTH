/**
 * SynthUi.dom: HTML escaping and a small DOM builder shared by the SYNTH dashboard pages.
 * Classic script, no dependencies; layouts/shell.twig loads it first of the ui/assets/lib files.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    const ENTITIES = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'};
    // null and undefined become '', everything else is stringified, and & < > " ' are replaced.
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ENTITIES[c]);

    /*
     * h(tag, attrs, ...children) builds an element. Every value enters as a text node or an attribute value, never as markup.
     * attrs: 'class' sets className, 'text' sets textContent, true writes an empty attribute, and false, null and undefined
     * (and an empty 'title') are skipped; anything else is written with setAttribute as a string.
     * children: nested arrays are flattened; null, undefined and false are skipped; Nodes are appended; other values become text.
     */
    const h = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        Object.entries(attrs).forEach(([key, value]) => {
            if (value === false || value === null || value === undefined || (key === 'title' && value === '')) return;
            if (key === 'class') node.className = value;
            else if (key === 'text') node.textContent = value;
            else node.setAttribute(key, value === true ? '' : String(value));
        });
        children.flat(Infinity).forEach(child => {
            if (child !== null && child !== undefined && child !== false) node.append(child instanceof Node ? child : String(child));
        });
        return node;
    };

    const qs = (selector, scope = document) => scope.querySelector(selector);
    const qsa = (selector, scope = document) => [...scope.querySelectorAll(selector)];

    // Format an ISO timestamp or Unix epoch into local time ("Dec\u00a021,\u00a02026 5:58\u00a0PM"),
    // using non-breaking spaces inside the date and time so table cells never wrap mid-date or mid-time.
    const formatLocalTime = value => {
        if (value === null || value === undefined || value === '' || typeof value === 'boolean') return '';
        let date = null;
        if (value instanceof Date) {
            date = value;
        } else if (typeof value === 'number') {
            if (!Number.isFinite(value)) return '';
            date = new Date(Math.abs(value) < 1e12 ? value * 1000 : value);
        } else {
            const raw = String(value).trim();
            if (!raw) return '';
            if (/^-?\d+(?:\.\d+)?$/.test(raw)) {
                const num = Number(raw);
                if (!Number.isFinite(num)) return '';
                date = new Date(Math.abs(num) < 1e12 ? num * 1000 : num);
            } else {
                const normalized = /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:\.\d+)?$/.test(raw)
                    ? raw.replace(' ', 'T') + 'Z'
                    : raw;
                date = new Date(normalized);
            }
        }
        if (!date || !Number.isFinite(date.getTime())) return '';
        const datePart = date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s+/g, '\u00a0');
        const timePart = date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s+/g, '\u00a0');
        return `${datePart} ${timePart}`;
    };

    // Build the shared dialog header bar (title left, close button right).
    const dialogHead = (title, onClose, attrs = {}) => {
        const {level = 'h2', className = '', ...rest} = attrs;
        const titleAttrs = {...rest, class: className || undefined, text: title};
        const close = h('button', {type: 'button', class: 'synth-dialog-close', 'aria-label': 'Close', text: '×'});
        if (typeof onClose === 'function') close.addEventListener('click', onClose);
        return h('div', {class: 'synth-dialog-head'}, h(level, titleAttrs), close);
    };

    SynthUi.dom = Object.freeze({escape, h, el: h, qs, qsa, formatLocalTime, dialogHead});
    SynthUi.escape = escape;
    SynthUi.h = h;
    SynthUi.formatLocalTime = formatLocalTime;
    SynthUi.dialogHead = dialogHead;
})();
