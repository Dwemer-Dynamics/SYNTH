/*
 * Compact help tip shared by the SYNTH menu, Settings, and Utilities. It shows the help text of the
 * control under the mouse or with keyboard focus in a small box right beside that control, so the
 * player does not have to look down at the footer. The tip is hidden from screen readers because
 * each control already exposes its help text, and pointer events pass through it.
 *
 * The tip is attached to document.body rather than inside a transformed panel so fixed coordinates
 * stay accurate. Its ID is `<root.id>-help-tip` for theme packs.
 *
 * Usage: const tip = new window.SynthHelpTip(rootElement); tip.show(control, text); tip.hide();
 */
(() => {
    'use strict';

    const GAP = 6;
    const EDGE = 8;

    function SynthHelpTip(root, allowOverlap) {
        this.allowOverlap = Boolean(allowOverlap);
        this.root = root;
        this.anchor = null;
        this.moving = false;
        this.node = document.createElement('div');
        this.node.id = root.id + '-help-tip';
        this.node.className = 'synth-help-tip';
        this.node.setAttribute('aria-hidden', 'true');
        this.node.hidden = true;
        document.body.appendChild(this.node);

        const self = this;
        root.addEventListener('animationstart', event => {
            if (event.target !== root) return;
            self.moving = true;
            self.node.style.visibility = 'hidden';
        });
        const finishAnimation = event => {
            if (event.target !== root) return;
            self.moving = false;
            self.place();
        };
        root.addEventListener('animationend', finishAnimation);
        root.addEventListener('animationcancel', finishAnimation);
        root.addEventListener('transitionend', () => self.place());
        root.addEventListener('scroll', () => self.place(), true);
        window.addEventListener('resize', () => self.place());
        new MutationObserver(records => {
            if (self.node.hidden) return;
            if (records.some(record => record.target !== self.node)) self.place();
        }).observe(document.body, {
            subtree: true,
            childList: true,
            attributes: true,
            attributeFilter: ['hidden', 'class', 'open']
        });
    }

    function coveredByDialog(control) {
        const dialogs = document.querySelectorAll('[role="dialog"], [role="alertdialog"], dialog[open]');
        return Array.prototype.some.call(dialogs, dialog =>
            !dialog.contains(control) && !dialog.hidden && dialog.getClientRects().length > 0
        );
    }

    SynthHelpTip.prototype.show = function (control, text) {
        if (!control || !text || !control.getBoundingClientRect) {
            this.hide();
            return;
        }
        this.anchor = control;
        if (this.node.textContent !== text) this.node.textContent = text;
        this.node.hidden = false;
        this.place();
    };

    SynthHelpTip.prototype.hide = function () {
        this.anchor = null;
        this.node.hidden = true;
    };

    SynthHelpTip.prototype.place = function () {
        if (!this.anchor || this.node.hidden || this.moving) return;
        if (!this.anchor.isConnected || coveredByDialog(this.anchor)) {
            this.hide();
            return;
        }
        const box = this.anchor.getBoundingClientRect();
        const scroller = this.anchor.closest('.choices, .tools, .modal-content');
        const bounds = (scroller || this.root).getBoundingClientRect();
        if (!box.width || !box.height || box.left < bounds.left || box.right > bounds.right ||
            box.top < bounds.top || box.bottom > bounds.bottom) {
            this.node.style.visibility = 'hidden';
            return;
        }
        const viewWidth = document.documentElement.clientWidth;
        const viewHeight = document.documentElement.clientHeight;
        this.node.style.left = EDGE + 'px';
        const tipWidth = this.node.offsetWidth;
        const tipHeight = this.node.offsetHeight;
        let left = box.left + Math.min(box.width, 240) / 2 - tipWidth / 2;
        left = Math.max(EDGE, Math.min(left, viewWidth - EDGE - tipWidth));
        const below = box.bottom + GAP;
        const above = box.top - GAP - tipHeight;
        const protectedElements = this.root.querySelectorAll(
            'button, input, select, h1, h2, h3, .menu-footer, .tool-progress, .tool-counts, .tool-status'
        );
        const fits = (candLeft, candTop) => {
            if (candLeft < EDGE || candLeft + tipWidth > viewWidth - EDGE ||
                candTop < EDGE || candTop + tipHeight > viewHeight - EDGE) return false;
            return !Array.prototype.some.call(protectedElements, element => {
                const area = element.getBoundingClientRect();
                return area.width && area.height && candLeft < area.right && candLeft + tipWidth > area.left &&
                    candTop < area.bottom && candTop + tipHeight > area.top;
            });
        };
        const middle = box.top + (box.height - tipHeight) / 2;
        let position = [[left, below], [left, above], [box.right + GAP, middle], [box.left - GAP - tipWidth, middle]]
            .find(point => fits(point[0], point[1]));
        if (!position && this.allowOverlap) {
            position = [left, below + tipHeight <= viewHeight - EDGE ? below : Math.max(EDGE, above)];
        }
        this.node.style.visibility = position ? '' : 'hidden';
        if (position) {
            this.node.style.left = Math.round(position[0]) + 'px';
            this.node.style.top = Math.round(position[1]) + 'px';
        }
    };

    window.SynthHelpTip = SynthHelpTip;
})();
