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
        // below the settings, the reading of the files of before (the database search only): a box
        // of its own, as a form inside the form of the settings would be dropped
        if (\Exceedone\Exment\Services\Meili\FileTextDb::searched()) {
            $content->row(new \ExmentAdminCore\Admin\Widgets\Box(exmtrans('system.meili_file_text_backfill'), static::backfillHtml()));
        }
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

    /**
     * Turning the text of the files on or off changes what the index searches and what the
     * documents carry: the settings of the index are sent again and every table is indexed again.
     *
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector|\Symfony\Component\HttpFoundation\Response
     * @throws \Throwable
     */
    public function post(\Illuminate\Http\Request $request)
    {
        $before = \Exceedone\Exment\Services\Meili\FileText::enabled();
        $response = parent::post($request);
        \Exceedone\Exment\Model\System::clearCache();
        if ($before !== \Exceedone\Exment\Services\Meili\FileText::enabled()) {
            static::refreshForFileText();
        }
        return $response;
    }

    /** The settings of the index again, and every indexable table again. */
    public static function refreshForFileText(): void
    {
        try {
            \Exceedone\Exment\Jobs\ApplyMeiliSettingsJob::dispatch();
            foreach (\Exceedone\Exment\Model\CustomTable::allRecords() as $table) {
                if (\Exceedone\Exment\Services\Meili\ExmentIndexer::isIndexable($table)) {
                    \Exceedone\Exment\Jobs\ReindexMeiliTableJob::dispatchUnlessBlocking($table->table_name);
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('[Meili] the index could not be refreshed for the text of the files: ' . $e->getMessage());
        }
    }

    /**
     * [前からのファイルを読みこむ]: the files attached before the search of the attachments on the
     * database was turned on, from the first one; a first step now, the rest by the schedule.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function fileTextBackfill(\Illuminate\Http\Request $request)
    {
        if (!\Exceedone\Exment\Services\Meili\FileTextDb::enabled()) {
            admin_toastr(exmtrans('system.meili_file_text_backfill_off'), 'warning');
            return redirect(admin_url($this->uri()));
        }
        \Exceedone\Exment\Services\Meili\FileTextBackfill::start();
        // with a queue of "sync" the files are read in this request: a few only, the rest by the schedule
        $limit = config('queue.default') === 'sync' ? \Exceedone\Exment\Services\Meili\FileTextBackfill::SYNC_LIMIT : \Exceedone\Exment\Services\Meili\FileTextBackfill::DEFAULT_LIMIT;
        $queued = \Exceedone\Exment\Services\Meili\FileTextBackfill::step($limit);
        admin_toastr(exmtrans('system.meili_file_text_backfill_started', ['count' => number_format($queued)]));
        return redirect(admin_url($this->uri()));
    }

    /** The state of the reading of the files of before, and its button. */
    protected static function backfillHtml(): string
    {
        $progress = \Exceedone\Exment\Services\Meili\FileTextBackfill::progress();
        $state = \Exceedone\Exment\Services\Meili\FileTextBackfill::state();
        $line = exmtrans('system.meili_file_text_backfill_progress', ['kept' => number_format($progress['kept']), 'total' => number_format($progress['total'])]);
        if ($state['running']) {
            $line .= ' ' . exmtrans('system.meili_file_text_backfill_running');
        }
        return '<div class="meili-file-text-backfill">'
            . '<p class="text-muted">' . esc_html(exmtrans('system.meili_file_text_backfill_help')) . '</p>'
            . '<p class="meili-file-text-backfill-progress">' . esc_html($line) . '</p>'
            . '<form method="POST" action="' . esc_html(admin_url('meili_setting/file-text-backfill')) . '" onsubmit="return confirm(this.dataset.confirm);" data-confirm="' . esc_html(exmtrans('system.meili_file_text_backfill_confirm')) . '">'
            . '<input type="hidden" name="_token" value="' . esc_html(csrf_token()) . '">'
            . '<button type="submit" class="btn btn-default meili-file-text-backfill-button"><i class="fa fa-refresh"></i> ' . esc_html(exmtrans('system.meili_file_text_backfill')) . '</button>'
            . '</form></div>';
    }

    /**
     * The address of a server the site did not set itself is not shown (MeiliStatus::hostShown):
     * the field is empty, and saving it empty keeps the address of the server.
     *
     * @return array<string, mixed>
     */
    protected function values(): array
    {
        $values = parent::values();
        if (!MeiliStatus::hostShown()) {
            $values['meili_host'] = '';
        }
        return $values;
    }

    protected function setFields(WidgetForm $form): void
    {
        $form->text('meili_host', exmtrans('system.meili_host'))->help(exmtrans(MeiliStatus::hostShown() ? 'system.help.meili_host' : 'system.help.meili_host_hidden'));
        $form->password('meili_key', exmtrans('system.meili_key'))->help(exmtrans('system.help.meili_key'));
        $form->text('meili_index', exmtrans('system.meili_index'))->help(exmtrans('system.help.meili_index'));
        $form->switchbool('meili_global_search', exmtrans('system.meili_global_search'))->help(exmtrans('system.help.meili_global_search'));
        $form->switchbool('meili_realtime_sync', exmtrans('system.meili_realtime_sync'))->help(exmtrans('system.help.meili_realtime_sync'));
        $form->switchbool('meili_file_text', exmtrans('system.meili_file_text'))->help(exmtrans('system.help.meili_file_text', [
            'files' => \Exceedone\Exment\Services\Meili\FileText::MAX_FILES,
            'mb' => intdiv(\Exceedone\Exment\Services\Meili\FileText::MAX_FILE_BYTES, 1024 * 1024),
            'chars' => number_format(\Exceedone\Exment\Services\Meili\FileText::MAX_CHARS),
        ]));
        // without Meilisearch, the attachments are searched on the database: with LIKE on MariaDB
        // and the others (no ngram parser), slow with much text (ISS02836)
        if (\Exceedone\Exment\Services\Meili\FileTextDb::mode() === 'like') {
            $form->descriptionHtml('<span class="text-muted meili-file-text-db-like"><i class="fa fa-info-circle"></i> ' . esc_html(exmtrans('system.meili_file_text_db_like')) . '</span>');
        }
        // the files attached before it was turned on: read by a button (or exment:file-text-backfill)
        if (\Exceedone\Exment\Services\Meili\FileTextDb::searched()) {
            $form->descriptionHtml('<span class="text-muted meili-file-text-backfill-note"><i class="fa fa-info-circle"></i> ' . esc_html(exmtrans('system.meili_file_text_backfill_note')) . '</span>');
        }
        // PDF are read by pdftotext (poppler-utils): say so when the server has none
        if (\Exceedone\Exment\Services\FileServer\TextExtractor::pdftotextPath() === null) {
            $form->descriptionHtml('<span class="text-warning meili-file-text-no-pdf"><i class="fa fa-exclamation-triangle"></i> ' . esc_html(exmtrans('system.meili_file_text_no_pdf')) . '</span>');
        }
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
