<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Meili\MeiliStatus;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;
use Illuminate\Http\Request;

/**
 * The settings of the full-text search (Meilisearch; the system settings of the group "meili"),
 * once on the detail page of the system settings (#2157). Services\Meili\MeiliConfig reads
 * them by their names.
 */
class MeiliSettingController extends SystemSettingPageControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('system.meili'), exmtrans('system.meili'), exmtrans('system.meili_description'), 'fa-search');
    }

    /**
     * The state of the search in plain words, what to do, and the commands to paste (ISS02836),
     * above the settings.
     *
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->AdminContent($content);
        $checks = MeiliStatus::checks();
        $content->row(view('exment::meili_setting.status', [
            'checks' => $checks,
            'overall' => MeiliStatus::overall($checks),
            'basePath' => base_path(),
            'tables' => MeiliStatus::searchableTables(),
        ]));
        // the settings, as on the other pages of the system settings
        $box = new \ExmentAdminCore\Admin\Widgets\Box($this->title(), $this->form());
        $box->tools(new \Exceedone\Exment\Form\Tools\SystemChangePageMenu());
        $content->row($box);
        return $content;
    }

    /**
     * [Test the connection]: the checks again, the result as a message.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function test(Request $request)
    {
        $checks = MeiliStatus::checks();
        $overall = MeiliStatus::overall($checks);
        $failed = array_values(array_filter($checks, fn ($check) => explode('_', $check['state'])[0] === MeiliStatus::NG));
        if ($overall === MeiliStatus::NG) {
            admin_toastr(exmtrans('meili_status.test_ng', ['what' => $failed[0]['text'] ?? '']), 'error');
        } else {
            admin_toastr(exmtrans($overall === MeiliStatus::OK ? 'meili_status.test_ok' : 'meili_status.test_warn'));
        }
        return redirect()->to(admin_url('meili_setting'));
    }

    /**
     * [Build the index]: every table searched sent to be indexed again (refused when the server
     * cannot be used).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function reindex(Request $request)
    {
        $checks = MeiliStatus::checks();
        $blocking = array_filter($checks, fn ($check) => in_array($check['key'], ['sdk', 'host', 'reach', 'key'], true) && $check['state'] === MeiliStatus::NG);
        if (count($blocking) > 0) {
            admin_toastr(exmtrans('meili_status.reindex_cannot'), 'error');
            return redirect()->to(admin_url('meili_setting'));
        }
        $count = MeiliStatus::reindex();
        admin_toastr(exmtrans('meili_status.reindex_sent', ['count' => $count]));
        return redirect()->to(admin_url('meili_setting'));
    }

    protected function uri(): string
    {
        return 'meili_setting';
    }

    protected function group(): string
    {
        return 'meili';
    }

    protected function title(): string
    {
        return exmtrans('system.meili');
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->text('meili_host', exmtrans('system.meili_host'))->help(exmtrans('system.help.meili_host'));
        $form->password('meili_key', exmtrans('system.meili_key'))->help(exmtrans('system.help.meili_key'));
        $form->text('meili_index', exmtrans('system.meili_index'))->help(exmtrans('system.help.meili_index'));
        $form->switchbool('meili_global_search', exmtrans('system.meili_global_search'))->help(exmtrans('system.help.meili_global_search'));
        $form->switchbool('meili_realtime_sync', exmtrans('system.meili_realtime_sync'))->help(exmtrans('system.help.meili_realtime_sync'));
        $form->number('meili_batch_size', exmtrans('system.meili_batch_size'))
            ->min(1)
            ->rules(['nullable', 'integer', 'min:1'])
            ->help(exmtrans('system.help.meili_batch_size'));
        $form->switchbool('queue_by_cron', exmtrans('system.queue_by_cron'))->help(exmtrans('system.help.queue_by_cron'));
        $form->switchbool('meili_repair_enabled', exmtrans('system.meili_repair_enabled'))->help(exmtrans('system.help.meili_repair_enabled'));
        $form->text('meili_repair_at', exmtrans('system.meili_repair_at'))
            ->rules(['nullable', 'regex:/^([01][0-9]|2[0-3]):[0-5][0-9]$/'])
            ->help(exmtrans('system.help.meili_repair_at'));
        $form->select('meili_filter_mode', exmtrans('system.meili_filter_mode'))
            ->options(['override' => exmtrans('system.meili_filter_mode_options.override'), 'manual' => exmtrans('system.meili_filter_mode_options.manual')])
            ->default('override')
            ->disableClear()
            ->help(exmtrans('system.help.meili_filter_mode'));
    }
}
