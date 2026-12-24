declare var toastr: any;
declare var math: any;
declare var LA: any;
declare var BigNumber: any;
declare var swal: any;
declare var tinyMCE: any; 

namespace Exment {
    export class CommonEvent {
        protected static relatedLinkageList = [];
        /**
         * Call only once. It's $(document).on event.
         */
        public static AddEventOnce() {
            $(document).on('change', '[data-changedata]', {}, async (ev) => {
                if (CommonEvent.isRowCopying($(ev.target))) {
                    return;
                }
                await CommonEvent.changeModelData($(ev.target));
            });
            $(document).on('ifChanged change check', '[data-filter],[data-filtertrigger]', {}, (ev: JQueryEventObject) => {
                CommonEvent.setFormFilter($(ev.target));
            });
            $(document).on('click', '.add,.remove', {}, (ev: JQueryEventObject) => {
                CommonEvent.addSelect2();
                CommonEvent.setFormFilter($(ev.target));
            });
            // Lazy relations load sequentially after the initial page becomes idle; keep submits disabled until they hydrate.
            CommonEvent.bindLazyRelationLoad();
            CommonEvent.bindLazyRelationAddGuard();
            CommonEvent.startLazyRelationAutoload();

            // Rows inserted by the Core lazy grid exist only after AddEvent ran, so bind row navigation and
            // row actions (data-add-swal, e.g. restore / hard delete) to them. Both skip already-bound elements.
            $(document).off('admin:lazy-grid:loaded.exmentRowLink').on('admin:lazy-grid:loaded.exmentRowLink', () => {
                CommonEvent.initGridRowLink();
                CommonEvent.addShowModalEvent();
            });

            CommonEvent.syncLazyRelationSubmitState();
            $(document).on('switchChange.bootstrapSwitch', '[data-filter],[data-filtertrigger]', {}, (ev: JQueryEventObject) => {
                CommonEvent.setFormFilter($(ev.target));
            });

            $(document).on('change', '[data-linkage]', {}, CommonEvent.setLinkageEvent);

            $(document).off('click', '[data-help-text]').on('click', '[data-help-text]', {}, CommonEvent.showHelpModalEvent);

            $(document).off('click', '[copyScript]').on('click', '[copyScript]', {}, CommonEvent.copyScriptEvent);

            // Day-count filter value (X日前/X日後の日付): integer in [0, 99999] (max 5 digits).
            // The number-spinner plugin reads the value with parseInt, so a full-width (IME) value such
            // as "１２３" makes parseInt return NaN and breaks the +/- buttons. Normalize full-width digits
            // to ASCII and strip any remaining non-digit. Cap at 5 digits because a huge value (e.g.
            // "9999999999999999") overflows the server-side Carbon date math and the filter returns no rows.
            // Run on input (but not while the IME is still composing) and on compositionend (when the IME
            // commits, where the input event may be skipped).
            const sanitizeDayCount = (el: HTMLInputElement) => {
                const s = String(el.value).replace(/[０-９]/g, (c: string) => String.fromCharCode(c.charCodeAt(0) - 0xFEE0));
                const clean = s.replace(/[^0-9]/g, '').slice(0, 5);
                if (el.value !== clean) {
                    el.value = clean;
                }
            };
            $(document)
                .on('input', 'input[data-day-count]', {}, (ev: any) => {
                    if (ev && ev.originalEvent && (ev.originalEvent as any).isComposing) {
                        return;
                    }
                    sanitizeDayCount(ev.currentTarget as HTMLInputElement);
                })
                .on('compositionend', 'input[data-day-count]', {}, (ev: any) => {
                    sanitizeDayCount(ev.currentTarget as HTMLInputElement);
                });

            // Before PJAX replaces the page: take the menus of the autocomplete fields out of the document (#3145),
            // and destroy the date pickers (flatpickr) of the inputs that are about to be removed.
            // First of all the widgets of the old page let go of what they keep outside the page (releaseWidgets):
            // a tooltip that is shown is hidden while the menus and the calendars are still in <body>.
            $(document).on('pjax:beforeReplace', function (event) {
                CommonEvent.releaseWidgets(event.target);
                CommonEvent.detachAutocompleteMenus(event.target);
                CommonEvent.destroyFlatpickrs(event.target);
            });

            $(document).on('pjax:complete', function (event) {
                CommonEvent.AddEvent();
                // PJAX replaces the form DOM, so recalculate whether a deferred relation still blocks submit.
                CommonEvent.syncLazyRelationSubmitState();
                $(document).trigger('exment:lazy-relation:complete');
            });
                        
            $(document).on('pjax:error', function(xhr, textStatus, error, options) {
                CommonEvent.pjaxError(xhr, textStatus, error, options);
            });

            $(document).on('filepredelete', function (event: any, key: any, jqXHR: any) {
                CommonEvent.sendVersionWithFileDelete(event.target, jqXHR);
            });
        }

        /**
         * A file deleted with its button on the edit page saves the record at once: the version the page opened goes
         * with it, and file-required.js puts the version of the record after it, which the server answers
         * (EditConflict::ofFileDelete), into the page: so its own deletion is not told as a change of another person.
         */
        public static sendVersionWithFileDelete(input: any, jqXHR: any) {
            const $form = $(input).closest('form');
            const $version = $form.find('input[name="_exment_version"]');
            if (!$version.length || !$version.val()) {
                return;
            }
            jqXHR.setRequestHeader('X-Exment-Version', $version.val());
            const children = $form.find('input[name="_exment_version_children"]').val();
            if (children) {
                jqXHR.setRequestHeader('X-Exment-Version-Children', children);
            }
        }

        /**
         * Take the menus of the autocomplete fields in the container out of the document, before the container is replaced.
         * Removing a field destroys its jQuery UI autocomplete, and the destroy of its menu calls show() on the hidden
         * <ul> of the menu (in <body>). For an element in the document, show() asks the browser for the computed style,
         * so the styles of the page are worked out again once per field: seconds with a child table of many rows (#3145).
         * For an element out of the document show() asks nothing. The destroy still runs as before (events, data and
         * the menu itself are removed); only where the menu is at that moment changes.
         */
        public static detachAutocompleteMenus(container: any): number {
            let count = 0;
            if (!container || container.nodeType !== 1) {
                return count;
            }
            let inputs: any;
            try {
                inputs = container.querySelectorAll('.ui-autocomplete-input');
            }
            catch (e) {
                return count;
            }
            for (let i = 0; i < inputs.length; i++) {
                try {
                    const instance: any = $.data(inputs[i], 'ui-autocomplete');
                    const menu = instance && instance.menu && instance.menu.element ? instance.menu.element[0] : null;
                    if (menu && menu.parentNode) {
                        menu.parentNode.removeChild(menu);
                        count++;
                    }
                }
                catch (e) {
                }
            }
            return count;
        }

        /**
         * Destroy the date pickers (flatpickr) of the inputs in the container, before the container is replaced.
         * flatpickr puts the calendar of an input in <body> and listens on the document (mousedown or touchstart,
         * focus) and on the window (resize) for each input. Removing the input does not remove them: only destroy()
         * of the picker does, and a page change by a link (PJAX) did not call it. So with every page change the
         * calendars of the old page stayed in <body>, with their listeners and the inputs of the old page they hold.
         * Only the inputs inside the container are touched; the pickers of the new page are made as before.
         */
        public static destroyFlatpickrs(container: any): number {
            let count = 0;
            if (!container || container.nodeType !== 1) {
                return count;
            }
            let inputs: any;
            try {
                inputs = container.querySelectorAll('input');
            }
            catch (e) {
                return count;
            }
            for (let i = 0; i < inputs.length; i++) {
                const instance: any = inputs[i]._flatpickr;
                if (!instance || typeof instance.destroy !== 'function') {
                    continue;
                }
                try {
                    instance.destroy();
                }
                catch (e) {
                }
                // as flatpickr does itself when it replaces the picker of an input: the input has no picker now
                inputs[i]._flatpickr = undefined;
                count++;
            }
            return count;
        }

        /**
         * Before the container is replaced: let go of what the widgets of the old page keep outside the page, so
         * that the old page can leave the memory. Removing an element does not tell these libraries anything:
         * - Bootstrap keeps every instance (tooltip, popover, dropdown, ...) in a Map with the element as the key,
         *   until dispose() (disposeBootstrapInstances);
         * - select2 keeps every instance in a cache of its own, until destroy (destroySelect2s);
         * - bootstrap-fileinput listens on the window, the document and its preview dialog in <body> for every
         *   file input (releaseFileInputs).
         * Each of them holds an element of the old page, and with one element the whole old page stays.
         * Only things of the container are touched. Each step is on its own: one that fails does not stop the next.
         */
        public static releaseWidgets(container: any): { bootstrap: number, select2: number, fileinput: number } {
            const released = { bootstrap: 0, select2: 0, fileinput: 0 };
            try {
                released.bootstrap = CommonEvent.disposeBootstrapInstances(container);
            }
            catch (e) {
            }
            try {
                released.select2 = CommonEvent.destroySelect2s(container);
            }
            catch (e) {
            }
            try {
                released.fileinput = CommonEvent.releaseFileInputs(container);
            }
            catch (e) {
            }
            return released;
        }

        /** the components of Bootstrap 5 that keep an instance for an element */
        private static bootstrapComponents = ['Tooltip', 'Popover', 'Dropdown', 'Collapse', 'Tab', 'Modal', 'Offcanvas', 'Toast', 'Alert', 'Button', 'Carousel', 'ScrollSpy'];
        /**
         * The elements that can have an instance of Bootstrap: the triggers (data-bs-toggle), an element whose title
         * a tooltip or popover took (data-bs-original-title) or that shows one now (aria-describedby), and the
         * elements that are a component themselves.
         */
        private static bootstrapElementSelector = '[data-bs-toggle],[data-bs-original-title],[aria-describedby],[data-bs-spy],.collapse,.collapsing,.modal,.offcanvas,.toast,.carousel,.column-help,.grid-column-help';

        /**
         * dispose() the instances of Bootstrap of the elements in the container, before the container is replaced.
         * Bootstrap 5 keeps the instances in a Map (element => instances) that only dispose() takes an entry out of.
         * A tooltip is made for a trigger when the mouse first comes over it (one delegated tooltip on <body>,
         * selector [data-bs-toggle='tooltip']), a dropdown at the first click, and so on. A link with a tooltip that
         * is clicked to change the page is the usual case: its tooltip is shown at that moment, so its Popper also
         * listens to scroll and resize of the window. Without dispose() the instance, the element and the page around
         * it stay for ever, one more with every page change.
         * dispose() removes the listeners and the tip of that element (a tooltip gives the title back to it) and reads
         * no layout. A modal or offcanvas that is open now is left alone (its backdrop and the scroll of the page
         * belong to closing it).
         * A tooltip or popover that is shown is hidden first (hideBootstrapTipNow).
         */
        public static disposeBootstrapInstances(container: any): number {
            let count = 0;
            const bs: any = (window as any).bootstrap;
            if (!bs || !container || container.nodeType !== 1) {
                return count;
            }
            const components: any[] = [];
            for (const name of CommonEvent.bootstrapComponents) {
                if (bs[name] && typeof bs[name].getInstance === 'function') {
                    components.push({ name: name, component: bs[name] });
                }
            }
            if (components.length === 0) {
                return count;
            }
            let elements: any;
            try {
                elements = container.querySelectorAll(CommonEvent.bootstrapElementSelector);
            }
            catch (e) {
                return count;
            }
            for (let i = 0; i < elements.length; i++) {
                const element = elements[i];
                for (const c of components) {
                    try {
                        const instance: any = c.component.getInstance(element);
                        if (!instance || typeof instance.dispose !== 'function') {
                            continue;
                        }
                        if ((c.name === 'Modal' || c.name === 'Offcanvas') && element.classList && element.classList.contains('show')) {
                            continue;
                        }
                        if (c.name === 'Tooltip' || c.name === 'Popover') {
                            CommonEvent.hideBootstrapTipNow(instance);
                        }
                        instance.dispose();
                        count++;
                    }
                    catch (e) {
                    }
                }
            }
            return count;
        }

