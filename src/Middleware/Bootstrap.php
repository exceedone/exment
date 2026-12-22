<?php

namespace Exceedone\Exment\Middleware;

use Illuminate\Http\Request;
use ExmentAdminCore\Admin\Facades\Admin as Ad;
use Exceedone\Exment\Controllers;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\BackButton;

/**
 * Middleware as Bootstrap.
 * Setup for display. ex. set css, js, ...
 */
class Bootstrap
{
    use BootstrapTrait;

    /**
     * @param \Closure(Request): mixed $next
     * @return mixed
     */
    public function handle(Request $request, \Closure $next)
    {
        // the theme of the site (ISS03011): its views in front of Exment's, on the screens of
        // the site only, with the feature "site_theme"
        \Exceedone\Exment\Services\Site\Theme::apply();
        $this->setCssJs($request, $next);
        $this->setBackButton($request);
        // phones and tablets (ISS00357, stage 4): the class of <body>
        \Exceedone\Exment\Services\MobileLayout::applyLayout();
        // how the left menu opens, a class of <body> (ISS02958)
        \Exceedone\Exment\Services\MenuOpen::applyLayout();
        // the dark mode (ISS00357): the class of <body>
        \Exceedone\Exment\Services\DarkMode::applyLayout();
        // one set of icons (ISS00357): the class of <body>
        \Exceedone\Exment\Services\IconSet::applyLayout();

        // Registered on every request (incl. pjax/ajax) — unlike setCssJs(),
        // which early-returns for those. See setSwitchFoucStyle().
        $this->setSwitchFoucStyle();

        $response = $next($request);

        // the menu split into the settings and the site (ISS03011): the area of the page, so pjax
        // loads the whole page when a link goes to the other area (Services\Site\SiteMenu::pjaxVersion())
        if ($response instanceof \Symfony\Component\HttpFoundation\Response) {
            try {
                $version = \Exceedone\Exment\Services\Site\SiteMenu::pjaxVersion();
            } catch (\Throwable $e) {
                $version = null;
            }
            if (!is_null($version)) {
                $response->headers->set(\Exceedone\Exment\Services\Site\SiteMenu::PJAX_VERSION_HEADER, $version);
            }
        }
        return $response;
    }

    /**
     * Prevent the bootstrap-switch "flash of unstyled checkbox" (FOUC).
     *
     * Grid switch columns (input.grid-switch-*) and form switch fields
     * (input.la_checkbox) are rendered as a plain <input type="checkbox"> that
     * JavaScript later converts into a bootstrap-switch. Until that JS runs the
     * raw checkbox is painted, then morphs into a switch.
     *
     * This is emitted as an inline <style> (Admin::style, rendered inside
     * #pjax-container right before the grid content), so it:
     *   - applies from the very first paint, on full loads AND pjax navigations;
     *   - is part of the HTML, so it is never served from a stale, version-
     *     stamped common.css cache.
     * bootstrap-switch hides the same input once wrapped, so the final switch
     * and its toggle behave exactly as before.
     *
     * @return void
     */
    protected function setSwitchFoucStyle()
    {
        Ad::style('input[type="checkbox"].la_checkbox,input[type="checkbox"][class*="grid-switch-"]{position:absolute;z-index:-1;opacity:0;}');
    }

    /**
     * The "back" button at the left of the page title (ISS00363). On pjax requests as well:
     * a pjax page has a new title, and the destination is of that page.
     *
     * @param Request $request
     * @return void
     */
    protected function setBackButton(Request $request)
    {
        $url = BackButton::destinationForRequest($request);
        if (is_null($url)) {
            return;
        }
        BackButton::append($url, exmtrans('common.back'));
    }

