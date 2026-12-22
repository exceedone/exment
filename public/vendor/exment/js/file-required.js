/**
 * The trash button of a stored file (bootstrap-fileinput).
 *
 * Required: a required file column that has a stored file is drawn without the required attribute. When its last
 * stored file was deleted, the browser asks for a file again. The input of a required column has data-file-required
 * (ColumnItems\CustomColumns\File); a column that is not required is never made required here. "filedeleted" comes only
 * after the server deleted the file: a cancelled or failed deletion changes nothing.
 *
 * The save: the button asks first ("really delete?"), and the plugin keeps the Promise of the question in
 * "ajaxAborted". While that is set the plugin stops the submit of the form, without a word; after "cancel" nobody took
 * it away, so the form could not be saved any more. The plugin needs it only while the button is handled: it is taken
 * away right after that. While the server deletes a file, the submit is stopped.
 */
(function($) {
    'use strict';

    var RUNNING = 'exmentFileDeleting';

    // after the handler of the plugin that runs now: stop the submit only while a deletion of the field runs
    function settle(input) {
        setTimeout(function() {
            var plugin = $.data(input, 'fileinput');
            if (plugin) {
                plugin.ajaxAborted = ($.data(input, RUNNING) || 0) > 0;
            }
        }, 0);
    }

    // The deletion saved the record: its new updated time goes into the form with the answer. The page writes it too
    // (CommonEvent.CallbackExmentAjax), but only when the picture has faded, about 0.6 seconds later ("filedeleted"): a save
    // before that was stopped as a change of another person, and the time of an earlier deletion came over a later one.
    var RENEWED = 'exmentFileRenewed';

    // the hidden fields of the form itself (the record of the page: also for a file of a child row, whose answer has the
    // time of the parent), by their whole names
    function write($form) {
        $.each($form.data(RENEWED) || {}, function(name, value) {
            $form.find('input[type="hidden"]').filter(function() {
                return this.name === name;
            }).val(value);
        });
    }

    function renew(input, res) {
        if (!res || res.error || res.result !== true || !res.updateValue) {
            return;
        }
        var $form = $(input).closest('form');
        var newest = $.extend({}, $form.data(RENEWED));
        $.each(res.updateValue, function(name, value) {
            // the answers of two deletions may come in the other order: the time ("Y-m-d H:i:s") never goes back
            if (name === 'updated_at' && newest[name] && String(value) < String(newest[name])) {
                return;
            }
            newest[name] = value;
        });
        $form.data(RENEWED, newest);
        write($form);
    }

    $(document).off('.exment_file_delete')
        // the question is asked
        .on('filebeforedelete.exment_file_delete', 'input[type="file"]', function() {
            settle(this);
        })
        // answered with yes: the request starts
        .on('filepredelete.exment_file_delete', 'input[type="file"]', function(event, key, jqXHR) {
            var input = this;
            if (!jqXHR || typeof jqXHR.always !== 'function') {
                return;
            }
            $.data(input, RUNNING, ($.data(input, RUNNING) || 0) + 1);
            settle(input);
            jqXHR.done(function(res) {
                renew(input, res);
            }).always(function() {
                $.data(input, RUNNING, $.data(input, RUNNING) - 1);
                settle(input);
            });
        })
        // after the handlers of the field itself: the page has written the values of this deletion, a later one may have newer
        .on('filedeleted.exment_file_delete', 'input[type="file"]', function() {
            write($(this).closest('form'));
        })
        .on('filedeleted.exment_file_delete', 'input[type="file"][data-file-required]', function() {
            // the stored files left (the deleted one is still in the page, marked, while the event runs)
            var left = $(this).closest('.file-input').find('.file-preview-initial').not('.file-deleted, .kv-zoom-thumb');
            if (left.length === 0) {
                $(this).attr('required', 'required').prop('required', true);
            }
        });

})(jQuery);
