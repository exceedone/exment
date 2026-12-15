interface JQueryStatic {
    numberformat(selector, options?): JQuery;
}
(function ($: JQueryStatic) {
    // The handlers on the document are set once for a selector and its options. $.numberformat() is called
    // again after every page change by PJAX (CommonEvent.AddEvent), and each call used to add the four
    // handlers below once more: they piled up on the document, and one change of a number input (or one
    // submit of a form) ran them as many times as pages had been opened.
    var registered: { [key: string]: boolean } = {};

    $.numberformat = function (selector, options?): JQuery {
        var $elem = $(selector);
        // option
        var setting = $.extend({
            align: 'left',
            separator: ',',
            readonly: false
        }, options);

        // remove comma
        var rmcomma = function (val) {
            if(val === null || val === undefined){
                return null;
            }
            return val.toString().replace(new RegExp(setting.separator, 'g'), '');
        };

        // format number
        var fmcomma = function (val) {
            if(val === null || val === undefined){
                return null;
            }
            var v = rmcomma(val);
            return v.replace(/(\d)(?=(?:\d{3}){2,}(?:\.|$))|(\d)(\d{3}(?:\.\d*)?$)/g
                , '$1$2' + setting.separator + '$3');
        };

        // a selector that is not a string has no key: its handlers are set on every call, as before
        var key = typeof selector === 'string' ? selector + '\n' + JSON.stringify(setting) : null;
        if (key === null || !registered[key]) {
            if (key !== null) {
                registered[key] = true;
            }

            // make the string formatted on changed
            $(document).on('change', selector, {}, function () {
                if ($(this).prop('readonly') && !setting.readonly) {
                    return;
                }
                var val = $(this).val();
                $(this).val(fmcomma($(this).val()))
                    .css({
                        textAlign: setting.align
                    });
            });

            // Move caret to end of string on focused
            $(document).on('focus', selector, {}, function () {
                if ($(this).prop('readonly') && !setting.readonly) {
                    return;
                }
                var v = $(this).val();
                $(this).val('').val(rmcomma(v));
            });

            // format number on blur
            $(document).on('blur', selector, {}, function () {
                if ($(this).prop('readonly') && !setting.readonly) {
                    return;
                }
                var v = $(this).val();
                $(this).val(fmcomma(v));
            });

            // Remove comma on submit
            $(document).on('submit', 'form', {}, function () {
                $(this).find('input').filter(selector).each(function () {
                    $(this).val(rmcomma($(this).val()));
                });
            });
        }
        // as before, on every call (it was chained to the 'change' handler above)
        $(document).change();

        // add comma
        $elem.each(function () {
            // Do something to each element here.
            $(this).val(fmcomma($(this).val()));
        });

        return this;
    };
})(jQuery);