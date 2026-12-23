'use strict';
// Recent Context viewer. The plugin calls window.synthRecentSet(json) with
// {"version": 1, "type": "recentSet", "corner": 0-3, "appear", "lines": [{"speaker", "text", "vanilla"}]}, oldest first,
// each time the lines or the corner change and each time it shows the view. appear replays CHIM 4's slide-in.
// The page sends nothing back; text is always set as text, never HTML.
(() => {
    const viewer = document.getElementById('recent-viewer');
    const log = document.getElementById('recent-log');
    const empty = document.getElementById('recent-empty');
    const corners = ['tl', 'tr', 'bl', 'br'];

    window.synthRecentSet = json => {
        let data;
        try { data = JSON.parse(json); } catch { return; }
        if (!data || data.version !== 1 || data.type !== 'recentSet' || !corners[data.corner] ||
            !Array.isArray(data.lines) || data.lines.length > 12 ||
            data.lines.some(row => typeof row?.speaker !== 'string' || typeof row.text !== 'string' ||
                typeof row.vanilla !== 'boolean')) return;
        viewer.dataset.corner = corners[data.corner];
        log.replaceChildren(...data.lines.map(row => {
            const line = document.createElement('p');
            if (row.vanilla) line.className = 'vanilla';
            if (row.speaker) {
                const speaker = document.createElement('strong');
                speaker.textContent = row.speaker;
                line.append(speaker);
            }
            line.append(row.text);
            return line;
        }));
        empty.hidden = log.childElementCount > 0;
        viewer.hidden = false;
        if (data.appear === true) {
            viewer.classList.remove('appear');
            void viewer.offsetWidth;
            viewer.classList.add('appear');
        }
        // The viewer follows the newest line; anything above it fades under the header.
        log.scrollTop = log.scrollHeight;
        log.classList.toggle('has-older', log.scrollTop > 0);
    };
})();
