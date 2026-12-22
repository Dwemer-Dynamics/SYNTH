/**
 * Memories page edits (CHIM 4's roleplay-memory-edits.js): edit, forget and restore memories, History with Undo, Sync, and
 * the rebuild of an NPC's stored recollections.
 *
 * roleplay-memories.js only reads; it announces each rendered list, memory and recollection list with synth:memory-list,
 * synth:memory-detail and synth:memory-digests, and this script adds the controls. Every write is one POST to
 * /api/v1/edit/memory-edits with X-Synth-Request: memory-admin (managers/MemoryManager): edit (summary, people, tags, at the
 * row's revision), forget and restore (store legacy), undo, sync (wakes the memory workers) and digest.legacy (removes the
 * NPC's middle-term digest so the worker writes it again). GET memory-edits gives the waiting work and the change history.
 */
(() => {
    'use strict';
    const ADMIN = 'memory-admin';
    const ACTIONS = {edit: 'Edited', forget: 'Forgot', restore: 'Restored', undo: 'Undid a change', 'digest.rebuild': 'Rebuilt recollections'};
    const plural = n => `${n} memor${n === 1 ? 'y' : 'ies'}`;
    let current = null;

    const admin = (ctx, body) => ctx.api.json(ctx.url.edit('/memory-edits'), {method: 'POST', body, purpose: ADMIN, signal: ctx.signal});
    const message = error => error?.status === 409 ? 'Someone changed this memory meanwhile. It was reloaded; make the change again.' : error?.message || 'The server could not be reached. Nothing was changed.';

    // Toasts at the bottom right, each with an optional action (Undo) and a close button; they leave after 20 seconds.
    const toast = (h, text, action = null) => {
        let host = document.querySelector('.event-edit-toasts');
        if (!host) {
            host = h('div', {class: 'event-edit-toasts', role: 'status', 'aria-live': 'polite'});
            document.body.append(host);
        }
        const item = h('div', {class: 'event-edit-toast'}, h('span', {text}));
        if (action) {
            const button = h('button', {type: 'button', text: action.label});
            button.addEventListener('click', () => { item.remove(); action.run(); });
            item.append(button);
        }
        const close = h('button', {type: 'button', class: 'event-edit-toast-close', 'aria-label': 'Dismiss', text: '×'});
        close.addEventListener('click', () => item.remove());
        item.append(close);
        host.append(item);
        setTimeout(() => item.remove(), 20000);
    };

    // One dialog at a time: a head with the title and ×, a body, a result line and a footer with Cancel (or Close).
    const modal = (ctx, title, opener, closeLabel = 'Cancel') => {
        const {h, root} = ctx;
        document.querySelector('.memory-edit-dialog')?.remove();
        const body = h('div', {class: 'event-edit-body'});
        const result = h('p', {role: 'status', 'data-result': true});
        const cancel = h('button', {type: 'button', 'data-cancel': true, text: closeLabel});
        const x = h('button', {type: 'button', class: 'synth-dialog-close', 'data-close': true, 'aria-label': 'Close', text: '×'});
        const footer = h('footer', {class: 'event-actions synth-dialog-foot'}, cancel);
        const dialog = h('dialog', {class: 'control-dialog event-edit-dialog memory-edit-dialog', 'aria-labelledby': 'memory-edit-title'},
            h('header', {class: 'synth-dialog-head'}, h('h2', {id: 'memory-edit-title', text: title}), x), body, result, footer);
        const close = () => { dialog.close(); dialog.remove(); (opener?.isConnected ? opener : root).focus(); };
        cancel.addEventListener('click', close);
        x.addEventListener('click', close);
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        root.append(dialog);
        dialog.showModal();
        return {dialog, body, footer, result, close};
    };

    const undo = async (ctx, auditId) => {
        try {
            await admin(ctx, {action: 'undo', audit_id: Number(auditId)});
            toast(ctx.h, 'Change undone.');
            current?.reload();
        } catch (error) {
            toast(ctx.h, message(error));
        }
    };
    const done = (ctx, text, auditId) => {
        toast(ctx.h, text, auditId ? {label: 'Undo', run: () => undo(ctx, auditId)} : null);
        current?.reload();
    };

    /** The inspector: Edit, Forget or Restore for the memory shown. */
    document.addEventListener('synth:memory-detail', ({detail}) => {
        const {ctx, item, body, reopen} = detail;
        const {h} = ctx;
        const forgotten = item.status === 'forgotten';
        const edit = h('button', {type: 'button', 'data-edit': true, text: 'Edit'});
        const toggle = h('button', {type: 'button', 'data-status': true, text: forgotten ? 'Restore' : 'Forget'});
        body.prepend(h('div', {class: 'event-actions memory-edit-actions'},
            forgotten ? h('p', {class: 'memory-forgotten-note'}, h('span', {class: 'memory-forgotten', text: 'Forgotten'}), ' No NPC recalls this memory. Restore makes it remembered again.') : null,
            edit, toggle));
        toggle.addEventListener('click', async () => {
            toggle.disabled = true;
            try {
                const result = await admin(ctx, {action: forgotten ? 'restore' : 'forget', store: 'legacy', ids: [Number(item.rowid)]});
                done(ctx, forgotten ? 'Memory restored.' : 'Memory forgotten. No NPC will recall it.', result.audit_id);
            } catch (error) {
                toggle.disabled = false;
                toast(h, message(error));
            }
        });
        edit.addEventListener('click', () => {
            const view = modal(ctx, 'Edit memory', edit);
            const field = (label, control) => h('label', {class: 'memory-edit-field'}, label, control);
            const summary = h('textarea', {'data-field': 'summary', rows: '6', maxlength: '20000'});
            summary.value = item.summary ?? '';
            const companions = h('input', {'data-field': 'companions', maxlength: '2000', value: item.companions ?? ''});
            const tags = h('input', {'data-field': 'tags', maxlength: '2000', value: item.tags ?? ''});
            view.body.append(h('p', {class: 'muted', text: 'Changed text is embedded again for recall.'}),
                field('Text', summary), field('People', companions), field('Tags', tags));
            const save = h('button', {type: 'button', class: 'btn-save', text: 'Save'});
            view.footer.append(save);
            save.addEventListener('click', async () => {
                const fields = {};
                if (summary.value !== (item.summary ?? '')) fields.summary = summary.value;
                if (companions.value !== (item.companions ?? '')) fields.companions = companions.value;
                if (tags.value !== (item.tags ?? '')) fields.tags = tags.value;
                if (!Object.keys(fields).length) { view.close(); return; }
                save.disabled = true;
                view.result.textContent = 'Saving…';
                try {
                    const result = await admin(ctx, {action: 'edit', id: Number(item.rowid), revision: Number(item.revision ?? 0), fields});
                    view.close();
                    toast(h, 'Memory saved.', result.audit_id ? {label: 'Undo', run: () => undo(ctx, result.audit_id)} : null);
                    current?.reload();
                } catch (error) {
                    view.result.className = 'error';
                    view.result.textContent = message(error);
                    save.disabled = false;
                    if (error?.status === 409) { current?.reload(); reopen(); }
                }
            });
        });
    });

    /** The list: a "Manage memories" disclosure with Forget/Restore selected, History and Sync Now. */
    document.addEventListener('synth:memory-list', ({detail}) => {
        current = detail;
        const {ctx, timeline} = detail;
        const {h, api, url, signal} = ctx;
        const forgetSelected = h('button', {type: 'button', 'data-forget-selected': true, disabled: true, text: 'Forget selected'});
        const restoreSelected = h('button', {type: 'button', 'data-restore-selected': true, disabled: true, text: 'Restore selected'});
        const historyButton = h('button', {type: 'button', 'data-history': true, text: 'History'});
        const syncButton = h('button', {type: 'button', 'data-sync': true, text: 'Sync Now…'});
        const bar = h('div', {class: 'event-actions memory-edit-bar'}, forgetSelected, restoreSelected, historyButton, syncButton);
        const manage = h('details', {class: 'memory-manage'}, h('summary', {text: 'Manage memories'}), bar);
        timeline.querySelector('.memory-summary').after(manage);
        const selected = () => [...timeline.querySelectorAll('[data-select]:checked')].map(box => Number(box.dataset.select));
        const sync = () => {
            const n = selected().length;
            if (n) manage.open = true;
            for (const [button, label] of [[forgetSelected, 'Forget'], [restoreSelected, 'Restore']]) {
                button.disabled = n === 0;
                button.textContent = n ? `${label} selected (${n})` : `${label} selected`;
            }
        };
        timeline.addEventListener('change', event => { if (event.target.matches('[data-select]')) sync(); });
        for (const [button, key] of [[forgetSelected, 'forget'], [restoreSelected, 'restore']]) {
            button.addEventListener('click', async () => {
                button.disabled = true;
                try {
                    const result = await admin(ctx, {action: key, store: 'legacy', ids: selected()});
                    const n = Number(result.changed ?? 0);
                    done(ctx, `${key === 'forget' ? 'Forgot' : 'Restored'} ${plural(n)}.`, result.audit_id);
                } catch (error) {
                    toast(h, message(error));
                    sync();
                }
            });
        }
        syncButton.addEventListener('click', async () => {
            const view = modal(ctx, 'Sync Memories Now', syncButton);
            view.body.replaceChildren(h('p', {role: 'status', text: 'Reading what is waiting…'}));
            try {
                const waiting = (await api.json(url.edit('/memory-edits'), {signal})).status ?? {};
                view.body.replaceChildren(h('p', {text: 'Processes new events, diaries and memories now instead of waiting for the next run.'}),
                    h('ul', {class: 'event-edit-list'},
                        h('li', {text: `Diary copies: ${Number(waiting.uncopied_diaries ?? 0)} waiting`}),
                        h('li', {text: `Embeddings: ${Number(waiting.missing_embeddings ?? 0)} waiting`})));
                const go = h('button', {type: 'button', class: 'btn-secondary', text: 'Sync Now'});
                view.footer.append(go);
                go.addEventListener('click', async () => {
                    go.disabled = true;
                    try {
                        const result = await admin(ctx, {action: 'sync'});
                        if (!result.woken?.length) {
                            view.result.className = 'error';
                            view.result.textContent = 'Background processing is not running. Restart SYNTH in DwemerDistro to start it, then sync.';
                            go.disabled = false;
                            return;
                        }
                        view.close();
                        toast(h, 'Sync started. Refresh in a minute to see new memories.');
                    } catch (error) {
                        view.result.className = 'error';
                        view.result.textContent = message(error);
                        go.disabled = false;
                    }
                });
            } catch (error) {
                view.body.replaceChildren(h('p', {class: 'error', role: 'alert', text: message(error)}));
            }
        });
        historyButton.addEventListener('click', async () => {
            const view = modal(ctx, 'Memory History', historyButton, 'Close');
            try {
                const items = (await api.json(url.edit('/memory-edits'), {signal})).history ?? [];
                if (!items.length) {
                    view.body.replaceChildren(h('p', {text: 'No memory was edited or forgotten in this playthrough yet.'}));
                    return;
                }
                view.body.replaceChildren(h('ul', {class: 'event-edit-recent'}, items.map(item => {
                    const n = Array.isArray(item.target_ids) ? item.target_ids.length : 0;
                    const canUndo = item.action !== 'undo' && !item.undone_by;
                    const when = SynthUi.formatLocalTime(item.created_at).replace(/ /g, ' ');
                    const button = canUndo ? h('button', {type: 'button', 'data-undo': String(item.id), text: 'Undo'}) : null;
                    button?.addEventListener('click', () => { button.disabled = true; view.close(); undo(ctx, item.id); });
                    return h('li', {}, h('div', {}, h('strong', {text: ACTIONS[item.action] ?? item.action}), ' ' + plural(n), h('br'),
                        h('small', {text: [when, item.channel === 'web' ? 'Memories page' : item.channel, item.undone_by ? 'undone' : ''].filter(Boolean).join(' · ')})), button);
                })));
            } catch (error) {
                view.body.replaceChildren(h('p', {class: 'error', role: 'alert', text: message(error)}));
            }
        });
    });

    /** The recollections: remove them all so the middle-term worker writes them again (Rebuild). */
    document.addEventListener('synth:memory-digests', ({detail}) => {
        const {ctx, npcName, digests, panel, reload} = detail;
        const {h} = ctx;
        if (!digests.length) return;
        const rebuild = h('button', {type: 'button', 'data-digest-rebuild': true, text: 'Rebuild all…'});
        panel.querySelector('h2')?.after(h('div', {class: 'event-actions memory-edit-actions'}, rebuild));
        rebuild.addEventListener('click', () => {
            const view = modal(ctx, 'Rebuild all recollections', rebuild);
            view.body.append(h('p', {text: `All ${digests.length} stored version${digests.length === 1 ? '' : 's'} of this NPC’s recollections will be removed, and the Recollections worker writes a new one on its next run from the remembered memories. This uses the Recollections connector.`}),
                h('p', {class: 'muted', text: 'The removed texts are kept in the edit audit, not in the NPC; History can undo this.'}));
            const go = h('button', {type: 'button', class: 'btn-danger', text: 'Remove all and rebuild'});
            view.footer.append(go);
            go.addEventListener('click', async () => {
                go.disabled = true;
                try {
                    const result = await admin(ctx, {action: 'digest.legacy', npc_name: npcName});
                    view.close();
                    toast(h, 'Recollections removed; the worker writes a new one on its next run.', result.audit_id ? {label: 'Undo', run: () => undo(ctx, result.audit_id)} : null);
                    reload();
                } catch (error) {
                    view.result.className = 'error';
                    view.result.textContent = message(error);
                    go.disabled = false;
                }
            });
        });
    });
})();
