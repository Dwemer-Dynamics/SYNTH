(() => {
    'use strict';
    const page = Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
    const panel = document.getElementById('startup');
    const check = document.getElementById('startup-check');
    const close = document.getElementById('startup-close');
    const health = document.getElementById('startup-health');
    const guide = document.getElementById('startup-guide');
    // Short state word plus one next step, as in the CHIM 4 connection strip.
    const labels = new Map([
        ['checking', ['Checking...', 'Contacting the SYNTH server.']],
        ['reachable', ['Connected', 'Ready to load a save.']],
        ['unreachable', ['Offline', 'Start the SYNTH server and check BaseUrl below.']],
        ['unavailable', ['Unavailable', "The health check couldn't start. Press Check Again."]]
    ]);
    const serial = value => typeof value === 'string' && /^[1-9][0-9]{0,19}$/.test(value);
    let token = '', request = 0, failed = false;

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
        if (failed || typeof raw !== 'string' || raw.length > 1024) return;
        let data;
        try { data = JSON.parse(raw); } catch { return; }
        if (data?.version !== 1) return;
        if (!token && data.type === 'probe' && serial(data.nonce)) return post({action: 'ready', nonce: data.nonce});
        if (data.type === 'focusProbe' && token && data.token === token && data.opening === token && serial(data.nonce)) {
            try { if (window.synthCommand(raw) !== false) return; } catch {}
            failed = true;
            return;
        }
        if (data.type !== 'startup' || data.page !== page || !serial(data.token) ||
            (token && data.token !== token) || !labels.has(data.status) ||
            !Number.isInteger(data.scale) || data.scale < 100 || data.scale > 200 || data.scale % 10) return;
        const first = !token;
        token = data.token;
        panel.style.fontSize = data.scale + '%';
        [health.textContent, guide.textContent] = labels.get(data.status);
        health.dataset.state = data.status;
        check.disabled = data.status === 'checking';
        document.body.classList.add('open');
        panel.hidden = false;
        if (first) close.focus();
    };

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
    document.addEventListener('keydown', event => {
        if ((event.key !== 'Escape' && event.keyCode !== 27) || !token) return;
        event.preventDefault();
        close.onclick();
    });
})();
