/**
 * Lines typed like a spreadsheet: a child table shown as a table in the form, whose table has the
 * option "grid_input" on (the table carries data-grid-input; DefaultForm::addHasManyTable).
 *
 * - Enter in a cell goes to the same column of the next line; on the last line it adds a line
 *   (with the "new" button, so every input is set up as usual). Tab goes across, as always.
 * - Ctrl+D copies the cell of the line above into this cell (as "fill down" in a spreadsheet).
 * - Text pasted from a spreadsheet (lines and tabs) fills the cells from this one, right and
 *   down, adding the lines it needs. A choice is matched by its value or its text; a choice that
 *   is searched on the server (select2 with ajax) is left as it is.
 * - Narrow cells: the icons before the inputs are hidden and the paddings smaller.
 *
 * What is typed is checked by Exment as before when the form is saved: nothing here saves.
 * The calculations of the form (calc_formula) run on the change events these send.
 */
(function ($) {
    'use strict';

    var TABLE = 'table.has-many-table[data-grid-input]';

    function injectStyle() {
        if (document.getElementById('exm-grid-input-style')) {
            return;
        }
        var css = TABLE + ' td,' + TABLE + ' th{padding:2px 3px!important}' +
            TABLE + ' .input-group-text,' + TABLE + ' .input-group-addon{display:none!important}' +
            TABLE + ' .input-group > .form-control{border-radius:3px!important}' +
            TABLE + ' .form-control{min-width:3em;width:100%;padding:2px 5px;height:auto}' +
            TABLE + ' .select2-container{min-width:5em;width:100%!important}' +
            TABLE + ' td .btn-sm,' + TABLE + ' td .btn{padding:1px 5px;font-size:12px}' +
            TABLE + ' td > .form-group, ' + TABLE + ' td .form-group{margin-bottom:0}' +
            TABLE + ' td:focus-within{outline:2px solid #3c8dbc;outline-offset:-2px}' +
            '[class*="hasmanyblock-"]:has(> ' + TABLE + '){overflow-x:auto}';
        var style = document.createElement('style');
        style.id = 'exm-grid-input-style';
        style.appendChild(document.createTextNode(css));
        document.head.appendChild(style);
    }

    function rowsOf($table) {
        return $table.find('> tbody > tr.has-many-table-row').filter(function () {
            return $(this).css('display') !== 'none';
        });
    }

    // the input a person types in, in a cell
    function fieldOf($td) {
        var $f = $td.find('select, textarea, input').filter(function () {
            var type = String(this.getAttribute('type') || '').toLowerCase();
            return ['hidden', 'checkbox', 'radio', 'file', 'button', 'submit'].indexOf(type) < 0;
        });
        return $f.first();
    }

    function focusField($f) {
        if (!$f.length) {
            return;
        }
        if ($f.is('select') && $f.data('select2')) {
            $f.select2('open');
            return;
        }
        $f.trigger('focus');
        if ($f.is('input') && typeof $f[0].select === 'function') {
            $f[0].select();
        }
    }

    // the box of a table of lines, with its "new" button and the template of a new line
    // (class "has-many-table-div", or "has-many-table-<name>" in the form of a custom table)
    function containerOf($table) {
        var $box = $table.closest('.has-many-table-div');
        return $box.length ? $box : $table.parent().closest('[class^="has-many-table-"], [class*=" has-many-table-"]');
    }

    function addRow($table) {
        var $container = containerOf($table);
        var before = rowsOf($table).length;
        $container.find('.add').first().trigger('click');
        var $rows = rowsOf($table);
        return $rows.length > before ? $rows.last() : $();
    }

    function setValue($f, value) {
        value = value === null || value === undefined ? '' : String(value);
        if ($f.is('select')) {
            if ($f.data('select2') && $f.data('select2').options && $f.data('select2').options.get('ajax')) {
                return false;
            }
            var matched = null;
            $f.find('option').each(function () {
                if (this.value === value || $.trim($(this).text()) === $.trim(value)) {
                    matched = this.value;
                    return false;
                }
            });
            if (matched === null) {
                return false;
            }
            $f.val(matched);
        } else {
            // numbers typed with thousands separators (as a spreadsheet shows them)
            if ($f.hasClass('number') || $f.attr('inputmode') === 'decimal' || $f.data('number_format')) {
                value = value.replace(/,/g, '');
            }
            $f.val(value);
        }
        $f.trigger('change');
        return true;
    }

    function cellIndex($td) {
        return $td.parent().children('td').index($td);
    }

    function editableCount($row) {
        // the last cell is the buttons of the line
        return Math.max(0, $row.children('td').length - 1);
    }

    $(document).on('keydown', TABLE + ' td input, ' + TABLE + ' td select', function (ev) {
        var $f = $(this);
        var $td = $f.closest('td');
        var $row = $td.closest('tr');
        var $table = $row.closest('table');
        var col = cellIndex($td);
        if (col < 0 || col >= editableCount($row)) {
            return;
        }

        // Enter: the same column of the next line (a new line after the last)
        if (ev.key === 'Enter' && !ev.shiftKey && !ev.ctrlKey && !ev.altKey && !ev.metaKey && !ev.isComposing && ev.keyCode !== 229) {
            ev.preventDefault();
            var $rows = rowsOf($table);
            var i = $rows.index($row);
            var $next = i >= 0 && i < $rows.length - 1 ? $rows.eq(i + 1) : addRow($table);
            if ($next.length) {
                focusField(fieldOf($next.children('td').eq(col)));
            }
            return;
        }

        // Ctrl+D: the cell of the line above
        if ((ev.ctrlKey || ev.metaKey) && !ev.shiftKey && (ev.key === 'd' || ev.key === 'D')) {
            ev.preventDefault();
            var $all = rowsOf($table);
            var j = $all.index($row);
            if (j > 0) {
                var $src = fieldOf($all.eq(j - 1).children('td').eq(col));
                if ($src.length) {
                    if ($src.is('select') && $f.is('select')) {
                        // bring the chosen option over too (a select searched on the server has only it)
                        $src.find('option:selected').each(function () {
                            var srcValue = this.value;
                            var own = $f.find('option').filter(function () {
                                return this.value === srcValue;
                            });
                            if (!own.length) {
                                $f.append(new Option($(this).text(), srcValue, false, false));
                            }
                        });
                        $f.val($src.val()).trigger('change');
                    } else {
                        setValue($f, $src.val());
                    }
                }
            }
        }
    });

    // text pasted from a spreadsheet: lines and tabs
    $(document).on('paste', TABLE + ' td input', function (ev) {
        var clip = ev.originalEvent && ev.originalEvent.clipboardData;
        var text = clip ? clip.getData('text/plain') : '';
        if (!text || (text.indexOf('\t') < 0 && text.replace(/\r?\n$/, '').indexOf('\n') < 0)) {
            return;
        }
        ev.preventDefault();
        var lines = text.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n');
        var $td = $(this).closest('td');
        var $row = $td.closest('tr');
        var $table = $row.closest('table');
        var col = cellIndex($td);
        var start = rowsOf($table).index($row);
        // at most 500 lines at once
        lines = lines.slice(0, 500);
        $.each(lines, function (n, line) {
            var $rows = rowsOf($table);
            var $target = start + n < $rows.length ? $rows.eq(start + n) : addRow($table);
            if (!$target.length) {
                return false;
            }
            var max = editableCount($target);
            $.each(line.split('\t'), function (k, value) {
                if (col + k >= max) {
                    return false;
                }
                var $f = fieldOf($target.children('td').eq(col + k));
                if ($f.length && !$f.prop('readonly') && !$f.prop('disabled')) {
                    setValue($f, value);
                }
            });
        });
    });

    // The widths of the columns of any table of lines (the form setting "table_width": a field with
    // data-table-width in the first line, or in the template of a new line, gives its header cell
    // the width). "auto" (no attribute) leaves the browser to decide, as before.
    var WIDTHS = {narrow: '5.5em', normal: '9em', wide: '16em'};

    function applyWidths() {
        $('table.has-many-table').each(function () {
            var $table = $(this);
            var $row = $table.find('> tbody > tr.has-many-table-row').first();
            if (!$row.length) {
                var tpl = containerOf($table).find('template').get(0);
                if (tpl && tpl.content) {
                    $row = $(tpl.content).find('tr').first();
                }
            }
            if (!$row.length) {
                return;
            }
            // a selector of this table alone (its class has-many-table-<name>-table)
            var key = (String($table.attr('class') || '').match(/(?:^|\s)(has-many-table-[\w-]+-table)(?:\s|$)/) || [])[1];
            if (!key) {
                return;
            }
            var css = '';
            $row.children('td').each(function (i) {
                var width = $(this).find('[data-table-width]').first().attr('data-table-width');
                if (width && WIDTHS[width]) {
                    var col = 'table.' + key + ' > * > tr > :nth-child(' + (i + 1) + ')';
                    css += col + '{width:' + WIDTHS[width] + ';min-width:' + WIDTHS[width] + ';max-width:' + WIDTHS[width] + '}' +
                        col + ' .form-control,' + col + ' .input-group,' + col + ' .select2-container{width:100%!important;min-width:0!important;max-width:100%}';
                    if (width === 'narrow') {
                        // no room for the icon before the input
                        css += col + ' .input-group-text,' + col + ' .input-group-addon{display:none!important}' +
                            col + ' .input-group > .form-control{border-radius:3px!important}';
                    }
                }
            });
            var id = 'exm-width-' + key;
            var style = document.getElementById(id);
            if (!css) {
                $(style).remove();
                return;
            }
            if (!style) {
                style = document.createElement('style');
                style.id = id;
                document.head.appendChild(style);
            }
            style.textContent = css;
        });
    }

    $(function () {
        injectStyle();
        applyWidths();
    });
    $(document).on('pjax:end', function () {
        injectStyle();
        applyWidths();
    });
})(jQuery);
