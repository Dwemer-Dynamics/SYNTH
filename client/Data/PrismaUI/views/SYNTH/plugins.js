/*
 * Flat in-game Plugins window (plugins.html, root #plugins-shell).
 * The native view (flat_plugins_view.cpp) owns every server HTTP call; this page sends commands and
 * draws the sanitized state it receives.
 *
 * Web -> native: window.synthPluginsCommand(json), each carrying the active "opening":
 *   {"action": "list", "request"}                       read installed server plugins
 *   {"action": "scan", "request"}                       scan server extensions folder and reload list
 *   {"action": "form", "request", "plugin"}             read one plugin's settings form (?for=game)
 *   {"action": "save", "write", "plugin", "values"}     patch changed settings (null resets / clears secret)
 *   {"action": "toggle", "write", "plugin", "enabled"}  enable or disable a plugin
 *   {"action": "fullPage", "plugin"}                    close and open the plugin's web page in server browser
 *   {"action": "close"}                                 close this window
 *
 * Native -> web: window.synthPluginsSetState(json)
 *   {"opening", "request", "write", "kind", "status", "fenced", "data"}
 *   kind "list" | "form" answer "request"; "save" | "toggle" answer "write"; "closed" retires the opening.
 *
 * Secrets are masked and write-only: never pre-filled, cleared after save/refused/unknown, never logged.
 */
