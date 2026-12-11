/*
 * The left menu split into the settings and the site (ISS03011, Feature management "site_theme").
 *
 * pjax swaps only the content of the page, not the left menu. A link from a page of the settings
 * to a page of the site (or back) would keep the menu of the other area ("Back to the site" kept
 * the menu of the settings until F5). The sidebar tells the area of the page it was drawn for
 * (#exm-sidebar-menu data-exm-area), and every page tells its own in the header X-PJAX-Version
 * (Services\Site\SiteMenu::pjaxVersion()). pjax compares the two and loads the whole page when
 * they differ. Without the split, neither is there and pjax works as before.
 */
(function (window) {
    'use strict';

    /** The version of the page shown: the area of its menu, or undefined (the menu is one). */
    function versionOf(document) {
        var menu = document && document.getElementById ? document.getElementById('exm-sidebar-menu') : null;
        var area = menu ? menu.getAttribute('data-exm-area') : null;
        return area ? 'exment-' + area : undefined;
    }

    function install($) {
        if (!$ || !$.pjax || !$.pjax.defaults || $.pjax.defaults.exmSiteMenu) {
            return;
        }
        var before = $.pjax.defaults.version;
        $.pjax.defaults.version = function () {
            var version = versionOf(window.document);
            if (version !== undefined) {
                return version;
            }
            return typeof before === 'function' ? before.apply(this, arguments) : before;
        };
        $.pjax.defaults.exmSiteMenu = true;
    }

    window.ExmentSiteMenu = { versionOf: versionOf, install: install };
    install(window.jQuery);
    // pjax loaded after this script: once the page is read
    if (window.document && window.document.addEventListener) {
        window.document.addEventListener('DOMContentLoaded', function () {
            install(window.jQuery);
        });
    }
})(window);
