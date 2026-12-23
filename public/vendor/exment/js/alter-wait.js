/**
 * A new column of a large table on MariaDB: the others wait with their saves (Services\\Storage\\AlterWaitNotice). The page
 * has the notice (#exment-alter-wait), and the form is sent only after the question. The words are read from the page when
 * it asks: with pjax the next table is another page in the same window.
 */
(function($) {
    'use strict';

    // once in a window; before the handlers of the page, which send the form
    if (window.exmentAlterWait) {
        return;
    }
    window.exmentAlterWait = true;

    // a column of several values stays in the JSON: no typed column is made, nobody waits
    function staysInJson(form) {
        var values = $(form).serializeArray().filter(function(field) {
            return field.name === 'options[multiple_enabled]';
        });
        return values.length > 0 && values[values.length - 1].value === '1';
    }

    document.addEventListener('submit', function(event) {
        var form = event.target;
        var notice = document.getElementById('exment-alter-wait');
        if (!notice || !form.querySelector('[name="column_name"]') || staysInJson(form)) {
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