        /**
         * Hide a tooltip or popover of Bootstrap that is shown, at once (no fade), before it is disposed.
         * On a touch screen Bootstrap puts an empty mouseover listener on every element directly in <body> while a
         * tip is shown, and takes them off in hide(). Its listeners are kept in a list of its own with the element,
         * so an element that still has one stays in the memory after it left the page: the calendars, the menus and
         * the tip itself. dispose() alone does not take them off; hide() does. Without the fade hide() finishes at
         * once, so nothing of it runs after dispose().
         */
        private static hideBootstrapTipNow(instance: any): void {
            try {
                if (typeof instance._isShown !== 'function' || typeof instance.hide !== 'function' || !instance._isShown()) {
                    return;
                }
                if (instance._config) {
                    instance._config.animation = false;
                }
                if (instance.tip && instance.tip.classList) {
                    instance.tip.classList.remove('fade');
                }
                instance.hide();
            }
            catch (e) {
            }
        }

        /**
         * Destroy the select2 of the selects in the container, before the container is replaced.
         * select2 4.0.13 keeps its data in a cache of its own (Utils.__cache, by data-select2-id): the instance of a
         * select, the data of its options, and for the box it draws the select it belongs to and the data of the
         * chosen option. Without destroy every select2 of the old page stays in that cache, and through the select the
         * whole old page.
         * select2('destroy') removes the box select2 drew, its observer and its listeners (a dropdown that is open is
         * closed), shows the plain select again and takes the select and its options out of the cache. It does not
         * take out what was kept for the box and the dropdown (the library forgets them), so every element of the
         * container that still has an id of select2 after that is taken out here with the library's own
         * Utils.RemoveData, and so are the entries that point to an <option> of the container.
         * Nothing reads the layout, and nothing is painted before the container is replaced.
         */
        public static destroySelect2s(container: any): number {
            let count = 0;
            if (!container || container.nodeType !== 1 || !(<any>$.fn).select2) {
                return count;
            }
            let selects: any;
            let marked: any;
            try {
                selects = container.querySelectorAll('.select2-hidden-accessible');
                // before destroy: the boxes are still in the container
                marked = selects.length > 0 ? Array.prototype.slice.call(container.querySelectorAll('[data-select2-id]')) : [];
            }
            catch (e) {
                return count;
            }
            for (let i = 0; i < selects.length; i++) {
                try {
                    const $select: any = $(selects[i]);
                    const instance: any = $select.data('select2');
                    if (!instance) {
                        continue;
                    }
                    // the dropdown is not in the container (in <body> while it is open, nowhere while it is closed)
                    const dropdown = instance.$dropdown && instance.$dropdown[0];
                    if (dropdown && dropdown.nodeType === 1) {
                        marked.push(dropdown);
                        const inner = dropdown.querySelectorAll('[data-select2-id]');
                        for (let j = 0; j < inner.length; j++) {
                            marked.push(inner[j]);
                        }
                    }
                    $select.select2('destroy');
                    count++;
                }
                catch (e) {
                }
            }
            if (count === 0) {
                return count;
            }
            try {
                const utils: any = (<any>$.fn).select2.amd.require('select2/utils');
                if (utils && typeof utils.RemoveData === 'function') {
                    for (const element of marked) {
                        if (element.hasAttribute('data-select2-id')) {
                            utils.RemoveData(element);
                        }
                    }
                }
                // what select2 drew and threw away since (the options of a dropdown, the "x" of a box: it draws them
                // again when the dropdown opens or the value changes): no element is left to ask, their entries
                // still hold the <option> of the select (one, or a list of the chosen ones)
                const cache: any = utils ? utils.__cache : null;
                if (cache && typeof cache === 'object') {
                    for (const id of Object.keys(cache)) {
                        const data: any = cache[id] ? cache[id].data : null;
                        if (!data) {
                            continue;
                        }
                        const items: any[] = Array.isArray(data) ? data : [data];
                        for (const item of items) {
                            const option = item ? item.element : null;
                            if (option && option.nodeType === 1 && container.contains(option)) {
                                delete cache[id];
                                break;
                            }
                        }
                    }
                }
            }
            catch (e) {
            }
            return count;
        }

        /**
         * Let go of the file inputs (bootstrap-fileinput) in the container, before the container is replaced.
         * For every file input the library listens on the window (resize) and on the document (full screen, drag and
         * drop) with a namespace of that input, and on its preview dialog (#kvFileinputModal, one for all, in <body>)
         * with five handlers. Removing the input removes none of them, and each one holds the input.
         * Here the handlers of the namespace of each input are taken off the window and the document (nothing is
         * written to the page). The handlers on the dialog cannot be told apart, so the dialog itself is removed, and
         * only when it is closed and no file input outside the container uses it: the next file input makes a new
         * one, as on the first page.
         */
        public static releaseFileInputs(container: any): number {
            let count = 0;
            if (!container || container.nodeType !== 1) {
                return count;
            }
            let inputs: any;
            try {
                inputs = container.querySelectorAll('input[type="file"]');
            }
            catch (e) {
                return count;
            }
            for (let i = 0; i < inputs.length; i++) {
                try {
                    const instance: any = $.data(inputs[i], 'fileinput');
                    if (!instance) {
                        continue;
                    }
                    count++;
                    const ns = instance.namespace;
                    if (typeof ns === 'string' && ns.indexOf('.fileinput_') === 0 && ns.length > 11) {
                        $(document).off(ns);
                        $(window).off(ns);
                    }
                }
                catch (e) {
                }
            }
            if (count === 0) {
                return count;
            }
            try {
                const modal = document.getElementById('kvFileinputModal');
                if (modal && !container.contains(modal) && !modal.classList.contains('show')) {
                    const all = document.querySelectorAll('input[type="file"]');
                    let usedOutside = false;
                    for (let i = 0; i < all.length; i++) {
                        if (!container.contains(all[i]) && $.data(all[i], 'fileinput')) {
                            usedOutside = true;
                            break;
                        }
                    }
                    if (!usedOutside) {
                        // remove() of jQuery: the handlers and the data of the dialog go with it
                        $(modal).remove();
                    }
                }
            }
            catch (e) {
            }
            return count;
        }

        public static AddEvent() {
            // Safety: never keep the pre-show guard across screen transitions.
            try {
                document.documentElement.classList.remove('exment-dtp-opening');
            }
            catch (e) {
            }
            CommonEvent.ToggleHelp();
            CommonEvent.addSelect2();
            CommonEvent.addShowModalEvent();
            CommonEvent.addFieldEvent();
            CommonEvent.setFormFilter($('[data-filter]'));
            CommonEvent.initGridRowLink();

            $.numberformat('[number_format]:not(".disableNumberFormat")');
        }

        /** Bind grid row navigation unless the table disables it. Already-bound rows are skipped. */
        private static initGridRowLink() {
            let gridrow_select_transition = $('#gridrow_select_transition').val() || "default";
            if (gridrow_select_transition !== 'none' &&
               (gridrow_select_transition !== 'default' || !$('#gridrow_select_disabled').val())) {
                CommonEvent.tableHoverLink();
            }
        }

        /** Bind manual lazy-relation load clicks once for the document. */
        private static bindLazyRelationLoad() {
            $(document).on('click', '.lazy-relation-load', {}, (ev: JQueryEventObject) => {
                CommonEvent.loadLazyRelation($(ev.target).closest('.lazy-relation-load'));
            });
        }

        /**
         * Block the "New" action of a relation block whose rows are not loaded yet. A capture listener runs before the
         * delegated add handler registered by the field script (which is re-registered on every hydration), so no row is created.
         */
        private static bindLazyRelationAddGuard() {
            if ((<any>window).__exmentLazyRelationAddGuardBound) {
                return;
            }

            (<any>window).__exmentLazyRelationAddGuardBound = true;
            document.addEventListener('click', (ev: MouseEvent) => {
                const target = <Element>ev.target;
                const add = target && target.closest ? target.closest('.add') : null;
                if (!add) {
                    return;
                }

                const $add = $(add);
                const $block = $add.closest('.has-many-table-div');
                if ($add.data('lazy-relation-add-locked') || $block.find('tbody[data-lazy-relation-url]').length > 0) {
                    ev.preventDefault();
                    ev.stopImmediatePropagation();
                }
            }, true);
        }

        /** Lock the add action of every block that still has a lazy placeholder. Unlocking happens only after a successful load. */
        private static lockPendingLazyRelationAdd($root = $(document)) {
            $root.find('.has-many-table-div').each(function() {
                const $block = $(this);
                if ($block.find('tbody[data-lazy-relation-url]').length === 0) {
                    return;
                }

                const $add = $block.find('.add');
                if ($add.length === 0 || $add.data('lazy-relation-add-locked')) {
                    return;
                }

                $add.data('lazy-relation-add-locked', true)
                    .data('lazy-relation-add-original-disabled', $add.hasClass('disabled'))
                    .data('lazy-relation-add-original-aria', $add.attr('aria-disabled'))
                    .addClass('disabled').attr('aria-disabled', 'true');
            });
        }

        /** Restore the add action to the state it had before it was locked. */
        private static unlockLazyRelationAdd($block) {
            const $add = $block.find('.add');
            if (!$add.data('lazy-relation-add-locked')) {
                return;
            }

            if (!$add.data('lazy-relation-add-original-disabled')) {
                $add.removeClass('disabled');
            }
            const originalAria = $add.data('lazy-relation-add-original-aria');
            if (typeof originalAria === 'undefined') {
                $add.removeAttr('aria-disabled');
            }
            else {
                $add.attr('aria-disabled', originalAria);
            }
            $add.removeData('lazy-relation-add-locked')
                .removeData('lazy-relation-add-original-disabled')
                .removeData('lazy-relation-add-original-aria');
        }

