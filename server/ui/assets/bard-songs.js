// Songs page (CHIM's bard-songs.js): browse the saved repertoire from /api/v1/roleplay/songs. Read-only; playing a song
// fetches its stored recording and never starts music generation or speech synthesis.
SynthUi.page('roleplay-bard-songs', ctx => {
    'use strict';
    const root = ctx.root.querySelector('[data-library]');
    const endpoint = ctx.url.root('/roleplay/songs');
    const get = selector => root.querySelector(selector);
    const list = get('[data-list]'), player = get('.bard-player'), audio = get('audio');
    const search = get('[data-search]'), bard = get('[data-bard]'), run = get('[data-run]');
    const notice = get('[data-notice]');
    let offset = 0, current = null, version = 0, timer;
    let selection = new URLSearchParams(location.search).get('playthrough') || '';
    let recording = null, audioUrl = '';
    const runName = item => (item.character_name || 'Playthrough') + ' · ' + item.playthrough_id.slice(0, 8);
    const span = text => ctx.h('span', {text});
    // Cancel an earlier audio read when changing tracks. A blob allows local seeking and repeat listening.
    const stop = () => {
        recording?.abort();
        recording = null;
        audio.pause();
        audio.removeAttribute('src');
        audio.load();
        if (audioUrl) URL.revokeObjectURL(audioUrl);
        audioUrl = '';
    };
    const select = async (song, autoplay = false) => {
        const changed = current?.id !== song?.id;
        current = song;
        if (changed) stop();
        player.hidden = !song;
        if (!song) return;
        for (const button of list.children) button.setAttribute('aria-current', String(button.dataset.id === song.id));
        get('[data-title]').textContent = song.title;
        get('[data-place]').textContent = song.performer;
        get('[data-lyrics]').textContent = song.lyrics;
        get('[data-lyrics-block]').hidden = !song.lyrics;
        get('[data-provider]').textContent = song.provider;
        get('[data-date]').textContent = song.recorded || 'Unknown';
        get('[data-playthrough]').textContent = [...run.options].find(o => o.value === song.playthrough_id)?.text || song.playthrough_id;
        const url = endpoint + '?audio=' + encodeURIComponent(song.id);
        const download = get('[data-download]');
        download.href = url;
        download.download = song.title + '.wav';
        if (audioUrl && !changed) {
            if (autoplay) audio.paused ? audio.play().catch(() => {}) : audio.pause();
            return;
        }
        recording?.abort();
        const controller = new AbortController();
        recording = controller;
        try {
            const response = await fetch(url, {signal: controller.signal, cache: 'no-store'});
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/wav')) throw new Error();
            const wav = await response.blob();
            if (controller.signal.aborted) return;
            audioUrl = URL.createObjectURL(wav);
            audio.src = audioUrl;
            if (autoplay) audio.play().catch(() => {});
        } catch {
            if (!controller.signal.aborted) notice.textContent = 'Recording unavailable. Select the song to retry.';
        }
    };
    // Keep an explicit scope even when that playthrough no longer has any recordings.
    const load = async () => {
        const request = ++version;
        const who = bard.value;
        const query = new URLSearchParams({offset, q: search.value.trim(), performer: who, playthrough_id: selection});
        notice.textContent = 'Loading songs…';
        try {
            const data = await ctx.api.json(endpoint + '?' + query, {signal: ctx.signal});
            if (request !== version) return;
            if (offset && !data.items.length) { offset = 0; return load(); }
            bard.replaceChildren(new Option('All bards', ''), ...data.performers.map(name => new Option(name, name)));
            if (who && !data.performers.includes(who)) bard.add(new Option(who, who));
            bard.value = who;
            run.replaceChildren(new Option('All saves', ''), ...data.playthroughs.map(row => new Option(runName(row), row.playthrough_id)));
            if (selection && !data.playthroughs.some(row => row.playthrough_id === selection)) run.add(new Option('Selected Save', selection));
            run.value = selection;
            get('[data-count]').textContent = data.total + (data.total === 1 ? ' song' : ' songs');
            get('.bard-pages').hidden = data.total <= 50;
            get('[data-page]').textContent = (offset + 1) + '–' + (offset + data.items.length) + ' of ' + data.total;
            get('[data-back]').disabled = !offset;
            get('[data-next]').disabled = offset + data.items.length >= data.total;
            list.replaceChildren();
            for (const song of data.items) {
                const seconds = Math.round(song.duration_ms / 1000);
                const details = span(song.performer);
                details.prepend(ctx.h('strong', {text: song.title}));
                const button = ctx.h('button', {type: 'button', class: 'bard-row', 'data-id': song.id},
                    details, span(song.provider), span(Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')));
                button.addEventListener('click', () => select(song, true));
                list.append(button);
            }
            notice.textContent = data.total ? '' : data.playthroughs.length ? 'No songs match these filters.' : 'New bard performances will appear here. Ask a bard to sing in game.';
            select(data.items.find(item => item.id === current?.id) || data.items[0] || null);
        } catch (error) {
            if (request === version && error?.name !== 'AbortError') notice.textContent = 'Could not read the song library. Check local access and the database.';
        }
    };
    const filter = () => { offset = 0; load(); };
    search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(filter, 200); });
    bard.addEventListener('change', filter);
    run.addEventListener('change', () => {
        selection = run.value;
        const url = new URL(location.href);
        if (selection) url.searchParams.set('playthrough', selection);
        else url.searchParams.delete('playthrough');
        history.replaceState(null, '', url);
        filter();
    });
    get('[data-back]').addEventListener('click', () => { offset = Math.max(0, offset - 50); load(); });
    get('[data-next]').addEventListener('click', () => { offset += 50; load(); });
    load();
    return () => { clearTimeout(timer); stop(); };
});
