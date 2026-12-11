/*
 * The bar at the very top of the screens (feature "admin_bar", Services\Site\AdminBar).
 * Loaded only while the feature is on. No request of its own:
 * - the two menus (add, the user) open and close: click, Escape, a click outside, the arrow keys;
 * - on a pjax page the server sends the bar of the new page in the script of the content
 *   (ExmentAdminBar.replace(html)), which takes the place of the old bar.
 * The handlers are on the document, so a replaced bar needs nothing more.
 */
(function () {
    'use strict';

    var BAR_ID = 'exm-admin-bar';

    function bar() {
        return document.getElementById(BAR_ID);
    }

    function menuOf(button) {
        var id = button.getAttribute('aria-controls');
        return id ? document.getElementById(id) : null;
    }

    function links(menu) {
        return Array.prototype.slice.call(menu.querySelectorAll('a[href]'));
    }

    function close(button, focusButton) {
        var menu = menuOf(button);
        button.setAttribute('aria-expanded', 'false');
        if (menu) {
            menu.hidden = true;
        }
        if (focusButton) {
            button.focus();
        }
    }

    function closeAll(except) {
        var root = bar();
        if (!root) {
            return;
        }
        root.querySelectorAll('.exm-ab-button[aria-expanded="true"]').forEach(function (button) {
            if (button !== except) {
                close(button, false);
            }
        });
    }

    function open(button, focusFirst) {
        var menu = menuOf(button);
        if (!menu) {
            return;
        }
        closeAll(button);
        button.setAttribute('aria-expanded', 'true');
        menu.hidden = false;
        if (focusFirst) {
            var items = links(menu);
            if (items.length > 0) {
                items[0].focus();
            }
        }
    }

    document.addEventListener('click', function (e) {
        var target = e.target instanceof Element ? e.target : null;
        var button = target ? target.closest('#' + BAR_ID + ' .exm-ab-button') : null;
        if (button) {
            e.preventDefault();
            if (button.getAttribute('aria-expanded') === 'true') {
                close(button, false);
            } else {
                open(button, false);
            }
            return;
        }
        // a click outside the menus (or on one of their links) closes them
        closeAll(null);
    });

    document.addEventListener('keydown', function (e) {
        var target = e.target instanceof Element ? e.target : null;
        var root = bar();
        if (!target || !root || !root.contains(target)) {
            return;
        }
        var button = target.closest('.exm-ab-button');
        var menu = target.closest('.exm-ab-dropdown');
        if (e.key === 'Escape') {
            var owner = menu ? root.querySelector('[aria-controls="' + menu.id + '"]') : button;
            if (owner && owner.getAttribute('aria-expanded') === 'true') {
                e.preventDefault();
                close(owner, true);
            }
            return;
        }
        if (button && e.key === 'ArrowDown') {
            e.preventDefault();
            open(button, true);
            return;
        }
        if (menu && (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Home' || e.key === 'End')) {
            var items = links(menu);
            var index = items.indexOf(target);
            if (items.length === 0) {
                return;
            }
            e.preventDefault();
            if (e.key === 'Home') {
                index = 0;
            } else if (e.key === 'End') {
                index = items.length - 1;
            } else {
                index = (index + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
            }
            items[index].focus();
        }
    });

    // leaving the menu with Tab closes it
    document.addEventListener('focusin', function (e) {
        var root = bar();
        var target = e.target instanceof Element ? e.target : null;
        if (!root || !target) {
            return;
        }
        root.querySelectorAll('.exm-ab-button[aria-expanded="true"]').forEach(function (button) {
            var menu = menuOf(button);
            if (target !== button && !(menu && menu.contains(target))) {
                close(button, false);
            }
        });
    });

    window.ExmentAdminBar = {
        /** Put the bar of the new page (a pjax page) in place of the bar shown. */
        replace: function (html) {
            var old = bar();
            if (!old || typeof html !== 'string' || html === '') {
                return;
            }
            var box = document.createElement('div');
            box.innerHTML = html.trim();
            var next = box.firstElementChild;
            if (next && next.id === BAR_ID) {
                old.replaceWith(next);
            }
        }
    };
})();
