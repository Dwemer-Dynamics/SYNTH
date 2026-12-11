/**
 * SynthUi.api: JSON requests with the headers and error shapes of the SYNTH server's /api/v1.
 *
 * Every request: cache 'no-store', credentials 'same-origin' and Accept: application/json. With a body:
 * Content-Type: application/json and the body as JSON. With a purpose: X-Synth-Request: <purpose>. The edit API
 * (/api/v1/edit, /api/v1/editing/*) refuses a write without X-Synth-Request: edit-api, so writes there pass
 * {purpose: SynthUi.api.EDIT}.
 * An aborted request rethrows the AbortError unchanged, so callers can keep ignoring it by name.
 *
 * SYNTH server error bodies are {schema: 'synth.error.response.v1', ok: false, error: <message>, code?: <machine code>}.
 */
(() => {
    'use strict';
    const SynthUi = window.SynthUi = window.SynthUi || {};

    const EDIT = 'edit-api';
    const fail = (message, fields) => Object.assign(new Error(message), fields);

    /*
     * send(url, {method, body, signal, purpose, headers}) resolves {ok, status, data, readable, response} for any HTTP
     * answer. readable is false when the body is not JSON; data is then null. It never judges the answer: pages that
     * word their own errors start here. A connection failure throws {message: 'The server could not be reached.',
     * status: 0, code: '', unknown: true, cause: <the fetch error>}.
     */
    const send = async (url, options = {}) => {
        const write = options.body !== undefined;
        let response;
        try {
            response = await fetch(url, {
                cache: 'no-store', credentials: 'same-origin', signal: options.signal, method: options.method || 'GET',
                headers: {
                    Accept: 'application/json',
                    ...(write ? {'Content-Type': 'application/json'} : {}),
                    ...(options.purpose ? {'X-Synth-Request': options.purpose} : {}),
                    ...(options.headers || {}),
                },
                ...(write ? {body: JSON.stringify(options.body)} : {}),
            });
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
            throw fail('The server could not be reached.', {status: 0, code: '', unknown: true, cause: error});
        }
        let data = null;
        let readable = true;
        try { data = await response.json(); } catch { readable = false; }
        return {ok: response.ok, status: response.status, data, readable, response};
    };

    /*
     * json(url, options) resolves the parsed object of a successful answer, or throws {message, status, code, unknown}:
     * - not reached: as send();
     * - an HTTP error: message is the body's string 'error' or 'The server answered HTTP <n>.'; code is the body's string
     *   'code' or ''; unknown is true when the body has no 'error' or the status is 500 or above (a write may have completed);
     * - a success that is not a JSON object: 'The server sent an answer this page cannot read.', unknown true.
     */
    const json = async (url, options = {}) => {
        const reply = await send(url, options);
        const value = reply.data;
        const body = value && typeof value === 'object' && !Array.isArray(value) ? value : null;
        if (!reply.ok) {
            const message = typeof body?.error === 'string' ? body.error : '';
            const code = typeof body?.code === 'string' ? body.code : '';
            throw fail(message || 'The server answered HTTP ' + reply.status + '.',
                {status: reply.status, code, unknown: message === '' || reply.status >= 500});
        }
        if (!body) throw fail('The server sent an answer this page cannot read.', {status: reply.status, code: '', unknown: true});
        return body;
    };

    SynthUi.api = Object.freeze({EDIT, send, json});
})();
