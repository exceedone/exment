namespace Exment {
    export abstract class WebApi {

        /**
         * Get object model
         */
        public static make() : WebApi{
            if(Exment.WebApiAdmin !== undefined){
                return new WebApiAdmin();
            }
            if(Exment.WebApiPublicForm !== undefined){
                return new WebApiPublicForm();
            }
            return null;
        }

        /** How many answers the fields of a form wait for: a request, or a calculation that reads one. */
        private static waiting = 0;

        /** The number of the form shown (forgetWaiting()). */
        private static page = 0;

        /** How many were counted since the page was opened (track()). */
        public static tracked = 0;

        /**
         * Count this as something the fields wait for, until it has ended (also with an error) and what
         * follows it at once has run (e.g. the calculation a value just set starts).
         */
        public static track<T extends { then: any }>(promise: T): T {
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
        public static forgetWaiting() {
            WebApi.page++;
            WebApi.waiting = 0;
        }

        /**
         * Whether a field still waits for a value (track()).
         */
        public static isWaiting(): boolean {
            return WebApi.waiting > 0;
        }

        /**
         * find table data
         * @param table_name 
         * @param value 
         * @param context 
         */
        public findValue(table_name, value, context = null) {
            let $d = $.Deferred();
            if (!hasValue(value)) {
                $d.resolve(null);
            } else {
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


        public select2Option(uri: string, $target:JQuery<HTMLElement>){
            // get url, join prefix
            let url = this.getFullUrl(uri);

            $.ajax({
                type: 'GET',
                url: url,
                data: {'label': 1},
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
        public linkage($target: JQuery<Element>, uri: string, val: any, expand?: any, linkage_text?: string, keepValue?: boolean) {
            var $d = $.Deferred();

            // the chosen options, to be chosen again in the new list
            let kept = [];
            if (keepValue) {
                $target.find('option').each(function (index, option: HTMLOptionElement) {
                    if (option.selected && hasValue(option.value)) {
                        kept.push({id: option.value, text: option.text});
                    }
                });
            }

            // create querystring
            if (!hasValue(expand)) { expand = {}; }
            if (!hasValue(linkage_text)) { linkage_text = 'text'; }

            expand['q'] = val;
            let query = $.param(expand);

            // get url, join prefix
            let url = this.getFullUrl(uri);

            $.get(url + '?' + query, function (json) {
                $target.find("option").remove();
                var options = [];
                options.push({id: '', text: ''});

                $.each(json, function(index, d){
                    options.push({id: hasValue(d.id) ? d.id : '', text: d[linkage_text]});
                })
                // a kept value that is not in the list stays, with its text
                $.each(kept, function(index, k){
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
                    $target.val(($target.prop('multiple') ? values : (values.length ? values[0] : '')) as any).trigger('change.select2');
                } else {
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
        public getSelect2AjaxOption($elem : JQuery<Element>) : {} {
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
                    if (!hasValue(data) || !hasValue(data.data)) { return { results: [] }; }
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


        protected isAbsolute(...args) : boolean{
            let uri = URLJoin(...args);
            return uri.indexOf('http://') === 0 || uri.indexOf('https://') === 0;
        }

        
        /**
         * Get url's prefix
         */
        protected abstract getPrefix() : string;
        
        protected abstract getFullUrl(...args) : string;
    }
}
