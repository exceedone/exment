/**
 * The postal code and the company search of the forms of the data (Services\Lookup).
 *
 * - a box with data-exment-postal (a postal code): 7 digits typed (with a hyphen or not, full-width
 *   too) fill the columns of the address; a button searches the postal code of an address typed
 *   in part. A digital address too, when the site uses the API of Japan Post.
 *   The address found by itself (one hit of a code typed, or of a code a company filled) fills
 *   only the columns that are empty: a column with another value keeps it, and a hint under the
 *   box shows the candidate with a button to use it. An address chosen from the list fills all.
 * - a box with data-exment-corporate (the name or the corporate number of a company): a button
 *   searches the companies, and the one chosen fills the columns.
 *
 * The server answers (webapi/postal_lookup/*, webapi/corporate_lookup/search): the browser never
 * calls Japan Post nor the National Tax Agency. Started by ExmentAddressLookup.start(config)
 * from the page, only while a feature is used.
 */
(function ($) {
    'use strict';

    var config = null;
    var panel = null;
    var timers = {};

    function text(key) {
        return (config && config.texts && config.texts[key]) || key;
    }

    function parse(attribute) {
        try {
            var value = JSON.parse(attribute || '{}');
            return value && typeof value === 'object' ? value : {};
        } catch (e) {
            return {};
        }
    }

    function halfWidth(value) {
        return String(value || '').replace(/[０-９Ａ-Ｚａ-ｚ]/g, function (c) {
            return String.fromCharCode(c.charCodeAt(0) - 0xFEE0);
        });
    }

    function postalCodeOf(value) {
        var digits = halfWidth(value).replace(/[〒\s\-‐－―ー−]/g, '');
        return /^[0-9]{7}$/.test(digits) ? digits : null;
    }

    function digitalAddressOf(value) {
        var code = halfWidth(value).toUpperCase().replace(/[\s\-]/g, '');
        return /^(?=.*[A-Z])[A-Z0-9]{7}$/.test(code) ? code : null;
    }

    /** The box of a column of the same record (the same row of a table of children first). */
    function target($input, column) {
        if (!column) {
            return $();
        }
        var selector = '[name="value[' + column + ']"], [name$="[value][' + column + ']"], [name="' + column + '"]';
        var $row = $input.closest('.has-many-table-tr, .has-many-form, .fields-group');
        var $found = $row.length ? $row.find(selector).not($input) : $();
        if (!$found.length) {
            $found = $input.closest('form').find(selector).not($input);
        }
        return $found.first();
    }

    function setValue($el, value) {
        if (!$el.length || value === undefined || value === null) {
            return;
        }
        value = String(value);
        if ($el.is('select')) {
            var match = null;
            $el.find('option').each(function () {
                if (match === null && ($(this).val() === value || $.trim($(this).text()) === value)) {
                    match = $(this).val();
                }
            });
            if (match === null) {
                return;
            }
            value = match;
        }
        $el.val(value).trigger('change');
    }

    function fill($input, targets, item) {
        $.each(targets || {}, function (what, column) {
            if (Object.prototype.hasOwnProperty.call(item, what)) {
                setValue(target($input, column), item[what]);
            }
        });
    }

    /** The value a box has now (the text of the option chosen too, for a select). */
    function currentOf($el) {
        var value = $.trim(String($el.val() || ''));
        if ($el.is('select') && value !== '') {
            return { value: value, text: $.trim($el.find('option:selected').text()) };
        }
        return { value: value, text: value };
    }

    /**
     * Which columns a candidate fills, and which keep a value of their own: a column empty (or
     * with the candidate already, or the candidate followed by more, as the block of a town)
     * is no conflict. columns: what => {current: {value, text}, value: the candidate}.
     *
     * @return {{fill: string[], conflicts: string[]}}
     */
    function splitFill(columns) {
        var result = { fill: [], conflicts: [] };
        $.each(columns || {}, function (what, column) {
            var wanted = $.trim(String(column.value === undefined || column.value === null ? '' : column.value));
            var current = column.current || { value: '', text: '' };
            if (wanted === '') {
                return;
            }
            if (current.value === '') {
                result.fill.push(what);
                return;
            }
            var same = [current.value, current.text].some(function (has) {
                return has === wanted || (has !== '' && has.indexOf(wanted) === 0);
            });
            if (!same) {
                result.conflicts.push(what);
            }
        });
        return result;
    }

    function clearHint($input) {
        var $hint = $input.data('exment-lookup-hint');
        if ($hint) {
            $hint.remove();
            $input.removeData('exment-lookup-hint');
        }
    }

    /** A hint under the box: the candidate of the columns that keep their value, to use with a click. */
    function showHint($input, labels, apply) {
        clearHint($input);
        var $hint = $('<div class="exment-lookup-hint alert alert-info" role="status" style="margin:4px 0;padding:6px 8px"></div>');
        $hint.append($('<div class="small"></div>').text(text('postal_kept')));
        $hint.append($('<div class="small exment-lookup-hint-candidate" style="font-weight:bold"></div>').text(text('postal_candidate') + ': ' + labels.join(' / ')));
        var $apply = $('<button type="button" class="btn btn-xs btn-sm btn-primary exment-lookup-hint-apply" style="margin-top:4px;margin-right:4px"></button>').text(text('postal_apply'));
        var $dismiss = $('<button type="button" class="btn btn-xs btn-sm btn-default btn-light exment-lookup-hint-dismiss" style="margin-top:4px"></button>').text(text('close'));
        $apply.on('click', function (e) {
            e.preventDefault();
            apply();
            clearHint($input);
        });
        $dismiss.on('click', function (e) {
            e.preventDefault();
            clearHint($input);
        });
        $hint.append($apply).append($dismiss);
        var $after = $input.closest('.input-group');
        if (!$after.length) {
            $after = $input;
        }
        var $tools = $after.next('.exment-lookup-tools');
        ($tools.length ? $tools : $after).after($hint);
        $input.data('exment-lookup-hint', $hint);
    }

    /**
     * An address found by itself: the empty columns are filled, the others keep their value and
     * the hint offers the candidate.
     */
    function fillEmpty($input, targets, item) {
        var columns = {};
        var boxes = {};
        $.each(targets || {}, function (what, column) {
            var $el = target($input, column);
            if (!$el.length || !Object.prototype.hasOwnProperty.call(item, what)) {
                return;
            }
            boxes[what] = $el;
            columns[what] = { current: currentOf($el), value: item[what] };
        });
        var split = splitFill(columns);
        $.each(split.fill, function (_, what) {
            setValue(boxes[what], item[what]);
        });
        if (!split.conflicts.length) {
            clearHint($input);
            return split;
        }
        var labels = $.map(split.conflicts, function (what) {
            return String(item[what]);
        });
        showHint($input, labels, function () {
            $.each(split.conflicts, function (_, what) {
                setValue(boxes[what], item[what]);
            });
        });
        return split;
    }

    /** The address of a postal code item, for the columns: town with the office's block. */
    function postalFill(item) {
        return {
            prefecture: item.prefecture,
            city: item.city,
            town: item.town + (item.street || ''),
            address: item.address
        };
    }

    function request(url, query, done) {
        $.ajax({
            url: url,
            method: 'GET',
            dataType: 'json',
            data: { q: query }
        }).done(function (data) {
            done(data && data.result ? (data.items || []) : null, data && data.message);
        }).fail(function (xhr) {
            var message = (xhr.responseJSON && xhr.responseJSON.message) || null;
            if (!message) {
                message = xhr.status === 429 ? text('too_many_requests') : text('failed');
            }
            done(null, message);
        });
    }

    // ---- the panel of the candidates ----

    function closePanel() {
        if (panel) {
            panel.remove();
            panel = null;
        }
    }

    /**
     * A panel under the box: a search box (when search is given), and the list.
     */
    function openPanel($input, options) {
        closePanel();
        panel = $('<div class="exment-lookup-panel panel panel-default card"></div>').css({
            position: 'absolute',
            zIndex: 1060,
            minWidth: Math.max(320, $input.outerWidth() || 0) + 'px',
            maxWidth: '640px',
            padding: '8px',
            background: 'var(--bs-body-bg, #fff)',
            boxShadow: '0 4px 12px rgba(0,0,0,.18)'
        });
        var $close = $('<button type="button" class="close" aria-label="close">&times;</button>').attr('title', text('close'));
        $close.css({ float: 'right', background: 'none', border: 0, fontSize: '18px', lineHeight: 1 }).on('click', closePanel);
        panel.append($close);
        panel.append($('<div class="exment-lookup-title" style="font-weight:bold;margin-bottom:6px"></div>').text(options.title));
        var $list = $('<div class="list-group exment-lookup-list" style="max-height:320px;overflow:auto;margin:6px 0 0"></div>');
        var $status = $('<div class="exment-lookup-status text-muted small"></div>');
        if (options.search) {
            var $box = $('<input type="text" class="form-control input-sm form-control-sm" autocomplete="off">')
                .attr('placeholder', options.placeholder || '')
                .val(options.initial || '');
            panel.append($box);
            var run = function () {
                var value = $.trim($box.val());
                if (value.length < 2) {
                    $list.empty();
                    $status.text(text('type_more'));
                    return;
                }
                $status.text(text('searching'));
                options.search(value, function (items, message) {
                    render($list, $status, items, message, options);
                });
            };
            $box.on('input', function () {
                clearTimeout(timers.panel);
                timers.panel = setTimeout(run, 400);
            }).on('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    clearTimeout(timers.panel);
                    run();
                }
            });
            setTimeout(function () {
                $box.trigger('focus');
            }, 0);
            if ($.trim($box.val()).length >= 2) {
                run();
            }
        }
        panel.append($status).append($list);
        if (options.notice) {
            // the source of the data, as the terms of its Web-API ask
            panel.append($('<div class="exment-lookup-notice text-muted small" style="margin-top:6px"></div>').text(options.notice));
        }
        if (options.items) {
            render($list, $status, options.items, null, options);
        }
        var offset = $input.offset() || { top: 0, left: 0 };
        panel.css({ top: (offset.top + ($input.outerHeight() || 30) + 2) + 'px', left: offset.left + 'px' });
        $('body').append(panel);
    }

    function render($list, $status, items, message, options) {
        $list.empty();
        if (items === null) {
            $status.addClass('text-danger').text(message || text('failed'));
            return;
        }
        $status.removeClass('text-danger').text(items.length ? '' : text('not_found'));
        $.each(items, function (_, item) {
            var $item = $('<button type="button" class="list-group-item list-group-item-action" style="text-align:left;width:100%"></button>');
            options.describe($item, item);
            $item.on('click', function () {
                options.choose(item);
                closePanel();
            });
            $list.append($item);
        });
    }

    $(document).on('mousedown', function (e) {
        if (panel && !$(e.target).closest('.exment-lookup-panel, .exment-lookup-button').length) {
            closePanel();
        }
    }).on('keydown', function (e) {
        if (panel && e.key === 'Escape') {
            closePanel();
        }
    }).on('pjax:start', closePanel);

    // ---- the postal code ----

    function describePostal($item, item) {
        $item.append($('<strong></strong>').text(item.formatted_postal_code || item.postal_code));
        $item.append(document.createTextNode(' ' + (item.address || '')));
        if (item.office_name) {
            $item.append($('<div class="small"></div>').text(item.office_name));
        }
        if (item.note) {
            $item.append($('<div class="small text-muted"></div>').text(item.note));
        }
        if (item.digital_address) {
            $item.append($('<div class="small text-muted"></div>').text(text('digital_address') + ': ' + item.digital_address));
        }
    }

    function lookupPostal($input) {
        var value = $input.val();
        var code = postalCodeOf(value);
        var digital = !code && config.digital ? digitalAddressOf(value) : null;
        var query = code || digital;
        if (!query) {
            // typed again later, the same code is looked up again
            $input.data('exment-postal-last', null);
            clearHint($input);
            return;
        }
        if ($input.data('exment-postal-last') === query) {
            return;
        }
        clearHint($input);
        $input.data('exment-postal-last', query);
        var targets = parse($input.attr('data-exment-postal'));
        request(config.urls.postal_code, query, function (items, message) {
            if (items === null) {
                openPanel($input, { title: text('postal_title'), items: null, describe: describePostal, choose: function () {} });
                render(panel.find('.exment-lookup-list'), panel.find('.exment-lookup-status'), null, message, {});
                return;
            }
            var setCode = function (item) {
                if (digital) {
                    $input.val(item.formatted_postal_code || item.postal_code).trigger('change');
                    $input.data('exment-postal-last', item.postal_code);
                }
            };
            // chosen from the list: the user asks for the address
            var choose = function (item) {
                setCode(item);
                clearHint($input);
                fill($input, targets, postalFill(item));
            };
            if (items.length === 1) {
                // found by itself: a value typed (or filled by a company) is not overwritten
                setCode(items[0]);
                fillEmpty($input, targets, postalFill(items[0]));
                return;
            }
            openPanel($input, { title: text(items.length ? 'postal_choose' : 'postal_title'), items: items, describe: describePostal, choose: choose });
        });
    }

    $(document).on('input change', 'input[data-exment-postal]', function () {
        var $input = $(this);
        var key = $input.attr('name') || 'postal';
        clearTimeout(timers[key]);
        timers[key] = setTimeout(function () {
            lookupPostal($input);
        }, 300);
    });

    function addressSearch($input) {
        var targets = parse($input.attr('data-exment-postal'));
        openPanel($input, {
            title: text('address_title'),
            placeholder: text('address_placeholder'),
            initial: '',
            search: function (value, done) {
                request(config.urls.postal_address, value, done);
            },
            describe: describePostal,
            choose: function (item) {
                $input.data('exment-postal-last', item.postal_code);
                $input.val(item.formatted_postal_code || item.postal_code).trigger('change');
                clearHint($input);
                fill($input, targets, postalFill(item));
            }
        });
    }

    // ---- the company ----

    function describeCorporate($item, item) {
        $item.append($('<strong></strong>').text(item.name || ''));
        if (item.closed) {
            $item.append(' ').append($('<span class="label label-default badge bg-secondary"></span>').text(text('closed') + (item.close_date ? ' ' + item.close_date : '')));
        }
        $item.append($('<div class="small"></div>').text([item.postal_code ? '〒' + item.postal_code : '', item.address || ''].join(' ')));
        $item.append($('<div class="small text-muted"></div>').text(text('corporate_number') + ': ' + (item.number || '')));
    }

    function corporateSearch($input) {
        var options = parse($input.attr('data-exment-corporate'));
        var targets = options.targets || {};
        openPanel($input, {
            title: text('corporate_title'),
            placeholder: text('corporate_placeholder'),
            notice: text('corporate_notice'),
            initial: $.trim($input.val() || ''),
            search: function (value, done) {
                request(config.urls.corporate, value, done);
            },
            describe: describeCorporate,
            choose: function (item) {
                var self = options.type === 'number' ? 'number' : 'name';
                var mine = false;
                $.each(targets, function (what, column) {
                    if (target($input, column).is($input)) {
                        mine = true;
                    }
                });
                if (!mine) {
                    $input.val(item[self] || '').trigger('change');
                }
                fill($input, targets, item);
            }
        });
    }

    // ---- the buttons ----

    function addButton($input, kind, label, icon, onClick) {
        var flag = 'exment-lookup-' + kind;
        if ($input.data(flag)) {
            return;
        }
        $input.data(flag, true);
        var $button = $('<button type="button" class="btn btn-default btn-light btn-xs btn-sm exment-lookup-button" style="margin-top:4px;margin-right:4px"></button>')
            .append($('<i class="fa"></i>').addClass(icon)).append(document.createTextNode(' ' + label))
            .on('click', function (e) {
                e.preventDefault();
                onClick($input);
            });
        var $after = $input.closest('.input-group');
        if (!$after.length) {
            $after = $input;
        }
        var $tools = $after.next('.exment-lookup-tools');
        if (!$tools.length) {
            $tools = $('<div class="exment-lookup-tools"></div>');
            $after.after($tools);
        }
        $tools.append($button);
    }

    function scan(root) {
        if (!config) {
            return;
        }
        $(root || document).find('input[data-exment-postal]').each(function () {
            addButton($(this), 'postal', text('address_button'), 'fa-search', addressSearch);
        });
        $(root || document).find('input[data-exment-corporate]').each(function () {
            addButton($(this), 'corporate', text('corporate_button'), 'fa-building', corporateSearch);
        });
    }

    var scheduled = false;
    function scheduleScan() {
        if (scheduled) {
            return;
        }
        scheduled = true;
        setTimeout(function () {
            scheduled = false;
            scan(document);
        }, 50);
    }

    window.ExmentAddressLookup = {
        start: function (options) {
            config = options || {};
            scan(document);
            $(document).off('pjax:end.exmentlookup').on('pjax:end.exmentlookup', scheduleScan);
            if (window.MutationObserver && !window.ExmentAddressLookup.observer) {
                // the rows of a table of children added by the button
                window.ExmentAddressLookup.observer = new MutationObserver(scheduleScan);
                window.ExmentAddressLookup.observer.observe(document.body, { childList: true, subtree: true });
            }
        },
        // for the tests of the page
        postalCodeOf: postalCodeOf,
        digitalAddressOf: digitalAddressOf,
        splitFill: splitFill,
        fillEmpty: fillEmpty,
        lookupPostal: lookupPostal
    };
})(jQuery);
