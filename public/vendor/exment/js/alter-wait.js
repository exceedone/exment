/**
 * A new column of a large table on MariaDB: the others wait with their saves (Services\\Storage\\AlterWaitNotice). The page
 * has the notice (#exment-alter-wait; #exment-alter-wait-search for the search index of a long text), and the form is sent only after the question. The words are read from the page when
 * it asks: with pjax the next table is another page in the same window.
 */
(function($) {
    'use strict';

    // once in a window; before the handlers of the page, which send the form
    if (window.exmentAlterWait) {
        return;
    }
    window.exmentAlterWait = true;

    // the last value of a field: a switch is a hidden field and a checkbox
    function valueOf(form, name) {
        var values = $(form).serializeArray().filter(function(field) {
            return field.name === name;
        });
        return values.length > 0 ? values[values.length - 1].value : null;
    }

    // the notice the form is to be asked with, or null
    function noticeOf(form) {
        // a column of several values stays in the JSON: no typed column is made, nobody waits
        if (valueOf(form, 'options[multiple_enabled]') === '1') {
            return null;
        }
        var all = document.getElementById('exment-alter-wait');
        if (all && form.querySelector('[name="column_name"]')) {
            return all;
        }
        // the search index of a long text
        var search = document.getElementById('exment-alter-wait-search');
        var types = search ? search.getAttribute('data-types').split(' ') : [];
        return valueOf(form, 'options[index_enabled]') === '1' && types.indexOf(valueOf(form, 'column_type')) >= 0 ? search : null;
    }

    document.addEventListener('submit', function(event) {
        var form = event.target;
        var notice = noticeOf(form);
        if (!notice) {
            return;
        }
        if (form.exmentAlterWaitAsked) {
            form.exmentAlterWaitAsked = false;
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        swal({
            title: notice.getAttribute('data-title'),
            text: notice.textContent,
            type: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#DD6B55',
            confirmButtonText: notice.getAttribute('data-confirm'),
            cancelButtonText: notice.getAttribute('data-cancel')
        }).then(function(result) {
            if (result.value) {
                form.exmentAlterWaitAsked = true;
                $(form).find(':submit').first().trigger('click');
            }
        });
    }, true);
})(jQuery);
