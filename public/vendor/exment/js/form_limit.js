/**
 * A form, before it is sent: when it has more fields or files than the server reads at once (PHP drops the
 * rest without an error: max_input_vars, max_file_uploads), or is larger than it takes (post_max_size), it
 * is not sent, and the user is told what to do; about the files also when they are chosen. The limits come with the page (window.exmentFormLimit) or with the first field
 * of a public form (Services\InputCut); the server refuses a form that arrived cut by itself. The same for a
 * chosen file that is larger than its field takes (upload_max_filesize): the server never hears of that one.
 */
(function () {
    'use strict';

    var BEGIN = '_exment_form';
    var END = '_exment_end';
    // what a file or a field needs besides its content, in a form with files
    var PART = 200;

    function fieldsOf(form, submitter) {
        try {
            return new FormData(form, submitter || undefined);
        } catch (e) {
            return new FormData(form);
        }
    }

    /**
     * How many fields, files, parts (both) and bytes the form sends. An input without a file is not a file
     * for PHP.
     */
    function measure(form, submitter) {
        var multipart = form.enctype === 'multipart/form-data';
        var size = { fields: 0, files: 0, parts: 0, bytes: 0 };
        var params = new URLSearchParams();
        fieldsOf(form, submitter).forEach(function (value, name) {
            size.parts++;
            if (typeof value !== 'string') {
                size.files += value.name === '' ? 0 : 1;
                size.bytes += (value.size || 0) + PART;
                return;
            }
            size.fields++;
            if (multipart) {
                size.bytes += new Blob([value]).size + PART;
            } else {
                params.append(name, value);
            }
        });
        if (!multipart) {
            size.bytes = params.toString().length;
        }
        return size;
    }

    function fill(text, values) {
        Object.keys(values).forEach(function (key) {
            text = text.replace(':' + key, function () { return values[key]; });
        });
        return text;
    }

    var megabytes = function (bytes) { return String(Math.ceil(bytes / 104857.6) / 10); };

    function tooManyFiles(form, count, limit) {
        if (!(limit.files > 0) || form.enctype !== 'multipart/form-data' || count <= limit.files) {
            return null;
        }
        var recommend = Math.max(limit.recommendedFiles, Math.ceil(count * 1.2 / 10) * 10);
        return fill(limit.textFiles, { count: count, max: limit.files, recommend: recommend });
    }

    /**
     * Whether a condition hides the field (CommonEvent.setFormFilter): it is not sent then.
     */
    function isHidden(input) {
        var group = input.closest('.form-group');
        return input.hasAttribute('data-filter') && group !== null && group.style.display === 'none';
    }

    /**
     * Whether the plugin of a file input (bootstrap-fileinput) has it disabled while it reads its files.
     */
    function isLocked(input) {
        var box = input.closest('.file-input');
        return box !== null && box.classList.contains('is-locked') && !isHidden(input);
    }

    /**
     * The file inputs of the form with files that are sent: also the ones their plugin has disabled for
     * the moment, not the ones disabled on purpose (hidden by a condition).
     */
    function inputsWithFiles(form) {
        return Array.prototype.filter.call(form.elements, function (input) {
            return input.type === 'file' && input.name && input.files && input.files.length > 0
                && !isHidden(input) && (!input.disabled || isLocked(input));
        });
    }

    /**
     * The files of an input its plugin (bootstrap-fileinput) refused as too large, by input: names and the largest size.
     * The plugin only shows a red text and empties the input, also of the smaller files chosen together, so the form would
     * be saved without them. Until others are chosen, or these are taken out of the field.
     */
    var tooLarge = new WeakMap();
    if (window.jQuery) {
        // events of the plugin: files dropped or pasted come without an event of the browser. The handlers return nothing
        window.jQuery(document).on('fileerror', 'input[type="file"]', function (ev, data) {
            var plugin = window.jQuery(this).data('fileinput');
            var max = plugin && !plugin.uploadUrl ? plugin.maxFileSize * 1024 : 0;
            var names = Array.prototype.filter.call((data && data.files) || [], function (file) {
                return max > 0 && file.size > max;
            }).map(function (file) { return file.name; });
            if (names.length > 0) {
                tooLarge.set(this, { names: names, max: plugin.maxFileSizeHuman });
            }
        });
        window.jQuery(document).on('filecleared fileremoved filereset', 'input[type="file"]', function () {
            tooLarge.delete(this);
        });
    }

    /**
     * Whether the input is in a row of a child table that is taken out of the form: its files are not saved.
     */
    function isInRemovedRow(form, input) {
        var row = /^[^\[]+\[[^\]]+\]/.exec(input.name);
        var removed = row ? form.elements[row[0] + '[_remove_]'] : null;
        return !!removed && removed.value === '1';
    }

    /**
     * What the user is told about files refused as too large, or null.
     */
    function tooLargeFiles(form, limit) {
        var names = [];
        var max = '';
        Array.prototype.forEach.call(form.elements, function (input) {
            var refused = input.type === 'file' ? tooLarge.get(input) : null;
            if (!refused || input.files.length > 0 || (input.disabled && !isLocked(input)) || isHidden(input) || isInRemovedRow(form, input)) {
                return;
            }
            names = names.concat(refused.names);
            max = refused.max;
        });
        return names.length > 0 ? fill(limit.textLarge, { max: max, name: names.join(', ') }) : null;
    }

    /**
     * What the user is told, or null when the form can be sent.
     */
    function problem(form, limit, submitter) {
        var large = tooLargeFiles(form, limit);
        if (large !== null) {
            return large;
        }
        var size = measure(form, submitter);
        var files = tooManyFiles(form, size.files, limit);
        if (files !== null) {
            return files;
        }
        if (limit.vars > 0 && (size.fields > limit.vars || (form.enctype === 'multipart/form-data' && size.parts > limit.parts))) {
            var recommend = Math.max(limit.recommended, Math.ceil(size.parts * 1.2 / 1000) * 1000);
            return fill(limit.textVars, { count: size.parts, max: limit.vars, recommend: recommend });
        }
        if (limit.size > 0 && size.bytes > limit.size) {
            return fill(limit.textSize, { size: megabytes(size.bytes), max: megabytes(limit.size) });
        }
        return null;
    }

    /** The notice on the page now. */
    var shown = null;

    function clearNotice() {
        if (shown && shown.remove) {
            shown.remove();
        }
        shown = null;
    }

    function tell(text, limit) {
        if (!window.toastr) {
            window.alert(text);
            return;
        }
        var box = document.createElement('div');
        box.textContent = text;
        if (limit.help) {
            var link = document.createElement('a');
            link.href = limit.help;
            link.target = '_blank';
            link.rel = 'noopener';
            link.style.textDecoration = 'underline';
            link.textContent = limit.helpText;
            box.appendChild(document.createElement('br'));
            box.appendChild(link);
        }
        // one at a time, and again each time the form is stopped
        clearNotice();
        shown = window.toastr.error(box.innerHTML, '', { timeOut: 0, extendedTimeOut: 0, closeButton: true, escapeHtml: false, preventDuplicates: false });
    }

    /**
     * The limits for this form: with the form (public forms) or the page. Null: none known, or a search.
     */
    function limitOf(form) {
        if (!form || !form.querySelector || String(form.getAttribute('method')).toLowerCase() !== 'post') {
            return null;
        }
        var begin = form.querySelector('input[name="' + BEGIN + '"]');
        var own = begin ? begin.getAttribute('data-form-limit') : null;
        return (own ? JSON.parse(own) : window.exmentFormLimit) || null;
    }

    // files chosen: told at once, not after everything was typed. Not an input that sends its files by
    // itself (the attachments of a record)
    function chosen(ev) {
        var input = ev.target;
        if (!input || input.type !== 'file') {
            return;
        }
        var plugin = window.jQuery ? window.jQuery(input).data('fileinput') : null;
        var limit = plugin && plugin.uploadUrl ? null : limitOf(input.form);
        if (limit === null) {
            return;
        }
        // after the plugin of the input looked at them: it may take none of them
        setTimeout(function () {
            if (!input.form) {
                return;
            }
            var count = inputsWithFiles(input.form).reduce(function (sum, each) { return sum + each.files.length; }, 0);
            var text = tooManyFiles(input.form, count, limit);
            if (text !== null) {
                tell(text, limit);
            }
        }, 100);
    }
    document.addEventListener('change', chosen, true);

    // a file the browser cannot read (removed meanwhile, no right): the plugin empties the input, and left it
    // disabled until the page was opened again
    if (window.jQuery) {
        window.jQuery(document).on('fileerror', 'input[type="file"]', function () {
            var input = this;
            setTimeout(function () {
                if (input.files.length === 0 && isLocked(input)) {
                    window.jQuery(input).fileinput('enable');
                }
            }, 0);
        });
    }

    /** The page is being left: what was asked ends without an answer then. */
    var leaving = false;
    window.addEventListener('beforeunload', function () {
        leaving = true;
        // it stays: a download, or the user did not leave after all
        setTimeout(function () { leaving = false; }, 5000);
    });
    // left for good, also when the next page took longer than that; shown again: from the cache of the browser
    window.addEventListener('pagehide', function () { leaving = true; });
    window.addEventListener('pageshow', function () { leaving = false; });

    /**
     * What was sent got no answer: the connection broke, or something in front of the site gave up waiting
     * (nginx: 502, 504; Cloudflare: 520, 524), or PHP ended in the middle (500, with Apache also 503). Not when
     * it was given up here, nor an answer of Exment.
     */
    function isUnanswered(xhr, textStatus) {
        if (!xhr || textStatus === 'abort' || textStatus === 'canceled' || leaving) {
            return false;
        }
        return xhr.status === 0 || ([500, 502, 503, 504, 520, 524].indexOf(xhr.status) !== -1 && !isOfExment(xhr));
    }

    function isOfExment(xhr) {
        return !!(xhr.getResponseHeader && xhr.getResponseHeader('X-Exment'));
    }

    /**
     * What the user is told when the site is in maintenance (503 of Exment itself: MarkMaintenance,
     * MaintenanceMode), else null. It was refused before anything was done, so nothing was saved. The message
     * of the administrator goes with it.
     */
    function maintenanceText(xhr, limit) {
        if (!limit || !limit.textMaintenance || !xhr || xhr.status !== 503 || !isOfExment(xhr)) {
            return null;
        }
        var answer = null;
        try { answer = JSON.parse(xhr.responseText); } catch (e) { answer = null; }
        if (answer && answer.toastr) {
            return null; // a table being prepared: the caller shows its own words
        }
        return limit.textMaintenance + (answer && answer.code === 'maintenance' && answer.message ? ' ' + answer.message : '');
    }

    /**
     * What the page says when the login is over, else null. A save after that is sent on to the login, and with
     * a login of another site (SSO) the browser stops there: it looks like no answer, and nothing was saved.
     */
    function askLoggedOut() {
        var base = document.getElementById('admin_uri');
        var text = document.getElementById('exment_expired_error');
        if (!base || !text || !window.fetch) {
            return Promise.resolve(null);
        }
        // as a script: otherwise Laravel keeps this address as the page before (back() after a refused form)
        var asked = window.fetch(base.value.replace(/\/+$/, '') + '/webapi/version', { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) { return response.status === 401 ? text.value : null; }, function () { return null; });
        // the server does not answer this either
        var late = new Promise(function (resolve) { setTimeout(function () { resolve(null); }, 5000); });
        return Promise.race([asked, late]);
    }

    /**
     * Something was saved and there is no answer: the server may still save it, so the user is told to look
     * before saving again. The browser also sends nothing, and says nothing, when a chosen file was moved,
     * removed or changed meanwhile: only after such a failure ask for the files of the form that cannot be
     * read, and name them instead. In maintenance nothing was saved, and that is said. True: told here, and the
     * caller says nothing of its own.
     */
    function tellNoAnswer(xhr, textStatus, form) {
        var limit = (form ? limitOf(form) : null) || window.exmentFormLimit;
        var maintenance = maintenanceText(xhr, limit);
        if (maintenance !== null) {
            tell(maintenance, {});
            return true;
        }
        if (!limit || !limit.textNoAnswer || !isUnanswered(xhr, textStatus)) {
            return false;
        }
        var names = [];
        var asked = [];
        if (xhr.status === 0 && form && form.elements) {
            inputsWithFiles(form).forEach(function (input) {
                Array.prototype.forEach.call(input.files, function (file) {
                    asked.push(file.slice(0, 1).arrayBuffer().catch(function () { names.push(file.name); }));
                });
            });
        }
        Promise.all(asked).then(function () {
            return names.length > 0 || xhr.status !== 0 ? null : askLoggedOut();
        }).then(function (loggedOut) {
            tell(names.length > 0 ? fill(limit.textGone, { name: names.join(', ') }) : loggedOut || limit.textNoAnswer, {});
        });
        return true;
    }
    // the windows and the buttons that save by themselves (modal.ts, common.ts, the kanban)
    window.exmentTellNoAnswer = tellNoAnswer;

    /**
     * PJAX gives the page the address the form is sent to, before the answer. When there is only an error, the form
     * stays, so its own address is put back: the next save tells the server where it came from (Referer), and a
     * refused one (a value that is there already) goes back to that page with what was typed. With the state of the
     * form as well: the back button then finds the page it is on and leaves it alone.
     */
    function putAddressBack(page) {
        if (page && !leaving && window.location.href !== page.address) {
            window.history.replaceState(page.state, '', page.address);
        }
    }

    /**
     * What the server says about a form larger than it takes (post_max_size) that was sent all the same: the page stays,
     * with what was typed. Else null.
     */
    function tooLargeText(xhr) {
        if (!xhr || xhr.status !== 413) {
            return null;
        }
        try { return JSON.parse(xhr.responseText).message || null; } catch (e) { return null; }
    }

    if (window.jQuery) {
        /** The page of the form sent last, and the request. */
        var sent = null;
        // the form of the page (PJAX); a page that is only opened (GET) saves nothing
        window.jQuery(document).on('pjax:beforeSend', function (ev, xhr, options) {
            sent = options && String(options.type).toUpperCase() !== 'GET'
                ? { xhr: xhr, address: window.location.href, state: window.history.state } : null;
        });
        window.jQuery(document).on('pjax:error', function (ev, xhr, textStatus, error, options) {
            if (options && String(options.type).toUpperCase() !== 'GET') {
                // given up: another page is being opened, with its own address
                putAddressBack(sent && sent.xhr === xhr && textStatus !== 'abort' ? sent : null);
                var large = tooLargeText(xhr);
                if (large !== null) {
                    tell(large, {});
                    return;
                }
                tellNoAnswer(xhr, textStatus, ev.relatedTarget);
            }
        });
    }

    // before every other handler of the submit (the question, PJAX, the calculations)
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!form.querySelector) {
            return;
        }
        // the plugin of a file input disables it while it reads the files (a moment for each), and a
        // disabled input is not sent: the record was saved without the files chosen just before
        if (String(form.getAttribute('method')).toLowerCase() === 'post') {
            // hidden while the plugin was reading: enabled again by the plugin when it ended
            Array.prototype.forEach.call(form.querySelectorAll('input[type="file"][data-filter]'), function (input) {
                if (isHidden(input)) {
                    input.disabled = true;
                }
            });
            inputsWithFiles(form).forEach(function (input) {
                input.disabled = false;
            });
        }
        // the last field, also after the ones a script added
        var end = form.querySelector('input[name="' + END + '"]');
        if (end && form.lastElementChild !== end) {
            form.appendChild(end);
        }
        var limit = limitOf(form);
        if (limit === null) {
            return;
        }
        var text = problem(form, limit, ev.submitter);
        if (text !== null) {
            ev.preventDefault();
            ev.stopImmediatePropagation();
            tell(text, limit);
            return;
        }
        clearNotice();
        // how many files the server has to get. For this sending only: the files can be others the next time
        if (end) {
            end.value = 'files:' + measure(form, ev.submitter).files;
            setTimeout(function () {
                end.value = '1';
            }, 0);
        }
    }, true);
})();
