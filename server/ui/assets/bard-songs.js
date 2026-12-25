// Songs page: browse, stream, favourite, download, and delete saved performances from /api/v1/music/songs.
// Playing a song streams its stored WAV and never starts music generation or speech synthesis.
SynthUi.page('roleplay-songs', ctx => {
    'use strict';
    const root = ctx.root.querySelector('[data-library]');
    const csrf = ctx.data.csrf || '';
    const endpoint = ctx.url.root('/music/songs');
    const get = selector => root.querySelector(selector);
    const list = get('[data-list]'), player = get('.song-player'), audio = get('audio');
    const search = get('[data-search]'), performer = get('[data-performer]'), run = get('[data-run]');
    const favFilter = get('[data-favourites]'), favToggle = get('[data-favourite]'), delButton = get('[data-delete]');
    const notice = get('[data-notice]');
    let offset = 0, current = null, version = 0, timer, mutating = false, favouritesOnly = false;
    let selection = new URLSearchParams(location.search).get('playthrough') || '';
    let recording = null;
    const audioCache = new Map();

    const runName = item => {
        const id = String(item.playthrough_id || '');
        const label = String(item.character_name || '').trim();
        if (!label || label === id) return id || 'Playthrough';
        return label + ' · ' + id.slice(0, 8);
    };
    const span = text => ctx.h('span', {text});
    const musicIconFor = provider => {
        const lower = String(provider || '').toLowerCase();
        if (lower.includes('eleven')) return 'eleven';
        if (lower.includes('suno')) return 'suno';
        if (lower.includes('minimax')) return 'minimax';
        if (lower.includes('ace')) return 'ace';
        return '';
    };
    const formatDuration = ms => {
        const seconds = Math.max(0, Math.round(Number(ms || 0) / 1000));
        return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    };
    const safeFilename = title => String(title || 'song').replace(/[\\/:*?"<>|]+/g, '_').trim() || 'song';
    const paintFavButton = song => {
        const on = Boolean(song?.favourite);
        favToggle.setAttribute('aria-pressed', String(on));
        favToggle.textContent = on ? '★ Favourited' : '☆ Favourite';
        favToggle.disabled = mutating || !song;
        delButton.disabled = mutating || !song;
    };
    const stop = () => {
        recording?.abort();
        recording = null;
        audio.pause();
        audio.removeAttribute('src');
        audio.load();
    };
    const revokeAllAudio = () => {
        for (const cachedUrl of audioCache.values()) URL.revokeObjectURL(cachedUrl);
        audioCache.clear();
    };

    const select = async (song, autoplay = false) => {
        const songId = song ? String(song.id) : '';
        const changed = String(current?.id ?? '') !== songId;
        current = song;
        if (changed) stop();
        player.hidden = !song;
        paintFavButton(song);
        if (!song) return;
        for (const button of list.children) {
            button.setAttribute('aria-current', String(button.dataset.id === songId));
        }
        get('[data-title]').textContent = song.title || 'Untitled';
        get('[data-place]').textContent = [song.performer, song.location].filter(Boolean).join(' · ');
        get('[data-lyrics]').textContent = song.lyrics || '';
        get('[data-lyrics-block]').hidden = !song.lyrics;
        const serviceLabel = song.provider + (song.model && song.model !== 'server-default' ? ' · ' + song.model : '');
        const providerEl = get('[data-provider]');
        providerEl.textContent = serviceLabel || 'Unknown';
        const iconSlug = musicIconFor(song.provider);
        if (iconSlug) providerEl.dataset.musicIcon = iconSlug;
        else delete providerEl.dataset.musicIcon;
        get('[data-date]').textContent = song.game_date || SynthUi.formatLocalTime(song.created_at) || 'Unknown';
        get('[data-playthrough]').textContent = [...run.options].find(o => o.value === song.playthrough_id)?.text || song.playthrough_id;
        get('[data-voice]').textContent = song.voice || 'Original singer';
        const wavUrl = endpoint + '?audio=' + encodeURIComponent(songId);
        const download = get('[data-download]');
        download.href = wavUrl;
        download.download = safeFilename(song.title) + '.wav';
        const cached = audioCache.get(songId);
        if (cached) {
            if (audio.src !== cached) audio.src = cached;
            if (autoplay) audio.paused ? audio.play().catch(() => {}) : audio.pause();
            return;
        }
        recording?.abort();
        const controller = new AbortController();
        recording = controller;
        try {
            const response = await fetch(wavUrl, {signal: controller.signal, cache: 'no-store', credentials: 'same-origin'});
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/wav')) throw new Error();
            const wav = await response.blob();
            if (controller.signal.aborted) return;
            const objectUrl = URL.createObjectURL(wav);
            audioCache.set(songId, objectUrl);
            audio.src = objectUrl;
            if (autoplay) audio.play().catch(() => {});
        } catch {
            if (!controller.signal.aborted) notice.textContent = 'Recording unavailable. Select the song to retry.';
        }
    };

    const mutate = async action => {
        if (mutating || !current) return;
        const target = current;
        if (action === 'delete' && !window.confirm('Permanently delete "' + (target.title || 'this song') + '"? This cannot be undone.')) {
            return;
        }
        mutating = true;
        paintFavButton(target);
        notice.textContent = action === 'delete' ? 'Deleting song…' : 'Updating favourite…';
        try {
            const answer = await ctx.api.json(endpoint, {
                method: 'POST',
                purpose: 'music-songs',
                headers: {'X-CSRF-Token': csrf},
                body: {id: Number(target.id), playthrough_id: target.playthrough_id, action, csrf_token: csrf},
                signal: ctx.signal,
            });
            if (!answer?.changed) throw new Error('The song could not be updated.');
            if (action === 'delete') {
                const key = String(target.id);
                const cachedUrl = audioCache.get(key);
                if (cachedUrl) {
                    URL.revokeObjectURL(cachedUrl);
                    audioCache.delete(key);
                }
                stop();
                current = null;
                mutating = false;
                await load();
                return;
            }
            target.favourite = action === 'favourite';
            mutating = false;
            paintFavButton(target);
            notice.textContent = '';
            await load();
        } catch (error) {
            mutating = false;
            paintFavButton(current);
            if (error?.name !== 'AbortError') notice.textContent = error.message || 'Could not update the song.';
        }
    };

    const load = async () => {
        const request = ++version;
        const who = performer.value;
        const query = new URLSearchParams({offset: String(offset), q: search.value.trim(), performer: who, playthrough_id: selection});
        if (favouritesOnly) query.set('favourites', '1');
        notice.textContent = 'Loading songs…';
        try {
            const data = await ctx.api.json(endpoint + '?' + query, {signal: ctx.signal});
            if (request !== version) return;
            if (offset && !data.items.length) { offset = 0; return load(); }
            const performers = Array.isArray(data.performers) ? data.performers : [];
            const playthroughs = Array.isArray(data.playthroughs) ? data.playthroughs : [];
            performer.replaceChildren(new Option('All musicians', ''), ...performers.map(name => new Option(name, name)));
            if (who && !performers.includes(who)) performer.add(new Option(who, who));
            performer.value = who;
            run.replaceChildren(new Option('All saves', ''), ...playthroughs.map(row => new Option(runName(row), row.playthrough_id)));
            if (selection && !playthroughs.some(row => row.playthrough_id === selection)) run.add(new Option('Selected Save', selection));
            run.value = selection;
            get('[data-count]').textContent = data.total + (data.total === 1 ? ' song' : ' songs');
            get('.song-pages').hidden = data.total <= 50;
            get('[data-page]').textContent = (offset + 1) + '–' + (offset + data.items.length) + ' of ' + data.total;
            get('[data-back]').disabled = !offset;
            get('[data-next]').disabled = offset + data.items.length >= data.total;
            list.replaceChildren();
            for (const song of data.items) {
                const titleLine = (song.favourite ? '★ ' : '') + (song.title || 'Untitled');
                const subLine = [song.performer, song.location].filter(Boolean).join(' · ');
                const details = span(subLine);
                details.prepend(ctx.h('strong', {text: titleLine}));
                const provSpan = span(song.provider || '');
                const provIcon = musicIconFor(song.provider);
                if (provIcon) provSpan.dataset.musicIcon = provIcon;
                const button = ctx.h('button', {type: 'button', class: 'song-row', 'data-id': String(song.id)},
                    details, provSpan, span(formatDuration(song.duration_ms)));
                button.addEventListener('click', () => select(song, true));
                list.append(button);
            }
            const filtered = Boolean(search.value.trim() || who || selection || favouritesOnly);
            notice.textContent = data.total ? '' : filtered
                ? 'No songs match these filters.'
                : 'New performances will appear here. Ask a musician to sing in the Commonwealth.';
            select(data.items.find(item => String(item.id) === String(current?.id ?? '')) || data.items[0] || null);
        } catch (error) {
            if (request === version && error?.name !== 'AbortError') notice.textContent = 'Could not read the song library. Check local access and the database.';
        }
    };

    const filter = () => { offset = 0; load(); };
    search.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(filter, 200); });
    performer.addEventListener('change', filter);
    run.addEventListener('change', () => {
        selection = run.value;
        const addr = new URL(location.href);
        if (selection) addr.searchParams.set('playthrough', selection);
        else addr.searchParams.delete('playthrough');
        history.replaceState(null, '', addr);
        filter();
    });
    favFilter.addEventListener('click', () => {
        favouritesOnly = !favouritesOnly;
        favFilter.setAttribute('aria-pressed', String(favouritesOnly));
        filter();
    });
    favToggle.addEventListener('click', () => mutate(current?.favourite ? 'unfavourite' : 'favourite'));
    delButton.addEventListener('click', () => mutate('delete'));
    get('[data-back]').addEventListener('click', () => { offset = Math.max(0, offset - 50); load(); });
    get('[data-next]').addEventListener('click', () => { offset += 50; load(); });
    load();

    return () => {
        clearTimeout(timer);
        stop();
        revokeAllAudio();
    };
});
