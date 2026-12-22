/**
 * The top bar's DwemerDistro Assistant (components/distro-assistant.twig), moved from the Server Logs panel. Distro uses
 * its own consent, conversation and cancellation: Pair registers this tab (a random owner id), Ask sends one question
 * and polls the turn every 2 seconds, Disconnect cancels. Every value is placed as text.
 */
(function () {
    'use strict';
    var root = document.querySelector('[data-distro-assistant]');
    if (!root) { return; }
    var api = root.dataset.api;
    var pair = root.querySelector('[data-pair]');
    var disconnect = root.querySelector('[data-disconnect]');
    var compose = root.querySelector('[data-ask]');
    var submit = compose.querySelector('button');
    var note = root.querySelector('[data-state]');
    var answer = root.querySelector('[data-answer]');
    var owner = '', turnId = '', timer;

    function send(action, fields) {
        return fetch(api + action, {
            method: 'POST', cache: 'no-store', credentials: 'same-origin',
            headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Synth-Request': 'distro-assistant'},
            body: JSON.stringify(Object.assign({owner: owner}, fields || {}))
        }).then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.json();
        });
    }
    function update(text, ready) {
        note.textContent = text;
        pair.disabled = !!owner;
        disconnect.disabled = !owner;
        submit.disabled = !ready;
    }
    pair.addEventListener('click', function () {
        owner = Array.from(crypto.getRandomValues(new Uint8Array(16)), function (n) { return n.toString(16).padStart(2, '0'); }).join('');
        answer.textContent = '';
        pair.disabled = true;
        note.textContent = 'Checking the local registration…';
        send('pair').then(function (reply) {
            if (reply.state !== 'paired') {
                owner = '';
                return update('Another turn is active. Try again after it ends.');
            }
            turnId = reply.next;
            update('Paired with ' + reply.engine + '. Disconnect before changing engines.', true);
        }).catch(function () {
            owner = '';
            update('Pairing failed. Check the SYNTH web registration, callback and engine in DwemerDistro.');
        });
    });
    function advance(action, tab, fields) {
        send(action, Object.assign({turn: turnId}, fields || {})).then(function (reply) {
            if (tab !== owner) { return; }
            if (['submitted', 'queued', 'running'].indexOf(reply.state) !== -1) {
                update('Assistant ' + reply.state + '…');
                timer = window.setTimeout(function () { advance('poll', tab); }, 2000);
                return;
            }
            if (reply.state === 'outcome_unknown') {
                owner = turnId = '';
                return update('Outcome unknown. Check Launcher history before reconnecting.');
            }
            turnId = reply.next;
            answer.textContent = typeof reply.answer === 'string' ? reply.answer : '';
            update('Assistant turn ' + reply.state + '.', !!turnId);
        }).catch(function () {
            if (tab === owner) { update('Outcome unknown. Disconnect and check Launcher history before asking again.'); }
        });
    }
    compose.addEventListener('submit', function (event) {
        event.preventDefault();
        var message = compose.elements.message.value.trim();
        if (!message || submit.disabled) { return; }
        answer.textContent = '';
        update('Sending…');
        advance('ask', owner, {message: message});
    });
    disconnect.addEventListener('click', function () {
        window.clearTimeout(timer);
        var closing = send('disconnect');
        owner = '';
        disconnect.disabled = submit.disabled = true;
        answer.textContent = '';
        closing.then(function (reply) {
            if (reply.state === 'disconnected') { return update('Disconnected.'); }
            var cancellation = reply.state === 'cancel_requested' ? 'Cancellation requested.'
                : reply.state === 'cancel_not_requested' ? 'Cancellation was not requested.'
                : 'Cancellation status unknown.';
            update('Disconnected. ' + cancellation + ' Check Launcher history.');
        }).catch(function () {
            update('Disconnect unconfirmed. Callback access for a running turn expires after one minute without polling.');
        });
    });
}());
