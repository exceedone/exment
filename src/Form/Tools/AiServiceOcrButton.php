<?php

namespace Exceedone\Exment\Form\Tools;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\AiService\AiServiceOcr;
use ExmentAdminCore\Admin\Facades\Admin;

/**
 * The button "Read with AI-OCR" on the form of a new row (ISS03119, stage 2): the person picks a
 * document, it is sent to the AI of exments.com, or read by the AI of the site's own key (BYO AI,
 * stage 2b) (AiServiceOcrController), and the values read fill the fields of the form (nothing is
 * saved by itself).
 */
class AiServiceOcrButton
{
    /**
     * The button, or null when AI-OCR is not there for the table.
     */
    public static function render(CustomTable $table): ?string
    {
        if (!AiServiceOcr::available($table) || $table->enableCreate(true) !== true) {
            return null;
        }
        $via = AiServiceFeatures::via(AiServiceFeatures::OCR);
        static::script();
        return view('exment::tools.button', [
            'href' => 'javascript:void(0);',
            'label' => exmtrans('ai_service.ocr.button'),
            'icon' => 'fa-file-text-o',
            'btn_class' => 'btn-info',
            'attributes' => [
                'data-ai-ocr-url' => admin_urls('data', $table->table_name, 'ai_ocr'),
                'data-ai-ocr-accept' => '.' . implode(',.', AiServiceOcr::extensions($via)),
                'data-ai-ocr-reading' => exmtrans($via === AiServiceFeatures::BYO ? 'ai_service.ocr.reading_byo' : 'ai_service.ocr.reading'),
                'data-ai-ocr-timeout' => exmtrans('ai_service.errors.expired'),
                'data-ai-ocr-buy' => exmtrans('ai_service.buy'),
            ],
        ])->render();
    }

    protected static function script(): void
    {
        Admin::script(<<<'EOT'
$(document).off('click.exment_ai_ocr').on('click.exment_ai_ocr', '[data-ai-ocr-url]', function (ev) {
    ev.preventDefault();
    var $button = $(this);
    if ($button.hasClass('disabled')) {
        return;
    }
    var url = String($button.data('ai-ocr-url'));
    var started = 0;
    var done = function () {
        $button.removeClass('disabled');
    };
    var fail = function (res) {
        done();
        res = res || {};
        var message = res.message || res.toastr || $button.data('ai-ocr-timeout');
        if (res.buy_url && /^https:\/\//.test(res.buy_url)) {
            message = $('<div>').text(message).html() + ' <a href="' + $('<div>').text(res.buy_url).html() + '" target="_blank" rel="noopener noreferrer">' + $('<div>').text($button.data('ai-ocr-buy')).html() + '</a>';
            toastr.error(message, null, {escapeHtml: false, timeOut: 0, extendedTimeOut: 0, closeButton: true});
            return;
        }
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
        // the server asks exments.com only when the time of the request came (BYO AI: read already)
        setTimeout(function () {
            if (Date.now() - started > 11 * 60 * 1000) {
                fail(null);
                return;
            }
            $.ajax({url: url + '/' + encodeURIComponent(requestId), method: 'GET', dataType: 'json'})
                .done(function (res) {
                    if (res.status === 'pending') {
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
    var $input = $('<input type="file" style="display:none">').attr('accept', String($button.data('ai-ocr-accept')));
    $input.on('change', function () {
        var file = this.files && this.files[0];
        $input.remove();
        if (!file) {
            return;
        }
        var data = new FormData();
        data.append('file', file);
        data.append('_token', LA.token);
        $button.addClass('disabled');
        started = Date.now();
        toastr.info($button.data('ai-ocr-reading'));
        $.ajax({url: url, method: 'POST', data: data, processData: false, contentType: false, dataType: 'json'})
            .done(function (res) {
                if (res && res.result && res.request_id) {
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
