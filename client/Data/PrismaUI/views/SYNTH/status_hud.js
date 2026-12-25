/* Passive SYNTH Info HUD rendering. Native code pushes state in; the page sends nothing out and
   fetches, stores and schedules nothing. */
(function () {
    'use strict';
    window.synthStatusHudVersion = 1;

    var NUMBER = /^[1-9][0-9]{0,19}$/;
    var MAX_JSON_LENGTH = 2048;
    var MAX_NAME_LENGTH = 80;
    var DASH = '\u2014';
    var MODE_MAX_LENGTH = 64;
    var REGISTRATION_TEXT = {
        active: 'SYNTH on',
        inactive: 'SYNTH off',
        pending: 'Activating...',
        none: 'Not in SYNTH'
    };

    var opening = '';
    var hud = document.getElementById('synth-status-hud');
    var voiceBadge = document.getElementById('voice-badge');
    var targetRow = document.getElementById('target-row');
    var targetName = document.getElementById('target-name');
    var targetStatus = document.getElementById('target-status');
    var modeBadge = document.getElementById('mode-badge');
    var profileRow = document.getElementById('profile-row');
    var profileBadge = document.getElementById('profile-badge');

    // Decimal receipts stay exact even beyond JavaScript's integer precision.
    function newer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // Long names are cut with an ellipsis; a cut never leaves half of a two-unit character behind.
    function clip(text, limit) {
        if (text.length <= limit) { return text; }
        var last = text.charCodeAt(limit - 1);
        var end = last >= 0xD800 && last <= 0xDBFF ? limit - 1 : limit;
        return text.slice(0, end) + '...';
    }

    // The facts must have exactly the expected types; anything else hides the HUD rather than
    // showing a part of it.
    function validFacts(facts) {
        if (!facts || typeof facts !== 'object' || typeof facts.speaking !== 'boolean') { return false; }
        if (!(facts.mode === null || typeof facts.mode === 'string')) { return false; }
        if (!(facts.profile === undefined || facts.profile === null || typeof facts.profile === 'string')) { return false; }
        if (!(facts.waitingFor === undefined || facts.waitingFor === null || typeof facts.waitingFor === 'string')) { return false; }
        var target = facts.target;
        return target === null || (typeof target === 'object' && typeof target.name === 'string'
            && Object.prototype.hasOwnProperty.call(REGISTRATION_TEXT, target.registration));
    }

    // Removes every earlier value first, so a hidden or invalid state leaves nothing on screen.
    function render(facts) {
        targetName.textContent = '';
        targetStatus.textContent = '';
        voiceBadge.textContent = '';
        modeBadge.textContent = '';
        if (profileBadge) { profileBadge.textContent = ''; }
        if (profileRow) { profileRow.hidden = true; }
        hud.hidden = !facts;
        if (!facts) { return; }
        var target = facts.target;
        modeBadge.textContent = facts.mode ? clip(facts.mode, MODE_MAX_LENGTH) : DASH;
        modeBadge.classList.toggle('unknown', !facts.mode);
        if (profileRow && profileBadge && facts.profile) {
            profileBadge.textContent = clip(facts.profile, MODE_MAX_LENGTH);
            profileRow.hidden = false;
        }
        hud.dataset.corner = ['tl', 'tr', 'bl', 'br'][facts.corner] || 'tr';
        hud.classList.toggle('stacked', facts.stacked === true);
        voiceBadge.classList.toggle('on', facts.speaking);
        voiceBadge.textContent = facts.speaking ? 'Speaking' : '';
        voiceBadge.hidden = !facts.speaking;
        targetRow.classList.toggle('has-target', !!target);
        targetRow.classList.toggle('blocked-target', !!target && target.registration !== 'active');
        targetName.textContent = target ? clip(target.name, MAX_NAME_LENGTH) : 'Nobody';
        if (!facts.speaking && typeof facts.waitingFor === 'string' && facts.waitingFor) {
            targetStatus.textContent = 'Waiting for ' + clip(facts.waitingFor, 48) + '...';
        } else {
            targetStatus.textContent = target ? REGISTRATION_TEXT[target.registration] : '';
        }
    }

    // Native state entry point: {"opening", "status": "shown" | "hidden", "facts"}. A state of an
    // earlier opening is ignored, so nothing late can bring back what was closed.
    window.synthStatusHudSetState = function (json) {
        var state;
        if (typeof json !== 'string' || json.length > MAX_JSON_LENGTH) { return; }
        try { state = JSON.parse(json); } catch (error) { return; }
        if (!state || typeof state.opening !== 'string' || !NUMBER.test(state.opening)
            || newer(opening, state.opening)) { return; }
        opening = state.opening;
        render(state.status === 'shown' && validFacts(state.facts) ? state.facts : null);
    };
}());