        /** Fetch one relation fragment, then allow the next queued relation to load. */
        private static async loadLazyRelation($button) {
            const $tbody = $button.closest('tbody[data-lazy-relation-url]');
            const $form = $tbody.closest('form');
            const $block = $tbody.closest('.has-many-table-div');
            const url = $tbody.data('lazy-relation-url');
            if (!hasValue(url) || $button.data('lazy-relation-loading')) {
                return;
            }

            $button.data('lazy-relation-loading', true).prop('disabled', true);
            try {
                const response = await $.get(url);
                CommonEvent.hydrateLazyRelation($tbody, response);
                CommonEvent.unlockLazyRelationAdd($block);
            }
            catch (_error) {
                $button.data('lazy-relation-loading', false).prop('disabled', false);
                toastr.error($('#exment_lazy_relation_load_failed').val());
            }
            finally {
                CommonEvent.syncLazyRelationSubmitState($form);
                $(document).trigger('exment:lazy-relation:complete');
            }
        }

        /** Replace a placeholder with its relation rows and initialize fragment scripts. */
        private static hydrateLazyRelation($tbody, response) {
            const $fragment = $('<div>').html(response.html);
            const $sourceTable = $fragment.find('table.has-many-table').first();
            const $targetTable = $tbody.closest('table.has-many-table');

            $targetTable.find('tbody').replaceWith($sourceTable.find('tbody'));
            $targetTable.closest('.has-many-table-div').find('template').replaceWith($fragment.find('template'));
            $.each(response.scripts || [], function(_index, script) {
                const formClasses = script.match(/\.form-[a-z0-9]+/g) || [];
                const $form = $targetTable.closest('form');
                $.each(formClasses, function(_classIndex, formClass) {
                    $form.addClass(formClass.substring(1));
                });
                $.globalEval(script);
            });
            CommonEvent.AddEvent();
        }

        /** Start the single sequential auto-loader after the browser becomes idle. */
        private static startLazyRelationAutoload() {
            if ((<any>window).__exmentLazyRelationAutoloadStarted) {
                return;
            }

            (<any>window).__exmentLazyRelationAutoloadStarted = true;
            const loadNext = () => {
                const $button = $('.lazy-relation-load').filter(function() {
                    return !$(this).data('lazy-relation-autoload-attempted');
                }).first();
                if ($button.length === 0) {
                    return;
                }
                $button.data('lazy-relation-autoload-attempted', true).trigger('click');
            };
            $(document).on('exment:lazy-relation:complete', loadNext);
            if ('requestIdleCallback' in window) {
                (<any>window).requestIdleCallback(loadNext, { timeout: 1000 });
            }
            else {
                setTimeout(loadNext, 500);
            }
        }

        /** Disable submits while relation inputs are absent, then restore their prior state. */
        private static syncLazyRelationSubmitState($forms = $('form')) {
            CommonEvent.lockPendingLazyRelationAdd();
            $forms.each(function() {
                const $form = $(this);
                const hasPendingLazyRelations = $form.find('tbody[data-lazy-relation-url]').length > 0;

                $form.find(':submit').each(function() {
                    const $submit = $(this);
                    const originalDisabled = $submit.data('lazy-relation-original-disabled');
                    if (hasPendingLazyRelations) {
                        if (typeof originalDisabled === 'undefined') {
                            $submit.data('lazy-relation-original-disabled', $submit.prop('disabled'));
                        }
                        $submit.prop('disabled', true);
                    }
                    else if (typeof originalDisabled !== 'undefined') {
                        $submit.prop('disabled', originalDisabled).removeData('lazy-relation-original-disabled');
                    }
                });
            });
        }

        /**
         * toggle right-top help link and color
         */
        public static ToggleHelp(){
            if(!hasValue($('#help_urls').val())){
                return;
            }

            const help_urls:string = String($('#help_urls').val());
            const helps = JSON.parse(help_urls);

            const pathname = trimAny(location.pathname, '/');
            // the button of the header and the item of the user menu (narrow screens)
            const $manual = $('#manual_link, #manual_link_menu');
            const manual_base_uri = $('#manual_base_uri').val();

            for(let i = 0; i < helps.length; i++){
                let help = helps[i];

                // if match first current uri and pathname, set help url
                let uri = trimAny(admin_base_path(help.uri), '/');
                let isMatch = false;
                if(!hasValue(uri)){
                    isMatch = (pathname == uri);
                }else if(trimAny(admin_base_path(''), '/') == uri){
                    isMatch = (pathname == uri);
                }else if(uri.indexOf('*') !== -1){
                    // "*" is one part of the path, as an id (ex. workflow/*/design, #2156)
                    const pattern = uri.split('/').map(function(part){
                        return part === '*' ? '[^/]+' : part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                    }).join('/');
                    isMatch = new RegExp('^' + pattern + '(/|$)').test(pathname);
                }else{
                    isMatch  = pathname.indexOf(uri) === 0;
                }
                // if has "query", match only when the url has the query string parameter(ex. qrcodesetting)
                if(isMatch && hasValue(help.query)){
                    isMatch = new URLSearchParams(location.search).has(help.query);
                }
                if(isMatch){
                    // set new url
                    // a full URL (the manual of a plugin) as it is, a page of the manual after its base
                    var help_url = /^https?:\/\//i.test(help.help_uri) ? help.help_uri : URLJoin(manual_base_uri, help.help_uri);
                    $manual.prop('href', help_url);
                    // chenge color
                    //$manual.children('i').addClass('help_personal');
                    return;
                }
            }

            // if not exists, default help
            $manual.prop('href', manual_base_uri);
            $manual.children('i').removeClass('help_personal');
        }
        
        /**
         * Add Help modal event
         */
        public static showHelpModalEvent(ev){
            let elem = $(ev.target).closest('[data-help-text]');
            swal(
                elem.data('help-title'),
                elem.data('help-text'),
                'info'
            );
        }
        
        /**
         * Copy Script event
         */
        public static copyScriptEvent(ev){
            let input = $(ev.target).closest('input');
            if(input.prop('type') == 'password'){
                return;
            }

            input.select();
            document.execCommand('copy');
            toastr.success($('#copy_toastr').val(), null, {timeOut:1000});
        }
        
        /**
         * 
         */
        public static CallbackExmentAjax(res, resolve = null) {
            // an answer that is not Exment's (a firewall or a proxy in front of the site refused
            // what was sent): the notice says so, not "no permission" or "an error"
            if(CommonEvent.isBlockedAnswer(res)){
                return;
            }

            if(hasValue(res.responseJSON)){
                res = res.responseJSON;
            }
            
            if (res.result === true || res.status === true) {
                // update value
                if(hasValue(res.updateValue)){
                    for(let key in res.updateValue){
                        let updatevalue = res.updateValue[key];
                        $('.' + key).val(updatevalue);
                    }
                }

                try {
                    if ($(".modal:visible").length > 0) {
                        $(".modal").off("hidden.bs.modal").on("hidden.bs.modal", function () {
                            // put your default event here
                            $(".modal").off("hidden.bs.modal");
                            CommonEvent.redirectCallback(res);
                        });
                    }
                    else {
                        CommonEvent.redirectCallback(res);
                    }
                } catch(e) {
                    // Guard: a synchronous exception thrown inside redirectCallback
                    // (e.g. NProgress failing to find its parent element on pages
                    // that do not include the standard #app wrapper) must not
                    // prevent resolve() from being called below, as that would
                    // leave a SweetAlert preConfirm promise permanently pending
                    // and the dialog stuck in "processing" state.
                    console.warn('[Exment] redirectCallback error (suppressed):', e);
                }

                // show toastr (toastrStay: until the user closes it)
                if (hasValue(res.toastr)) {
                    toastr.success(res.toastr, undefined, res.toastrStay ? { timeOut: 0, extendedTimeOut: 0, closeButton: true } : undefined);
                }
                else if(hasValue(res.swal)){
                    swal(res.swal, (hasValue(res.swaltext) ? res.swaltext : ''), 'success');
                }

                if(!hasValue(res.keepModal) || !res.keepModal){
                    $('.modal').modal('hide');
                }

                // response as file
                if(hasValue(res.fileBase64)){
                    const blob = b64toBlob(res.fileBase64, res.fileContentType);
                    const blobUrl = URL.createObjectURL(blob);
                    const a = document.createElement("a");
                    document.body.appendChild(a);
                    a.download = res.fileName;
                    a.href = blobUrl;
                    a.click();
                    a.remove();
                    setTimeout(() => {
                        URL.revokeObjectURL(blobUrl);
                    }, 1E4);
                }

                if(hasValue(resolve) && !hasValue(res.swal)){
                    resolve(res);
                }
            }
            else {
                // show toastr
                if (hasValue(res.toastr)) {
                    toastr.error(res.toastr);
                }
                // show swal
                else if(hasValue(res.swal)){
                    swal(res.swal, (hasValue(res.swaltext) ? res.swaltext : ''), 'error');
                }
                // if has message, show swal
                else if(hasValue(res.message)){
                    if(swal.isVisible()){
                        swal.close();
                    }

                    swal($('#exment_error_title').val(), res.message, 'error');
                }
                else {
                    Exment.CommonEvent.UndefinedError();
                    return;
                }

                // the answer may ask to draw the list again behind the message, because the row
                // it was about is stale (WorkflowTaskController::rowDelete())
                if (res.reload === true) {
                    $.pjax.reload('#pjax-container');
                }
            }
        }

        private static redirectCallback(res) {
            if(hasValue(res.reload) && res.reload === false){
                return;
            }

            if (hasValue(res.redirect)) {
                // whether other site redirect
                if(trimAny(res.redirect, '/').indexOf(trimAny(admin_url(''), '/')) === -1){
                    window.location.href = res.redirect;
                }
                else{
                    $.pjax({ container: '#pjax-container', url: res.redirect });
                }
            } 
            else if(res.logoutAsync){
                setTimeout(function(){
                    location.href = admin_url('auth/logout');
                }, 5000);
            }
            else {
                $.pjax.reload('#pjax-container');
            }
        }

        /**
         * Whether a failed ajax answer did not come from Exment (blocked_notice.js): then the notice
         * of the block is shown, and the caller shows nothing of its own.
         */
        public static isBlockedAnswer(xhr): boolean {
            const notice = (window as any).ExmentBlockedNotice;
            if(!hasValue(notice) || !hasValue(xhr) || typeof xhr.getResponseHeader !== 'function'){
                return false;
            }
            if(!notice.isBlockedXhr(xhr, true)){
                return false;
            }
            if(swal.isVisible()){
                swal.close();
            }
            // the handler of the page shows the notice with where it was sent; this one, when that
            // handler did not run (a call with global: false)
            setTimeout(function(){
                notice.fromXhr(xhr, null, null, true);
            }, 0);
            return true;
        }

        /**
         * Whether something that saves got no answer (the connection, a proxy that gave up waiting), or the site is
         * in maintenance: then the user is told that it may have been saved, or that nothing was (form_limit.js),
         * and the caller shows nothing of its own.
         */
        public static isUnanswered(xhr, textStatus, form = null): boolean {
            const tell = (window as any).exmentTellNoAnswer;
            if(typeof tell !== 'function' || !tell(xhr, textStatus, form)){
                return false;
            }
            if(swal.isVisible()){
                swal.close();
            }
            return true;
        }

        public static UndefinedError(){
            let undefined_error = $('#exment_undefined_error').val();
            if(!hasValue(undefined_error)){
                undefined_error = 'Undefined Error';
            }
            toastr.error(undefined_error);

            if(swal.isVisible()){
                swal.close();
            }
            return;
        }

