// A local close shell around the SYNTH server's own pages; never fetches, stores or forwards their contents.
// synthBrowserSetState({opening, status: 'open' | 'closed', url}) comes from flat_server_page.cpp; the shell
// answers {"action":"close"|"fallback","opening"} through synthBrowserCommand.
(() => {
    'use strict';
    const root = document.getElementById('browser-container');
    const slot = document.getElementById('frame-slot');
    const status = document.getElementById('browser-status');
    const confirm = document.getElementById('browser-confirm');
    const close = document.getElementById('browser-close');
    const cancel = document.getElementById('browser-cancel');
    const discard = document.getElementById('browser-discard');
    let opening = '0';
    let retired = true;
    let frame = null;
    let fallbackSent = false;
    window.synthBrowserVersion = 3;
    // The only server pages this shell frames, by path and query under the server's /ui/ folder, with the titles
    // shown in the header strip. The plugin builds the URL from the same fixed list; anything else is refused.
    const PAGES = {
        '': 'Server Home',
        '?section=roleplay&tab=backgroundlife': 'Background Life',
        '?section=roleplay&tab=backgroundlife&bgl_tab=history': 'Background Life History',
        '?section=roleplay&tab=diaries#narrator': 'Narrator Diary',
        'configuration?tab=player#player-character': 'Player',
        'configuration?tab=player&ingame=1': 'Player',
        'configuration?tab=player&ingame=1&diary=1': 'Player Diary',
        'configuration?tab=narration': 'Narrators',
        'configuration?tab=settings&settings_tab=global-connectors': 'Models',
        'configuration?tab=settings': 'Settings',
        'configuration?tab=profiles': 'Profiles',
        'configuration?tab=prompts': 'Prompts',
        'configuration?tab=npc': 'NPCs'
    };
    // A plugin's own web page, opened from the in-game Plugins window: plugin/<id>/web/ or extensions/<id>/web/.
    const PLUGIN_PAGE = /^(?:plugin|extensions)\/[a-z][a-z0-9]*(?:-[a-z0-9]+)*\/web\/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_-][A-Za-z0-9._-]*)*)?\?synth_embed=1$/;
    // Profiles accept a numeric record; the NPC editor accepts one placed NPC; Player accepts playthrough.
    const PLAYER_WITH_PLAYTHROUGH = /^(configuration\?tab=player&ingame=1(?:&diary=1)?)&playthrough=[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/;
    const RECORDS = [
        [/^\?section=roleplay&tab=diaries#narrator(?:\/[A-Za-z0-9][A-Za-z0-9._:-]{0,127}){2}$/, '?section=roleplay&tab=diaries#narrator'],
        [/^configuration\?tab=profiles&profile=[1-9][0-9]{0,19}$/, 'configuration?tab=profiles'],
        [/^configuration\?tab=npc&actor=(0x[0-9A-F]{8}|local-[0-9a-f]{6})&playthrough=[A-Za-z0-9][A-Za-z0-9._:-]{0,127}&(runtime=[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|plugin=(%[0-9A-F]{2}){0,512})$/,
            'configuration?tab=npc']
    ];

    // Compare native decimal counters without rounding a 64-bit value through a JS number.
    function older(value) {
        return value.length < opening.length || (value.length === opening.length && value < opening);
    }

    // Removing the document also removes its private DOM and prevents reuse on the next opening.
    function clearFrame() {
        if (frame) frame.remove();
        frame = null;
        slot.textContent = '';
        confirm.hidden = true;
        close.disabled = false;
        discard.disabled = false;
    }

    // A page or receipt from an earlier opening cannot restore content after a close.
    window.synthBrowserSetState = raw => {
        let state;
        try { state = typeof raw === 'string' ? JSON.parse(raw) : raw; } catch (_) { return; }
        if (!state || typeof state.opening !== 'string' || !/^(0|[1-9][0-9]{0,19})$/.test(state.opening) ||
            !['open', 'closed'].includes(state.status) || older(state.opening)) return;
        if (state.status === 'open' && state.opening === opening) return;
        opening = state.opening;
        fallbackSent = false;
        clearFrame();
        status.classList.remove('is-title');
        retired = state.status === 'closed';
        root.hidden = retired;
        document.body.classList.toggle('open', !retired);
        if (retired) return;
        status.textContent = 'Opening page... If it stays blank, check the SYNTH server.';
        close.focus();
        let url;
        try { url = new URL(state.url); } catch (_) { status.textContent = 'Check the SYNTH Server Address.'; return; }
        const at = url.pathname.lastIndexOf('/ui/');
        let page = at < 0 ? null : url.pathname.slice(at + 4) + url.search + url.hash;
        const playerMatch = page === null ? null : PLAYER_WITH_PLAYTHROUGH.exec(page);
        if (playerMatch) page = playerMatch[1];
        const record = page === null ? null : RECORDS.find(([pattern]) => pattern.test(page));
        if (record) page = record[1];
        const title = page !== null && Object.prototype.hasOwnProperty.call(PAGES, page)
            ? PAGES[page]
            : page !== null && PLUGIN_PAGE.test(page) ? 'Plugin Page' : null;
        if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password || title === null) {
            status.textContent = "This page can't open in game.";
            return;
        }
        const current = opening;
        root.classList.toggle('player-browser', Boolean(playerMatch) ||
            page === 'configuration?tab=player&ingame=1' || page === 'configuration?tab=player&ingame=1&diary=1');
        frame = document.createElement('iframe');
        frame.title = 'SYNTH ' + title;
        frame.setAttribute('sandbox', 'allow-same-origin allow-scripts allow-forms allow-modals');
        frame.referrerPolicy = 'no-referrer';
        frame.addEventListener('load', () => {
            // A frame load does not prove HTTP success; error pages also fire this event.
            if (!retired && current === opening && !fallbackSent) {
                status.textContent = title;
                status.classList.add('is-title');
            }
        });
        frame.src = url.href;
        slot.append(frame);
    };

    // If the embedded browser's injected CSP refuses framing the local server, ask native to open the system browser.
    // Ignore harmless frame-ancestors meta warnings or unrelated directives; only react to actual frame-src / child-src refusal.
    window.addEventListener('securitypolicyviolation', event => {
        if (retired || fallbackSent || !frame) return;
        const effective = String(event.effectiveDirective || '').toLowerCase();
        const violated = String(event.violatedDirective || '').toLowerCase();
        if (effective === 'frame-ancestors' || violated.startsWith('frame-ancestors')) return;
        const isFrameRefusal =
            effective === 'frame-src' || effective === 'child-src' ||
            violated.startsWith('frame-src') || violated.startsWith('child-src');
        if (!isFrameRefusal) return;
        if (event.target && event.target !== document && event.target !== window && event.target !== frame) return;
        fallbackSent = true;
        status.textContent = 'Opening in your system browser...';
        status.classList.remove('is-title');
        if (typeof window.synthBrowserCommand === 'function') {
            window.synthBrowserCommand(JSON.stringify({action: 'fallback', opening}));
        }
    });

    // The parent cannot inspect cross-origin drafts, so every close asks before destroying them.
    function askClose() {
        if (retired || root.hidden) return;
        discard.disabled = false;
        confirm.hidden = false;
        if (frame) frame.style.visibility = 'hidden';
        cancel.focus();
    }

    // Cancelling keeps the exact frame alive, including any drafts and pending server operations.
    function keepOpen() {
        confirm.hidden = true;
        if (frame) frame.style.visibility = '';
        close.focus();
    }
    close.addEventListener('click', askClose);
    cancel.addEventListener('click', keepOpen);
    discard.addEventListener('click', () => {
        // Only the plugin's close clears the frame; an unavailable listener never silently discards it.
        if (typeof window.synthBrowserCommand !== 'function') {
            status.textContent = "Couldn't close the page. Press Close again.";
            status.classList.remove('is-title');
            keepOpen();
            return;
        }
        discard.disabled = true;
        window.synthBrowserCommand(JSON.stringify({action: 'close', opening}));
    });
    document.addEventListener('keydown', event => {
        // Keys pressed inside the server page do not reach the shell; the Close button stays available.
        if (root.hidden) return;
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (confirm.hidden) askClose(); else keepOpen();
        } else if (!confirm.hidden && event.key === 'Tab') {
            event.preventDefault();
            (document.activeElement === cancel && !discard.disabled ? discard : cancel).focus();
        }
    });
})();
