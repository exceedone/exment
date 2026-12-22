<?php

namespace Exceedone\Exment\Middleware;

use Illuminate\Http\Request;
use ExmentAdminCore\Admin\Facades\Admin as Ad;
use Exceedone\Exment\Model\PublicForm;

/**
 * Middleware as Bootstrap, for public form.
 * Setup for display. ex. set css, js, ...
 */
class BootstrapPublicForm
{
    use BootstrapTrait;

    /**
     * @param \Closure(Request): mixed $next
     * @return mixed
     */
    public function handle(Request $request, \Closure $next)
    {
        $this->setCssJs($request, $next);

        return $next($request);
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

        if ($this->isStaticRequest($request)) {
            return;
        }

        static::setCssJsList(['lib/js/jquery-ui.min.js'], false);
        static::setCssJsList(['lib/css/jquery-ui.min.css'], true);
        static::setCssJsList(['lib/js/bignumber.min.js'], false);

        static::setCssJsList([
            'vendor/exment/css/common.css',
            // move to publicform
            //'vendor/exment/css/publicform.css',
            'vendor/exment/codemirror/codemirror.css',
            'vendor/exment/jstree/themes/default/style.min.css',
        ], true);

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
            // the date pickers made on first use: after flatpickr (admin-core), before the scripts of a page
            'vendor/exment/js/datepicker_lazy.js',
            'vendor/exment/js/common.js',
            // many YES/NO switches on one page: sized with one measurement per kind (after common.js)
            'vendor/exment/js/switch_init.js',
            'vendor/exment/js/form_limit.js',
            'vendor/exment/js/file-required.js',
            'vendor/exment/js/calc.js',
            'vendor/exment/js/modal.js',
            'vendor/exment/js/changefield.js',
            'vendor/exment/js/webapi.js',
            'vendor/exment/js/publicform.webapi.js',
            'vendor/exment/js/getbox.js',
            'vendor/exment/js/publicform.getbox.js',
        ], false);
        // Get public form and set style script ----------------------------------------------------
        // Now, this function calls from PublicForm's. Because We want to call same timing preview and real form.
        // $public_form = PublicForm::getPublicFormByRequest();
        // static::setPublicFormCssJs($public_form);
    }


    /**
     * @return void
     */
    public static function setPublicFormCssJs(?PublicForm $public_form)
    {
        if ($public_form) {
            foreach ($public_form->getCssJsPlugins() as $plugin) {
                static::appendStyleScript($plugin, true);
            }

            if (!is_null($css = $public_form->getOption("custom_css"))) {
                // custom_css is intentional, but it must stay inside the <style> block:
                // css_clean() neutralizes any "</style>" breakout that would escalate the
                // documented CSS injection (JVN#92835104) into stored XSS.
                Ad::style(css_clean($css));
            }
            if (!is_null($js = $public_form->getOption("custom_js"))) {
                Ad::script($js);
            }
        }

        static::setCssJsList([
            'vendor/exment/js/customscript.js',
        ], false, true);
    }
}
