/**
 * WkList: the list furniture shared by World Knowledge's three views (Lore, World State, Dynamic): filter chips, the
 * count line above a table, the numbered pager below it, tag chips and the small badges. Every value enters the page as
 * a text node or an attribute value, never as markup.
 */
(() => {
    'use strict';
    const h = SynthUi.h;
    const number = value => Number(value || 0).toLocaleString('en-US');

    // One "Label: [chip] [chip]" row. options: [[value, text]]; the chosen chip has aria-pressed="true".
    const filterRow = ({label, options, value, onPick}) => h('div', {class: 'wk-filter'},
        h('strong', {class: 'wk-filter-label', text: label + ':'}),
        h('div', {class: 'wk-filter-chips', role: 'group', 'aria-label': label}, options.map(([key, text]) => {
            const chip = h('button', {type: 'button', class: 'wk-chip', 'aria-pressed': String(key === value), 'data-value': key, text});
            chip.addEventListener('click', () => onPick(key));
            return chip;
        })));

    // "Showing 1–50 of 312 entries" on the left, "Page 1 of 7" on the right.
    const countBar = ({offset, shown, total, size, noun}) => h('p', {class: 'wk-count', role: 'status'},
        h('span', {}, 'Showing ', h('strong', {text: `${number(offset + 1)}–${number(offset + shown)}`}), ' of ', h('strong', {text: number(total)}), ' ' + noun),
        h('span', {}, 'Page ', h('strong', {text: number(Math.floor(offset / size) + 1)}), ' of ', h('strong', {text: number(Math.max(1, Math.ceil(total / size)))})));

    // « Previous 1 … 4 5 6 … 12 Next »; empty when one page holds everything. onGo receives the new offset.
    const pager = ({offset, total, size, onGo}) => {
        const pages = Math.ceil(total / size);
        if (pages <= 1) return [];
        const current = Math.floor(offset / size) + 1;
        const button = (text, page, attrs = {}) => {
            const node = h('button', {type: 'button', text, ...attrs});
            node.addEventListener('click', () => onGo((page - 1) * size));
            return node;
        };
        const list = [];
        for (let page = 1; page <= pages; page++) {
            if (page === 1 || page === pages || Math.abs(page - current) <= 2) {
                list.push(button(String(page), page, {'aria-label': `Page ${page}`, 'aria-current': page === current ? 'page' : null}));
            } else if (page === 2 || page === pages - 1) {
                list.push(h('span', {class: 'wk-pager-gap', 'aria-hidden': 'true', text: '…'}));
            }
        }
        return [
            button('« Previous', current - 1, {disabled: current === 1}),
            ...list,
            button('Next »', current + 1, {disabled: current === pages}),
        ];
    };

    // Comma separated tags (or a list) as chips; a muted word when there are none.
    const tags = (value, none = 'None') => {
        const list = (Array.isArray(value) ? value : String(value ?? '').split(',')).map(tag => String(tag).trim()).filter(Boolean);
        return list.length ? h('div', {class: 'wk-tags'}, list.map(tag => h('span', {class: 'wk-tag', text: tag})))
            : h('span', {class: 'wk-none', text: none});
    };

    const badge = (text, tone) => h('span', {class: `wk-badge is-${tone}`, text});

    // A stored slug as people read it: "food_drink" is "Food Drink".
    const words = slug => String(slug ?? '').split(/[_\s]+/).filter(Boolean).map(word => word[0].toUpperCase() + word.slice(1)).join(' ');

    // Article text with {{player}} shown as the player, in the accent colour; "The" where a sentence starts.
    const playerText = text => String(text ?? '').split('{{player}}').flatMap((part, index, parts) => (index
        ? [h('em', {class: 'wk-player', text: `${/(^|[.!?])\s*$/.test(parts[index - 1]) ? 'The' : 'the'} Sole Survivor`}), part] : [part]));

    // The dashed box shown instead of an empty table.
    const empty = (title, ...body) => h('div', {class: 'wk-empty'}, h('strong', {text: title}), body);

    window.WkList = {filterRow, countBar, pager, tags, badge, words, playerText, empty, number};
})();
