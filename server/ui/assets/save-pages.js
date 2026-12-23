// Keep the confirmed page visible until its replacement is complete.
// Optional on the page: data-saves-pager hides the pager while one page holds every save, data-empty-text replaces the
// empty-list line, and onTotal receives the save count after each read.
window.SynthSavePages = function (ctx, panel, order, renderRow, refreshActive, onTotal) {
    'use strict';
    const {api, url, status, signal, root} = ctx;
    const size = 25;
    const find = selector => panel.querySelector(selector);
    const line = find('[data-saves-status]');
    const region = find('[data-saves-region]');
    const rows = region.querySelector('tbody');
    const previous = find('[data-saves-prev]');
    const next = find('[data-saves-next]');
    const refresh = find('[data-saves-refresh]');
    const pager = find('[data-saves-pager]');
    const dialog = panel.closest('dialog');
    let sequence = 0, offset = 0, total = 0, retry = null, range = '';

    async function load(requested) {
        const token = ++sequence;
        const current = () => token === sequence && !signal.aborted && (!dialog || dialog.open);
        const pressed = document.activeElement;
        previous.disabled = next.disabled = true;
        status(line, 'Loading saved playthroughs…');
        try {
            for (let attempt = 0; attempt < 2; attempt++) {
                const list = await api.json(url.edit('/playthrough-profile') +
                    `?limit=${size}&offset=${requested}&order=${order}`, {signal});
                if (!current()) return;
                if (list.limit !== size || list.offset !== requested || !Number.isSafeInteger(list.total) || list.total < 0 ||
                    !Array.isArray(list.items) || list.items.length !== Math.min(size, Math.max(0, list.total - requested))) {
                    throw new Error('Incomplete page');
                }
                // A removal can put the requested page beyond the end. Recheck once.
                if (list.total && requested >= list.total) {
                    requested = Math.floor((list.total - 1) / size) * size;
                    if (attempt) throw new Error('List changed');
                    continue;
                }
                rows.replaceChildren(...list.items.map(renderRow));
                region.hidden = !list.total;
                region.scrollTop = 0;
                offset = list.total ? requested : 0;
                total = list.total;
                retry = null;
                range = total ? `${offset + 1}–${offset + list.items.length} of ${total} saved playthroughs.` : (line.dataset.emptyText || 'No playthroughs saved yet.');
                status(line, range);
                if (pager) pager.hidden = total <= size;
                onTotal?.(total);
                break;
            }
        } catch {
            if (!current()) return;
            retry = requested;
            status(line, (range ? range + ' ' : '') + 'Could not load saves. Select Retry.', 'error');
        } finally {
            if (current()) {
                previous.disabled = offset === 0;
                next.disabled = offset + size >= total;
                refresh.textContent = retry === null ? 'Refresh' : 'Retry';
                if ((pressed === previous || pressed === next) && document.activeElement === document.body) {
                    (retry !== null || pressed.disabled ? refresh : pressed).focus();
                }
            }
        }
    }

    previous.addEventListener('click', () => load(offset - size));
    next.addEventListener('click', () => load(offset + size));
    refresh.addEventListener('click', () => {
        refreshActive?.();
        load(retry ?? offset);
    });
    if (!dialog) {
        refreshActive?.();
        load(0);
        return;
    }

    const opener = root.querySelector('[data-home-saves]');
    find('[data-saves-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        if (dialog.open || signal.aborted) return;
        sequence++;
        opener.focus();
    });
    opener.addEventListener('click', () => {
        if (signal.aborted || dialog.open) return;
        offset = total = 0;
        retry = null;
        range = '';
        refresh.textContent = 'Refresh';
        region.hidden = true;
        rows.replaceChildren();
        dialog.showModal();
        load(0);
    });
};