        /**
         * Show Swal Event
         */
        public static ShowSwal(url: string, options?: any) {
            options = $.extend(
                {
                    title: 'Swal',
                    text: null,
                    html: null,
                    type: "warning",
                    input: null,
                    inputKey: null,
                    confirm: 'OK',
                    cancel: 'Cancel',
                    method: 'POST',
                    data: [],
                    redirect: null,
                    preConfirmValidate: null,
                    postEvent: null,
                    showCancelButton: true,
                    confirmCallback: null,
                    htmlTitle: false,
                },
                options
            );

            let data = $.extend(
                {
                    _pjax: true,
                    _token: LA.token,
                }, options.data
            );

            if(options.method.toLowerCase() == 'delete'){
                data._method = 'delete';
                options.method = 'POST';
            }

            // Escape title
            if(!options.htmlTitle){
                options.title = $( '<span/>' ).text( options.title ).html();
            }

            let swalOptions:any = {
                title: options.title,
                type: options.type,
                showCancelButton: options.showCancelButton,
                confirmButtonColor: "#DD6B55",
                confirmButtonText: options.confirm,
                showLoaderOnConfirm: true,
                allowOutsideClick: false,
                cancelButtonText: options.cancel,
                preConfirm: function (input) {
                    if(!hasValue(url)){
                        return;
                    }

                    $('.swal2-cancel').hide();
                    
                    if(hasValue(options.preConfirmValidate)){
                        var result = options.preConfirmValidate(input);
                        if(result !== true){
                            return result;
                        }
                    }
                    
                    if(hasValue(options.inputKey)){
                        data[options.inputKey] = input;
                    }

                    if(hasValue(options.postEvent)){
                        return options.postEvent(data);
                    }

                    return new Promise(function (resolve) {
                        $.ajax({
                            type: options.method,
                            url: url,
                            //container: "#pjax-container",
                            data: data,
                            success: function (repsonse) {
                                if (hasValue(options.reload)) {
                                    repsonse.reload = options.reload;
                                }
                                if(hasValue(options.redirect)){
                                    repsonse.redirect = options.redirect;
                                }
                                Exment.CommonEvent.CallbackExmentAjax(repsonse, resolve);
                                //resolve(repsonse);
                            },
                            error: function (repsonse, textStatus) {
                                // copied, or done by a button: maybe without an answer
                                if (String(options.method).toUpperCase() === 'POST' && data._method !== 'delete' && CommonEvent.isUnanswered(repsonse, textStatus)) {
                                    return;
                                }
                                Exment.CommonEvent.CallbackExmentAjax(repsonse);
                            }
                        });
                    });
                }
            };
            if(hasValue(options.input)){ swalOptions.input = options.input; }
            if(hasValue(options.text)){ swalOptions.text = options.text; }
            if(hasValue(options.html)){ swalOptions.html = options.html; }

            swal(swalOptions)
                .then(function(result) {
                    if(hasValue(options.confirmCallback)){
                        options.confirmCallback(result);
                        return;
                    }
                    var data = result.value;
                    if (typeof data === 'object' && hasValue(data.message)) {
                        let message = data.message;
                        let swaltext = hasValue(data.swaltext) ? data.swaltext : '';
                        let swalresult = (data.status === true || data.result === true) ? 'success' : 'error';
                        
                        swal(message, swaltext, swalresult);
                    } else if (typeof data === 'string') {
                        swal(data, '', 'error');
                    }
                });
        }

        public static addShowModalEvent(){
            $('[data-add-swal]').not('.added-swal').each(function (index, elem: Element) {
                $(elem).on('click', function (ev){
                    let $target = $(ev.target).closest('[data-add-swal]');
                    const keys = [
                        'title',
                        'text',
                        'html',
                        'type',
                        'input',
                        'confirm',
                        'cancel',
                        'method',
                        'data',
                        'redirect',
                        'preConfirmValidate'
                    ];
                        
                    let options = [];
                    for(let i = 0; i < keys.length; i++){
                        let value = $target.data('add-swal-' + keys[i]);
                        if(!hasValue(value)){
                            continue;
                        }

                        options[keys[i]] = value;
                    }

                    CommonEvent.ShowSwal($target.data('add-swal'), options);
                });
            }).addClass('added-swal');
        } 

        /**
         * if click grid row, move page
         */
        public static tableHoverLink() {
            // On a cell wired to the inline editor the first click has to
            // wait out the double-click window before it is allowed to
            // navigate - see the note further down. One timer for the whole
            // table: the next click on any row cancels whatever is pending.
            let rowClickTimer: any = null;
            // Was an inline editor open when the mouse went down? While one
            // is, the grid behaves like a form: a click on a row means "I am
            // done with this cell", not "open this row". The answer is
            // latched on mousedown because that is the last moment the editor
            // is still marked - losing focus closes it about 80ms later, so a
            // click held longer than that would find nothing left to test.
            let inlineEditWasOpen = false;
            $('table').find('[data-id],.rowclick').closest('tr').not('.tableHoverLinkEvent').on('click', function (ev: JQueryEventObject) {
                if (rowClickTimer) {
                    clearTimeout(rowClickTimer);
                    rowClickTimer = null;
                }

                // Excel-like keyboard mode (the toolbar switch, grid_tools.js):
                // there a click selects a cell and does not leave the page.
                // The row is opened by a double click on a cell that cannot
                // be edited - on an editable one that gesture edits.
                if ($(ev.target).closest('table.exm-kbd-on').length > 0) {
                    let kbdClicks = (ev as any).detail || (ev.originalEvent ? (ev.originalEvent as any).detail : 0) || 1;
                    if (kbdClicks < 2 || $(ev.target).closest('td.exm-editable').length > 0) {
                        return;
                    }
                }
                // The click that puts the editor away is spent doing exactly
                // that. The editor commits itself on blur, and navigating now
                // would leave the page while that save is still in flight.
                if (inlineEditWasOpen || $('td.exm-editing,td.exm-saving').length > 0) {
                    inlineEditWasOpen = false;
                    return;
                }
                // if e.target closest"a" is length > 0, return
                if ($(ev.target).closest('a,.rowclick').length > 0) {
                    return;
                }
                // the batch checkbox is a control, not a link to the row:
                // ticking it must not navigate away, otherwise selecting
                // rows for a batch action is impossible
                if ($(ev.target).closest('.grid-row-checkbox,.column-__row_selector__').length > 0) {
                    return;
                }
                // the pen icon and an editor that is already open are
                // controls in their own right - clicking either of them is
                // never a request to leave the page
                if ($(ev.target).closest('.exm-edit-pen,td.exm-editing').length > 0) {
                    return;
                }
                // the "show" button of an encrypted value (ISS00148) shows it in the list
                if ($(ev.target).closest('.exm-encrypted-reveal').length > 0) {
                    return;
                }
                if ($(ev.target).closest('.popover').length > 0) {
                    return;
                }

                let openRow = function () {
                    let editFlg = $('#gridrow_select_edit').val();
                    let tableOpt = $('#gridrow_select_transition').val();
                    let linkElem = $(ev.target).closest('tr').find('.rowclick');
                    if (tableOpt == 'edit') {
                        editFlg = 1;
                    } else if (tableOpt == 'show') {
                        editFlg = 0;
                    }
                    if (editFlg) {
                        if (!hasValue(linkElem)) {
                            linkElem = $(ev.target).closest('tr').find('.fa-edit');
                        }
                        if (!hasValue(linkElem)) {
                            linkElem = $(ev.target).closest('tr').find('.fa-eye');
                        }
                    } else {
                        if (!hasValue(linkElem)) {
                            linkElem = $(ev.target).closest('tr').find('.fa-eye');
                        }
                        if (!hasValue(linkElem)) {
                            linkElem = $(ev.target).closest('tr').find('.fa-edit');
                        }
                    }

                    if (!hasValue(linkElem)) {
                        linkElem = $(ev.target).closest('tr').find('.fa-external-link');
                    }
                    if (!hasValue(linkElem)) {
                        return;
                    }
                    linkElem.closest('a,.rowclick').trigger('click');
                };

                // An editable cell carries two gestures on the same spot:
                // one click opens the row, like everywhere else in the grid,
                // two clicks open the inline editor. The browser cannot know
                // which is coming when the first click fires, so here the
                // navigation is held back for the length of the double-click
                // window; the second click arrives with detail == 2 and has
                // already cancelled the timer at the top of this handler.
                if ($(ev.target).closest('td.exm-editable').length > 0) {
                    const clicks = (ev as any).detail || (ev.originalEvent ? (ev.originalEvent as any).detail : 0) || 1;
                    if (clicks > 1) {
                        return;
                    }
                    rowClickTimer = setTimeout(function () {
                        // A slower second click is still a dblclick for the browser (up to the double
                        // click time of the OS): the inline editor (grid_tools.js) does not open on a
                        // row that is already being opened (#2167).
                        (<any>window).__exmRowOpenedAt = Date.now();
                        openRow();
                    }, 250);
                    return;
                }
                openRow();
            }).on('mousedown', function () {
                inlineEditWasOpen = $('td.exm-editing,td.exm-saving').length > 0;
            }).addClass('tableHoverLinkEvent');

            $('.janCodeRow').on('click', function (ev) {
                let janCodeId = $(ev.target).closest('tr').attr('jan-code-id');
                let id = $(ev.target).closest('tr').attr('id');
                window.location.href = admin_url("/assign-jan-code/?table_id=") + id + "&jan_code_id=" + janCodeId;
            });
        }

        /**
         * Whether the element is in a child table row that is being copied (hasmany-copy.js, #3043).
         * The copy puts the values of the row into the new row and fires 'change' on them, so that
         * select2, switches and calculations follow; the form linkage (changedata, linkage) is not run
         * then, or it would overwrite or clear the copied values. Later edits run it as usual.
         */
        public static isRowCopying($elem: JQuery<any>): boolean {
            return !!$elem && $elem.closest('[data-exment-row-copying]').length > 0;
        }

        /**
         * Set changedata event
         */
        public static setChangedataEvent(datalist) {
            // loop "data-changedata" targets   
            for (let key in datalist) {
                let data = datalist[key];

                // set change event
                let $targetBox = CommonEvent.getBlockElement(key.split('/')[0]);
                let column_name = key.split('/')[1];
                $targetBox.on('change', CommonEvent.getClassKey(column_name), { data: data }, async (ev) => {
                    if (CommonEvent.isRowCopying($(ev.target))) {
                        return;
                    }
                    CalcEvent.resetLoopConnt();
                    await CommonEvent.changeModelData($(ev.target), ev.data.data);
                });

                // if hasvalue to_block, add event when click add button
                for (let table_name in data) {
                    let target_table_data = data[table_name];
                    if (!hasValue(target_table_data)) {
                        continue;
                    }

                    for (let i = 0; i < target_table_data.length; i++) {
                        let d = target_table_data[i];
                        if (!hasValue(d.to_block)) {
                            continue;
                        }
                        $(d.to_block).on('click', '.add', { key: key, data: target_table_data, index: i, table_name: table_name }, async (ev) => {
                            // a row added to copy another row gets the values of that row
                            if (CommonEvent.isRowCopying($(ev.target))) {
                                return;
                            }
                            // get target
                            let $target = CommonEvent.getParentRow($(ev.target)).find(CommonEvent.getClassKey(ev.data.key));
                            let data = ev.data.data;
                            // set to_lastindex matched index
                            for (let i = 0; i < data.length; i++) {
                                if (i != ev.data.index) { continue; }
                                data[i]['to_lastindex'] = true;
                            }
                            // create rensou array.
                            let modelArray = {};
                            modelArray[ev.data.table_name] = data;
                            await CommonEvent.changeModelData($target, modelArray);
                        });
                    }
                }
            }
        }

