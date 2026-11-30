/*
 * Phones and tablets with the modern design (ISS00357, stage 4; Feature management "mobile_layout").
 * Only on <body class="exm-mobile">. The tables of the data lists and of the dashboard get the
 * class "exm-cards" and each cell the name of its column (data-exm-label), which
 * modern-mobile.css shows as cards below 768px. The dashboard loads its boxes later, and the
 * pages change by pjax: new tables are found as they come. The left menu over the page closes
 * when the shade beside it is touched.
 */
(function () {
    'use strict';
    if (!document.body || !document.body.classList.contains('exm-mobile')) {
        return;
    }

    var SELECTOR = 'table[id^="grid-table"], .box-dashboard table.table, #exm-dashboard table.table';

    function headings(table) {
        var names = [];
        var row = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1] : null;
        if (!row) {
            return names;
        }
        for (var i = 0; i < row.cells.length; i++) {
            var cell = row.cells[i];
            var text = (cell.textContent || '').replace(/\s+/g, ' ').trim();
            var span = parseInt(cell.getAttribute('colspan') || '1', 10) || 1;
            for (var k = 0; k < span; k++) {
                names.push(text);
            }
        }
        return names;
    }

    function label(table) {
        if (!table.tBodies.length) {
            return;
        }
        var names = headings(table);
        if (!names.length) {
            return;
        }
        table.classList.add('exm-cards');
        for (var b = 0; b < table.tBodies.length; b++) {
            var rows = table.tBodies[b].rows;
            for (var r = 0; r < rows.length; r++) {
                var cells = rows[r].cells;
                // a row of one cell across the table (no data, a message): as it is
                if (cells.length === 1 && cells[0].colSpan > 1) {
                    rows[r].classList.add('exm-cards-message');
                    continue;
                }
                var at = 0;
                for (var c = 0; c < cells.length; c++) {
                    if (!cells[c].hasAttribute('data-exm-label')) {
                        cells[c].setAttribute('data-exm-label', names[at] || '');
                    }
                    // a cell with nothing in it: left out of the card
                    // (not the check box and the buttons of a row)
                    var fixed = cells[c].classList.contains('column-__actions__') || cells[c].classList.contains('column-__row_selector__');
                    var empty = !fixed && (cells[c].textContent || '').trim() === '' && !cells[c].querySelector('img, svg, input, select, .label, .badge');
                    cells[c].classList.toggle('exm-cards-empty', empty);
                    at += cells[c].colSpan || 1;
                }
            }
        }
    }

    function scan(root) {
        var tables = (root || document).querySelectorAll ? (root || document).querySelectorAll(SELECTOR) : [];
        for (var i = 0; i < tables.length; i++) {
            label(tables[i]);
        }
    }

    scan(document);
    if (window.MutationObserver) {
        var pending = false;
        new MutationObserver(function () {
            if (pending) {
                return;
            }
            pending = true;
            window.setTimeout(function () {
                pending = false;
                scan(document);
            }, 50);
        }).observe(document.body, { childList: true, subtree: true });
    }

    // the left menu over the page: the shade closes it
    document.addEventListener('click', function (event) {
        var target = event.target;
        if (!target || !target.classList || !target.classList.contains('exm-mobile-shade')) {
            return;
        }
        var toggle = document.querySelector('.sidebar-toggle, [data-toggle="push-menu"], [data-toggle="offcanvas"]');
        if (toggle) {
            toggle.click();
        } else {
            document.body.classList.remove('sidebar-open');
        }
    });
    if (!document.querySelector('.exm-mobile-shade')) {
        var shade = document.createElement('div');
        shade.className = 'exm-mobile-shade';
        shade.setAttribute('aria-hidden', 'true');
        document.body.appendChild(shade);
    }
})();
