// Plays one published diary entry aloud in bounded WAV sections; the server owns text, voice, and chunking.
window.SynthDiaryAudio = {
    create(apiRoot, onError) {
        let active = null;

        // Clear active state before releasing media resources so late callbacks cannot revive stopped playback.
        const stop = () => {
            if (!active) return;
            const {button, controller, audio, url} = active;
            active = null;
            controller.abort();
            audio.onended = null;
            audio.onerror = null;
            audio.pause();
            audio.removeAttribute('src');
            audio.load();
            if (url) URL.revokeObjectURL(url);
            button.textContent = 'Play';
            button.setAttribute('aria-pressed', 'false');
        };
        window.addEventListener('pagehide', stop);

        const toggle = (button, identity) => {
            const stopping = active?.button === button;
            stop();
            if (stopping) return;

            const controller = new AbortController();
            const audio = new Audio();
            const job = {button, controller, audio, url: null};
            active = job;

            const fail = (message, code) => {
                if (active !== job) return;
                stop();
                if (typeof onError === 'function') onError(message, code);
            };

            const play = async part => {
                if (active !== job) return;
                button.textContent = 'Stop · Preparing…';
                button.setAttribute('aria-pressed', 'true');
                try {
                    const response = await fetch(apiRoot + '/diary/audio', {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        signal: controller.signal,
                        headers: {
                            'Content-Type': 'application/json',
                            'X-Synth-Request': 'diary-audio',
                        },
                        body: JSON.stringify({...identity, part}),
                    });
                    if (active !== job) return;
                    if (!response.ok) {
                        const error = await response.json().catch(() => ({}));
                        fail(error.error || 'Voice unavailable.', error.code);
                        return;
                    }
                    const more = response.headers.get('X-Synth-More');
                    const blob = await response.blob();
                    if (active !== job) return;
                    if (blob.type !== 'audio/wav' || !['0', '1'].includes(more)) {
                        fail('Invalid diary audio.');
                        return;
                    }
                    if (job.url) URL.revokeObjectURL(job.url);
                    job.url = URL.createObjectURL(blob);
                    audio.onended = () => {
                        if (active !== job) return;
                        if (more === '1' && part < 31) play(part + 1);
                        else stop();
                    };
                    audio.src = job.url;
                    await audio.play();
                    if (active === job) button.textContent = 'Stop';
                } catch (err) {
                    if (err?.name === 'AbortError') return;
                    fail('Could not play this diary entry.');
                }
            };

            audio.onerror = () => fail('Could not play this diary entry.');
            play(0);
        };

        return {toggle, stop};
    },
};
