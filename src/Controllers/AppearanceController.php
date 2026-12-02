<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Site\Theme;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * Appearance (ISS03011 stage 1): everything about the look of the site in one place, as
 * WordPress has it. In stage 1: the theme of the site, and the screen design and the colors
 * (still saved on the system settings, linked from here). Only the system administrators
 * (Auth\Permission, "appearance"), only with the feature "site_theme" (Features).
 */
class AppearanceController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('appearance.header'), exmtrans('appearance.header'), exmtrans('appearance.description'), 'fa-paint-brush');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        static::onlyAdministrators();
        $this->AdminContent($content);

        $content->row(view('exment::appearance.index', [
            'themes' => Theme::available(),
            'active' => Theme::activeName(),
            'forced' => Theme::forcedName(),
            'themeUrl' => admin_urls('appearance', 'theme'),
            'uiDesign' => \Exment::getUiDesign(),
            'skin' => strval(System::site_skin() ?: config('admin.skin')),
            'systemUrl' => admin_url('system'),
        ]));
        return $content;
    }

    /**
     * Choose the theme of the site.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function theme(Request $request)
    {
        static::onlyAdministrators();
        if (!is_null(Theme::forcedName())) {
            admin_toastr(exmtrans('appearance.message.forced'), 'error');
            return redirect(admin_url('appearance'));
        }
        $name = strval($request->input('theme'));
        $themes = Theme::available();
        if (!isset($themes[$name]) || count($themes[$name]['problems']) > 0) {
            admin_toastr(exmtrans('appearance.message.not_a_theme'), 'error');
            return redirect(admin_url('appearance'));
        }
        System::site_theme($name === Theme::STANDARD ? null : $name);
        System::clearCache();
        admin_toastr(exmtrans('appearance.message.chosen', ['name' => $themes[$name]['label']]));
        return redirect(admin_url('appearance'));
    }

    protected static function onlyAdministrators(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }
}
