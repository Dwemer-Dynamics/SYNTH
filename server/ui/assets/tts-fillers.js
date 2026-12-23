// Edit the shared library and request clips only for the selected Studio voice.
SynthUi.page('fillers', ({root, api, url, signal, guard}) => {
    const field = name => root.querySelector('#filler-' + name);
    const input = field('text');
    const npc = field('npc');
    const status = field('status');
    const endpoint = url.root('/tts/fillers');
    let busy = false, editing = null, bank = null, audio = null, lines = null;
    const dirty = () => input.value !== (editing?.line ?? '');
    const release = guard(() => busy || dirty());

    // Keep the original revision until the draft is saved or discarded.
    function edit(row) {
        editing = row;
        field('label').textContent = row ? 'Edit Custom Line' : 'New Line';
        field('save').textContent = row ? 'Save Changes' : 'Add Line';
        field('cancel').hidden = !row;
        input.value = row?.line ?? '';
        input.focus();
    }

    // Offer actions only for the current voice and cache state.
    function draw() {
        field('driver').textContent = bank?.driver ?? '';
        field('custom').replaceChildren();
        field('shipped').replaceChildren();
        for (const row of lines ?? []) {
            const item = document.createElement('div');
            item.className = 'filler-row';
            const label = document.createElement('label');
            const toggle = document.createElement('input');
            toggle.type = 'checkbox';
            toggle.checked = row.enabled;
            toggle.id = 'filler-toggle-' + row.id;
            toggle.onchange = () => run('toggle', row, toggle.checked);
            label.append(toggle, document.createTextNode(row.line));
            item.append(label);
            const button = (name, click) => {
                const control = document.createElement('button');
                control.type = 'button';
                control.id = 'filler-' + name.toLowerCase() + '-' + row.id;
                control.className = name === 'Edit' || name === 'Delete' ? 'btn-linklike' : 'action-button';
                control.textContent = name;
                control.setAttribute('aria-label', name + ' ' + row.line);
                control.onclick = click;
                item.append(control);
            };
            if (bank && row.enabled) {
                const reason = bank.blocked?.[row.id];
                if (reason) {
                    const hint = document.createElement('span');
                    hint.className = 'tts-error';
                    hint.textContent = reason === 'clip_too_long'
                        ? 'Over three seconds. Choose a shorter line.'
                        : 'Unusable cached clip. Choose another line or voice.';
                    item.append(hint);
                } else if (bank.ready.includes(row.id)) {
                    button('Preview', () => run('preview', row));
                } else {
                    button('Generate', () => {
                        if (confirm('Generate one clip for ' + npc.selectedOptions[0].text + '? Your provider may charge for this request.')) {
                            run('generate', row);
                        }
                    });
                }
            }
            if (!row.shipped) {
                button('Edit', () => {
                    if (editing?.id === row.id) input.focus();
                    else if (!dirty() || confirm('Discard the unsaved line?')) edit(row);
                });
                button('Delete', () => {
                    if (confirm('Delete this custom line?\n' + row.line)) run('delete', row);
                });
            }
            field(row.shipped ? 'shipped' : 'custom').append(item);
        }
    }

    const post = body => api.json(endpoint, {method: 'POST', purpose: api.EDIT, headers: {'X-CSRF-Token': root.dataset.csrf}, body, signal});
    // Serialize actions and refresh the selected voice after a change.
    async function run(action, row, value = null) {
        if (busy) return;
        const opener = document.activeElement;
        busy = true;
        audio?.pause();
        audio = null;
        root.querySelectorAll('#tts-fillers :is(button,input,select)').forEach(el => el.disabled = true);
        status.classList.remove('tts-error');
        status.textContent = action === 'generate' ? 'Generating one clip…' : 'Loading…';
        const id = row?.id ?? null, revision = row?.revision ?? null;
        const actor = Number(npc.value);
        let focus;
        try {
            if (!action) {
                const result = await api.json(endpoint, {signal});
                lines = result.lines;
                for (const actor of result.actors) npc.add(new Option(actor.npc_name + ' · ' + actor.form_id, actor.id));
                if (!result.actors.length) npc.options[0].text = 'No eligible NPCs in the loaded save';
            } else if (action === 'generate' || action === 'preview') {
                const result = await post({action, id, revision, npc: actor, binding: bank.binding});
                if (action === 'preview') {
                    audio = new Audio('data:audio/wav;base64,' + result.audio);
                    await audio.play();
                    status.textContent = 'Playing cached clip.';
                    return;
                }
            } else if (action !== 'inspect') {
                lines = (await post({action, id, revision, value})).lines;
                if (action === 'add' || action === 'edit' || (action === 'delete' && id === editing?.id)) {
                    edit(null);
                    focus = input;
                } else if (action === 'toggle' && editing?.id === id && editing.revision === revision) {
                    editing = {...editing, revision: revision + 1};
                }
            }
            bank = null;
            if (actor) {
                bank = await post({action: 'inspect', npc: actor});
                lines = bank.lines;
            }
            status.textContent = lines.filter(row => row.enabled).length + ' of ' + lines.length + ' lines enabled.'
                + (bank ? ' ' + bank.ready.length + ' cached for this voice.' : '');
        } catch (error) {
            if (bank && (error.code === 'clip_too_long' || error.code === 'cache_invalid')) {
                bank.blocked = {...bank.blocked, [id]: error.code};
                bank.ready = bank.ready.filter(key => key !== id);
            }
            if ((actor && !bank) || action === 'inspect' || error.code === 'filler_changed' || error.code === 'cache_miss' || error.code === 'actor_missing' || error.code === 'voice_missing') {
                bank = null;
                npc.value = '';
            }
            status.textContent = error.unknown ? 'Request unconfirmed. Reload to check before retrying.' : error.message;
            status.classList.add('tts-error');
        } finally {
            busy = false;
            draw();
            root.querySelectorAll('#tts-fillers :is(button,input,select)').forEach(el => el.disabled = !lines);
            npc.disabled = npc.options.length < 2;
            // Restore the initiating control after redraw unless the user moved elsewhere.
            if (action === 'inspect') focus = npc;
            if (action === 'add' || action === 'edit') focus = input;
            if (action === 'toggle') focus = field('toggle-' + id);
            if (action === 'delete') focus = field('delete-' + id) ?? input;
            if (action === 'generate' || action === 'preview') {
                focus = field('preview-' + id) ?? field('generate-' + id) ?? npc;
            }
            if (!signal.aborted && (document.activeElement === document.body || document.activeElement === opener)) focus?.focus();
        }
    }

    npc.onchange = () => run('inspect');
    field('form').onsubmit = event => {
        event.preventDefault();
        run(editing ? 'edit' : 'add', editing, input.value);
    };
    field('cancel').onclick = () => edit(null);
    input.onkeydown = event => { if (event.key === 'Escape' && editing) edit(null); };
    run();
    return () => { audio?.pause(); release(); };
});