    /**
     * Set css and js. only first request(not ajax and pjax)
     *
     * @param Request $request
     * @param \Closure $next
     * @return void
     */
    protected function setCssJs(Request $request, \Closure $next)
    {
        if ($request->ajax() || $request->pjax()) {
            return;
        }

        // A JSON response never renders a layout, so building the admin
        // CSS/JS buckets for it is pure overhead.
        if ($request->expectsJson()) {
            return;
        }

        if ($this->isStaticRequest($request)) {
            return;
        }

        Ad::navbar(function (\ExmentAdminCore\Admin\Widgets\Navbar $navbar) {
            $navbar->left(Controllers\SearchController::renderSearchHeader());
            $navbar->left(new \Exceedone\Exment\Form\Navbar\Hidden());
            $navbar->right(new \Exceedone\Exment\Form\Navbar\WorkflowTaskNav());
            // the chatbot (ISS03119): only while it is used
            $navbar->right(new \Exceedone\Exment\Form\Navbar\ByoAiChatNav());
            $navbar->right(new \Exceedone\Exment\Form\Navbar\HelpNav());
            $navbar->right(new \Exceedone\Exment\Form\Navbar\NotifyNav());
            if (DemoMode::enabled()) {
                $navbar->left(new \Exceedone\Exment\Form\Navbar\DemoModeNav());
            }
            // maintenance mode: in it, or planned
            $maintenance = \Exceedone\Exment\Form\Navbar\MaintenanceNav::make();
            if (isset($maintenance)) {
                $navbar->left($maintenance);
            }
        });
        static::setCssJsList(['lib/js/jquery-ui.min.js'], false);
        static::setCssJsList(['lib/css/jquery-ui.min.css'], true);

        static::setCssJsList(['lib/js/bignumber.min.js'], false);

        static::setCssJsList([
            // no iCheck (admin-core 2.0): the check boxes are native ones, and every
            // handler listens to the native change event
            'vendor/exment/css/common.css',
            'vendor/exment/css/workflow.css',
            'vendor/exment/css/workflow_task_navbar.css',
            'vendor/exment/css/workflow_designer.css',
            'vendor/exment/css/workflow_design_edit.css',
            'vendor/exment/css/customform.css',
            'vendor/exment/css/dashboard.css',
            'vendor/exment/codemirror/codemirror.css',
            'vendor/exment/jstree/themes/default/style.min.css',
        ], true);

        // The AdminLTE bundles are appended after everything above, so a
        // stylesheet meant to override the theme's table rules has to go
        // through csslast or it silently loses every specificity tie.
        static::setCssJsList([
            'vendor/exment/css/grid_tools.css',
            'vendor/exment/css/menu-flyout.css',
            // the favorites and the search of the menu (ISS00357): only with #exm-menu-favorites
            'vendor/exment/css/menu-favorites.css',
        ], true, true);

        // The "modern" screen design (system setting "Screen design", or
        // EXMENT_UI_DESIGN on the server). With "classic" the stylesheet is
        // not even requested. It goes after grid_tools.css because it
        // overrides that file's colors with the same selectors, and equal
        // selectors are settled by order.
        if (\Exment::isModernUi()) {
            static::setCssJsList([
                'vendor/exment/css/modern.css',
            ], true, true);
            // the dark mode (ISS00357): only the values of the variables, after modern.css
            if (\Exceedone\Exment\Services\DarkMode::on()) {
                static::setCssJsList([
                    'vendor/exment/css/modern-dark.css',
                ], true, true);
            }
            // one set of icons (ISS00357): the Lucide icons for the names of Font Awesome
            if (\Exceedone\Exment\Services\IconSet::on()) {
                static::setCssJsList([
                    \Exceedone\Exment\Services\IconSet::STYLESHEET,
                ], true, true);
            }
            // the colors of the theme of the site (ISS03011): its CSS variables over modern.css
            $themeCss = \Exceedone\Exment\Services\Site\Theme::variablesCss();
            if ($themeCss !== '') {
                Ad::style($themeCss);
            }
            // its stylesheets (theme.json "css"): after modern.css (the same selectors: the later wins)
            foreach (\Exceedone\Exment\Services\Site\Theme::cssUrls() as $themeCssUrl) {
                // @phpstan-ignore-next-line the docblock of csslast() says null; it takes a URL
                Ad::csslast($themeCssUrl);
            }
        }

        // phones and tablets with the modern design (ISS00357, stage 4): below 768px only, after modern.css
        if (\Exceedone\Exment\Services\MobileLayout::on()) {
            static::setCssJsList([
                'vendor/exment/css/modern-mobile.css',
            ], true, true);
            static::setCssJsList([
                'vendor/exment/js/mobile-layout.js',
            ], false, true);
        }

        static::setCssJsList([
            'vendor/exment/validation/jquery.validate.min.js',
            'vendor/exment/chartjs/chart.min.js',
            'vendor/exment/codemirror/codemirror.js',
            'vendor/exment/codemirror/mode/htmlmixed/htmlmixed.js',
            'vendor/exment/codemirror/mode/xml/xml.js',
            'vendor/exment/codemirror/mode/javascript/javascript.js',
            'vendor/exment/codemirror/mode/css/css.js',
            'vendor/exment/codemirror/mode/php/php.js',
            'vendor/exment/codemirror/mode/clike/clike.js',
            'vendor/exment/jquery/jquery.color.min.js',
            'vendor/exment/mathjs/math.min.js',
            'vendor/exment/js/numberformat.js',
            'vendor/exment/fullcalendar/index.global.min.js',
            'vendor/exment/fullcalendar/locales-all.global.min.js',
            'vendor/exment/fullcalendar/UltraDate.min.js',
            'vendor/exment/jstree/jstree.min.js',
            'vendor/exment/js/common_all.js',
            'vendor/exment/js/menu-flyout.js',
            // the menu split into the settings and the site (ISS03011): the whole page when the area changes
            'vendor/exment/js/site-menu.js',
            'vendor/exment/js/menu-favorites.js',
            // the date pickers made on first use: after flatpickr (admin-core), before the scripts of a page
            'vendor/exment/js/datepicker_lazy.js',
            'vendor/exment/js/common.js',
            // many YES/NO switches on one page: sized with one measurement per kind (after common.js)
            'vendor/exment/js/switch_init.js',
            // before every other handler of a submit
            'vendor/exment/js/form_limit.js',
            'vendor/exment/js/confirm_submit.js',
            'vendor/exment/js/grid_tools.js',
            'vendor/exment/js/cellstyle_preset.js',
            'vendor/exment/js/dashboard.js',
            'vendor/exment/js/file-required.js',
            'vendor/exment/js/alter-wait.js',
            'vendor/exment/js/scroll-restore.js',
            'vendor/exment/js/search.js',
            'vendor/exment/js/calc.js',
            // one shared timer for the navbar polls (ISS02824): before the two that use it
            'vendor/exment/js/navbar_poll.js',
            'vendor/exment/js/notify_navbar.js',
            'vendor/exment/js/workflow_task_navbar.js',
            'vendor/exment/js/modal.js',
            'vendor/exment/js/workflow.js',
            'vendor/exment/js/workflow_designer.js',
            'vendor/exment/js/workflow_design_edit.js',
            'vendor/exment/js/changefield.js',
            'vendor/exment/js/customcolumn.js',
            'vendor/exment/js/customformitem.js',
            'vendor/exment/js/customform.js',
            'vendor/exment/js/hasmanytable-validation.js',
            'vendor/exment/js/hasmany-copy.js',
            'vendor/exment/js/grid-input.js',
            'vendor/exment/js/preview.js',
            'vendor/exment/js/assign_me.js',
            'vendor/exment/js/paste_attach.js',
            'vendor/exment/js/quickadd.js',
            'vendor/exment/js/mention.js',
            'vendor/exment/js/comment_markdown.js',
            'vendor/exment/js/webapi.js',
            'vendor/exment/js/admin.webapi.js',
            'vendor/exment/js/getbox.js',
            'vendor/exment/js/admin.getbox.js',
            'vendor/exment/js/zxing.js',
        ], false);

        // set scripts
        $pluginPublics = Plugin::getPluginScriptStyles();
        foreach ($pluginPublics as $pluginPublic) {
            static::appendStyleScript($pluginPublic);
        }

        // get exment version
        $ver = \Exment::getExmentCurrentVersion();
        if (!isset($ver)) {
            $ver = date('YmdHis');
        }
        // @phpstan-ignore-next-line
        Ad::jslast(admin_asset('vendor/exment/js/customscript.js?ver='.$ver));

        // a save refused on its way by a firewall in front of the site (ISS02935): said as one
        // @phpstan-ignore-next-line
        Ad::jslast(admin_asset('vendor/exment/js/blocked_notice.js?ver='.$ver));
        $blockedTexts = [];
        foreach (['title', 'back_title', 'body', 'details', 'help', 'close', 'd_status', 'd_where', 'd_headers', 'd_text'] as $key) {
            $blockedTexts[$key] = exmtrans('blocked_notice.' . $key);
        }
        Ad::script('if (window.ExmentBlockedNotice) { window.ExmentBlockedNotice.start(' . json_encode([
            'texts' => $blockedTexts,
            'help' => getManualUrl('troubleshooting_firewall'),
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '); }');

        // the postal code and the company search of the forms (Services\Lookup), while one is used
        if (\Exceedone\Exment\Services\Lookup\Lookup::postalEnabled() || \Exceedone\Exment\Services\Lookup\Lookup::corporateEnabled()) {
            // @phpstan-ignore-next-line
            Ad::jslast(admin_asset('vendor/exment/js/address_lookup.js?ver='.$ver));
            Ad::script('if (window.ExmentAddressLookup) { window.ExmentAddressLookup.start(' . json_encode(\Exceedone\Exment\Services\Lookup\Lookup::scriptConfig(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . '); }');
        }

        // the log of the browser (ISS02904): only for a user who has it, nothing for the others
        if (\Exceedone\Exment\Services\LogManagement\BrowserLogs::active()) {
            // @phpstan-ignore-next-line
            Ad::jslast(admin_asset('vendor/exment/js/browser_log.js?ver='.$ver));
            Ad::script('if (window.ExmentBrowserLog) { window.ExmentBrowserLog.start(' . json_encode(\Exceedone\Exment\Services\LogManagement\BrowserLogs::scriptConfig(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . '); }');
        }

        // delete object
        $delete_confirm = trans('admin.delete_confirm');
        $confirm = trans('admin.confirm');
        $cancel = trans('admin.cancel');
        // the values every admin page gives its scripts, in one place (window.<name>; JSON, so a
        // quote or a line break in a text cannot break the script)
        $globals = [
            // the label of the QR scanner's way back (zxing.js)
            'backButton' => exmtrans('common.back_button'),
            // the cancel button of the confirm dialogs (confirm_submit.js) in the language of the user
            'exmentCancelLabel' => strval($cancel),
            // how much a form may send (form_limit.js)
            'exmentFormLimit' => \Exceedone\Exment\Services\InputCut::scriptConfig(),
            // the key of the bodies of the dashboard boxes the browser keeps (dashboard.js): a hash
            // of the user and the language, so that none of them is given back to another
            'exmentBoxCacheKey' => substr(hash('sha256', strval(\Exment::user()?->base_user_id) . '|' . app()->getLocale() . '|' . strval(config('app.key'))), 0, 16),
        ];
        $window_values = implode("\n", array_map(function ($name, $value) {
            return '    window.' . $name . ' = ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';';
        }, array_keys($globals), array_values($globals)));

        // the words as JavaScript strings: a quote in a translation or a name must not end the string
        $delete_confirmJs = esc_js_string($delete_confirm);
        $confirmJs = esc_js_string($confirm);
        $cancelJs = esc_js_string($cancel);
        $script = <<<EOT
$window_values

    ///// delete click event
    $(document).off('click', '[data-exment-delete]').on('click', '[data-exment-delete]', {}, function(ev){
        ev.preventDefault();

        // get url
        let url = $(ev.target).closest('[data-exment-delete]').data('exment-delete');

        Exment.CommonEvent.ShowSwal(url, {
            title: {$delete_confirmJs},
            confirm:{$confirmJs},
            method: 'delete',
            cancel:{$cancelJs},
        });
    });

EOT;
        Ad::script($script);
    }
}
