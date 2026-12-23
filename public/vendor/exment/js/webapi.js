var Exment;
(function (Exment) {
    class WebApi {
        /**
         * Get object model
         */
        static make() {
            if (Exment.WebApiAdmin !== undefined) {
                return new Exment.WebApiAdmin();
            }
            if (Exment.WebApiPublicForm !== undefined) {
                return new Exment.WebApiPublicForm();
            }
            return null;
        }
        /**
         * Count this as something the fields wait for, until it has ended (also with an error) and what
         * follows it at once has run (e.g. the calculation a value just set starts).
         */
        static track(promise) {
            WebApi.waiting++;
            WebApi.tracked++;
            const page = WebApi.page;
            const ended = () => {
                setTimeout(() => {
                    // not one of the page before (forgetWaiting)
                    if (page === WebApi.page) {
                        WebApi.waiting--;
                    }
                }, 0);
            };
            promise.then(ended, ended);
            return promise;
        }
        /**
         * A new form is shown (PJAX): what the fields of the one before waited for is not waited for any
         * more, also when it never ends (a request with no answer).
         */
        static forgetWaiting() {
            WebApi.page++;
            WebApi.waiting = 0;
        }
        /**
         * Whether a field still waits for a value (track()).
         */
        static isWaiting() {
            return WebApi.waiting > 0;
        }
        /**
         * find table data
         * @param table_name
         * @param value
         * @param context
         */
        findValue(table_name, value, context = null) {
            let $d = $.Deferred();
            if (!hasValue(value)) {
                $d.resolve(null);
            }
            else {
                $.ajax({
                    url: this.getFullUrl('data', table_name, value),
                    type: 'GET',
                    context: context,
                })
                    .done(function (modeldata) {
                    $d.resolve(modeldata, this);
                })
                    .fail(function (errordata) {
                    $d.reject(errordata);
                });
            }
            return WebApi.track($d.promise());
        }
        select2Option(uri, $target) {
            // get url, join prefix
            let url = this.getFullUrl(uri);
            $.ajax({
                type: 'GET',
                url: url,
                data: { 'label': 1 },
                async: false,
                success: function (repsonse) {
                    let newOption = new Option(repsonse.label, repsonse.id, true, false);
                    $target.append(newOption);
                }
            });
        }
        /**
         * Execute linkage.
         * @param $target
         * @param url
         * @param val
         * @param expand
         * @param linkage_text
         * @param keepValue true: keep the chosen value(s) and do not fire 'change' (only select2 is
         *     updated), so no other linkage runs. For a row of a child table that was copied (#3043).
         */
        linkage($target, uri, val, expand, linkage_text, keepValue) {
            var $d = $.Deferred();
            // the chosen options, to be chosen again in the new list
            let kept = [];
            if (keepValue) {
                $target.find('option').each(function (index, option) {
                    if (option.selected && hasValue(option.value)) {
                        kept.push({ id: option.value, text: option.text });
                    }
                });
            }
            // create querystring
            if (!hasValue(expand)) {
                expand = {};
            }
            if (!hasValue(linkage_text)) {
                linkage_text = 'text';
            }
            expand['q'] = val;
            let query = $.param(expand);
            // get url, join prefix
            let url = this.getFullUrl(uri);
            $.get(url + '?' + query, function (json) {
                $target.find("option").remove();
                var options = [];
                options.push({ id: '', text: '' });
                $.each(json, function (index, d) {
                    options.push({ id: hasValue(d.id) ? d.id : '', text: d[linkage_text] });
                });
                // a kept value that is not in the list stays, with its text
                $.each(kept, function (index, k) {
                    if (!options.some((o) => String(o.id) === String(k.id))) {
                        options.push(k);
                    }
                });
                $target.select2({
                    data: options,
                    "allowClear": true,
                    "placeholder": $target.next().find('.select2-selection__placeholder').text(),
                });
                if (keepValue) {
                    let values = kept.map((k) => k.id);
                    $target.val(($target.prop('multiple') ? values : (values.length ? values[0] : ''))).trigger('change.select2');
                }
                else {
                    $target.trigger('change');
                }
                $d.resolve();
            });
            return $d.promise();
        }
        /**
         * get select2 ajax option. if input, call ajax.
         * @param $elem
         */
        getSelect2AjaxOption($elem) {
            let uri = $elem.data('add-select2-ajax');
            // get url, join prefix
            let url = this.getFullUrl(uri);
            return {
                url: url,
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        q: params.term,
                        page: params.page,
                        expand: $elem.data('add-select2-expand'),
                    };
                },
                processResults: function (data, params) {
                    if (!hasValue(data) || !hasValue(data.data)) {
                        return { results: [] };
                    }
                    params.page = params.page || 1;
                    return {
                        results: $.map(data.data, function (d) {
                            d.id = d.id;
                            d.text = hasValue(d.text) ? d.text : d.label; // label is custom value label appended.
                            return d;
                        }),
                        pagination: {
                            more: data.next_page_url
                        }
                    };
                },
                cache: true
            };
        }
        isAbsolute(...args) {
            let uri = URLJoin(...args);
            return uri.indexOf('http://') === 0 || uri.indexOf('https://') === 0;
        }
    }
    /** How many answers the fields of a form wait for: a request, or a calculation that reads one. */
    WebApi.waiting = 0;
    /** The number of the form shown (forgetWaiting()). */
    WebApi.page = 0;
    /** How many were counted since the page was opened (track()). */
    WebApi.tracked = 0;
    Exment.WebApi = WebApi;
})(Exment || (Exment = {}));