(function () {
    'use strict';

    window.synthPluginsVersion = 1;

    var number = /^(0|[1-9][0-9]{0,19})$/;
    var STATE_LABELS = {
        enabled: 'Enabled',
        disabled: 'Disabled',
        auto_disabled: 'Disabled After Errors',
        load_failed: 'Failed To Load',
        needs_upgrade: 'Needs Upgrade',
        invalid: 'Invalid',
        incompatible: 'Incompatible',
        missing: 'Missing'
    };
    var PROBLEM_STATES = ['auto_disabled', 'load_failed', 'needs_upgrade', 'invalid', 'incompatible', 'missing'];
    var OUTCOME_TEXT = {
        not_sent: "The change didn't reach the SYNTH server. Check the server and try again.",
        unknown: "SYNTH couldn't confirm the change. Refresh before changing it again.",
        busy: 'Another change is still saving. Try again in a moment.',
        invalid: "These values can't be saved here."
    };
    var MAX_COMMAND_BYTES = 64 * 1024;
    var BRIDGE_TIMEOUT_MS = 60000;

    var opening = '', request = '', write = '', active = false;
    // "list", "form", or "author" (unsupported local page notice), and the selected plugin id.
    var screen = 'list', current = '';
    var plugins = [];
    // Active form data, row handles by key, unsaved edits by key, and server field errors by key.
    var form = null, rows = {}, edits = {}, errors = {};
    var saving = false, fenced = false, toggling = '', scanning = false;
    var waitingForm = [], waitingSave = null, frame = null, routeCalls = {}, nextCall = 0;
    var afterDiscard = null;

    function byId(id) { return document.getElementById(id); }
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        return node;
    }

    function utf8ByteLength(text) {
        if (typeof TextEncoder === 'function') {
            return new TextEncoder().encode(text).length;
        }
        return unescape(encodeURIComponent(text)).length;
    }

    function titleCaseKey(key) {
        return String(key || '').replace(/_/g, ' ').replace(/\b[a-z]/g, function (c) { return c.toUpperCase(); });
    }

    var shell = byId('plugins-shell');
    var tipEl = byId('plugins-help-tip');

    function hideTip() {
        if (!tipEl) { return; }
        tipEl.hidden = true;
        tipEl.textContent = '';
    }

    function showTip(anchor, text) {
        if (!tipEl || !text) { hideTip(); return; }
        tipEl.textContent = text;
        tipEl.hidden = false;
        var rect = anchor.getBoundingClientRect();
        var top = rect.bottom + 6;
        var left = Math.max(10, Math.min(rect.left, window.innerWidth - tipEl.offsetWidth - 10));
        if (top + tipEl.offsetHeight > window.innerHeight - 10) {
            top = Math.max(10, rect.top - tipEl.offsetHeight - 6);
        }
        tipEl.style.left = left + 'px';
        tipEl.style.top = top + 'px';
    }

    ['mouseover', 'focusin'].forEach(function (name) {
        shell.addEventListener(name, function (event) {
            var field = event.target && event.target.closest ? event.target.closest('[data-help]') : null;
            if (field && field.dataset.help) { showTip(field, field.dataset.help); } else { hideTip(); }
        });
    });
    ['mouseleave', 'focusout'].forEach(function (name) {
        shell.addEventListener(name, hideTip);
    });

    // ---- Receipts -------------------------------------------------------------------------------

    function isNewer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    function after(value) {
        var digits = (value || '0').split(''), i = digits.length - 1;
        while (i >= 0 && digits[i] === '9') { digits[i--] = '0'; }
        if (i < 0) { digits.unshift('1'); } else { digits[i] = String(Number(digits[i]) + 1); }
        var next = digits.join('');
        return next.length > 20 || isNewer(next, '18446744073709551615') ? '' : next;
    }

    function command(action, extra) {
        if (!active || typeof window.synthPluginsCommand !== 'function') { return false; }
        var message = {action: action, opening: opening};
        if (action === 'list' || action === 'scan' || action === 'form') {
            var next = after(request);
            if (!next) { return false; }
            request = message.request = next;
        } else if (action === 'save' || action === 'toggle') {
            var nextWrite = after(write);
            if (!nextWrite) { return false; }
            write = message.write = nextWrite;
        }
        Object.keys(extra || {}).forEach(function (key) { message[key] = extra[key]; });
        var json = JSON.stringify(message);
        if (utf8ByteLength(json) > MAX_COMMAND_BYTES) { return false; }
        window.synthPluginsCommand(json);
        return true;
    }

    // ---- Status lines ---------------------------------------------------------------------------

    function status(text, kind) {
        var line = byId('status-line');
        line.textContent = text || '';
        line.parentNode.className = 'status-line' + (kind ? ' ' + kind : '');
        line.parentNode.hidden = !text;
    }

    function saveNote(text, kind) {
        var note = byId('save-status');
        note.textContent = text || '';
        note.className = kind || '';
    }

    // ---- Screens --------------------------------------------------------------------------------

    function picture(node, item) {
        node.textContent = '';
        node.appendChild(document.createTextNode((item.name || item.id || '?').trim().charAt(0).toUpperCase()));
        if (typeof item.image === 'string' &&
            /^https?:\/\/[^\s"'<>]+\/api\/v1\/extensions\/[a-z][a-z0-9-]*\/image$/.test(item.image)) {
            var image = el('img');
            image.alt = '';
            image.hidden = true;
            image.onload = function () { image.hidden = false; };
            image.onerror = function () { image.remove(); };
            image.src = item.image;
            node.appendChild(image);
        }
    }

    function show(name, plugin) {
        screen = name;
        byId('list-page').hidden = name !== 'list';
        byId('form-page').hidden = name !== 'form';
        byId('author-page').hidden = name !== 'author';
        byId('back-button').hidden = name === 'list';
        byId('footer-close').hidden = name !== 'list';
        byId('save-button').hidden = name !== 'form';
        byId('reset-all-button').hidden = name !== 'form';
        byId('scan-button').hidden = name !== 'list';
        byId('refresh-button').hidden = name === 'author';
        var head = byId('plugins-picture');
        head.hidden = name === 'list' || !plugin;
        byId('plugins-title').textContent = name === 'list' || !plugin ? 'Plugins' : plugin.name || plugin.id;
        var subtitle = byId('plugins-subtitle');
        subtitle.hidden = name === 'list' || !plugin;
        subtitle.textContent = plugin && plugin.version ? 'Version ' + plugin.version : '';
        if (plugin && name !== 'list') { picture(head, plugin); }
        saveNote('');
        hideTip();
    }

    function listed(id) {
        for (var i = 0; i < plugins.length; i++) {
            if (plugins[i].id === id) { return plugins[i]; }
        }
        return null;
    }

    function drawList() {
        var list = byId('plugin-list');
        list.textContent = '';
        byId('plugins-empty').hidden = plugins.length > 0;
        byId('scan-button').disabled = scanning || toggling !== '' || saving;
        plugins.forEach(function (item) {
            var row = el('div', 'settings-section plugin-row');
            row.setAttribute('role', 'listitem');
            var image = el('span', 'plugin-picture');
            image.setAttribute('aria-hidden', 'true');
            picture(image, item);
            row.appendChild(image);

            var info = el('div', 'plugin-info');
            var name = el('div', 'plugin-name');
            name.appendChild(el('h2', '', item.name));
            if (item.version) { name.appendChild(el('span', 'plugin-version', 'Version ' + item.version)); }
            var state = item.state || (item.enabled ? 'enabled' : 'disabled');
            var problem = PROBLEM_STATES.indexOf(state) >= 0;
            name.appendChild(el('span', 'plugin-state' + (item.enabled ? ' is-on' : problem ? ' is-problem' : ''),
                STATE_LABELS[state] || titleCaseKey(state)));
            info.appendChild(name);
            if (item.description) { info.appendChild(el('p', 'plugin-description', item.description)); }
            if (item.problem) { info.appendChild(el('p', 'plugin-problem', item.problem)); }
            row.appendChild(info);

            var actions = el('div', 'plugin-actions');
            var toggle = el('label', 'toggle-field');
            var check = el('input');
            check.type = 'checkbox';
            check.checked = item.enabled;
            check.disabled = toggling !== '' || saving || scanning || state === 'invalid';
            check.setAttribute('data-fid', 'enabled|' + item.id);
            check.addEventListener('change', function () {
                check.checked = item.enabled;
                if (command('toggle', {plugin: item.id, enabled: !item.enabled})) {
                    toggling = item.id;
                    status((item.enabled ? 'Turning off ' : 'Turning on ') + item.name + '...');
                    drawList();
                }
            });
            toggle.appendChild(check);
            toggle.appendChild(el('span', '', toggling === item.id ? 'Changing...' : item.enabled ? 'On' : 'Off'));
            toggle.dataset.help = 'Turn ' + item.name + ' on or off.';
            actions.appendChild(toggle);

            if (item.hasSettings && state !== 'invalid') {
                var open = el('button', 'button secondary compact', 'Settings');
                open.type = 'button';
                open.setAttribute('data-fid', 'open|' + item.id);
                open.addEventListener('click', function () { openSettings(item); });
                actions.appendChild(open);
            } else if (item.hasIngamePage && state !== 'invalid') {
                var infoBtn = el('button', 'button secondary compact', 'In-Game Page');
                infoBtn.type = 'button';
                infoBtn.addEventListener('click', function () { openUnsupportedAuthorPage(item); });
                actions.appendChild(infoBtn);
            }

            if (item.enabled && item.pageTitle) {
                var web = el('button', 'button secondary compact', 'Open ' + item.pageTitle + ' \u2197');
                web.type = 'button';
                web.dataset.help = 'Close this window and open this plugin\'s web page in the server browser.';
                web.addEventListener('click', function () { command('fullPage', {plugin: item.id}); });
                actions.appendChild(web);
            }
            row.appendChild(actions);
            list.appendChild(row);
        });
    }

    function openSettings(item) {
        clearForm();
        current = item.id;
        show('form', item);
        status('Loading settings...');
        command('form', {plugin: item.id});
    }

    // PrismaUI for Fallout 4 does not expose an external page root outside views/SYNTH, so local
    // ingame_page files are not loaded via relative file:// traversal.
    function openUnsupportedAuthorPage(item) {
        clearForm();
        current = item.id;
        show('author', item);
        status('');
        var slot = byId('author-slot');
        slot.textContent = '';
        var box = el('div', 'author-notice');
        box.appendChild(el('h2', '', 'Custom In-Game Page Unavailable'));
        box.appendChild(el('p', '',
            'This plugin declares a local in-game page, which Fallout 4 PrismaUI cannot safely load from outside SYNTH\'s views folder.'));
        var actions = el('div', 'author-notice-actions');
        if (item.hasSettings) {
            actions.appendChild(button('Open Settings', function () { openSettings(item); }));
        }
        if (item.enabled && item.pageTitle) {
            actions.appendChild(button('Open ' + item.pageTitle + ' \u2197', function () { command('fullPage', {plugin: item.id}); }));
        }
        actions.appendChild(button('Back To Plugins', backToList));
        box.appendChild(actions);
        slot.appendChild(box);
    }

    function backToList() {
        clearForm();
        current = '';
        show('list');
        status('Loading plugins...');
        command('list');
    }

    function leave(then) {
        if (screen === 'form' && Object.keys(edits).length) {
            afterDiscard = then;
            var count = Object.keys(edits).length;
            byId('unsaved-summary').textContent = count + (count === 1 ? ' setting has' : ' settings have') + ' changed and not been saved.';
            byId('unsaved-backdrop').hidden = false;
            byId('unsaved-keep').focus();
            return;
        }
        then();
    }

    function keepEditing() {
        byId('unsaved-backdrop').hidden = true;
        afterDiscard = null;
        var first = byId('form-sections').querySelector('.is-dirty input, .is-dirty select, .is-dirty textarea, .is-dirty button');
        if (first) { first.focus(); }
    }

    function closeWindow() { leave(function () { command('close'); }); }

    // ---- Settings form --------------------------------------------------------------------------

    function clearForm() {
        form = null;
        rows = {};
        edits = {};
        errors = {};
        removeFrame();
        byId('form-sections').textContent = '';
    }

    function same(left, right) { return JSON.stringify(left) === JSON.stringify(right); }

    function shownValue(setting) {
        if (Object.prototype.hasOwnProperty.call(edits, setting.key)) {
            return edits[setting.key] === null ? setting.default : edits[setting.key];
        }
        return setting.value;
    }

    function setEdit(setting, value) {
        delete errors[setting.key];
        if (setting.type !== 'secret' && same(value, setting.value)) {
            delete edits[setting.key];
        } else {
            edits[setting.key] = value;
        }
        refreshForm();
    }

    function button(text, onClick) {
        var node = el('button', 'button secondary compact', text);
        node.type = 'button';
        node.addEventListener('click', onClick);
        return node;
    }

    function rangeText(setting) {
        var min = typeof setting.min === 'number', max = typeof setting.max === 'number';
        var step = typeof setting.step === 'number' ? ' (step ' + setting.step + ')' : '';
        var span = min && max ? setting.min + ' to ' + setting.max : min ? 'At least ' + setting.min : max ? 'At most ' + setting.max : '';
        return span ? span + step : '';
    }

    function settingRow(setting) {
        var labelText = setting.label || titleCaseKey(setting.key);
        var box = el('div', 'field mcm-row');
        var caption = el('span', '', labelText);
        box.appendChild(caption);
        if (setting.description) { box.dataset.help = setting.description; }
        var line = el('div', 'mcm-control');
        var row = {setting: setting, box: box, parse: null, typing: ''};
        var type = setting.type;
        var node;

        if (type === 'boolean') {
            var toggle = el('label', 'toggle-field mcm-toggle');
            node = el('input');
            node.type = 'checkbox';
            var state = el('span');
            toggle.appendChild(node);
            toggle.appendChild(state);
            line.appendChild(toggle);
            node.addEventListener('change', function () { setEdit(setting, node.checked); });
            row.set = function (value) { node.checked = value === true; state.textContent = value === true ? 'On' : 'Off'; };
        } else if (type === 'enum' || /_connector$/.test(type)) {
            node = el('select');
            var choices = type === 'enum'
                ? (setting.options || [])
                : [{value: 0, label: 'Global Default'}].concat(
                    ((form.connectors || {})[setting.connectorKind] || []).map(function (item) {
                        return {value: item.id, label: item.label};
                    })
                );
            choices.forEach(function (choice) {
                var option = el('option', '', choice.label);
                option.value = JSON.stringify(choice.value);
                node.appendChild(option);
            });
            node.setAttribute('aria-label', labelText);
            line.appendChild(node);
            node.addEventListener('change', function () { setEdit(setting, JSON.parse(node.value)); });
            row.set = function (value) {
                var wanted = JSON.stringify(value);
                var found = Array.prototype.some.call(node.options, function (item) { return item.value === wanted; });
                if (!found && value !== null && value !== undefined) {
                    var extra = el('option', '', String(value) + ' (Saved)');
                    extra.value = wanted;
                    node.insertBefore(extra, node.firstChild);
                }
                node.value = wanted;
            };
        } else if (type === 'integer' || type === 'number') {
            var slider = typeof setting.min === 'number' && typeof setting.max === 'number' && typeof setting.step === 'number';
            node = el('input', slider ? 'mcm-slider' : '');
            node.type = slider ? 'range' : 'number';
            if (typeof setting.min === 'number') { node.min = String(setting.min); }
            if (typeof setting.max === 'number') { node.max = String(setting.max); }
            node.step = typeof setting.step === 'number' ? String(setting.step) : type === 'integer' ? '1' : 'any';
            node.setAttribute('aria-label', labelText);
            line.appendChild(node);
            var output = slider ? el('output', 'mcm-value') : null;
            if (output) { line.appendChild(output); }
            if (!slider && rangeText(setting)) { line.appendChild(el('span', 'plugin-range', rangeText(setting))); }
            row.parse = function () {
                var text = node.value.trim(), value = Number(text);
                if (text === '' || !isFinite(value) || (type === 'integer' && Math.floor(value) !== value)) {
                    return {message: type === 'integer' ? 'Enter a whole number.' : 'Enter a number.'};
                }
                return {value: value};
            };
            node.addEventListener('input', function () {
                if (output) { output.textContent = node.value; }
                var parsed = row.parse();
                row.typing = parsed.message || '';
                if (!parsed.message) { setEdit(setting, parsed.value); } else { refreshForm(); }
            });
            row.set = function (value) {
                if (slider && typeof value === 'number') {
                    node.min = String(Math.min(setting.min, value));
                    node.max = String(Math.max(setting.max, value));
                }
                node.value = value === null || value === undefined ? '' : String(value);
                if (output) { output.textContent = node.value; }
            };
        } else if (type === 'secret') {
            node = el('input');
            node.type = 'password';
            node.autocomplete = 'new-password';
            node.spellcheck = false;
            if (typeof setting.maxLength === 'number') { node.maxLength = setting.maxLength; }
            node.setAttribute('aria-label', labelText);
            var secretState = el('span', 'secret-state');
            line.appendChild(node);
            line.appendChild(secretState);
            node.addEventListener('input', function () {
                if (node.value !== '') { setEdit(setting, node.value); } else { delete edits[setting.key]; refreshForm(); }
            });
            row.clear = button('Clear', function () {
                node.value = '';
                if (edits[setting.key] === null) {
                    delete edits[setting.key];
                    delete errors[setting.key];
                    refreshForm();
                } else {
                    setEdit(setting, null);
                }
            });
            line.appendChild(row.clear);
            row.set = function () {
                var clearing = edits[setting.key] === null, typed = typeof edits[setting.key] === 'string';
                secretState.textContent = clearing ? 'Clears On Save' : typed ? 'Replaces On Save' : setting.isSet ? 'Set' : 'Not Set';
                secretState.className = 'secret-state' + (setting.isSet && !clearing ? ' is-set' : '');
                node.placeholder = setting.isSet ? 'Type a new value to replace it' : 'Not set';
                if (!typed) { node.value = ''; }
                row.clear.textContent = clearing ? 'Keep' : 'Clear';
                row.clear.dataset.help = clearing
                    ? 'Keep the saved ' + labelText + '.'
                    : 'Remove the saved ' + labelText + ' when you save.';
                row.clear.setAttribute('aria-label', (clearing ? 'Keep ' : 'Clear ') + labelText);
                row.clear.hidden = !setting.isSet;
            };
        } else {
            node = el(type === 'text' ? 'textarea' : 'input');
            if (type === 'text') { node.rows = 4; } else { node.type = 'text'; }
            node.maxLength = typeof setting.maxLength === 'number' ? setting.maxLength : type === 'text' ? 8000 : 500;
            node.spellcheck = false;
            node.setAttribute('aria-label', labelText);
            line.appendChild(node);
            node.addEventListener('input', function () { setEdit(setting, node.value); });
            row.set = function (value) { node.value = value === null || value === undefined ? '' : String(value); };
        }

        node.setAttribute('data-fid', 'setting|' + setting.key);
        row.control = node;
        if (type !== 'secret') {
            row.reset = button('Default', function () {
                row.typing = '';
                setEdit(setting, null);
                row.set(setting.default);
                refreshForm();
            });
            row.reset.dataset.help = 'Use the default value when you save.';
            line.appendChild(row.reset);
        }
        box.appendChild(line);
        row.note = el('p', 'field-note');
        box.appendChild(row.note);
        row.set(shownValue(setting));
        rows[setting.key] = row;
        return box;
    }

    function drawForm(data) {
        form = data;
        rows = {};
        var holder = byId('form-sections');
        holder.textContent = '';
        var count = 0;
        (form.sections || []).forEach(function (section) {
            if (!section.settings || !section.settings.length) { return; }
            var box = el('section', 'settings-section');
            box.appendChild(el('h2', '', section.title || 'General'));
            section.settings.forEach(function (setting) { box.appendChild(settingRow(setting)); count++; });
            holder.appendChild(box);
        });
        if (!count) { holder.appendChild(el('p', 'plugins-empty', 'This plugin has no settings to change in game.')); }
        refreshForm();
    }

    function visible(setting) {
        var rule = setting.visibleIf;
        var target = rule && rows[rule.setting];
        if (!target) { return true; }
        var value = shownValue(target.setting);
        return (rule['in'] || []).some(function (item) { return same(item, value); });
    }

    function refreshForm() {
        var keys = Object.keys(rows);
        var typing = false;
        keys.forEach(function (key) {
            var row = rows[key], setting = row.setting;
            var dirty = Object.prototype.hasOwnProperty.call(edits, key);
            var message = errors[key] || row.typing || '';
            row.box.hidden = !visible(setting);
            row.box.classList.toggle('is-dirty', dirty && !message);
            row.box.classList.toggle('has-error', !!message);
            row.note.textContent = message;
            row.note.className = 'field-note' + (message ? ' error' : '');
            row.note.hidden = !message;
            if (row.reset) {
                row.reset.disabled = saving || edits[key] === null || (!dirty && same(setting.value, setting.default));
            }
            if (setting.type === 'secret' && row.set) { row.set(); }
            if (setting.type === 'boolean') { row.set(shownValue(setting)); }
            row.control.disabled = saving;
            if (row.clear) { row.clear.disabled = saving; }
            typing = typing || !!row.typing;
        });
        var changed = Object.keys(edits).length;
        byId('save-button').disabled = saving || fenced || typing || !changed;
        byId('reset-all-button').disabled = saving || !keys.length;
        if (!saving && !fenced) {
            saveNote(changed ? changed + (changed === 1 ? ' unsaved change' : ' unsaved changes') : '');
        }
    }

    function resetAll() {
        Object.keys(rows).forEach(function (key) {
            var setting = rows[key].setting;
            rows[key].typing = '';
            delete errors[key];
            if (setting.type === 'secret' ? setting.isSet : !same(setting.value, setting.default)) {
                edits[key] = null;
            } else {
                delete edits[key];
            }
            rows[key].set(setting.default);
        });
        refreshForm();
        saveNote('Every setting goes back to its default when you save.');
    }

    function save() {
        if (!form || saving || fenced || !Object.keys(edits).length) { return; }
        // Stop Enter from saving while any field shows a typing error.
        if (Object.keys(rows).some(function (key) { return !!rows[key].typing; })) { return; }
        var values = {};
        Object.keys(edits).forEach(function (key) { values[key] = edits[key]; });
        if (!command('save', {plugin: current, values: values})) {
            saveNote("The settings weren't sent. Shorten long texts and try again.", 'error');
            return;
        }
        saving = true;
        refreshForm();
        saveNote('Saving...');
    }

    function saveResult(state) {
        var data = state.data || {};
        saving = false;
        // Drop a late answer for a plugin the window has since left.
        if (!waitingSave && data.plugin && data.plugin !== current) { return; }
        fenced = state.fenced === true;
        var outcome = state.status;
        if (outcome === 'saved' || outcome === 'refused' || outcome === 'unknown') {
            // Secrets are write-only: drop typed values once sent or refused.
            Object.keys(edits).forEach(function (key) {
                if (typeof edits[key] === 'string' && rows[key] && rows[key].setting.type === 'secret') {
                    delete edits[key];
                }
            });
        }
        if (waitingSave) {
            var reply = waitingSave;
            waitingSave = null;
            reply({outcome: outcome, error: data.error || '', fields: data.fields || {}, form: data.form || null});
            if (data.form) { form = data.form; }
            status(outcome === 'saved' ? '' : data.error || OUTCOME_TEXT[outcome] || '', outcome === 'saved' ? '' : 'error');
            return;
        }
        if (screen !== 'form') { return; }
        if (outcome === 'saved' && data.form) {
            edits = {};
            errors = {};
            drawForm(data.form);
            saveNote('Saved.', 'ok');
            status('');
            return;
        }
        if (outcome === 'refused') {
            errors = data.fields || {};
            refreshForm();
            saveNote(data.error || "The server didn't save the settings.", 'error');
            var first = Object.keys(errors)
                .map(function (key) { return rows[key]; })
                .filter(function (row) { return row && !row.box.hidden; })[0];
            if (first) { first.control.focus(); }
            return;
        }
        if (outcome === 'unknown' && data.form) {
            edits = {};
            drawForm(data.form);
        } else {
            refreshForm();
        }
        saveNote(OUTCOME_TEXT[outcome] || OUTCOME_TEXT.unknown, 'error');
    }

    // ---- Bridge frame cleanup (window.synthPlugin compatibility) --------------------------------

    function removeFrame() {
        if (frame) { frame.remove(); }
        frame = null;
        waitingForm.forEach(function (reply) { reply(null); });
        waitingForm = [];
        if (waitingSave) { waitingSave({outcome: 'not_sent', error: '', fields: {}, form: null}); }
        waitingSave = null;
        Object.keys(routeCalls).forEach(function (call) {
            routeCalls[call]({status: 0, body: null, error: 'Page closed.'});
        });
        routeCalls = {};
        byId('author-slot').textContent = '';
    }

    window.addEventListener('message', function (event) {
        if (!frame || event.source !== frame.contentWindow || screen !== 'author') { return; }
        var message = event.data;
        if (!message || message.synthPlugin !== 1 || typeof message.id !== 'number' || typeof message.type !== 'string') { return; }
        var source = frame.contentWindow;
        var replied = false;
        var timer = 0;
        var reply = function (answer) {
            if (replied) { return; }
            replied = true;
            window.clearTimeout(timer);
            if (frame && frame.contentWindow === source) {
                source.postMessage({synthPlugin: 1, reply: message.id, answer: answer}, '*');
            }
        };
        timer = window.setTimeout(function () { reply(null); }, BRIDGE_TIMEOUT_MS);
        if (message.type === 'getSettings') {
            if (form) { reply(form); } else { waitingForm.push(reply); }
        } else if (message.type === 'saveSettings') {
            if (waitingSave || !form || !message.values || typeof message.values !== 'object' ||
                !command('save', {plugin: current, values: message.values})) {
                reply({outcome: waitingSave ? 'busy' : 'invalid', error: '', fields: {}, form: null});
                return;
            }
            waitingSave = reply;
        } else if (message.type === 'callRoute') {
            var method = typeof message.method === 'string' ? message.method.toUpperCase() : 'GET';
            var path = typeof message.path === 'string' ? message.path : '';
            var validPath = /^[A-Za-z0-9][A-Za-z0-9._\/-]{0,255}$/.test(path) && path.indexOf('..') < 0 && path.indexOf('//') < 0;
            if (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'].indexOf(method) < 0 || !validPath) {
                reply({status: 0, body: null, error: 'Invalid plugin route call.'});
                return;
            }
            var callId = String(++nextCall);
            var routeCmd = {plugin: current, call: callId, method: method, path: path};
            if (typeof message.query === 'string' && message.query.length <= 1024 && !/[\r\n]/.test(message.query)) {
                routeCmd.query = message.query;
            }
            if (message.body !== undefined) { routeCmd.body = message.body; }
            if (!command('route', routeCmd)) {
                reply({status: 0, body: null, error: 'Route call could not be sent.'});
                return;
            }
            routeCalls[callId] = function (answer) {
                delete routeCalls[callId];
                reply(answer);
            };
            window.clearTimeout(timer);
            timer = window.setTimeout(function () {
                delete routeCalls[callId];
                reply({status: 0, body: null, error: 'Plugin route call timed out.'});
            }, BRIDGE_TIMEOUT_MS);
        } else if (message.type === 'back') {
            reply(true);
            backToList();
        } else if (message.type === 'close') {
            reply(true);
            command('close');
        } else {
            reply(null);
        }
    });

    // ---- Native state ---------------------------------------------------------------------------

    function retire() {
        active = false;
        saving = false;
        fenced = false;
        toggling = '';
        scanning = false;
        clearForm();
        plugins = [];
        byId('plugin-list').textContent = '';
        byId('unsaved-backdrop').hidden = true;
        afterDiscard = null;
        shell.hidden = true;
        hideTip();
        if (window.synthDropdown) { window.synthDropdown.close(false); }
    }

    window.synthPluginsSetState = function (json) {
        var state;
        try { state = typeof json === 'string' ? JSON.parse(json) : json; } catch (_) { return; }
        if (!state || !number.test(state.opening) || !number.test(state.request) || !number.test(state.write) || typeof state.kind !== 'string') { return; }
        if (isNewer(state.opening, opening) || !active) {
            if (state.kind !== 'list' || state.status !== 'loading' || !isNewer(state.opening, opening)) { return; }
            retire();
            opening = state.opening;
            request = state.request;
            write = state.write;
            active = true;
            shell.hidden = false;
            show('list');
            status('Loading plugins...');
            byId('close-button').focus();
            return;
        }
        if (state.opening !== opening) { return; }
        var data = state.data || {};
        if (state.kind === 'closed') {
            retire();
            return;
        }
        if (state.kind === 'route') {
            var callId = typeof data.call === 'string' ? data.call : '';
            if (callId && routeCalls[callId]) {
                routeCalls[callId]({
                    status: typeof data.status === 'number' ? data.status : 0,
                    body: data.body !== undefined ? data.body : null,
                    error: typeof data.error === 'string' ? data.error : ''
                });
            }
            return;
        }
        if (state.kind === 'save' || state.kind === 'toggle') {
            if (state.write !== write) { return; }
            if (state.kind === 'save') {
                saveResult(state);
                return;
            }
            var item = listed(data.plugin);
            toggling = '';
            if (state.status === 'saved' && item) {
                status(item.name + (item.enabled ? ' is off.' : ' is on.'));
            } else {
                status(data.error || OUTCOME_TEXT[state.status] || OUTCOME_TEXT.unknown, 'error');
            }
            if (screen === 'list') { command('list'); }
            return;
        }
        if (state.request !== request) { return; }
        if (state.kind === 'list' && screen === 'list') {
            var wasScanning = scanning;
            scanning = false;
            byId('scan-button').disabled = false;
            if (state.status === 'error') {
                status("Can't load plugins. Check the SYNTH server, then press Refresh.", 'error');
                return;
            }
            if (state.status !== 'ready' || !Array.isArray(data.plugins)) { return; }
            plugins = data.plugins;
            if (wasScanning) {
                var count = plugins.length;
                status('Scanned server folder: ' + count + (count === 1 ? ' plugin' : ' plugins') + ' found.');
            } else if (byId('status-line').textContent === 'Loading plugins...') {
                status('');
            }
            drawList();
        } else if (state.kind === 'form' && data.plugin && (data.plugin.id || data.plugin) === current) {
            if (state.status !== 'ready') {
                status("Can't load this plugin's settings. Check the SYNTH server, then press Refresh.", 'error');
                waitingForm.forEach(function (reply) { reply(null); });
                waitingForm = [];
                return;
            }
            fenced = state.fenced === true;
            if (screen === 'author') {
                form = data;
                waitingForm.forEach(function (reply) { reply(form); });
                waitingForm = [];
                return;
            }
            if (screen !== 'form') { return; }
            edits = {};
            errors = {};
            status('');
            show('form', data.plugin);
            drawForm(data);
            var first = byId('form-sections').querySelector('input, select, textarea');
            if (first) { first.focus(); }
        }
    };

    // ---- Buttons and keys -----------------------------------------------------------------------

    byId('close-button').addEventListener('click', closeWindow);
    byId('footer-close').addEventListener('click', closeWindow);
    byId('back-button').addEventListener('click', function () { leave(backToList); });
    byId('save-button').addEventListener('click', save);
    byId('reset-all-button').addEventListener('click', resetAll);
    byId('scan-button').addEventListener('click', function () {
        if (screen !== 'list' || scanning || toggling !== '' || saving) { return; }
        if (command('scan')) {
            scanning = true;
            byId('scan-button').disabled = true;
            status('Scanning extensions folder...');
        }
    });
    byId('refresh-button').addEventListener('click', function () {
        if (screen === 'list') {
            status('Loading plugins...');
            command('list');
        } else if (screen === 'form') {
            leave(function () {
                clearForm();
                fenced = false;
                status('Loading settings...');
                command('form', {plugin: current});
            });
        }
    });
    byId('form-page').addEventListener('submit', function (event) { event.preventDefault(); save(); });
    byId('unsaved-keep').addEventListener('click', keepEditing);
    byId('unsaved-discard').addEventListener('click', function () {
        var then = afterDiscard;
        byId('unsaved-backdrop').hidden = true;
        afterDiscard = null;
        edits = {};
        if (then) { then(); }
    });
    document.addEventListener('keydown', function (event) {
        if (!active || shell.hidden) { return; }
        var dialog = !byId('unsaved-backdrop').hidden;
        if (event.key === 'Escape') {
            event.preventDefault();
            if (dialog) { keepEditing(); } else if (screen === 'list') { closeWindow(); } else { leave(backToList); }
        } else if (dialog && event.key === 'Tab') {
            event.preventDefault();
            (document.activeElement === byId('unsaved-keep') ? byId('unsaved-discard') : byId('unsaved-keep')).focus();
        } else if (event.key === 'Enter' && screen === 'form' && event.target.tagName === 'INPUT' && event.target.type !== 'checkbox') {
            event.preventDefault();
            save();
        }
    });
}());
