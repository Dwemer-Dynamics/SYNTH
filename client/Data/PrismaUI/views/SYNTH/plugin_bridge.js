/*
 * window.synthPlugin bridge for a sandboxed plugin in-game page hosted by the SYNTH Plugins window.
 *
 * Every call returns a Promise scoped to the currently open plugin:
 *   getSettings()         returns {plugin, sections, connectors}, or null when unavailable.
 *                         Secrets carry no value, only "isSet".
 *   saveSettings(values)  patches {name: value} of changed settings; null resets a setting to its
 *                         default (or clears a secret). Resolves to {outcome, error, fields, form}.
 *   callRoute(method, path, {query, body})  calls one of the plugin's own server routes.
 *   back()                returns to the Plugins window list.
 *   close()               closes the Plugins window.
 */
(function () {
    'use strict';
    var parentWindow = window.parent;
    var waiting = {};
    var nextId = 0;

    window.addEventListener('message', function (event) {
        var message = event.data;
        if (event.source !== parentWindow || !message || message.synthPlugin !== 1 || typeof message.reply !== 'number') { return; }
        var resolve = waiting[message.reply];
        delete waiting[message.reply];
        if (resolve) { resolve(message.answer === undefined ? null : message.answer); }
    });

    function ask(type, fields) {
        return new Promise(function (resolve) {
            if (!parentWindow || parentWindow === window) {
                resolve(null);
                return;
            }
            var id = ++nextId;
            waiting[id] = resolve;
            var message = {synthPlugin: 1, id: id, type: type};
            Object.keys(fields || {}).forEach(function (key) { message[key] = fields[key]; });
            parentWindow.postMessage(message, '*');
        });
    }

    window.synthPlugin = {
        getSettings: function () { return ask('getSettings'); },
        saveSettings: function (values) { return ask('saveSettings', {values: values}); },
        callRoute: function (method, path, options) {
            var extra = options || {};
            return ask('callRoute', {method: method, path: path, query: extra.query || null, body: extra.body === undefined ? null : extra.body});
        },
        back: function () { return ask('back'); },
        close: function () { return ask('close'); }
    };
}());
