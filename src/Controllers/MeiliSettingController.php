<?php

namespace Exceedone\Exment\Controllers;

use ExmentAdminCore\Admin\Widgets\Form as WidgetForm;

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

    protected function setFields(WidgetForm $form): void
    {
        $form->text('meili_host', exmtrans('system.meili_host'))->help(exmtrans('system.help.meili_host'));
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
        // PDF are read by pdftotext (poppler-utils): say so when the server has none
        if (\Exceedone\Exment\Services\FileServer\TextExtractor::pdftotextPath() === null) {
            $form->descriptionHtml('<span class="text-warning meili-file-text-no-pdf"><i class="fa fa-exclamation-triangle"></i> ' . esc_html(exmtrans('system.meili_file_text_no_pdf')) . '</span>');
        }
        $form->number('meili_batch_size', exmtrans('system.meili_batch_size'))
            ->min(1)
            ->rules(['nullable', 'integer', 'min:1'])
            ->help(exmtrans('system.help.meili_batch_size'));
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
