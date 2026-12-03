/*
 * The favorites and the search of the left menu (ISS00357, Feature management "menu_favorites").
 * Only when the sidebar has #exm-menu-favorites (the feature is on for the user).
 *
 * - a star on each item (on hover or focus; on a touch screen, always): put on or taken off by
 *   the server (webapi/menu_favorites/toggle), which answers with the favorites drawn again
 * - the search: the items whose name has the words, with their groups opened
 * - the groups opened below ("open below"): kept in the browser (localStorage), opened again on
 *   the next page
 */
(function () {
    'use strict';

    var STORE = 'exment.menu.open';

    function ready(fn) {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn);
        }
    }

    function readOpen() {
        try {
            var v = JSON.parse(window.localStorage.getItem(STORE) || '[]');
            return Array.isArray(v) ? v.map(String) : [];
        } catch (e) {
            return [];
        }
    }

    function writeOpen(ids) {
        try {
            window.localStorage.setItem(STORE, JSON.stringify(ids));
        } catch (e) {
            // a private window: not kept
        }
    }

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    ready(function () {
        var box = document.getElementById('exm-menu-favorites');
        var menu = document.getElementById('exm-sidebar-menu');
        if (!box || !menu) {
            return;
        }
        var ids = [];
        try {
            ids = JSON.parse(box.getAttribute('data-ids') || '[]').map(String);
        } catch (e) {
            ids = [];
        }
        var url = box.getAttribute('data-toggle-url');
        var addLabel = box.getAttribute('data-add');
        var removeLabel = box.getAttribute('data-remove');

        // ---- the stars
        function paint(button, on) {
            button.classList.toggle('is-on', on);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
            button.setAttribute('title', on ? removeLabel : addLabel);
            button.setAttribute('aria-label', on ? removeLabel : addLabel);
            button.firstChild.className = 'fa ' + (on ? 'fa-star' : 'fa-star-o');
        }

        function redraw(html) {
            Array.prototype.slice.call(box.querySelectorAll('li:not(.header)')).forEach(function (li) {
                li.parentNode.removeChild(li);
            });
            box.insertAdjacentHTML('beforeend', html);
        }

        menu.querySelectorAll('li[data-menu-id]:not(.treeview)').forEach(function (li) {
            var id = li.getAttribute('data-menu-id');
            var link = li.querySelector(':scope > a');
            if (!id || !link) {
                return;
            }
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'exm-menu-star';
            button.appendChild(document.createElement('i'));
            paint(button, ids.indexOf(id) >= 0);
            button.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var body = new FormData();
                body.append('id', id);
                body.append('_token', csrf());
                fetch(url, {method: 'POST', body: body, credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}})
                    .then(function (r) {
                        return r.json().then(function (json) {
                            return {ok: r.ok, json: json};
                        });
                    })
                    .then(function (res) {
                        if (!res.ok) {
                            if (window.toastr && res.json && res.json.message) {
                                window.toastr.error(res.json.message);
                            }
                            return;
                        }
                        ids = (res.json.ids || []).map(String);
                        paint(button, !!res.json.favorite);
                        redraw(res.json.html || '');
                    });
            });
            li.classList.add('exm-has-star');
            li.appendChild(button);
        });

        // ---- the search
        var search = document.getElementById('exm-menu-search');
        if (search) {
            search.addEventListener('input', function () {
                var words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
                menu.querySelectorAll('li[data-menu-id]').forEach(function (li) {
                    li.classList.remove('exm-menu-hidden', 'exm-menu-found');
                });
                if (words.length === 0) {
                    menu.classList.remove('exm-menu-searching');
                    return;
                }
                menu.classList.add('exm-menu-searching');
                menu.querySelectorAll('li[data-menu-id]:not(.treeview)').forEach(function (li) {
                    var text = (li.textContent || '').toLowerCase();
                    var hit = words.every(function (w) {
                        return text.indexOf(w) >= 0;
                    });
                    if (hit) {
                        li.classList.add('exm-menu-found');
                        // its groups too
                        var parent = li.parentElement ? li.parentElement.closest('li.treeview') : null;
                        while (parent) {
                            parent.classList.add('exm-menu-found');
                            parent = parent.parentElement ? parent.parentElement.closest('li.treeview') : null;
                        }
                    }
                });
                menu.querySelectorAll('li[data-menu-id]').forEach(function (li) {
                    if (!li.classList.contains('exm-menu-found')) {
                        li.classList.add('exm-menu-hidden');
                    }
                });
            });
            search.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    search.value = '';
                    search.dispatchEvent(new Event('input'));
                }
            });
        }

        // ---- the groups opened below: kept in the browser
        if (!document.body.classList.contains('exm-menu-flyout')) {
            var open = readOpen();
            open.forEach(function (id) {
                var li = menu.querySelector('li.treeview[data-menu-id="' + CSS.escape(id) + '"]');
                if (li) {
                    li.classList.add('menu-open');
                    var sub = li.querySelector(':scope > ul.treeview-menu');
                    if (sub) {
                        sub.style.display = 'block';
                    }
                }
            });
            menu.addEventListener('click', function (e) {
                var link = e.target.closest('li.treeview > a');
                if (!link) {
                    return;
                }
                // after the menu opened or closed it
                window.setTimeout(function () {
                    var now = Array.prototype.slice.call(menu.querySelectorAll('li.treeview.menu-open[data-menu-id]')).map(function (li) {
                        return li.getAttribute('data-menu-id');
                    });
                    writeOpen(now);
                }, 400);
            });
        }
    });
})();
