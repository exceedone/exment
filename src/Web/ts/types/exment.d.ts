/**
 * Type declarations of the Exment browser API, for plugin authors.
 *
 * Exment loads public/vendor/exment/js/*.js on its pages. They define the global namespace `Exment`
 * and a few global helper functions. A plugin's script (a script plugin, the js of a page plugin,
 * a view plugin and so on) can call them. This file describes the part of that API that plugins use,
 * so an editor can complete it and `tsc` (or `// @ts-check` in a .js file) can check the calls.
 *
 * How to use it:
 *   - TypeScript: copy this file into the plugin (or point to it with `/// <reference path="..." />`),
 *     and install @types/jquery (Exment's pages load jQuery 3).
 *   - JavaScript with `// @ts-check`: add this file to "include" (or "files") of the plugin's
 *     jsconfig.json / tsconfig.json.
 *
 * It describes the code in src/Web/ts (the source of public/vendor/exment/js). Members that are not
 * listed here are internal and may change in any version. Values the server returns are typed loosely.
 */

/// <reference types="jquery" />

/** An answer of an Exment ajax action (the json of a controller that Exment's js calls). */
interface ExmentAjaxResponse {
    /** true: the action succeeded. `status` is the older name of the same flag. */
    result?: boolean;
    status?: boolean;
    /** The message for a toastr notice. */
    toastr?: string;
    /** The title and text of a SweetAlert message (shown when there is no toastr). */
    swal?: string;
    swaltext?: string;
    /** The message of an error (shown when there is neither toastr nor swal). */
    message?: string;
    /** Move to this url after a success. Otherwise the page (#pjax-container) is drawn again. */
    redirect?: string;
    /** false: do not draw the page again after a success. true after an error: draw the list again. */
    reload?: boolean;
    /** true: keep the open modal after a success. */
    keepModal?: boolean;
    /** Set these values: key = a class name of an input, value = the value. */
    updateValue?: { [className: string]: any };
    /** Download a file: base64 of the body, its content type and file name. */
    fileBase64?: string;
    fileContentType?: string;
    fileName?: string;
    /** true: log out five seconds later. */
    logoutAsync?: boolean;
    [key: string]: any;
}

/** Options of Exment.CommonEvent.ShowSwal. */
interface ExmentShowSwalOptions {
    /** The title. Text, escaped unless htmlTitle is true. Default 'Swal'. */
    title?: string;
    htmlTitle?: boolean;
    text?: string | null;
    html?: string | null;
    /** The icon of SweetAlert2: 'warning' (default), 'info', 'question', 'success' or 'error'. */
    type?: string;
    /** An input of SweetAlert2 ('text', 'textarea', 'select' ...). Its value is sent as `data[inputKey]`. */
    input?: string | null;
    inputKey?: string | null;
    /** The labels of the buttons. */
    confirm?: string;
    cancel?: string;
    showCancelButton?: boolean;
    /** The http method. 'DELETE' is sent as POST with _method=delete. Default 'POST'. */
    method?: string;
    /** More data to send (with _pjax and _token). */
    data?: any;
    /** Move to this url after a success (overrides the answer's redirect). */
    redirect?: string | null;
    /** Set the answer's reload. */
    reload?: boolean;
    /** Check the input before it is sent: return true to send, or a message (or a rejected promise). */
    preConfirmValidate?: ((input: any) => any) | null;
    /** Send it yourself: called with the data instead of the default ajax call. */
    postEvent?: ((data: any) => any) | null;
    /** Called with the result of the dialog instead of the default handling. */
    confirmCallback?: ((result: any) => void) | null;
}

