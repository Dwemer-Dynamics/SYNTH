/*
 * Themed dropdown list shared by SYNTH PrismaUI views with <select> controls.
 * The in-game web view draws native <select> popups as plain white system lists
 * that ignore page styles, so this script opens a themed list instead while
 * keeping the underlying <select> element, ID, value, and native input/change
 * events intact.
 */
(function () {
    'use strict';

    var GAP = 2;
    var EDGE = 8;
    var MAX_HEIGHT = 320;

    // The in-game web view may omit event.key on some keys, so map keyCode first.
    var KEY_CODES = {
        9: 'Tab',
        13: 'Enter',
        27: 'Escape',
        32: ' ',
        33: 'PageUp',
        34: 'PageDown',
        35: 'End',
        36: 'Home',
        38: 'ArrowUp',
        40: 'ArrowDown',
        115: 'F4'
    };

    var list = null;
    var owner = null;
    var openRect = null;
    var typed = '';
    var typedAt = 0;

    function keyName(event) {
        return KEY_CODES[event.keyCode] || event.key;
    }

    function selectDisabled(select) {
        return !select || select.disabled ||
            (typeof select.matches === 'function' && select.matches(':disabled'));
    }

    function themed(select) {
        return !!(select && select.tagName === 'SELECT' && !selectDisabled(select) && !select.multiple && !(select.size > 1));
    }

    function optionDisabled(option) {
        return !option || option.disabled ||
            (option.parentNode && option.parentNode.tagName === 'OPTGROUP' && option.parentNode.disabled);
    }

    function close(refocus) {
        if (!list) { return; }
        var select = owner;
        if (list.parentNode) { list.parentNode.removeChild(list); }
        list = null;
        owner = null;
        openRect = null;
        typed = '';
        typedAt = 0;
        if (select) {
            select.setAttribute('aria-expanded', 'false');
            if (refocus && select.isConnected && !selectDisabled(select)) {
                select.focus();
            }
        }
    }

    // Re-verify the select and option before applying a pick: the host may
    // disconnect, disable, or refill the select while its list is open.
    function choose(select, index, expectedOption) {
        close(true);
        if (!select || !select.isConnected || selectDisabled(select)) { return; }
        var option = select.options[index];
        if (!option || (expectedOption && option !== expectedOption) || optionDisabled(option)) { return; }
        if (select.selectedIndex === index) { return; }
        select.selectedIndex = index;
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function addOption(select, option, index) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'synth-dropdown-option';
        button.setAttribute('role', 'option');
        button.setAttribute('aria-selected', index === select.selectedIndex ? 'true' : 'false');
        button.textContent = option.label || option.text;
        button.disabled = optionDisabled(option);
        if (option.title) button.title = option.title;
        button.addEventListener('click', function (event) {
            event.stopPropagation();
            choose(select, index, option);
        });
        list.appendChild(button);
        return button;
    }

    // Size the list to its select and keep it within the viewport, flipping above when needed.
    function place(select) {
        var box = select.getBoundingClientRect();
        openRect = { top: box.top, left: box.left };
        var below = window.innerHeight - box.bottom - GAP - EDGE;
        var above = box.top - GAP - EDGE;
        var up = below < Math.min(MAX_HEIGHT, list.scrollHeight) && above > below;
        var room = Math.max(80, Math.min(MAX_HEIGHT, up ? above : below));
        list.style.maxHeight = room + 'px';
        list.style.minWidth = Math.max(box.width, 0) + 'px';
        list.style.maxWidth = Math.max(box.width, window.innerWidth - 2 * EDGE) + 'px';
        var left = Math.min(box.left, window.innerWidth - list.offsetWidth - EDGE);
        list.style.left = Math.max(EDGE, left) + 'px';
        var top = up ? box.top - GAP - list.offsetHeight : box.bottom + GAP;
        list.style.top = Math.max(EDGE, top) + 'px';
    }

    function open(select) {
        close(false);
        if (!themed(select) || !select.isConnected) { return; }
        owner = select;
        list = document.createElement('div');
        list.className = 'synth-dropdown';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-modal', 'true');
        if (select.id) { list.id = select.id + '-dropdown'; }
        var label = select.getAttribute('aria-label') ||
            (select.labels && select.labels[0] && select.labels[0].textContent);
        if (!label) {
            var labelledBy = select.getAttribute('aria-labelledby');
            var labelNode = labelledBy && document.getElementById(labelledBy);
            if (labelNode) { label = labelNode.textContent; }
        }
        if (label) { list.setAttribute('aria-label', label.trim()); }
        var style = window.getComputedStyle(select);
        list.style.fontFamily = style.fontFamily;
        list.style.fontSize = style.fontSize;

        var current = null;
        var group = null;
        for (var i = 0; i < select.options.length; i++) {
            var option = select.options[i];
            if (option.hidden) { continue; }
            var parent = option.parentNode;
            if (parent && parent.tagName === 'OPTGROUP' && parent !== group) {
                group = parent;
                var heading = document.createElement('div');
                heading.className = 'synth-dropdown-group';
                heading.textContent = parent.label;
                list.appendChild(heading);
            }
            var button = addOption(select, option, i);
            if (i === select.selectedIndex) { current = button; }
        }

        // Mount on document.body (or inside an active modal <dialog> so top-layer inertness never blocks clicks).
        var host = select.closest('dialog[open]') || document.body;
        host.appendChild(list);
        select.setAttribute('aria-haspopup', 'listbox');
        select.setAttribute('aria-expanded', 'true');
        place(select);

        var first = current && !current.disabled ? current : list.querySelector('.synth-dropdown-option:not(:disabled)');
        if (first) {
            first.focus();
            list.scrollTop = Math.max(0, first.offsetTop - (list.clientHeight - first.offsetHeight) / 2);
        }
    }

    function step(delta, toEnd, key) {
        if (!list) { return; }
        var buttons = Array.prototype.slice.call(list.querySelectorAll('.synth-dropdown-option:not(:disabled)'));
        if (!buttons.length) { return; }
        var at = buttons.indexOf(document.activeElement);
        var next;
        if (key) {
            var now = Date.now();
            typed = (now - typedAt < 750 ? typed : '') + key.toLowerCase();
            typedAt = now;
            next = -1;
            for (var i = 0; i < buttons.length && next < 0; i++) {
                if (buttons[i].textContent.toLowerCase().indexOf(typed) === 0) { next = i; }
            }
            if (next < 0) { return; }
        } else if (toEnd) {
            next = delta < 0 ? 0 : buttons.length - 1;
        } else {
            next = at < 0 ? (delta < 0 ? buttons.length - 1 : 0) : Math.max(0, Math.min(buttons.length - 1, at + delta));
        }
        buttons[next].focus();
        buttons[next].scrollIntoView({ block: 'nearest' });
    }

    // Stop the native popup: the in-game web view draws it as an unstyled white system list.
    document.addEventListener('mousedown', function (event) {
        if (themed(event.target) && event.button === 0) {
            event.preventDefault();
            event.target.focus();
        }
    }, true);

    document.addEventListener('click', function (event) {
        var select = event.target;
        if (!themed(select)) { return; }
        event.preventDefault();
        event.stopPropagation();
        if (owner === select) {
            close(true);
        } else {
            open(select);
        }
    }, true);

    // Capture on window with stopImmediatePropagation so Escape closes only the
    // open dropdown and never closes the host menu or modal.
    window.addEventListener('keydown', function (event) {
        var key = keyName(event);
        if (list) {
            switch (key) {
            case 'Escape':
                close(true);
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            case 'Tab':
                close(true);
                return;
            case 'Enter':
            case ' ':
                event.preventDefault();
                event.stopImmediatePropagation();
                if (!event.repeat && list.contains(document.activeElement) && !document.activeElement.disabled) {
                    document.activeElement.click();
                }
                return;
            case 'ArrowDown':
                step(1, false);
                break;
            case 'ArrowUp':
                step(-1, false);
                break;
            case 'Home':
            case 'PageUp':
                step(-1, true);
                break;
            case 'End':
            case 'PageDown':
                step(1, true);
                break;
            default:
                if (!key || key.length !== 1 || key === ' ' || event.ctrlKey || event.altKey || event.metaKey) {
                    return;
                }
                step(0, false, key);
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        var select = event.target;
        if (!themed(select)) { return; }
        var opens = key === 'Enter' || key === ' ' || key === 'F4' ||
            (event.altKey && (key === 'ArrowDown' || key === 'ArrowUp'));
        if (opens) {
            event.preventDefault();
            event.stopImmediatePropagation();
            if (!event.repeat) { open(select); }
        }
    }, true);

    // Dismiss on outside click, resize, blur, focus leaving, or a scroll that actually moves owner.
    document.addEventListener('mousedown', function (event) {
        if (list && !list.contains(event.target) && event.target !== owner) { close(false); }
    }, true);
    document.addEventListener('scroll', function (event) {
        if (!list || !owner || event.target === list) { return; }
        if (!owner.isConnected) {
            close(false);
            return;
        }
        var rect = owner.getBoundingClientRect();
        if (!openRect || Math.abs(rect.top - openRect.top) > 1 || Math.abs(rect.left - openRect.left) > 1) {
            close(false);
        }
    }, true);
    document.addEventListener('toggle', function (event) {
        if (list && owner && event.target && event.target.contains && event.target.contains(owner) && !event.target.open) {
            close(false);
        }
    }, true);
    window.addEventListener('resize', function () { close(false); });
    window.addEventListener('blur', function () { close(false); });
    document.addEventListener('focusin', function (event) {
        if (list && !list.contains(event.target) && event.target !== owner) { close(false); }
    });

    window.synthDropdown = { close: close };
}());
