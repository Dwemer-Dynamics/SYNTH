/* Shared SYNTH confirmation dialog: Buy/Cancel for a confirmed trade, Give Caps/Cancel for a payment,
   Allow/Cancel for a player-confirmed action, Decide Later/Delete History/Keep History for a save rollback
   warning, Cancel/Delete for rollback deletion confirmation, or OK for startup/connection warnings.
   Native code pushes the question and kind in; the page sends back one answer per opening and stores,
   fetches and schedules nothing. */
(function () {
    'use strict';
    window.synthConfirmationVersion = 2;

    var NUMBER = /^[1-9][0-9]{0,19}$/;
    var MAX_JSON_LENGTH = 8192;
    var MAX_MESSAGE_LENGTH = 1024;
    var MAX_TITLE_LENGTH = 160;
    // A click or key already in flight when the dialog appeared must not buy, give, keep, delete or allow anything.
    var ARM_DELAY_MS = 400;

    var root = document.getElementById('synth-confirmation');
    var title = document.getElementById('confirmation-title');
    var message = document.getElementById('confirmation-message');
    var cancelButton = document.getElementById('confirmation-cancel');
    var acceptButton = document.getElementById('confirmation-accept');
    var giveButton = document.getElementById('confirmation-give');
    var deleteButton = document.getElementById('confirmation-delete');
    var keepButton = document.getElementById('confirmation-keep');
    var allowButton = document.getElementById('confirmation-allow');
    var closeButton = document.getElementById('confirmation-close');

    // Tab order: harmless resting button first, then effectful buttons in reading order, then header close.
    var KINDS = {
        trade: {
            title: 'Confirm Purchase',
            closeLabel: 'Cancel Purchase',
            dismiss: 'cancel',
            shown: [acceptButton],
            controls: [cancelButton, acceptButton, closeButton],
            effectful: {buy: true}
        },
        purchase: {
            title: 'Confirm Purchase',
            closeLabel: 'Cancel Purchase',
            dismiss: 'cancel',
            shown: [acceptButton],
            controls: [cancelButton, acceptButton, closeButton],
            effectful: {buy: true}
        },
        payment: {
            title: 'Give Caps',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [giveButton],
            controls: [cancelButton, giveButton, closeButton],
            effectful: {give: true}
        },
        action: {
            title: 'Allow Action?',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [allowButton],
            controls: [cancelButton, allowButton, closeButton],
            effectful: {allow: true}
        },
        narrator: {
            title: 'Allow Action?',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [allowButton],
            controls: [cancelButton, allowButton, closeButton],
            effectful: {allow: true}
        },
        plugin: {
            title: 'Allow Action?',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [allowButton],
            controls: [cancelButton, allowButton, closeButton],
            effectful: {allow: true}
        },
        rollback: {
            title: 'Timeline Warning',
            closeLabel: 'Decide Later',
            cancelText: 'Decide Later',
            dismiss: 'dismiss',
            boldLead: true,
            shown: [deleteButton, keepButton],
            controls: [cancelButton, deleteButton, keepButton, closeButton],
            effectful: {keep: true, 'delete': true}
        },
        rollbackDelete: {
            title: 'Delete History?',
            closeLabel: 'Cancel',
            dismiss: 'dismiss',
            boldLead: true,
            shown: [deleteButton],
            controls: [cancelButton, deleteButton, closeButton],
            effectful: {confirmDelete: true}
        },
        version: {
            title: 'Version Mismatch',
            closeLabel: 'Dismiss',
            cancelText: 'OK',
            dismiss: 'dismiss',
            boldLead: true,
            shown: [],
            controls: [cancelButton, closeButton],
            effectful: {}
        },
        incompatible: {
            title: 'Incompatible Versions',
            closeLabel: 'Dismiss',
            cancelText: 'OK',
            dismiss: 'dismiss',
            boldLead: true,
            shown: [],
            controls: [cancelButton, closeButton],
            effectful: {}
        },
        connection: {
            title: 'SYNTH Connection Warning',
            closeLabel: 'Dismiss',
            cancelText: 'OK',
            dismiss: 'dismiss',
            boldLead: true,
            shown: [],
            controls: [cancelButton, closeButton],
            effectful: {}
        },
        pluginIssues: {
            title: 'SYNTH Plugin Warning',
            closeLabel: 'Dismiss',
            cancelText: 'OK',
            dismiss: 'dismiss',
            boldLead: true,
            shown: [],
            controls: [cancelButton, closeButton],
            effectful: {}
        }
    };
    var ANSWER_BUTTONS = [acceptButton, giveButton, deleteButton, keepButton, allowButton];

    var opening = '', active = false, openedAt = 0, kind = KINDS.trade;

    // Decimal receipts stay exact even beyond JavaScript's integer precision.
    function newer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // Lower case without punctuation or spaces, to compare a message's first line with the title.
    function plain(text) {
        return text.toLowerCase().replace(/[^a-z0-9]+/g, '');
    }

    // Removes the question, so a closed dialog never keeps an earlier question on the page.
    function hide() {
        active = false;
        root.hidden = true;
        message.textContent = '';
    }

    function applyKind(nextKind, kindName, customTitle) {
        kind = nextKind;
        root.setAttribute('data-kind', kindName);
        var heading = typeof customTitle === 'string' && customTitle.trim() && customTitle.length <= MAX_TITLE_LENGTH
            ? customTitle.trim() : kind.title;
        title.textContent = heading;
        closeButton.setAttribute('aria-label', kind.closeLabel);
        closeButton.title = kind.closeLabel + ' (Esc)';
        cancelButton.textContent = kind.cancelText || 'Cancel';
        cancelButton.hidden = false;
        if (kind === KINDS.rollback || kind === KINDS.rollbackDelete) {
            deleteButton.textContent = kind === KINDS.rollback ? 'Delete History' : 'Delete';
        }
        ANSWER_BUTTONS.forEach(function (button) { button.hidden = kind.shown.indexOf(button) < 0; });
    }

    // Sends the one answer of this opening. The dialog is retired first, so a double click or
    // second key press finds nothing to answer; native code checks the echoed opening again.
    function answer(choice) {
        if (!active) { return; }
        if (kind.effectful[choice] === true && Date.now() - openedAt < ARM_DELAY_MS) { return; }
        var echoed = opening;
        hide();
        if (typeof window.synthConfirmationAnswer === 'function') {
            window.synthConfirmationAnswer(JSON.stringify({opening: echoed, answer: choice}));
        }
    }

    // Native state entry point: {"opening", "status": "open" | "closed",
    // "kind": "trade" | "purchase" | "payment" | "action" | "narrator" | "plugin" | "rollback" | "rollbackDelete" | "version" | "incompatible" | "connection" | "pluginIssues",
    // "title"?: string, "message": string}. Only a newer opening can show the dialog, and only the current one can close it.
    window.synthConfirmationSetState = function (json) {
        var state;
        if (typeof json !== 'string' || json.length > MAX_JSON_LENGTH) { return; }
        try { state = JSON.parse(json); } catch (error) { return; }
        if (!state || typeof state.opening !== 'string' || !NUMBER.test(state.opening)) { return; }
        if (state.status === 'closed') {
            if (state.opening === opening) { hide(); }
            return;
        }
        if (state.status !== 'open' || !newer(state.opening, opening)
            || !Object.prototype.hasOwnProperty.call(KINDS, state.kind)
            || typeof state.message !== 'string' || state.message.length === 0
            || state.message.length > MAX_MESSAGE_LENGTH) { return; }
        opening = state.opening;
        applyKind(KINDS[state.kind], state.kind, state.title);
        if (kind.boldLead === true) {
            var firstLine = state.message.split('\n', 1)[0];
            var rest = state.message.slice(firstLine.length);
            message.textContent = '';
            // A first line that only repeats the title is dropped rather than shown twice.
            if (plain(firstLine) === plain(title.textContent) && rest.trim() !== '') {
                message.textContent = rest.replace(/^\s+/, '');
            } else if (typeof document.createElement === 'function' && typeof document.createTextNode === 'function'
                && typeof message.appendChild === 'function') {
                var lead = document.createElement('strong');
                lead.textContent = firstLine;
                message.appendChild(lead);
                message.appendChild(document.createTextNode(rest));
            } else {
                message.textContent = state.message;
            }
        } else {
            message.textContent = state.message;
        }
        root.hidden = false;
        active = true;
        openedAt = Date.now();
        cancelButton.focus();
    };

    cancelButton.addEventListener('click', function () { answer(kind.dismiss); });
    closeButton.addEventListener('click', function () { answer(kind.dismiss); });
    acceptButton.addEventListener('click', function () { answer('buy'); });
    giveButton.addEventListener('click', function () { answer('give'); });
    keepButton.addEventListener('click', function () { answer('keep'); });
    deleteButton.addEventListener('click', function () { answer(kind === KINDS.rollbackDelete ? 'confirmDelete' : 'delete'); });
    allowButton.addEventListener('click', function () { answer('allow'); });

    // A click beside the panel must not take the keyboard away from the buttons.
    root.addEventListener('mousedown', function (event) {
        if (kind.controls.indexOf(event.target) < 0) { event.preventDefault(); }
    });

    // Escape always sends the harmless dismiss answer. Tab and arrow keys stay inside the shown controls.
    document.addEventListener('keydown', function (event) {
        if (!active) { return; }
        var key = event.key;
        if (key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            answer(kind.dismiss);
            return;
        }
        var step = key === 'Tab' ? (event.shiftKey ? -1 : 1)
            : (key === 'ArrowRight' || key === 'ArrowDown') ? 1
            : (key === 'ArrowLeft' || key === 'ArrowUp') ? -1 : 0;
        if (step === 0) { return; }
        event.preventDefault();
        var controls = kind.controls;
        var index = controls.indexOf(document.activeElement);
        var next = index < 0 ? 0 : (index + step + controls.length) % controls.length;
        controls[next].focus();
    });
}());
