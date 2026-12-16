namespace Exment {
    /**
     * The date pickers of the form fields are made when the field is first used, not when the page is drawn.
     *
     * flatpickr (bundled with exment-admin-core) builds the whole calendar of an input when the picker is made
     * (about 90 elements in <body> for a date, more with a time), adds listeners on the document and the window
     * for it, and - with the week numbers admin-core asks for - measures the calendar in the next frame (two
     * layout reads an input). A child table of 30 rows with 5 date columns paid that 150 times before the form
     * could be used, for calendars that are almost never opened.
     *
     * admin-core's script calls window.flatpickr(input, options) for every date input, after every page change
     * (PJAX) and for a row that is added. This file puts a function in front of window.flatpickr. For an input
     * that Exment marked (ATTRIBUTE, set by the date columns of a custom table) and whose picker would change
     * nothing that can be seen before it is opened (see whyNot), it only remembers the options. The first focus,
     * mouse button, touch or key on the input makes the real picker, with the same options, just before
     * flatpickr's own handlers run: so the calendar opens as it always did, and a typed date is read by the real
     * picker. Every other call goes to flatpickr unchanged.
     *
     * An input that waits has no _flatpickr. Code that needs the picker of such an input calls
     * Exment.LazyDatePicker.get(input).
     */
    export class LazyDatePicker {
        /** The date inputs Exment lets wait (ColumnItems\CustomColumns\Date::setAdminOptions). */
        public static ATTRIBUTE = 'data-exment-lazy-picker';

        /** The options a waiting picker may have. Any other option makes the picker at once, as before. */
        private static ALLOWED: string[] = [
            'dateFormat', 'allowInput', 'time_24hr', 'enableTime', 'enableSeconds', 'noCalendar', 'weekNumbers',
            'locale', 'defaultHour', 'defaultMinute', 'defaultSeconds', 'minuteIncrement', 'hourIncrement',
            'disableMobile', 'mode',
        ];

        /** The other options of flatpickr 4.6.13 (it also reads them from the data-* attributes of the input). */
        private static OTHERS: string[] = [
            'allowInvalidPreload', 'altFormat', 'altInput', 'altInputClass', 'animate', 'appendTo', 'ariaDateFormat',
            'autoFillDefaultTime', 'clickOpens', 'closeOnSelect', 'conjunction', 'defaultDate', 'disable', 'enable',
            'errorHandler', 'formatDate', 'getWeek', 'ignoredFocusElements', 'inline', 'maxDate', 'maxTime', 'minDate',
            'minTime', 'monthSelectorType', 'nextArrow', 'now', 'onChange', 'onClose', 'onDayCreate', 'onDestroy',
            'onKeyDown', 'onMonthChange', 'onOpen', 'onParseConfig', 'onPreCalendarPosition', 'onReady',
            'onValueUpdate', 'onYearChange', 'parseDate', 'plugins', 'position', 'positionElement', 'prevArrow',
            'shorthandCurrentMonth', 'showMonths', 'static', 'weekdays', 'months', 'wrap',
        ];

        /** flatpickr's own test for "a phone or tablet" (there it shows the date input of the browser). */
        private static MOBILE = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i;

        /** input → the options of its picker, while it waits. An input that leaves the page is forgotten with it. */
        private static waiting: WeakMap<object, any> = new WeakMap<object, any>();

        /** window.flatpickr as the library made it. */
        private static original: any = null;

        /**
         * Put the function in front of window.flatpickr (once), and listen for the first use of a waiting input.
         * Runs when this file is loaded: after flatpickr, before the scripts of the page.
         */
        public static install(): boolean {
            const win: any = window;
            const original: any = win.flatpickr;
            if (typeof original !== 'function' || original.exmentLazyDatePicker || typeof WeakMap !== 'function') {
                return false;
            }
            LazyDatePicker.original = original;

            const front: any = function (this: any, target: any, config: any) {
                if (LazyDatePicker.wait(target, config)) {
                    return undefined;
                }
                return original.apply(this, arguments);
            };
            front.exmentLazyDatePicker = true;
            // flatpickr.l10ns, defaultConfig, setDefaults, localize, parseDate, formatDate, compareDates: the library's
            Object.keys(original).forEach(function (key: string) {
                Object.defineProperty(front, key, {
                    configurable: true,
                    enumerable: true,
                    get: function () { return original[key]; },
                    set: function (value: any) { original[key] = value; },
                });
            });
            win.flatpickr = front;

            // Capture on the document: this runs before the listeners flatpickr puts on the input itself, and
            // listeners added to the input now are still called for this same event. So the new picker opens on
            // this focus / click and reads this key, as a picker made earlier would.
            const first = function (event: any) {
                const target: any = event ? event.target : null;
                if (target && target.nodeType === 1 && LazyDatePicker.waiting.has(target)) {
                    LazyDatePicker.get(target);
                }
            };
            document.addEventListener('focus', first, true);
            document.addEventListener('mousedown', first, true);
            document.addEventListener('keydown', first, true);
            document.addEventListener('touchstart', first, { capture: true, passive: true } as any);
            return true;
        }

        /**
         * Remember the options instead of making the picker. false: the caller makes the picker now.
         */
        private static wait(target: any, config: any): boolean {
            if (!target || target.nodeType !== 1 || typeof target.hasAttribute !== 'function') {
                return false;
            }
            // Asked again for an input that waits: the first options stay. The scripts that make pickers ask
            // "has this input a picker?" (el._flatpickr) and leave it alone when it has one: admin-core's field
            // script when a row is added, and Exment's own addFlatpickrs (common.ts), which would give a date
            // column its plain options (no week numbers) if it were let through. A waiting input has a picker
            // as far as they are concerned.
            if (LazyDatePicker.waiting.has(target)) {
                return true;
            }
            try {
                if (LazyDatePicker.whyNot(target, config) !== null) {
                    return false;
                }
            }
            catch (e) {
                return false;
            }
            LazyDatePicker.waiting.set(target, Object.assign({}, config));
            // what the picker would do to the input when it is made, and nothing else
            target.classList.add('flatpickr-input');
            return true;
        }

        /**
         * Why this input cannot wait (null: it can). It can when making the picker now would change nothing
         * that the user or the page can see until the input is used:
         * - a plain text input marked by Exment, without a picker, not the one being typed in;
         * - only simple options (ALLOWED): no hooks, plugins, limits, default date, second input, inline or
         *   wrapped calendar - those do something when the picker is made, or other code reaches for the picker;
         * - typing allowed (otherwise flatpickr makes the input read-only at once);
         * - not where flatpickr swaps the input for the date input of the browser (a phone, without week numbers);
         * - the value is empty, or already written the way the picker writes it (flatpickr rewrites the value
         *   when it is made: '2026-12-16 00:00:00' in a date becomes '2026-12-16').
         */
        public static whyNot(target: any, config: any): string | null {
            const original: any = LazyDatePicker.original;
            if (!original) {
                return 'no flatpickr';
            }
            if (target.tagName !== 'INPUT' || !target.hasAttribute(LazyDatePicker.ATTRIBUTE)) {
                return 'not marked';
            }
            if (String(target.getAttribute('type') || 'text').toLowerCase() !== 'text') {
                return 'not a text input';
            }
            if (target._flatpickr) {
                return 'has a picker';
            }
            if (target.getAttribute('data-fp-omit') !== null) {
                return 'omitted';
            }
            if (document.activeElement === target) {
                return 'in use';
            }

            // as flatpickr reads them: its defaults, the data-* attributes of the input, the options of the call
            const defaults: any = original.defaultConfig || {};
            const data: any = {};
            const dataset: any = target.dataset || {};
            Object.keys(dataset).forEach(function (key: string) {
                // an attribute of Exment (data-calc...) is nothing to flatpickr: only its own option names count
                if (LazyDatePicker.ALLOWED.indexOf(key) >= 0 || LazyDatePicker.OTHERS.indexOf(key) >= 0) {
                    data[key] = dataset[key];
                }
            });
            const merged: any = Object.assign({}, defaults, data, config || {});
            const keys = Object.keys(merged);
            for (let i = 0; i < keys.length; i++) {
                if (LazyDatePicker.ALLOWED.indexOf(keys[i]) < 0) {
                    return 'option ' + keys[i];
                }
            }
            const on = function (key: string) { return merged[key] === true || merged[key] === 'true'; };
            if (!on('allowInput')) {
                return 'option allowInput';
            }
            if (merged.mode !== undefined && merged.mode !== 'single') {
                return 'option mode';
            }
            // only digits: 2026-12-16 10:20:30. Names of months and days depend on the language.
            const format: any = merged.dateFormat;
            if (typeof format !== 'string' || !/^[YmdHiS\-\/:. ]+$/.test(format)) {
                return 'option dateFormat';
            }
            if (merged.locale !== undefined && (typeof merged.locale !== 'string' || !original.l10ns || typeof original.l10ns[merged.locale] === 'undefined')) {
                return 'option locale';
            }
            if (!on('disableMobile') && !on('weekNumbers') && LazyDatePicker.MOBILE.test(navigator.userAgent)) {
                return 'mobile';
            }

            const value: string = String(target.value === undefined || target.value === null ? '' : target.value);
            if (value !== '') {
                if (target.placeholder && value === target.placeholder) {
                    return 'value';
                }
                if (typeof original.parseDate !== 'function' || typeof original.formatDate !== 'function') {
                    return 'value';
                }
                const date: any = original.parseDate(value, format);
                if (!date || isNaN(date.getTime()) || original.formatDate(date, format) !== value) {
                    return 'value';
                }
            }
            return null;
        }

        /**
         * The picker of an input: made now when it was waiting. For code that needs the picker itself
         * (setDate, set, open...). undefined when the input has no picker and none is waiting.
         */
        public static get(target: any): any {
            if (!target) {
                return undefined;
            }
            const config: any = LazyDatePicker.waiting.get(target);
            if (config === undefined || !LazyDatePicker.original) {
                return target._flatpickr;
            }
            LazyDatePicker.waiting.delete(target);
            if (target._flatpickr) {
                return target._flatpickr;
            }
            // With week numbers flatpickr sets the width of the calendar in the next animation frame
            // (setCalendarWidth: it shows the calendar unseen, reads the width of the days and of the week numbers,
            // writes the sum). A picker made when the page was drawn had that frame long before it was opened. This
            // one is opened by the very event that makes it, before any frame: it would be placed by the width of a
            // calendar without week numbers (right edge of the window: 42px off). So the frames flatpickr asks for while the
            // picker is made are run here at once, before the calendar opens: the same code, at the same point of
            // the picker's life (made, still closed). Only simple options wait (no hooks, no plugins), so nothing
            // but that width is asked for.
            const win: any = window;
            const frame: any = win.requestAnimationFrame;
            const asked: any[] = [];
            let picker: any;
            try {
                if (typeof frame === 'function') {
                    win.requestAnimationFrame = function (callback: any) {
                        asked.push(callback);
                        return 0;
                    };
                }
                picker = LazyDatePicker.original(target, config);
            }
            catch (e) {
                picker = undefined;
            }
            finally {
                if (typeof frame === 'function') {
                    win.requestAnimationFrame = frame;
                }
            }
            for (let i = 0; i < asked.length; i++) {
                try {
                    asked[i](typeof performance !== 'undefined' && performance.now ? performance.now() : 0);
                }
                catch (e) {
                }
            }
            return picker;
        }

        /** Is the picker of this input waiting to be made? */
        public static isWaiting(target: any): boolean {
            return !!target && LazyDatePicker.waiting.has(target);
        }
    }
}

Exment.LazyDatePicker.install();
