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
    use \Exceedone\Exment\Services\Installer\InitializeFormTrait;

    /** The settings of the look of the site that Appearance saves (on the system settings without it). */
    public const DESIGN_KEYS = ['site_logo', 'site_logo_mini', 'site_favicon', 'site_skin', 'site_layout', 'ui_design'];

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

        // the look of the site: the same fields as the system settings had, saved here
        $form = new \ExmentAdminCore\Admin\Widgets\Form(System::get_system_values(['initialize']));
        $form->disableReset();
        $form->action(admin_urls('appearance', 'design'));
        static::addDesignFields($form, false, admin_urls('system', 'filedelete'));
        $designForm = (new \ExmentAdminCore\Admin\Widgets\Box(exmtrans('appearance.design.header'), $form))->style('default');

        $content->row(view('exment::appearance.index', [
            'themes' => Theme::available(),
            'active' => Theme::activeName(),
            'forced' => Theme::forcedName(),
            'themeUrl' => admin_urls('appearance', 'theme'),
            'uiDesign' => \Exment::getUiDesign(),
            'skin' => strval(System::site_skin() ?: config('admin.skin')),
            'systemUrl' => admin_url('system'),
            'loginSettingUrl' => admin_url('login_setting'),
        ]));
        $content->row($designForm);
        // the settings of the theme used (theme.json "settings", ISS03027)
        $settingsBox = static::settingsBox();
        if (!is_null($settingsBox)) {
            $content->row($settingsBox);
        }
        return $content;
    }

    /**
     * The settings of the theme used on the site, when it has any.
     */
    protected static function settingsBox(): ?\ExmentAdminCore\Admin\Widgets\Box
    {
        $theme = Theme::activeName();
        $definitions = \Exceedone\Exment\Services\Site\ThemeSettings::definitions($theme);
        if (count($definitions) === 0) {
            return null;
        }
        $values = \Exceedone\Exment\Services\Site\ThemeSettings::values($theme);
        $data = [];
        foreach ($values as $key => $value) {
            $data[$key] = $definitions[$key]['type'] === 'links' ? \Exceedone\Exment\Services\Site\ThemeSettings::linksText($value) : $value;
        }
        $form = new \ExmentAdminCore\Admin\Widgets\Form($data);
        $form->disableReset();
        $form->action(admin_urls('appearance', 'settings'));
        foreach ($definitions as $key => $setting) {
            $label = Theme::localized($setting['definition'], 'label', $key);
            $help = Theme::localized($setting['definition'], 'help', '');
            switch ($setting['type']) {
                case 'textarea':
                    $field = $form->textarea($key, $label)->rows(4);
                    break;
                case 'links':
                    $field = $form->textarea($key, $label)->rows(4);
                    $help = trim($help . ' ' . exmtrans('appearance.settings.links_help', ['max' => \Exceedone\Exment\Services\Site\ThemeSettings::MAX_LINKS]));
                    break;
                case 'boolean':
                    $field = $form->switchbool($key, $label);
                    break;
                case 'color':
                    $field = $form->text($key, $label)->attribute(['placeholder' => '#0f4c81', 'pattern' => '#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})']);
                    break;
                case 'url':
                    $field = $form->text($key, $label)->attribute(['placeholder' => 'https://']);
                    break;
                default:
                    $field = $form->text($key, $label);
            }
            if ($help !== '') {
                $field->help(esc_html($help));
            }
        }
        $themes = Theme::available();
        $name = strval($themes[$theme]['label'] ?? $theme);
        return (new \ExmentAdminCore\Admin\Widgets\Box(exmtrans('appearance.settings.header', ['name' => $name]), $form))->style('default');
    }

    /**
     * Save the settings of the theme used on the site.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function settings(Request $request)
    {
        static::onlyAdministrators();
        $theme = Theme::activeName();
        if (count(\Exceedone\Exment\Services\Site\ThemeSettings::definitions($theme)) === 0) {
            return redirect(admin_url('appearance'));
        }
        \Exceedone\Exment\Services\Site\ThemeSettings::save($theme, $request->all());
        admin_toastr(exmtrans('appearance.message.settings_saved'));
        return redirect(admin_url('appearance'));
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

    /**
     * Save the look of the site: only the fields of Appearance. A logo not sent stays as it is.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function design(Request $request)
    {
        static::onlyAdministrators();
        foreach (['site_logo', 'site_logo_mini', 'site_favicon'] as $key) {
            if ($request->hasFile($key)) {
                System::{$key}($request->file($key));
            }
        }
        if ($request->has('site_skin') && in_array($request->input('site_skin'), \Exceedone\Exment\Model\Define::SYSTEM_SKIN, true)) {
            System::site_skin($request->input('site_skin'));
        }
        if ($request->has('site_layout') && array_key_exists(strval($request->input('site_layout')), \Exceedone\Exment\Model\Define::SYSTEM_LAYOUT)) {
            System::site_layout($request->input('site_layout'));
        }
        if ($request->has('ui_design') && is_null(\Exment::getUiDesignForced()) && in_array($request->input('ui_design'), \Exceedone\Exment\Model\Define::SYSTEM_UI_DESIGN, true)) {
            System::ui_design($request->input('ui_design'));
        }
        System::clearCache();
        admin_toastr(trans('admin.save_succeeded'));
        return redirect(admin_url('appearance'));
    }

    /**
     * Download a child theme of a theme (a zip of a plugin of the type theme). Nothing is written
     * on the server: the administrator changes it and adds it on the plugins page.
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function child(Request $request, string $name)
    {
        static::onlyAdministrators();
        $themes = Theme::available();
        if (!isset($themes[$name])) {
            abort(404);
        }
        $zipPath = tempnam(sys_get_temp_dir(), 'exment-theme-');
        $zip = new \ZipArchive();
        if ($zipPath === false || $zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            abort(500);
        }
        $files = Theme::childFiles($name);
        $folder = strval(json_decode($files['theme.json'], true)['name'] ?? $name . '_child');
        foreach ($files as $path => $content) {
            $zip->addFromString($folder . '/' . $path, $content);
        }
        $zip->close();
        return response()->download($zipPath, $folder . '.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    protected static function onlyAdministrators(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }
}
