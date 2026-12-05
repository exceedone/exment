// The question before a form that changes or removes something is sent, the same on every
// system page: <form data-exment-confirm="..."> or <button data-exment-confirm="..."> (the
// button's wins). SweetAlert like the other questions of Exment (the browser's confirm()
// when it is not there). Yes: the form is sent as before, with the same button (its
// formaction, its name and value). data-exment-confirm-danger="1": the red button.
(function () {
    'use strict';
    function attr(submitter, form, name) {
        return (submitter && submitter.getAttribute(name)) || form.getAttribute(name) || '';
    }
    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = String(text);
        return div.innerHTML;
    }
    function ask(text, okLabel, cancelLabel, danger) {
        if (typeof window.swal !== 'function') {
            return Promise.resolve(window.confirm(text));
        }
        return window.swal({
            title: escapeHtml(text),
            type: 'warning',
            showCancelButton: true,
            confirmButtonText: escapeHtml(okLabel),
            cancelButtonText: escapeHtml(cancelLabel),
            confirmButtonColor: danger ? '#DD6B55' : undefined,
            focusCancel: danger
        }).then(function (r) { return !!(r && r.value); });
    }
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var submitter = e.submitter || null;
        var text = attr(submitter, form, 'data-exment-confirm');
        if (!text) {
            return;
        }
        if (form.getAttribute('data-exment-confirmed') === '1') {
            form.removeAttribute('data-exment-confirmed');
            return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();
        var okLabel = (submitter && submitter.textContent.trim()) || 'OK';
        // the page's own word, else the user's language (Middleware\Bootstrap), else English
        var cancelLabel = attr(submitter, form, 'data-exment-confirm-cancel') || window.exmentCancelLabel || 'Cancel';
        var danger = attr(submitter, form, 'data-exment-confirm-danger') === '1';
        ask(text, okLabel, cancelLabel, danger).then(function (ok) {
            if (!ok) {
                return;
            }
            form.setAttribute('data-exment-confirmed', '1');
            if (submitter && typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter);
            } else {
                form.submit();
            }
        });
    }, true);
})();
