<?php

namespace Exceedone\Exment\Form\Tools;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcr;
use Exceedone\Exment\Services\AiFeatures\ByoAiOcrConsent;
use ExmentAdminCore\Admin\Facades\Admin;

/**
 * The button "Read with AI-OCR" on the form of a new row (ISS03119): the person picks a document, an
 * AI reads it (ByoAiOcrController), and the values read fill the fields of the form (nothing is saved
 * by itself). The first time, the person agrees that the image or PDF goes to the AI as it is (it
 * cannot be masked: ByoAiOcrConsent).
 */
class ByoAiOcrButton
{
    /**
     * The button, or null when AI-OCR is not there for the table.
     */
    public static function render(CustomTable $table): ?string
    {
        if (!ByoAiOcr::available($table) || $table->enableCreate(true) !== true) {
            return null;
        }
        static::script();
        return view('exment::tools.button', [
            'href' => 'javascript:void(0);',
            'label' => exmtrans('byo_ai_ocr.button'),
            'icon' => 'fa-file-text-o',
            'btn_class' => 'btn-info',
            'attributes' => [
                'data-byo-ai-ocr-url' => admin_urls('data', $table->table_name, 'byo_ai_ocr'),
                'data-byo-ai-ocr-accept' => '.' . implode(',.', ByoAiOcr::extensions()),
                'data-byo-ai-ocr-reading' => exmtrans('byo_ai_ocr.reading'),
                'data-byo-ai-ocr-timeout' => exmtrans('byo_ai_feature.errors.expired'),
                // the first time: the person agrees that the image or PDF goes to the AI as it is (ByoAiOcrConsent)
                'data-byo-ai-ocr-consent' => ByoAiOcrConsent::given() ? '' : ByoAiOcrConsent::text(),
            ],
        ])->render();
    }

    protected static function script(): void
    {
        Admin::script(<<<'EOT'
$(document).off('click.exment_byo_ai_ocr').on('click.exment_byo_ai_ocr', '[data-byo-ai-ocr-url]', function (ev) {
    ev.preventDefault();
    var $button = $(this);
    if ($button.hasClass('disabled')) {
        return;
    }
    var url = String($button.data('byo-ai-ocr-url'));
    // the first time: an image or a PDF cannot be masked, the person agrees that it goes to the AI as it is
    var consent = String($button.attr('data-byo-ai-ocr-consent') || '');
    if (consent !== '' && !window.confirm(consent)) {
        return;
    }
    var started = 0;
    var reading = null;
    var done = function () {
        $button.removeClass('disabled');
        // the notice "reading" stays until the answer (filled, failed or refused), then goes
        if (reading) {
            // the notice is shown where the button was pressed, so the mouse is often on it: the
            // hover of toastr keeps a notice shown, so it is taken off before the notice is cleared
            reading.off('mouseenter mouseleave');
            toastr.clear(reading, {force: true});
            reading = null;
        }
        // and gone at once, whatever toastr does (a refusal answers before the notice is shown
        // whole; a notice not given back by toastr): every notice "reading" of AI-OCR is removed
        $('.byo-ai-ocr-reading').stop(true, true).remove();
    };
    var fail = function (res) {
        done();
        res = res || {};
        var message = res.message || res.toastr || $button.data('byo-ai-ocr-timeout');
        toastr.error(message);
    };
    var fill = function (values) {
        $.each(values || {}, function (name, value) {
            if (!/^[A-Za-z0-9_]+$/.test(name)) {
                return;
            }
            var $radio = $('form input[type="radio"][name="value[' + name + ']"]');
            if ($radio.length) {
                $radio.filter(function () { return String($(this).val()) === String(value); }).prop('checked', true).trigger('change');
                return;
            }
            var $field = $('form [name="value[' + name + ']"]').not('[type="hidden"],[type="checkbox"],[type="file"]').first();
            if (!$field.length) {
                return;
            }
            if ($field.is('select') && !$field.find('option').filter(function () { return String($(this).val()) === String(value); }).length) {
                return;
            }
            $field.val(value).trigger('change');
        });
    };
    var poll = function (requestId, delay) {
        // read already by a provider that answers at once; else asked again until the AI answered
        setTimeout(function () {
            if (Date.now() - started > 11 * 60 * 1000) {
                fail(null);
                return;
            }
            $.ajax({url: url + '/' + encodeURIComponent(requestId), method: 'GET', dataType: 'json'})
                .done(function (res) {
                    if (res.status === 'processing') {
                        poll(requestId);
                        return;
                    }
                    if (res.status === 'completed') {
                        done();
                        fill(res.values);
                        toastr.success(res.message);
                        return;
                    }
                    fail(res);
                })
                .fail(function (xhr) { fail(xhr.responseJSON); });
        }, delay === undefined ? 3000 : delay);
    };
    var $input = $('<input type="file" style="display:none">').attr('accept', String($button.data('byo-ai-ocr-accept')));
    $input.on('change', function () {
        var file = this.files && this.files[0];
        $input.remove();
        if (!file) {
            return;
        }
        var data = new FormData();
        data.append('file', file);
        data.append('_token', LA.token);
        if (consent !== '') {
            data.append('consent', '1');
        }
        $button.addClass('disabled');
        started = Date.now();
        reading = toastr.info($button.data('byo-ai-ocr-reading'), '', {timeOut: 0, extendedTimeOut: 0, toastClass: 'toast byo-ai-ocr-reading'}) || null;
        $.ajax({url: url, method: 'POST', data: data, processData: false, contentType: false, dataType: 'json'})
            .done(function (res) {
                if (res && res.result && res.request_id) {
                    // agreed: not asked again on this page
                    $button.attr('data-byo-ai-ocr-consent', '');
                    poll(res.request_id, res.status === 'completed' ? 0 : 3000);
                    return;
                }
                fail(res);
            })
            .fail(function (xhr) { fail(xhr.responseJSON); });
    });
    $('body').append($input);
    $input.trigger('click');
});
EOT);
    }
}