        /**
        * get model and change value
        */
        private static async changeModelData($target: JQuery<Element>, data: any = null) {
            var $d = $.Deferred();
            // get parent element from the form field.
            var $parent = CommonEvent.getParentRow($target);

            // if has data, get from data object
            if (hasValue(data)) {
                for (var table_name in data) {
                    var target_table_data = data[table_name];
                    if (!hasValue(target_table_data)) {
                        continue;
                    }
                    // get selected model
                    // get value.
                    var value = $target.val();
                    if (!hasValue(value)) {
                        await CommonEvent.setModelItem(null, $parent, $target, target_table_data);
                        continue;
                    }

                    const webapi = WebApi.make();
                    webapi.findValue(table_name, value, {
                        data: target_table_data,
                    })
                    .done(async function (modeldata, context) {
                        await CommonEvent.setModelItem(modeldata, $parent, $target, context.data);
                        $d.resolve();
                    })
                    .fail(function (errordata) {
                        console.log(errordata);
                        $d.reject();
                    });
                }
            }

            // getItem
            var changedata_data = $target.data('changedata');
            if (hasValue(changedata_data)) {
                var getitem = changedata_data.getitem;
                if (hasValue(getitem)) {
                    var send_data = {};
                    send_data['value'] = $target.val();
                    // get data-key
                    for (var index in getitem.key) {
                        var key = getitem.key[index];
                        var $elem = $parent.find(CommonEvent.getClassKey(key));
                        if ($elem.length == 0) {
                            continue;
                        }
                        send_data[key] = $elem.val();
                    }

                    // send ajax. The token in the header is for this request only: set for all of them
                    // ($.ajaxSetup), it also let a form through that arrived without its token
                    const once = ({
                        headers: {
                            'X-CSRF-TOKEN': $('[name="_token"]').val() as string
                        }
                    });
                    const request = $.ajax({
                        url: getitem.uri,
                        type: 'POST',
                        data: send_data,
                        headers: once.headers,
                        context: {
                            target: $target,
                            parent: $parent,
                        }
                    })
                        .done(function (data) {
                            CommonEvent.setModelItemKey(this.target, this.parent, data);
                            $d.resolve();
                        })
                        .fail(function (data) {
                            console.log(data);
                            $d.reject();
                        });
                    WebApi.track(request);
                }
            }

            return $d.promise();
        }

        /**
         * set getmodel or getitem data to form
         */
        private static async setModelItem(modeldata: any, $changedata_target: JQuery<Element>, $elem: JQuery<Element>, options: Array<any>) {
            // loop for options
            for (let i = 0; i < options.length; i++) {
                let option = options[i];
                // if has changedata_to_block, get $elem using changedata_to_block
                if (hasValue(option.to_block)) {
                    $changedata_target = $(option.to_block);
                    // if has to_lastindex, get last children item
                    if (hasValue(option.to_lastindex)) {
                        $changedata_target = $changedata_target.find(option.to_block_form).last();
                    }
                }
                // get element
                let $elem = $changedata_target.find(CommonEvent.getClassKey(option.to));
                if (!hasValue(modeldata)) {
                    await CommonEvent.setValue($elem, null);
                } else {
                    // get element value from model
                    let from = modeldata['value'][option.from];
                    await CommonEvent.setValue($elem, from);
                }

                // view filter execute
                CommonEvent.setFormFilter($elem);

                // add $elem to option
                option['elem'] = $elem;
            }
        }

        /**
         * set getmodel or getitem data to form
         */
        private static setModelItemKey($target: JQuery, $parent: JQuery, data: any) {
            // Loop with acquired element
            for (var key in data) {
                //remove id, created_at, updated_at
                if ($.inArray(key, ['id', 'created_at', 'updated_at']) != -1) {
                    continue;
                }
                var $elem = $parent.find('.' + key);
                if ($elem.length == 0) {
                    continue;
                }

                for (var i = 0; i < $elem.length; i++) {
                    var $e = $elem.eq(i);
                    // 選択した要素そのものであればcontinue
                    if ($e.data('getitem')) {
                        continue;
                    }
                    CommonEvent.setValue($e, data[key]);
                    
                    // if target-item is "iconpicker-input", set icon
                    if ($e.hasClass('icon')) {
                        $e.data('iconpicker').update(data['icon']);
                    }
                }
            }
            CommonEvent.setFormFilter($target);
        }

        /**
         * Set RelatedLinkage event
         */
        public static setRelatedLinkageEvent(datalist) {
            // set relatedLinkageList for after flow.
            CommonEvent.relatedLinkageList = [];
            // loop "related Linkage" targets   
            for (var key in datalist) {
                var data = datalist[key];

                // set data to element
                // cannot use because cannot fire new row
                //$(CommonEvent.getClassKey(key)).data('calc_data', data);
                // set relatedLinkageList array. key is getClassKey. data is data
                CommonEvent.relatedLinkageList.push({ "key": key, "classKey": CommonEvent.getClassKey(key), "data": data });

                // set linkage event
                GetBox.make().getBox().on('change', CommonEvent.getClassKey(key), { data: data, key: key }, CommonEvent.setRelatedLinkageChangeEvent);
            }
        }

        /**
         * call select2 items using linkage
         */
        private static setRelatedLinkageChangeEvent = (ev: JQueryEventObject) => {
            var $base = $(ev.target).closest(CommonEvent.getClassKey(ev.data.key));
            if (!hasValue($base)) {
                return;
            }
            var $parent = CommonEvent.getParentRow($base);
            var linkages = ev.data.data;
            if (!hasValue(linkages)) {
                return;
            }
            // While a row is copied, its select keeps the value copied into it, and gets the choices
            // of the copied value of $base, without running another linkage (#3043).
            var copying = CommonEvent.isRowCopying($base);

            // execute linkage event
            for (var key in linkages) {
                // set param from PHP
                var link = linkages[key];
                var uri = link.uri;
                var expand = link.expand;
                var $target = $parent.find(CommonEvent.getClassKey(link.to)).filter('select');

                // if has 'widgetmodal_expand' on button, append linkage_value_id
                CommonEvent.setLinkgaeExpandToSearchButton(expand, $target, $base.val());

                // if target has 'data-add-select2-ajax'(Call as ajax), set data to $target, and not call linkage
                if(hasValue($target.data('add-select2-ajax'))){
                    let select2_expand = $target.data('add-select2-expand');
                    if(!hasValue(select2_expand)){
                        select2_expand = {};
                    }

                    select2_expand['linkage_value_id'] = $base.val();
                    $target.data('add-select2-expand', select2_expand);
                    if (!copying) {
                        $target.val(null).trigger("change");
                    }
                    continue;
                }
                WebApi.make().linkage($target, uri, $base.val(), expand, undefined, copying);
            }
        }

        /**
         * call select2 items using linkage
         */
        private static setLinkageEvent = (ev: JQueryEventObject) => {
            let $base = $(ev.target).closest('[data-linkage]');
            if (!hasValue($base)) {
                return;
            }
            // while a row is copied, the targets keep the copied values (#3043)
            let copying = CommonEvent.isRowCopying($base);
            let $parent = CommonEvent.getParentRow($base);
            let linkages = $base.data('linkage');
            if (!hasValue(linkages)) {
                return;
            }

            // get expand data
            let expand = $base.data('linkage-expand');
            if(!hasValue(expand)){
                expand = {};
            }

            // get input data
            let getdata = $base.data('linkage-getdata');
            if(hasValue(getdata)){
                // execute linkage event
                for (let i = 0;  i < getdata.length; i++) {
                    let g = getdata[i];
                    let $getdata = $parent;
                    if(hasValue(g.parent)){
                        $getdata = CommonEvent.getParentRow($parent);
                    }

                    let key = g.key;
                    let $target = $getdata.find(CommonEvent.getClassKey(key));
                    expand[key] = $target.val();
                }
            }
            
            let linkage_text = $base.data('linkage-text');
            // execute linkage event
            for (var key in linkages) {
                var link = linkages[key];
                var url = link;
                // if link is object and has 'text', set linkage_text
                if(link instanceof Object){
                    url = link.url;
                    linkage_text = link.text;
                }
                var $target = $parent.find(CommonEvent.getClassKey(key));
                WebApi.make().linkage($target, url, $base.val(), expand, linkage_text, copying);
            }
        }

        /**
         * Set linkage expand info for modal search
         * @param expand 
         * @param $target 
         */
        private static setLinkgaeExpandToSearchButton(expand, $target, linkage_value_id){
            let $button = $target.parent().find('[data-widgetmodal_url]');
            if(!hasValue($button)){
                return;
            }

            let buttonExpand = $button.data('widgetmodal_expand');
            if(!hasValue(buttonExpand)){
                buttonExpand = {};
            }
            expand['linkage_value_id'] = linkage_value_id;
            buttonExpand['linkage'] = expand;
            $button.data('widgetmodal_expand', buttonExpand);
        }