declare namespace Exment {
    /** The events and helpers of the pages after login. */
    class CommonEvent {
        /** Binds the document-wide events. Exment calls it once. */
        static AddEventOnce(): void;
        /** Binds the events of the current page. Exment calls it after each pjax load; call it after adding Exment fields yourself. */
        static AddEvent(): void;
        /**
         * Handles an answer of an Exment ajax action: shows the toastr / swal / error, closes the modal,
         * downloads a file, then moves to `redirect` or draws the page again.
         * @param res the answer (or the jqXHR of a failed call)
         * @param resolve called with the answer after a success (for a promise of SweetAlert)
         */
        static CallbackExmentAjax(res: ExmentAjaxResponse | JQuery.jqXHR | any, resolve?: ((res: any) => void) | null): void;
        /** Whether a failed answer came from a firewall or proxy, not from Exment (then its notice is already shown). */
        static isBlockedAnswer(xhr: JQuery.jqXHR | any): boolean;
        /** Shows the general "an error occurred" message. */
        static UndefinedError(): void;
        /**
         * Shows a confirm dialog (SweetAlert2). On OK it sends the request to url, then handles the answer
         * with CallbackExmentAjax.
         * @param url the url to send to (no request when empty)
         */
        static ShowSwal(url: string, options?: ExmentShowSwalOptions): void;
        /** Makes the rows of the list tables open their record on click. */
        static tableHoverLink(): void;
        /** Shows or hides fields by the value of the input their filter looks at. */
        static setFormFilter: ($target: JQuery<Element>) => void;
        /** Sets a value into an Exment field (number format, column type ...). */
        static setValue($target: any, value: any): void;
        /** Turns the select boxes of the page into select2 ones. */
        static addSelect2(): void;
        /** The element of a form block. */
        static getBlockElement(block_name: string): JQuery<HTMLElement>;
        static getDefaultBox(): JQuery<HTMLElement>;
        /** Whether the iCheck plugin is loaded (admin-core 2.0 drops it; then check boxes stay native). */
        static hasICheck(): boolean;
        static getParentRow($query: any): any;
        static getClassKey(key: string, prefix?: string): string;
        /**
         * Finds a record of a table.
         * @deprecated use the web api (/api/data/...) instead
         */
        static findModel(table_name: string, value: any, context?: any): JQuery.Promise<any, any, any>;
    }

    /** The events of pages with and without login (the public form too). */
    class CommonAllEvent {
        static AddEventOnce(): void;
        static AddEvent(): void;
    }

    /** The modal of Exment (#modal-showmodal). */
    class ModalEvent {
        static AddEventOnce(): void;
        static AddEvent(): void;
        /**
         * Gets the html of a modal from url (POST) and shows it.
         * The answer is the object that setBodyHtml takes.
         * @param $target the clicked element (its button is disabled while loading)
         */
        static ShowModal($target: JQuery<Element> | any, url: string, post_params?: { [key: string]: any }): void;
        /** Shows static html in the modal. */
        static ShowModalHtml($target: JQuery<Element> | any, $html: JQuery<Element> | string | any, title: string): void;
        /**
         * Sets the body of the modal. res: {
         *   body, script, title, actionurl, closelabel, submitlabel, showSubmit, showReset,
         *   preventSubmit, modalSize, modalClass
         * }
         */
        static setBodyHtml(res: { [key: string]: any }, button?: JQuery<Element> | null, original_title?: string | null): void;
        /**
         * Enables the submit button again and restores its text.
         * Private in the source, but plugins call it: kept, not a stable API.
         */
        static enableSubmit(button: JQuery<Element> | null): void;
    }

    /** Gets the box (the form area) of the current page. */
    abstract class GetBox {
        static make(): GetBox;
        abstract getBox(): JQuery<HTMLElement>;
    }

    /** Calls Exment's web api from the page (admin, or the public form). */
    abstract class WebApi {
        static make(): WebApi;
        /** Finds a record of a table. */
        findValue(table_name: string, value: any, context?: any): any;
        select2Option(uri: string, $target: JQuery<HTMLElement>): void;
        linkage($target: JQuery<Element>, uri: string, val: any, expand?: any, linkage_text?: string): any;
        getSelect2AjaxOption($elem: JQuery<Element>): {};
    }
}

/** The url of the admin page `path` (adds the admin prefix, for example /admin). */
declare const admin_url: (path: string) => string;
declare const admin_base_path: (path: string) => string;
/** Joins url parts with single slashes. */
declare const URLJoin: (...args: any[]) => string;
/** The data-id of the first checked row of the list, and of all checked rows. */
declare const selectedRow: () => any;
declare const selectedRows: () => any[];
declare const getParamFromArray: (array: any[]) => string;
declare const serializeFromArray: (form: any) => {};
declare const getFormData: (form: any) => FormData;
declare const getUuid: () => string;
/** base64 to Blob. */
declare const b64toBlob: (b64Data: string, contentType?: string, sliceSize?: number) => Blob;
/** parseInt / parseFloat after removing commas; 0 for an empty value. */
declare const pInt: (obj: any) => number;
declare const pFloat: (obj: any) => number;
/** true for 'true' / '1' (any case, also true and 1); otherwise false. */
declare const pBool: (obj: any) => boolean;
/** false for undefined, null and anything with length 0 ('' or an empty array). */
declare const hasValue: (obj: any) => boolean;
/** val1 == val2, and true when both are empty (see hasValue). */
declare const isMatchString: (val1: any, val2: any) => boolean;
/** Adds or removes the thousands commas. */
declare const comma: (x: any) => any;
declare const rmcomma: (x: any) => any;
/** Removes `any` (a regular expression part) from both ends of str. */
declare const trimAny: (str: any, any: string) => any;
/** Escapes &, <, >, ", ', /, ` and = for html (an empty value is returned as it is). */
declare function escHtml(string: any): any;
