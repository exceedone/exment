/**
 * A form, before it is sent: when it has more fields than the server reads at once (max_input_vars of PHP
 * drops the rest without an error), or is larger than it takes (post_max_size), it is not sent, and the
 * user is told what to do. The limits come with the page (window.exmentFormLimit) or with the first field
 * of a public form (Services\InputCut); the server refuses a form that arrived cut by itself.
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
     * How many fields, parts (with the files) and bytes the form sends.
     */
    function measure(form, submitter) {
        var multipart = form.enctype === 'multipart/form-data';
        var size = { fields: 0, parts: 0, bytes: 0 };
        var params = new URLSearchParams();
        fieldsOf(form, submitter).forEach(function (value, name) {
            size.parts++;
            if (typeof value !== 'string') {
                size.bytes += (value.size || 0) + PART;
                return;
            }
            size.fields++;
            if (multipart) {
                size.bytes += value.length + PART;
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
            text = text.replace(':' + key, values[key]);
        });
        return text;
    }

    var megabytes = function (bytes) { return String(Math.ceil(bytes / 104857.6) / 10); };

    /**
     * What the user is told, or null when the form can be sent.
     */
    function problem(form, limit, submitter) {
        var size = measure(form, submitter);
        if (limit.vars > 0 && (size.fields > limit.vars || (form.enctype === 'multipart/form-data' && size.parts > limit.parts))) {
            var recommend = Math.max(limit.recommended, Math.ceil(size.parts * 1.2 / 1000) * 1000);
            return fill(limit.textVars, { count: size.parts, max: limit.vars, recommend: recommend });
        }
        if (limit.size > 0 && size.bytes > limit.size) {
            return fill(limit.textSize, { size: megabytes(size.bytes), max: megabytes(limit.size) });
        }
        return null;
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
        window.toastr.error(box.innerHTML, '', { timeOut: 0, extendedTimeOut: 0, closeButton: true, escapeHtml: false, preventDuplicates: true });
    }

    // before every other handler of the submit (the question, PJAX, the calculations)
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!form.querySelector || String(form.getAttribute('method')).toLowerCase() !== 'post') {
            return;
        }
        var begin = form.querySelector('input[name="' + BEGIN + '"]');
        // the last field, also after the ones a script added
        var end = form.querySelector('input[name="' + END + '"]');
        if (end && form.lastElementChild !== end) {
            form.appendChild(end);
        }
        var own = begin ? begin.getAttribute('data-form-limit') : null;
        var limit = own ? JSON.parse(own) : window.exmentFormLimit;
        if (!limit) {
            return;
        }
        var text = problem(form, limit, ev.submitter);
        if (text !== null) {
            ev.preventDefault();
            ev.stopImmediatePropagation();
            tell(text, limit);
        }
    }, true);
})();