        /**
         * Switch display / non-display according to the target input value
         * @param $target
         */
        public static setFormFilter = ($target: JQuery<Element>) => {
            $target = CommonEvent.getParentRow($target).find('[data-filter]');
            for (let tIndex = 0; tIndex < $target.length; tIndex++) {
                let $t = $target.eq(tIndex);
                // Get parent element of that input
                let $parent = CommonEvent.getParentRow($t);
                // Get parent element with row
                let $eParent = $t.parents('.form-group');

                // Get search target key and value
                try {
                    let array = $t.data('filter');
                    // if not array, convert array
                    if (!Array.isArray(array)) {
                        array = [array];
                    }
                    
                    // check isshow, isReadOnly, isRequired(default is null:not toggle)
                    let isShow = true;
                    let isReadOnly = false;
                    let isRequired = null;


                    for (let index = 0; index < array.length; index++) {
                        let a = array[index];
                        // Get value of class with that key
                        // if has parent value
                        let parentCount = a.parent ? a.parent : 0;
                        if (parentCount > 0) {
                            let $calcParent = $parent;
                            for (let i = 0; i < parentCount; i++) {
                                $calcParent = CommonEvent.getParentRow($calcParent);
                            }
                            var filterVal = CommonEvent.getFilterVal($calcParent, a);
                        } else {
                            var filterVal = CommonEvent.getFilterVal($parent, a);
                        }

                        if (isShow) {
                            // check whether null
                            if (a.hasValue) {
                                if (!hasValue(filterVal)) {
                                    isShow = false;
                                }
                            }
                            
                            // when value is null and not set "nullValue", isSnow = false
                            if (filterVal == null && !a.nullValue) {
                                isShow = false;
                            } else if (filterVal != null && a.nullValue) {
                                isShow = false;
                            }

                            if (a.value) {
                                if(!CommonEvent.findValue(filterVal, a.value)){
                                    isShow = false;
                                }
                            }
                            
                            if (a.notValue) {
                                if(!hasValue(filterVal) || CommonEvent.findValue(filterVal, a.notValue)){
                                    isShow = false;
                                }
                            }
                        }

                        // change readonly attribute
                        if (!isReadOnly && a.readonlyValue) {
                            if(CommonEvent.findValue(filterVal, a.readonlyValue)){
                                isReadOnly = true;
                            }
                        }

                        // change isrequired
                        if(isRequired === null && a.requiredValue){
                            isRequired = CommonEvent.findValue(filterVal, a.requiredValue);
                        }
                    }
                    if (isShow) {
                        $eParent.show();
                        if ($t.parents().hasClass('bootstrap-switch')) {
                            $t.bootstrapSwitch('disabled', false);
                        } else {
                            $t.prop('disabled', false);
                        }
                        // disabled false
                    } else {
                        $eParent.hide();
                        $t.prop('disabled', true);
                        ///// remove value
                        // comment out because remove default value
                        //$t.val('');
                    }

                    // if selectbox, disabled
                    const propName = $t.prop('type') == 'select-one' || $t.prop('tagName').toLowerCase() == 'select'
                        ? 'disabled' : 'readonly';
                    if (isReadOnly) {
                        $t.prop(propName, true);
                    } else {
                        if (propName != 'disabled' || isShow){
                            $t.prop(propName, false);
                        }
                    }

                    // toggle required
                    if (isRequired !== null) {
                        $t.prop('required', isRequired);

                        // find label
                        let $label = $eParent.find('label');
                        if(isRequired){
                            $label.addClass('asterisk');
                        }
                        else{
                            $label.removeClass('asterisk');
                        }
                    }
                } catch (e) {

                }
            }
        }


        /**
         * find table data
         * @param table_name 
         * @param value 
         * @param context 
         * 
         * @deprecated Please use webapi model
         */
        public static findModel(table_name, value, context = null) {
            return WebApi.make().findValue(table_name, value, context);
        }
        
        /**
         * set value. check number format, column type, etc...
         * @param $target 
         */
        public static setValue($target, value) {
            if (!hasValue($target)) { return; }
            let column_type = $target.data('column_type');

            // if has data-disable-setvalue, return (For use view only)
            if(pBool($target.data('disable-setvalue'))){
                return;
            }
            // if 'image' or 'file', cannot setValue, continue
            if ($.inArray(column_type, ['file', 'image']) != -1) {
                return;
            }

            let isNumber = $.inArray(column_type, ['integer', 'decimal', 'currency']) != -1;
            // if number, remove comma
            if (isNumber) {
                value = rmcomma(value);
            }

            // if integer, floor value
            if (column_type == 'integer') {
                if(hasValue(value)){
                    let bn = new BigNumber(value);
                    value = bn.integerValue().toPrecision();
                }
            }

            // if 'decimal' or 'currency', floor 
            if ($.inArray(column_type, ['decimal', 'currency']) != -1 && hasValue($target.attr('decimal_digit'))) {
                if(hasValue(value)){
                    let bn = new BigNumber(value);
                    value = bn.decimalPlaces(pInt($target.attr('decimal_digit'))).toPrecision();
                }
            }

            // switch bootstrapSwitch
            if ($.inArray(column_type, ['boolean', 'yesno']) != -1) {
                let $bootstrapSwitch = $target.filter('[type="checkbox"]');
                $bootstrapSwitch.bootstrapSwitch('toggleReadonly').bootstrapSwitch('state', $bootstrapSwitch.data('onvalue') == value).bootstrapSwitch('toggleReadonly');
            }
            
            // if select2 and has 'data-add-select2-ajax-webapi', call api, and select2 options
            if ($target.filter('[data-add-select2-ajax-webapi]').length > 0) {
                let uri = URLJoin($target.data('add-select2-ajax-webapi'), value);
                WebApi.make().select2Option(uri, $target);
            }
            
            // set value and trigger next
            let isChange = !isMatchString(value, $target.val());
            
            // If editor, call tinymce event
            if (column_type == 'editor') {
                let t = tinyMCE.get($target.attr('id'));
                if(hasValue(t)){
                    t.setContent(hasValue(value) ? value : '');
                }
            }
            // default 
            else {
                $target.val(value);
            }

            if(isChange){
                $target.trigger('change');
            }
        }

        /**
         * add select2
         */
        public static addSelect2() {
            CommonEvent.quietSelect2WheelSetup();
            $('[data-add-select2]').not('.added-select2').each(function (index, elem: Element) {
                let $elem = $(elem);
                let allowClear = hasValue($elem.data('add-select2-allow-clear')) ? $elem.data('add-select2-allow-clear') : true;
                let options = {
                    "allowClear": allowClear, 
                    "placeholder": $elem.data('add-select2'), 
                    width: '100%',
                    dropdownParent: pBool($elem.data('add-select2-as-modal')) ? $("#modal-showmodal .modal-dialog") : null,
                };
                if (hasValue($elem.data('add-select2-ajax'))) {
                    // get ue
                    options['ajax'] = WebApi.make().getSelect2AjaxOption($elem);
                    // Ajax results and the selected value are server-provided record labels. Escape them
                    // for html so a label like "<img onerror=...>" cannot run when select2 renders it.
                    options['escapeMarkup'] = function (markup) {
                        return $('<div/>').text(markup == null ? '' : markup).html();
                    };
                    options['minimumInputLength'] = 1;
                }
                $(elem).select2(options);
            }).addClass('added-select2');
        }

        /**
         * Making many select2 fields at once (a child table of many rows) worked the styles of the whole page out again
         * once per field. select2.full (4.0.13) carries jquery-mousewheel, and select2 binds 'mousewheel' on the list of
         * each field while it is made. The setup of that event (jquery-mousewheel, special.setup) asks at once for
         *   - the line height: the font size of the offset parent of the list. The list is not in the document yet, so
         *     that is <html>, and $('html').css('fontSize') makes the browser work out the styles of the page, which the
         *     select2 box put into the page a moment before has just made stale;
         *   - the page height: $(list).height(), of a list that is not in the document: 0.
         * Here the two questions of jquery-mousewheel are answered without the browser for an element that is not in the
         * document: the line height is asked once and kept until the running script ends (every list gets the same
         * number as before), the page height is 0 as before. For an element in the document nothing changes. The two
         * numbers are only used for a wheel event that counts in lines or pages; the select2 box and its list are
         * the same. The files of select2 are not changed. Safe to call again; does nothing without jquery-mousewheel.
         * @returns true when the setup was changed by this call
         */
        public static quietSelect2WheelSetup(): boolean {
            let special: any = null;
            try {
                const jq: any = $;
                special = jq && jq.event && jq.event.special ? jq.event.special.mousewheel : null;
            }
            catch (e) {
                return false;
            }
            if (!special || special.exmentQuietSetup
                || typeof special.getLineHeight !== 'function' || typeof special.getPageHeight !== 'function') {
                return false;
            }
            const getLineHeight = special.getLineHeight;
            const getPageHeight = special.getPageHeight;
            let kept: number | null = null;

            special.getLineHeight = function (elem: any) {
                if (!CommonEvent.isOutOfDocument(elem)) {
                    return getLineHeight.call(this, elem);
                }
                if (kept !== null) {
                    return kept;
                }
                const lineHeight = getLineHeight.call(this, elem);
                // keep it only when it is the font size of <html> (not a number of this element), and only
                // until the running script ends
                let root: number = NaN;
                try {
                    root = parseInt($(document.documentElement).css('fontSize'), 10);
                }
                catch (e) {
                }
                if (root && root === lineHeight) {
                    kept = lineHeight;
                    const forget = () => { kept = null; };
                    if (typeof Promise === 'function') {
                        Promise.resolve().then(forget);
                    }
                    else {
                        setTimeout(forget, 0);
                    }
                }
                return lineHeight;
            };
            special.getPageHeight = function (elem: any) {
                // not in the document and no style of its own: jQuery answers 0
                if (CommonEvent.isOutOfDocument(elem) && !elem.getAttribute('style')) {
                    return 0;
                }
                return getPageHeight.call(this, elem);
            };
            special.exmentQuietSetup = true;
            return true;
        }

        /**
         * Whether the element is surely not in a document (false when the browser cannot tell).
         */
        private static isOutOfDocument(elem: any): boolean {
            return !!elem && elem.nodeType === 1 && elem.isConnected === false && typeof elem.getAttribute === 'function';
        }

        /**
         * Making many file fields at once (a child table of many rows) worked the styles of the whole page out again
         * once per field. bootstrap-fileinput (5.5.4) tests the browser each time a field is made (FileInput._init ->
         * $h.canOrientImage): it puts an <img style="width:1px;height:1px"> after the file input, asks
         * $img.css('image-orientation') and removes the image. The image is in the document, and the box of the field
         * made a moment before has just made the styles of the page stale, so the question makes the browser work them
         * out. fileinput only looks whether the answer is empty (does the browser know "image-orientation"), which is
         * the same for every field.
         * Here jQuery gets a hook for that one question ($.cssHooks.imageOrientation, the documented way to answer a
         * css() question): for such a test image (see isFileInputProbe) the browser is asked once and the answer is
         * kept until the running script ends; every other element is asked as before (the hook answers nothing, and
         * jQuery reads the computed style itself). Setting image-orientation is not touched. The files of
         * bootstrap-fileinput are not changed. Safe to call again.
         * @returns true when the hook was put in by this call
         */
        public static quietFileInputProbe(): boolean {
            let jq: any = null;
            try {
                jq = $;
            }
            catch (e) {
                return false;
            }
            if (!jq || !jq.cssHooks || typeof jq.css !== 'function' || jq.cssHooks.imageOrientation) {
                return false;
            }
            let kept: string | null = null;
            let asking = false;
            jq.cssHooks.imageOrientation = {
                exmentQuietProbe: true,
                get: function (elem: any, computed: any) {
                    // undefined: jQuery reads the computed style itself, as without the hook
                    if (asking || !computed || !CommonEvent.isFileInputProbe(elem)) {
                        return undefined;
                    }
                    if (kept !== null) {
                        return kept;
                    }
                    let value: any;
                    asking = true;
                    try {
                        value = jq.css(elem, 'image-orientation');
                    }
                    finally {
                        asking = false;
                    }
                    // keep only a real answer, and only until the running script ends
                    if (typeof value === 'string' && value !== '') {
                        kept = value;
                        const forget = () => { kept = null; };
                        if (typeof Promise === 'function') {
                            Promise.resolve().then(forget);
                        }
                        else {
                            setTimeout(forget, 0);
                        }
                    }
                    return value;
                }
            };
            return true;
        }

        /**
         * Whether the element is the test image of bootstrap-fileinput ($h.canOrientImage): an <img> in the document
         * with nothing but style="width: 1px; height: 1px", right after a file input.
         */
        private static isFileInputProbe(elem: any): boolean {
            try {
                if (!elem || elem.nodeName !== 'IMG' || elem.isConnected !== true || !elem.attributes || elem.attributes.length !== 1) {
                    return false;
                }
                const style = elem.style;
                if (!style || style.length !== 2 || style.width !== '1px' || style.height !== '1px') {
                    return false;
                }
                const input = elem.previousElementSibling;
                return !!input && input.nodeName === 'INPUT' && input.type === 'file';
            }
            catch (e) {
                return false;
            }
        }

