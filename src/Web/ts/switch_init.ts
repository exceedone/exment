namespace Exment {
    /**
     * Many YES/NO switches (bootstrap-switch) on one page, for example a child table with switch columns.
     *
     * To size a switch the library writes styles and reads widths in turn (_init: is(":visible"); _width: width() of
     * both handles, width() of the label, outerWidth() of a handle and of the label; _containerPosition: the computed
     * margin-left). Every read after a write makes the browser lay out the page again, and in a table that is the
     * whole table: about 3 layouts per switch, so the time grows with rows x rows.
     *
     * Here the library still sizes the first switch of a kind itself. What it wrote on that switch (the inline widths
     * and its two numbers) is kept, and the next switches of the same kind in the same table or form get the same
     * values written, with nothing read. "Same kind" = the same options that make the size (size, texts, classes,
     * widths), the same parent (tag and class) and the same table / form / modal around it.
     *
     * A switch that cannot be measured yet (not visible, and no values kept for its kind) waits in one list with one
     * timer for all, in place of one 50 ms timer per switch that the library never stops when the switch is taken
     * out of the page.
     *
     * The file of the library is not changed: two functions of its prototype are wrapped. The elements, the classes,
     * the events and the methods of a switch stay as the library makes them.
     */
    export class SwitchInit {
        /** false: the library runs as it is (for a comparison in the browser; set it, then open the page again) */
        public static enabled = true;

        private static installed = false;
        /** table / form / modal => kind => what the library wrote on the first switch of that kind */
        private static measured: WeakMap<object, { [kind: string]: any }> = new WeakMap();
        /** switches that are not visible yet and have nothing to copy from */
        private static waiting: any[] = [];
        private static timer: any = null;
        private static checkQueued = false;
        /** the switch that is being initialised now, the values to write on it (null: let the library measure) and where to keep them */
        private static current: any = null;
        private static currentWidths: any = null;
        private static currentPlace: any = null;

        /**
         * Wrap _init and _width of the library, once. False while the library is not loaded yet.
         */
        public static install(): boolean {
            if (SwitchInit.installed) {
                return true;
            }
            const jq: any = (window as any).jQuery;
            const plugin: any = jq && jq.fn ? jq.fn.bootstrapSwitch : null;
            const proto: any = plugin && plugin.Constructor ? plugin.Constructor.prototype : null;
            if (!proto || typeof proto._init !== 'function' || typeof proto._width !== 'function') {
                return false;
            }
            const init = proto._init;
            const width = proto._width;
            proto._init = function () {
                if (!SwitchInit.enabled) {
                    return init.apply(this, arguments);
                }
                return SwitchInit.init(this, init);
            };
            proto._width = function () {
                // only inside the init of this switch: size(), onText() and the others of the library measure as before
                if (SwitchInit.current !== this) {
                    return width.apply(this, arguments);
                }
                if (SwitchInit.currentWidths) {
                    SwitchInit.write(this, SwitchInit.currentWidths);
                    return this.$wrapper;
                }
                const result = width.apply(this, arguments);
                SwitchInit.keep(this, SwitchInit.currentPlace);
                return result;
            };
            SwitchInit.installed = true;
            return true;
        }

        /**
         * Forget the kept widths (another page, another window size, a font that arrived).
         */
        public static reset(): void {
            SwitchInit.measured = new WeakMap();
        }

        /**
         * The page inside the container is about to be replaced (PJAX): its waiting switches are dropped.
         */
        public static leave(container: any): void {
            SwitchInit.reset();
            if (!container || container.nodeType !== 1) {
                return;
            }
            SwitchInit.waiting = SwitchInit.waiting.filter((w) => !container.contains(w.sw.$wrapper[0]));
            SwitchInit.stopIfIdle();
        }

        /** how many switches wait to be visible */
        public static waitingCount(): number {
            return SwitchInit.waiting.length;
        }

        /**
         * Look at the waiting switches: first read which ones are visible now, then initialise those.
         */
        public static check(): void {
            SwitchInit.checkQueued = false;
            const ready: any[] = [];
            const rest: any[] = [];
            const root = document.documentElement;
            for (const w of SwitchInit.waiting) {
                const inPage = root.contains(w.sw.$wrapper[0]);
                if (!inPage && w.wasInPage) {
                    // taken out of the page: nothing to wait for (the library would look at it for ever)
                    continue;
                }
                w.wasInPage = inPage;
                (inPage && w.sw.$wrapper.is(':visible') ? ready : rest).push(w);
            }
            SwitchInit.waiting = rest;
            for (const w of ready) {
                try {
                    SwitchInit.run(w.sw, SwitchInit.find(w.place), w.place, w.init);
                }
                catch (e) {
                }
            }
            SwitchInit.stopIfIdle();
        }

        private static init(sw: any, init: Function): any {
            let place: any;
            try {
                place = SwitchInit.placeOf(sw);
            }
            catch (e) {
                return init.call(sw);
            }
            const widths = SwitchInit.find(place);
            if (widths) {
                // nothing is read: a switch that is not visible gets its size now as well
                return SwitchInit.run(sw, widths, place, init);
            }
            const sameWaits = SwitchInit.waiting.some((w) => w.place.context === place.context && w.place.kind === place.kind);
            if (!sameWaits && sw.$wrapper.is(':visible')) {
                return SwitchInit.run(sw, null, place, init);
            }
            SwitchInit.waiting.push({ sw: sw, place: place, init: init, wasInPage: document.documentElement.contains(sw.$wrapper[0]) });
            SwitchInit.start();
        }

        /**
         * Run the _init of the library for a switch that is visible, or that has widths to copy. The library then calls
         * _width (wrapped above) and _containerPosition itself, so the values and the order are its own.
         */
        private static run(sw: any, widths: any, place: any, init: Function): any {
            const $wrapper = sw.$wrapper;
            const $container = sw.$container;
            SwitchInit.current = sw;
            SwitchInit.currentWidths = widths;
            SwitchInit.currentPlace = place;
            // _init asks is(":visible") (a layout): already known here
            $wrapper.is = function () {
                return true;
            };
            // _containerPosition sets margin-left with a function, and for a function jQuery first reads the computed
            // margin-left (a layout). The function of the library does not use that value: call it and set the result.
            $container.css = function (name: any, value: any) {
                if (typeof value === 'function') {
                    value = value.call(this[0], 0, '');
                }
                return $.fn.css.call(this, name, value);
            };
            try {
                return init.call(sw);
            }
            finally {
                delete $wrapper.is;
                delete $container.css;
                SwitchInit.current = null;
                SwitchInit.currentWidths = null;
                SwitchInit.currentPlace = null;
            }
        }

        /** the table / form / modal around the switch, and its kind */
        private static placeOf(sw: any): any {
            const o = sw.options;
            const wrapper = sw.$wrapper[0];
            const parent = wrapper.parentNode;
            const kind = [
                o.baseClass, [].concat(o.wrapperClass).join(' '), o.size, o.onText, o.offText, o.labelText,
                o.handleWidth, o.labelWidth, o.onColor, o.offColor, o.inverse ? 1 : 0,
                parent ? parent.nodeName : '', parent ? parent.className : '',
            ].join('\u0001');
            return { context: sw.$wrapper.closest('table, form, .modal')[0] || document.body, kind: kind };
        }

        private static find(place: any): any {
            const kinds = SwitchInit.measured.get(place.context);
            return kinds && kinds[place.kind] ? kinds[place.kind] : null;
        }

        /** keep what the library wrote on this switch */
        private static keep(sw: any, place: any): void {
            const widths = {
                on: sw.$on[0].style.width,
                off: sw.$off[0].style.width,
                label: sw.$label[0].style.width,
                container: sw.$container[0].style.width,
                wrapper: sw.$wrapper[0].style.width,
                handleWidth: sw._handleWidth,
                labelWidth: sw._labelWidth,
            };
            if (!place || !(widths.handleWidth > 0) || !(widths.labelWidth > 0)
                || !widths.on || !widths.off || !widths.label || !widths.container || !widths.wrapper) {
                return;
            }
            let kinds = SwitchInit.measured.get(place.context);
            if (!kinds) {
                kinds = {};
                SwitchInit.measured.set(place.context, kinds);
            }
            kinds[place.kind] = widths;
        }

        /** write the kept values: the same inline styles and the same two numbers as _width of the library leaves */
        private static write(sw: any, widths: any): void {
            sw.$on[0].style.width = widths.on;
            sw.$off[0].style.width = widths.off;
            sw.$label[0].style.width = widths.label;
            sw._handleWidth = widths.handleWidth;
            sw._labelWidth = widths.labelWidth;
            sw.$container[0].style.width = widths.container;
            sw.$wrapper[0].style.width = widths.wrapper;
        }

        private static start(): void {
            if (SwitchInit.timer === null) {
                // the same 50 ms as the library, but one timer for all the waiting switches
                SwitchInit.timer = window.setInterval(SwitchInit.check, 50);
            }
            if (!SwitchInit.checkQueued) {
                // and once right after the script that makes the switches: a visible switch behind a hidden one of
                // its kind is sized before the page is painted
                SwitchInit.checkQueued = true;
                Promise.resolve().then(SwitchInit.check);
            }
        }

        private static stopIfIdle(): void {
            if (SwitchInit.waiting.length === 0 && SwitchInit.timer !== null) {
                window.clearInterval(SwitchInit.timer);
                SwitchInit.timer = null;
            }
        }
    }

    /**
     * A read-only YES/NO switch is not changed by the user. bootstrap-switch looks at "readonly" for its own
     * handles, its knob and the arrow keys, but not for the checkbox inside it: the checkbox can have the focus, and
     * Space (or a click on the label of the field) checks it like any checkbox, which the library then shows and
     * writes to the hidden input that is posted. "readonly" does not stop that on a checkbox. So Space and the click
     * on such a checkbox are stopped here, before anything changes. The scripts of Exment that set the value of a
     * read-only switch (the data linkage: toggleReadonly, state, toggleReadonly) do not go through these events.
     */
    export class SwitchReadonly {
        private static installed = false;

        /** the checkbox of a switch field that is read-only (a plain checkbox too, when the switch is not made) */
        public static isReadonly(target: any): boolean {
            if (!target || target.nodeType !== 1 || target.tagName !== 'INPUT' || String(target.type).toLowerCase() !== 'checkbox') {
                return false;
            }
            if (target.hasAttribute('readonly') && (target.classList.contains('la_checkbox') || target.closest('.bootstrap-switch'))) {
                return true;
            }
            return !!target.closest('.bootstrap-switch-readonly');
        }

        public static install(): void {
            if (SwitchReadonly.installed) {
                return;
            }
            SwitchReadonly.installed = true;
            // capture: before the handlers of the page and of the library
            document.addEventListener('keydown', function (event: KeyboardEvent) {
                if ((event.key === ' ' || event.key === 'Spacebar' || event.keyCode === 32) && SwitchReadonly.isReadonly(event.target)) {
                    event.preventDefault();
                }
            }, true);
            document.addEventListener('keyup', function (event: KeyboardEvent) {
                if ((event.key === ' ' || event.key === 'Spacebar' || event.keyCode === 32) && SwitchReadonly.isReadonly(event.target)) {
                    event.preventDefault();
                }
            }, true);
            // a click (also the one Space or the label of the field makes): the checkbox stays as it is
            document.addEventListener('click', function (event: MouseEvent) {
                if (SwitchReadonly.isReadonly(event.target)) {
                    event.preventDefault();
                }
            }, true);
        }
    }
}

(function () {
    Exment.SwitchReadonly.install();
    // The script of the page that makes the switches runs on "ready", and it is put on the list before this file is
    // loaded. So wrap the library now, or (when it is loaded after this file) before "ready" is given out.
    if (!Exment.SwitchInit.install()) {
        window.addEventListener('DOMContentLoaded', function () {
            Exment.SwitchInit.install();
        }, true);
    }
    $(document).on('pjax:beforeReplace', function (event) {
        Exment.SwitchInit.install();
        Exment.SwitchInit.leave(event.target);
    });
    $(window).on('resize', function () {
        Exment.SwitchInit.reset();
    });
    try {
        (document as any).fonts.addEventListener('loadingdone', function () {
            Exment.SwitchInit.reset();
        });
    }
    catch (e) {
    }
})();
