(() => {
    'use strict';
    const page = Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
    const panel = document.getElementById('startup');
    const check = document.getElementById('startup-check');
    const close = document.getElementById('startup-close');
    const health = document.getElementById('startup-health');
    const guide = document.getElementById('startup-guide');
    const build = document.getElementById('startup-build');
    const version = document.getElementById('startup-version');
    const notice = document.getElementById('startup-notice');
    const address = document.getElementById('startup-api');
    const save = document.getElementById('startup-save-api');
    const incompatible = document.getElementById('startup-incompatible');
    const incompatibleMessage = document.getElementById('startup-incompatible-message');
    // Short state word plus one next step, as in the CHIM 4 connection strip.
    const labels = new Map([
        ['checking', ['Checking...', 'Contacting the SYNTH server.']],
        ['reachable', ['Connected', 'Ready to load a save.']],
        ['unreachable', ['Offline', 'Start the SYNTH server and check BaseUrl (Server Address) below or in F4SE/Plugins/SYNTH_custom.ini / SYNTH.ini (in MO2, check the Overwrite folder).']],
        ['unavailable', ['Unavailable', "The health check couldn't start. Press Check Again."]],
        ['mismatch', ['Incompatible', 'Update the SYNTH mod and server to match.']]
    ]);
    const serial = value => typeof value === 'string' && /^[1-9][0-9]{0,19}$/.test(value);
    let token = '', request = 0, failed = false, warned = false;

    // CHIM 4's Incompatible Versions notice: the update advice leads, then both versions. OK only dismisses it.
    function warnIncompatible(advice, build, server) {
        const lead = document.createElement('strong');
        lead.textContent = advice;
        incompatibleMessage.replaceChildren(lead, document.createTextNode('\nYour mod and server are incompatible.' +
            (build && server ? '\n\nMod ' + build + ' \u00b7 Server ' + server : '')));
        if (!incompatible.hasAttribute('open')) {
            if (typeof incompatible.showModal === 'function') incompatible.showModal();
            else incompatible.setAttribute('open', '');
        }
        document.getElementById('startup-incompatible-ok').focus();
    }

    function post(payload) {
        try {
            if (!failed && window.synthCommand(JSON.stringify({version: 1, page, ...payload})) !== false) return;
        } catch {}
        // Stop acknowledging probes so the host releases focus after a broken bridge.
        failed = true;
        check.disabled = true;
        health.textContent = 'Menu disconnected. Closing...';
        health.dataset.state = 'unavailable';
        guide.textContent = '';
    }

    window.synthReceive = raw => {
        if (failed || typeof raw !== 'string' || raw.length > 16384) return;
        let data;
        try { data = JSON.parse(raw); } catch { return; }
        if (data?.version === 1 && !token && data.type === 'probe' && serial(data.nonce)) return post({action: 'ready', nonce: data.nonce});
        if (data?.version === 1 && data.type === 'focusProbe' && token && data.token === token && data.opening === token && serial(data.nonce)) {
            try { if (window.synthCommand(raw) !== false) return; } catch {}
            failed = true;
            return;
        }
        // Startup state version 2 adds the mod build, server version, server address and save notice; version 3 adds
        // the mismatch state and its advice.
        if (data?.version !== 3 || data.type !== 'startup' || data.page !== page || !serial(data.token) ||
            (token && data.token !== token) || !labels.has(data.status) ||
            !Number.isInteger(data.scale) || data.scale < 100 || data.scale > 200 || data.scale % 10 ||
            !['build', 'serverVersion', 'address', 'notice', 'advice'].every(key => typeof data[key] === 'string')) return;
        const first = !token;
        token = data.token;
        panel.style.fontSize = incompatible.style.fontSize = data.scale + '%';
        [health.textContent, guide.textContent] = labels.get(data.status);
        health.dataset.state = data.status;
        check.disabled = data.status === 'checking';
        const rawBuild = typeof data.build === 'string' && data.build.length <= 64 ? data.build.trim() : '';
        build.textContent = rawBuild.replace(/^Mod\s+/i, '').replace(/^(\d+\.\d+\.\d+)\.0$/, '$1');
        const answered = data.status === 'reachable' || data.status === 'mismatch';
        version.textContent = answered && data.serverVersion && data.serverVersion.length <= 64 ? data.serverVersion : '—';
        notice.textContent = data.notice || (data.status === 'reachable' ? 'Load a save to manage characters.' : '');
        // Refreshing health must never overwrite an address the player is editing.
        if (first) address.value = data.address;
        document.body.classList.add('open');
        panel.hidden = false;
        if (first) close.focus();
        // Once per mismatch: a later check that still finds it does not reopen the notice.
        if (data.status === 'mismatch' && !warned && data.advice && data.advice.length <= 128) {
            warned = true;
            warnIncompatible(data.advice, build.textContent ? data.build : '', version.textContent === '—' ? '' : version.textContent);
        } else if (data.status !== 'mismatch' && data.status !== 'checking') {
            warned = false;
            hideNotice();
        }
    };

    // OK, the close control and Escape all dismiss the notice and return to the startup panel.
    const hideNotice = () => {
        if (!incompatible.hasAttribute('open')) return;
        if (typeof incompatible.close === 'function') incompatible.close();
        else incompatible.removeAttribute('open');
    };
    const dismiss = () => { hideNotice(); close.focus(); };
    document.getElementById('startup-incompatible-ok').onclick = dismiss;
    document.getElementById('startup-incompatible-close').onclick = dismiss;
    incompatible.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });

    close.onclick = () => {
        if (!token || failed) return;
        post({action: 'close', token, request: ++request});
        failed = true;
    };
    check.onclick = () => {
        if (!token || check.disabled) return;
        check.disabled = true;
        post({action: 'check', token, request: ++request});
    };
    save.onclick = () => {
        if (!token || failed) return;
        notice.textContent = 'Saving...';
        post({action: 'saveAddress', token, request: ++request, address: address.value});
    };
    document.addEventListener('keydown', event => {
        if ((event.key !== 'Escape' && event.keyCode !== 27) || !token) return;
        event.preventDefault();
        // Escape on the open notice closes only the notice.
        if (incompatible.hasAttribute('open')) return dismiss();
        close.onclick();
    });
})();