        /**
         * @param block_name block name
         */
        public static getBlockElement(block_name) : JQuery<HTMLElement>{
            const box = GetBox.make();
            if(!hasValue(block_name) || block_name == 'default'){
                return CommonEvent.getDefaultBox();
            }
            if(block_name == 'parent_id'){
                return box.getBox().find('.parent_id').closest('.form-group');
            }

            // if 1:n, return children.
            return box.getBox().find('.hasmanyblock-' + block_name);
        }


        public static getDefaultBox() : JQuery<HTMLElement>{
            return GetBox.make().getBox().children('.fields-group').children('.embed-value');
        }

        
        /**
         * Whether the element is a genuine Exment date-picker input.
         *
         * The "X days before/after" view-condition value field is a Number input, but it
         * still inherits data-column_type="date" from its (date-type) column. So matching
         * on input[data-column_type="date"] alone wrongly catches that Number field and
         * turns it into a date picker. A real date field is marked with data-add-date, or
         * is rendered by laravel-admin with a calendar icon (.fa-calendar) in its input-group;
         * the Number field has neither (it has bootstrapNumber up/down buttons instead).
         */
        private static isExmentDatePickerInput($el: any): boolean {
            if (!$el || !$el.length) {
                return false;
            }
            if ($el.is('[data-add-date]') || $el.find('[data-add-date]').length > 0) {
                return true;
            }
            return $el.closest('.input-group').find('.fa-calendar').length > 0;
        }
        /**
         * Datepicker helpers used by addFieldEvent().
         * Exment date inputs are matched by DATE_INPUT_SELECTOR; isExmentDatePickerInput() then excludes
         * inputs that only inherit data-column_type="date" (the "X days" Number filter field).
         */
        private static get DATE_INPUT_SELECTOR(): string {
            return '[data-add-date], input[data-column_type="date"]';
        }
        private static get DATE_PICKER_ICONS(): any {
            return {
                time: 'fa fa-clock-o',
                date: 'fa fa-calendar',
                up: 'fa fa-chevron-up',
                down: 'fa fa-chevron-down',
                previous: 'fa fa-chevron-left',
                next: 'fa fa-chevron-right',
                today: 'fa fa-calendar-check-o',
                clear: 'fa fa-trash',
                close: 'fa fa-times'
            };
        }
        /**
         * Whether the iCheck plugin is loaded. admin-core 2.0 drops it; then checkboxes stay native.
         */
        public static hasICheck(): boolean {
            return !!($ as any).fn && typeof ($ as any).fn.iCheck === 'function';
        }
        /**
         * Element the datetimepicker is bound to: the .input-group.date wrapper when present, else the element itself.
         */
        private static datePickerTarget($el: JQuery): JQuery {
            var $wrapper = $el.closest('.input-group.date');
            return $wrapper.length ? $wrapper : $el;
        }
        /**
         * Find an existing DateTimePicker instance on the element, its input-group, or the input inside.
         */
        private static findDatePicker($el: JQuery): any {
            if (!$el || !$el.length) {
                return null;
            }
            var $group = $el.closest('.input-group');
            var $input = $el.is('input') ? $el : $el.find('input');
            if (!$input.length) {
                $input = $group.find('input');
            }
            return $el.data('DateTimePicker') || $group.data('DateTimePicker') || $input.data('DateTimePicker') || null;
        }
        /**
         * Initialize a datetimepicker for the element and return the instance.
         * bootstrap-datetimepicker needs a relatively positioned widget parent: the input-group, else the form-group, else the parent.
         */
        private static initDatePicker($el: JQuery): any {
            var $parent = $el.closest('.input-group');
            if (!$parent.length) {
                $parent = $el.closest('.form-group');
            }
            if (!$parent.length) {
                $parent = $el.parent();
            }
            if ($parent.css('position') === 'static') {
                $parent.css('position', 'relative');
            }
            // Font Awesome icons, the same set admin-core's Date field passes: the picker's default icons
            // are glyphicons, and no glyphicon font is loaded, so its arrows were blank.
            CommonEvent.datePickerTarget($el)
                .datetimepicker({ "useCurrent": false, "format": "YYYY-MM-DD", "locale": "ja", "allowInputToggle": true, "widgetParent": $parent, "icons": CommonEvent.DATE_PICKER_ICONS })
                .addClass('added-datepicker');
            return CommonEvent.findDatePicker($el);
        }
        /**
         * Toggle the "exment-dtp-opening" class on <html>. CSS uses it to keep the widget fixed and hidden at (0,0)
         * until it is positioned, so opening a picker inside a scrollable table cannot create temporary scrollbars.
         * A safety timeout clears it in case dp.show never fires (picker not initialized yet, etc.).
         */
        private static setDatePickerOpeningGuard(on: boolean): void {
            var classList = document.documentElement.classList;
            if ((window as any).__exment_dtp_opening_timer) {
                clearTimeout((window as any).__exment_dtp_opening_timer);
                (window as any).__exment_dtp_opening_timer = null;
            }
            if (!on) {
                classList.remove('exment-dtp-opening');
                return;
            }
            classList.add('exment-dtp-opening');
            (window as any).__exment_dtp_opening_timer = setTimeout(function () {
                classList.remove('exment-dtp-opening');
            }, 1500);
        }
        /**
         * Move the widget to <body> (absolute positioning, so it follows the page scroll and is never clipped by
         * overflow containers) and place it below the anchor input, or above when there is no room below.
         */
        private static placeDatePickerWidget($widget: JQuery, $anchor: JQuery): void {
            $widget.css({ position: 'absolute', top: 0, left: 0, right: 'auto', bottom: 'auto', visibility: 'hidden', 'z-index': 9999 });
            if ($widget.parent()[0] !== document.body) {
                $(document.body).append($widget);
            }
            var off: any = $anchor.length ? $anchor.offset() : null;
            if (off) {
                var $win = $(window);
                var winTop = $win.scrollTop(), winLeft = $win.scrollLeft(), winH = $win.height(), winW = $win.width();
                var anchorTop = off.top - winTop, anchorLeft = off.left - winLeft;
                var anchorH = $anchor.outerHeight(), anchorW = $anchor.outerWidth();
                var widgetH = $widget.outerHeight(), widgetW = $widget.outerWidth();

                // Vertical: prefer below, then above; otherwise clamp toward the side with more space.
                var spaceBelow = winH - (anchorTop + anchorH), spaceAbove = anchorTop;
                var placeBelow: boolean, top: number;
                if (widgetH <= spaceBelow) {
                    placeBelow = true;
                    top = anchorTop + anchorH;
                }
                else if (widgetH <= spaceAbove) {
                    placeBelow = false;
                    top = anchorTop - widgetH;
                }
                else {
                    placeBelow = spaceBelow >= spaceAbove;
                    top = placeBelow ? Math.min(anchorTop + anchorH, Math.max(0, winH - widgetH)) : Math.max(0, anchorTop - widgetH);
                }

                // Horizontal: align left, else align the right edge, else clamp to the viewport.
                var left: number;
                if (anchorLeft + widgetW <= winW) {
                    left = anchorLeft;
                }
                else if (anchorLeft + anchorW - widgetW >= 0) {
                    left = anchorLeft + anchorW - widgetW;
                }
                else {
                    left = Math.max(0, winW - widgetW);
                }
                // Shift slightly left when the input has an addon/icon so the arrow still points at the input.
                var hasAddon = $anchor.closest('.input-group').find('.input-group-addon, .input-group-btn, .btn').length > 0;
                left = Math.max(0, Math.min(left - (hasAddon ? 36 : 0), winW - widgetW));

                $widget.toggleClass('top', !placeBelow).toggleClass('bottom', placeBelow)
                    .css({ top: winTop + top, left: winLeft + left, bottom: 'auto', right: 'auto' });
            }
            $widget.css('visibility', 'visible');
        }
        /**
         * add field event (datepicker positioning fix + icheck)
         */
        private static addFieldEvent() {
            var SELECTOR = CommonEvent.DATE_INPUT_SELECTOR;

            // admin-core 2.0: flatpickr. It puts its calendar on <body> and places it itself, so the
            // positioning fixes of the old datetimepicker below are not needed.
            if (typeof (window as any).flatpickr === 'function') {
                CommonEvent.addFlatpickrs(SELECTOR);
                CommonEvent.addCheckFields();
                return;
            }

            // Lazy init/show (installed once): covers pages where the datetimepicker plugin loads after the initial AddEvent().
            if (!(window as any).__exment_datepicker_lazy_init) {
                (window as any).__exment_datepicker_lazy_init = true;
                $(document)
                    .off('click.exmentDtpLazy')
                    .on('click.exmentDtpLazy', SELECTOR, function (this: any) {
                        try {
                            if (typeof $.fn.datetimepicker !== 'function') {
                                return;
                            }
                            var $src = $(this);
                            // Skip Number filter fields that merely inherit data-column_type="date".
                            if (!CommonEvent.isExmentDatePickerInput($src)) {
                                return;
                            }
                            var picker: any = CommonEvent.findDatePicker($src) || CommonEvent.initDatePicker($src);
                            if (picker && typeof picker.show === 'function') {
                                picker.show();
                            }
                        }
                        catch (e) {
                        }
                    });
            }

            if (typeof $.fn.datetimepicker === 'function') {
                if (!(window as any).__exment_datetimepicker_body_fix) {
                    (window as any).__exment_datetimepicker_body_fix = true;

                    // Pre-show guard for pickers inside scrollable tables (see setDatePickerOpeningGuard).
                    $(document)
                        .off('mousedown.exmentDtpPrep pointerdown.exmentDtpPrep touchstart.exmentDtpPrep focusin.exmentDtpPrep')
                        .on('mousedown.exmentDtpPrep pointerdown.exmentDtpPrep touchstart.exmentDtpPrep focusin.exmentDtpPrep', SELECTOR + ', .input-group .input-group-addon, .input-group .btn', function (this: any, e: any) {
                            try {
                                var $src = $(this);
                                var $dateInput = $src.is(SELECTOR) ? $src : $src.closest('.input-group').find('input[data-column_type="date"], input[data-add-date]').first();
                                // Skip Number filter fields (e.g. "X days before/after") that only inherit
                                // data-column_type="date"; their up/down buttons must keep working.
                                if (!CommonEvent.isExmentDatePickerInput($dateInput) || !$dateInput.closest('.table-responsive').length) {
                                    return;
                                }
                                CommonEvent.setDatePickerOpeningGuard(true);

                                // Clicking the input itself already opens the picker (allowInputToggle); calling show() too
                                // would open two widgets. For an addon/button click, open it ourselves and stop the default.
                                if (e && (e.type === 'mousedown' || e.type === 'pointerdown' || e.type === 'touchstart') && !$src.is('input')) {
                                    var picker: any = CommonEvent.findDatePicker($dateInput);
                                    if (picker && typeof picker.show === 'function') {
                                        picker.show();
                                    }
                                    return false;
                                }
                            }
                            catch (e2) {
                            }
                        })
                        .off('dp.hide.exmentDtpPrep')
                        .on('dp.hide.exmentDtpPrep', function () {
                            CommonEvent.setDatePickerOpeningGuard(false);
                        });

                    // dp.show may be triggered on a plain .input-group wrapper (no .date class); only act for Exment date inputs.
                    $(document)
                        .off('dp.show.exmentFix')
                        .on('dp.show.exmentFix', function (ev: any) {
                            try {
                                var $t = $(ev.target);
                                var isExmentDate = $t.is(SELECTOR) ||
                                    $t.closest('[data-add-date]').length > 0 ||
                                    $t.closest('.input-group').find('input[data-column_type="date"]').length > 0;
                                if (!isExmentDate) {
                                    return;
                                }

                                // If another datepicker plugin is also bound, hide it to avoid "two calendars".
                                $('.datepicker.datepicker-dropdown:visible').hide();

                                var $anchor = $t.is('input') ? $t : $t.closest('.input-group').find('input[data-column_type="date"], input[data-add-date], input').first();
                                // Ensure the pre-show guard is set even for a keyboard-triggered show.
                                if ($anchor.length && $anchor.closest('.table-responsive').length) {
                                    CommonEvent.setDatePickerOpeningGuard(true);
                                }

                                // IMPORTANT: do not call picker.widgetParent() here; that method triggers hide/show.
                                var picker: any = CommonEvent.findDatePicker($t);
                                var $widget: any = (picker && typeof picker.widget === 'function') ? picker.widget() : null;
                                if (!$widget || !$widget.length) {
                                    // Fallback: some pages store the instance differently.
                                    $widget = $('.bootstrap-datetimepicker-widget:visible').first();
                                }
                                if (!$widget.length) {
                                    return;
                                }
                                // Repeated init or a race can leave more than one widget; keep only this one visible.
                                $('.bootstrap-datetimepicker-widget:visible').not($widget)
                                    .css({ position: 'absolute', top: 0, left: 0, right: 'auto', bottom: 'auto', visibility: 'hidden' })
                                    .hide();
                                CommonEvent.placeDatePickerWidget($widget, $anchor);
                                CommonEvent.setDatePickerOpeningGuard(false);
                            }
                            catch (e) {
                                // swallow to avoid breaking picker display
                            }
                        });
                }

                // Initialize pickers for the date inputs already on the page.
                var targets: any[] = $(SELECTOR).filter(function (this: any) {
                    return CommonEvent.isExmentDatePickerInput($(this));
                }).map(function (this: any) {
                    return CommonEvent.datePickerTarget($(this)).get(0);
                }).get();
                targets = targets.filter(function (dom: any, i: number) {
                    return targets.indexOf(dom) === i;
                });
                $(targets).not('.added-datepicker').each(function (index: number, elem: any) {
                    var $elem = $(elem);
                    if (CommonEvent.findDatePicker($elem)) {
                        // Already initialized elsewhere.
                        $elem.addClass('added-datepicker');
                        return;
                    }
                    CommonEvent.initDatePicker($elem);
                });
            }
            CommonEvent.addCheckFields();
        }
        /**
         * The date inputs of Exment (DATE_INPUT_SELECTOR) with a flatpickr calendar, once an input,
         * yyyy-mm-dd, in the language of the screen (<html lang>).
         */
        private static addFlatpickrs(selector: string) {
            var fp: any = (window as any).flatpickr;
            var l10ns: any = fp.l10ns || {};
            var lang = String(document.documentElement.lang || '').toLowerCase().replace('_', '-');
            var config: any = { dateFormat: 'Y-m-d', allowInput: true };
            if (l10ns[lang]) {
                config.locale = lang;
            }
            else if (l10ns[lang.split('-')[0]]) {
                config.locale = lang.split('-')[0];
            }
            $(selector).each(function (index: number, elem: any) {
                if (elem.tagName !== 'INPUT' || elem._flatpickr || !CommonEvent.isExmentDatePickerInput($(elem))) {
                    return;
                }
                // the field script of the column gave this input its picker already; it is made on first use
                // (datepicker_lazy.ts), with the options of the column (week numbers, a time)
                if ((Exment as any).LazyDatePicker && (Exment as any).LazyDatePicker.isWaiting(elem)) {
                    return;
                }
                fp(elem, config);
                $(elem).addClass('added-datepicker');
            });
        }
        /**
         * The check boxes added by Exment ([data-add-icheck]): native ones, iCheck only when a page
         * still loads it.
         */
        private static addCheckFields() {
            $('[data-add-icheck]').not('.added-icheck').each(function (index: number, elem: Element) {
                // without iCheck the checkbox stays a native one
                if (CommonEvent.hasICheck()) {
                    $(elem).iCheck({ checkboxClass: 'icheckbox_minimal-blue' });
                }
                $(elem).addClass('added-icheck');
            });
        }
        private static getFilterVal($parent: JQuery, a) {
            // get filter object
            let $filterObj = $parent.find(CommonEvent.getClassKey(a.key));

            // if redio
            if($filterObj.is(':radio')){
                $filterObj = $filterObj.filter(':checked');
                return hasValue($filterObj) ? $filterObj.val() : null;
            }

            $filterObj = $filterObj.filter(':last');

            // if checkbox
            if ($filterObj.is(':checkbox')) {
                return $filterObj.is(':checked') ? $filterObj.val() : null;
            }
            return $filterObj.val();
        }

        public static getParentRow($query) {
            if ($query.closest('tr').length > 0) {
                return $query.closest('tr');
            }
            //return $query.closest('.fields-group');
            // if hasClass ".fields-group" in $query, return parents
            if ($query.hasClass('fields-group')) {
                return $query.parents('.fields-group').eq(0);
            }
            return $query.closest('.fields-group');
        }
        public static getClassKey(key, prefix = '') {
            return '.' + prefix + key + ',.' + prefix + 'value_' + key;
        }

        private static findValue(values, keys){
            if(!hasValue(values)){
                return false;
            }

            keys = !Array.isArray(keys) ? keys.split(',') : keys;
            values = !Array.isArray(values) ? values.split(',') : values;
            for(let i = 0; i < keys.length; i++){
                for(let j = 0; j < values.length; j++){
                    if(keys[i] == values[j]){
                        return true;
                    }
                }
            }
            return false;
        }

        private static pjaxError(xhr, textStatus, error, options){
            if(textStatus.status == 419){
                toastr.error($('#exment_expired_error').val(), null, {timeOut:10000});
            }
        }
    }
}

// select2: before the scripts of the fields make the select2 boxes (they run before the ready handler below when the
// page is loaded in full). When select2 is loaded after this file, the document is still loading: try again then.
Exment.CommonEvent.quietSelect2WheelSetup();
if (typeof document !== 'undefined' && document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
        Exment.CommonEvent.quietSelect2WheelSetup();
    });
}
// file fields: the same, before the scripts of the fields make them (see quietFileInputProbe)
Exment.CommonEvent.quietFileInputProbe();

$(function () {
    Exment.CommonEvent.AddEvent();
    Exment.CommonEvent.AddEventOnce();
});

const selectedRow = function () {
    var id = $('.grid-row-checkbox:checked').eq(0).data('id');
    return id;
}

const selectedRows = function () {
    var rows = [];
    $('.grid-row-checkbox:checked').each((num, element) => {
        rows.push($(element).data('id'));
    });
    return rows;
}

const admin_base_path = function (path) {
    var urls = [];

    var admin_base_uri = trimAny($('#admin_base_uri').val(), '/');
    if (admin_base_uri.length > 0) {
        urls.push(admin_base_uri);
    }

    var prefix = trimAny($('#admin_prefix').val(), '/');
    if(hasValue(prefix)){
        urls.push(prefix);
    }

    prefix = '/' + urls.join('/');
    prefix = (prefix == '/') ? '' : prefix;
    return prefix + '/' + trimAny(path, '/');
}

const admin_url = function (path) {
    return URLJoin($('#admin_uri').val(), path);
}

const getParamFromArray = function (array) {
    array = array.filter(function (x): boolean /* @ts-expect-error TS2873: (undefined || null || '') is just ''. Kept as it is so the built js stays the same (this comment is in the type, so it is not in the js) */ {
        return (x.value !== (undefined || null || ''));
    });
    return $.param(array);
}

const serializeFromArray = function (form) {
    let param = {};
    $(form.serializeArray()).each(function(i, v) {
        // if name is array
        if(v.name.slice(-2) == '[]'){
            if(!hasValue(v.value)){
                return;
            }
            let name = v.name.slice(0, -2);
            if(!hasValue(param[name])){
                param[name] = [];
            }
            param[name].push(v.value);
        }else{
            param[v.name] = v.value;
        }
    });

    return param;
}

const getUuid = function() : string{
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
      var r = Math.random() * 16 | 0, v = c == 'x' ? r : (r & 0x3 | 0x8);
      return v.toString(16);
    });
}

const getFormData = function (form) {
    var formData = new FormData(form);
    if (tinyMCE.activeEditor) {
        tinyMCE.activeEditor.save();
    }
    $('textarea[data-column_type="editor"]').each(function (index, elem) {
        let $elem = $(elem);
        formData.append($elem.attr('name'), $elem.val() as string);
    });
    return formData;
}

/**
 * Convert base64 to blob
 * @param b64Data base64 string
 * @param contentType download content type
 * @param sliceSize 
 * @returns blob data
 */
const b64toBlob = (b64Data, contentType='', sliceSize=512) => {
    const byteCharacters = atob(b64Data);
    const byteArrays = [];
  
    for (let offset = 0; offset < byteCharacters.length; offset += sliceSize) {
      const slice = byteCharacters.slice(offset, offset + sliceSize);
  
      const byteNumbers = new Array(slice.length);
      for (let i = 0; i < slice.length; i++) {
        byteNumbers[i] = slice.charCodeAt(i);
      }
  
      const byteArray = new Uint8Array(byteNumbers);
      byteArrays.push(byteArray);
    }
  
    const blob = new Blob(byteArrays, {type: contentType});
    return blob;
}

/**
 * A switch field (YES/NO, boolean column) is a checkbox that bootstrapSwitch turns into a switch, and a hidden
 * input next to it holds the value that is posted. When the switch is not made (e.g. a script stopped before it,
 * #1716), the checkbox stays a plain checkbox and changing it did not change the hidden input, so the first value
 * was saved. Keep the hidden input in step with the plain checkbox. (bootstrapSwitch triggers only
 * "change.bootstrapSwitch", so this does not run for a working switch.)
 */
$(document).on('change', 'input[type="checkbox"].la_checkbox[data-onvalue]', function () {
    const $checkbox = $(this);
    if ($checkbox.closest('.bootstrap-switch').length > 0) {
        return;
    }
    const $hidden = $checkbox.nextAll('input[type="hidden"]').first();
    if ($hidden.length == 0) {
        return;
    }
    const value = String($checkbox.prop('checked') ? $checkbox.data('onvalue') : $checkbox.data('offvalue'));
    if ($hidden.val() !== value) {
        $hidden.val(value).trigger('change');
    }
});
