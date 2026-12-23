<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Services\Installer\InitializeFormTrait;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\TemplateImportExport;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Enums\TemplateExportTarget;
use ExmentAdminCore\Admin\Layout\Content;
use ExmentAdminCore\Admin\Widgets\Box;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use GuzzleHttp\Client;

class TemplateController extends AdminControllerBase
{
    use InitializeFormTrait;

    public function __construct()
    {
        $this->setPageInfo(exmtrans("template.header"), exmtrans("template.header"), exmtrans("template.description"), 'fa-clone');
    }

    /**
     * Redirect legacy GET template/import and template/export to the template index.
     * Defined as a controller action (instead of a route closure) so the route table
     * stays serializable for `php artisan route:cache`.
     *
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Routing\Redirector
     */
    public function redirectIndex()
    {
        return redirect(admin_url('template'));
    }

    /**
     * Index interface.
     *
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->AdminContent($content);
        $this->exportBox($content);
        // demo mode: export only
        if (!DemoMode::enabled()) {
            $this->importBox($content);
        }
        return $content;
    }

    /**
     * search template
     */
    // @phpstan-ignore-next-line
    public function searchTemplate(Request $request)
    {
        if (System::initialized()) {
            $login_user = \Exment::user();
            if (!$login_user || !$login_user->hasPermission(Permission::SYSTEM)) {
                abort(403);
            }
            // these routes are open before the login (the install): a user who has passed the
            // password but not yet the second factor is refused as by the other pages
            if (\Exceedone\Exment\Services\Auth2factor\Auth2factorService::waiting($login_user)) {
                abort(403);
            }
        }

        // search from exment api
        // $client = new Client();

        $q = $request->get('q');
        $name = $request->get('name');
        $column = $request->get('column');
        $page = $request->get('page') ?? 1;

        // $query = [
        //     'q' => $q,
        //     'page' => $page,
        //     'maxCount' => 10,
        // ];

        try {
            // $response = $client->request('GET', config('exment.template_search_url', 'https://exment-manage.exment.net/api/template'), [
            //     'http_errors' => false,
            //     'query' => $query,
            // ]);
            // $contents = $response->getBody()->getContents();
            // $json = json_decode_ex($contents, true);

            // // create paginator
            // $paginator = new LengthAwarePaginator(
            //     collect($json['data']),
            //     $json['total'],
            //     $json['per_page'],
            //     $json['current_page']
            // );

            // $paginator->setPath(admin_urls('template', 'search'));

            // // create datalist
            // $datalist = [];
            // foreach($json['data'] as $d){
            //     $datalist[] = [
            //         'thumbnail' => array_get($d, 'value.thumbnail'),
            //         'template_name' => array_get($d, 'value.template_name'),
            //         'description' => array_get($d, 'value.description'),
            //         'author' => array_get($d, 'value.author'),
            //         'author_url' => array_get($d, 'value.author_url'),
            //     ];
            // }

            $importer = new TemplateImportExport\TemplateImporter();
            $array = $importer->getTemplates();
            if (is_null($array)) {
                $array = [];
            }
            // @phpstan-ignore-next-line
            $no_thumbnail_file = base64_encode(file_get_contents(exment_package_path('templates/noimage.png')));

            $datalist = [];
            foreach ($array as $a) {
                // get thumbnail_path
                if (isset($a['thumbnail_file'])) {
                    $thumbnail_file = $a['thumbnail_file'];
                } else {
                    $thumbnail_file = $no_thumbnail_file;
                }

                // get delete url
                if (array_get($a, 'template_type') == 'user') {
                    $delete_url = admin_urls('webapi', 'template', 'delete?template=' . array_get($a, 'template_name'));
                } else {
                    $delete_url = null;
                }

                $thumbnailExt = strtolower(pathinfo(array_get($a, 'thumbnail', ''), PATHINFO_EXTENSION));
                $mimeMap = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'];
                $mimeType = $mimeMap[$thumbnailExt] ?? 'image/png';

                $datalist[] = [
                    'id' => json_encode(['template_type' => array_get($a, 'template_type'), 'template_name' => array_get($a, 'template_name')]),
                    'title' => array_get($a, 'template_view_name'),
                    'description' => array_get($a, 'description'),
                    'author' => array_get($a, 'author'),
                    'thumbnail' => "data:{$mimeType};base64,{$thumbnail_file}",
                    'delete_url' => $delete_url,
                ];
            }

            $paginator = new LengthAwarePaginator(
                collect($datalist),
                1,
                1,
                1
            );
            // $paginator = new LengthAwarePaginator(
            //     collect($json['data']),
            //     $json['total'],
            //     $json['per_page'],
            //     $json['current_page']
            // );

            // return body and footer
            return view('exment::form.field.tile-items', [
                'paginator' => $paginator,
                'options' => $datalist,
                'name' => $name,
                'column' => $column,
            ])->render();
        } catch (\Throwable $th) {
            \Log::error($th);
            // return body and footer
            return view('exment::form.field.tile-items', [
                'paginator' => null,
                'options' => [],
                'name' => $name,
                'column' => $column,
            ])->render();
        }
    }

    /**
     * create export box
     */
    // @phpstan-ignore-next-line
    protected function exportBox(Content $content)
    {
        $form = $this->exportBoxForm();
        $content->row((new Box(exmtrans('template.header_export'), $form))->style('info'));
    }


    /**
     * create export box
     *
     * @return \ExmentAdminCore\Admin\Widgets\Form
     */
    protected function exportBoxForm()
    {
        $form = new \ExmentAdminCore\Admin\Widgets\Form();
        $form->disablePjax();
        $form->disableReset();
        $form->submitLabel(strval(exmtrans('template.submit_export')));
        $form->action(admin_url('template/export'));

        $form->descriptionHtml(exmtrans('template.description_export'));
        $form->text('template_name', exmtrans('template.template_name'))
            ->required()
            ->help(exmtrans('common.help_code'))
            ->rules(["max:64", 'regex:/'.Define::RULES_REGEX_ALPHANUMERIC_UNDER_HYPHEN.'/']);

        $form->text('template_view_name', exmtrans('template.template_view_name'))
            ->required()
            ->rules("max:64");

        $form->textarea('description', exmtrans('template.form_description'))
            ->rows(3)
            ->rules("max:1000");

        $fileOption = Define::FILE_OPTION();
        $form->image('thumbnail', exmtrans('template.thumbnail'))
            ->removable()
            ->help(exmtrans('template.help.thumbnail'). exmtrans('common.separate_word') . array_get($fileOption, 'maxFileSizeHelp'))
            ->rules('nullable|file|mimes:jpeg,gif,png')
            ->options($fileOption);

        // export target
        $form->checkbox('export_target', exmtrans('template.export_target'))
            ->options(TemplateExportTarget::transArrayFilter('template.export_target_options', TemplateExportTarget::exportOptions()))
            ->help(exmtrans('template.help.export_target'))
            ->default([TemplateExportTarget::TABLE, TemplateExportTarget::MENU])
        ;

        $form->listbox('target_tables', exmtrans('template.target_tables'))
            ->options(CustomTable::filterList()->pluck('table_view_name', 'table_name'))
            ->help(exmtrans('template.help.target_tables'))
            ->settings(['nonSelectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.nonSelectedListLabel'), 'selectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.selectedListLabel')]);
        ;

        // the plugins carried (only while the feature is on)
        if (TemplateImportExport\TemplatePlugins::enabled()) {
            $form->listbox('target_plugins', exmtrans('template.target_plugins'))
                ->options(TemplateImportExport\TemplatePlugins::options())
                ->help(exmtrans('template.plugin_help.target_plugins'))
                ->settings(['nonSelectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.nonSelectedListLabel'), 'selectedListLabel' => exmtrans('common.bootstrap_duallistbox_container.selectedListLabel')]);

            // a plugin chosen: the target "plugins" is checked too (the plugins were left out of
            // the zip when only the list was chosen)
            $pluginTarget = json_encode(TemplateExportTarget::PLUGIN);
            \Admin::script(<<<EOT
    $(document).off('change.templateExportPlugins').on('change.templateExportPlugins', 'select[name="target_plugins[]"]', function(){
        if ($(this).find('option:selected').filter(function(){ return $(this).val() !== ''; }).length === 0) {
            return;
        }
        var target = $('input[name="export_target[]"]').filter(function(){ return $(this).val() === $pluginTarget; });
        if (target.length === 0 || target.prop('checked')) {
            return;
        }
        target.prop('checked', true);
        if ($.fn.iCheck) {
            target.iCheck('update');
        }
        target.trigger('change');
    });
EOT);
        }

        $form->hidden('_token')->default(csrf_token());

        return $form;
    }

    /**
     * create import box
     */
    // @phpstan-ignore-next-line
    protected function importBox(Content $content)
    {
        $form = new \ExmentAdminCore\Admin\Widgets\Form();
        $form->disableReset();
        $form->submitLabel(strval(exmtrans('template.submit_import')));
        $form->action(admin_url('template/import'));

        $form->descriptionHtml(exmtrans('template.description_import'));
        $this->addTemplateTile($form);
        // hybrid storage (02 §16): the storage mode of the tables this import creates; offered only where available,
        // the initial choice is EXMENT_STORAGE_NEW_TABLE_MODE (NewTableStorage)
        if (app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->isOffered()) {
            $form->select('storage_mode_request', exmtrans('custom_table.storage_mode'))
                ->options([
                    \Exceedone\Exment\Enums\StorageMode::JSON => exmtrans('custom_table.storage_mode_json'),
                    \Exceedone\Exment\Enums\StorageMode::PHYSICAL => exmtrans('custom_table.storage_mode_physical'),
                ])
                ->default(\Exceedone\Exment\Services\Storage\NewTableStorage::defaultMode())
                ->help(\Exceedone\Exment\Services\Storage\NewTableStorage::formHelp());
        }
        $this->addTemplatePlugins($form);
        $form->hidden('_token')->default(csrf_token());
        // MariaDB, large tables: the others wait with their saves while a template adds a column to one
        if (!is_null($wait = \Exceedone\Exment\Services\Storage\AlterWaitNotice::templateMessage())) {
            $content->row('<div class="callout callout-warning" id="exment-alter-wait-template">' . esc_html($wait) . '</div>');
        }
        $content->row((new Box(exmtrans('template.header_import'), $form))->style('info'));
    }

    /**
     * export
     */
    // @phpstan-ignore-next-line
    public function export(Request $request)
    {
        // validation
        $form = static::exportBoxForm();
        if (($response = $form->validateRedirect($request)) instanceof \Illuminate\Http\RedirectResponse) {
            return $response;
        }


        // execute export
        return TemplateImportExport\TemplateExporter::exportTemplate(
            $request->input('template_name'),
            $request->input('template_view_name'),
            $request->input('description'),
            $request->file('thumbnail'),
            [
                'export_target' => array_filter((array)$request->input('export_target', [])),
                'target_tables' => array_filter((array)$request->input('target_tables', [])),
                'target_plugins' => array_filter((array)$request->input('target_plugins', [])),
            ]
        );
    }

    /**
     * import
     */
    // @phpstan-ignore-next-line
    public function import(Request $request)
    {
        \Exment::setTimeLimitLong();

        // upload template file and install
        try {
            $results = $this->uploadTemplateWithPlugins($request);
        } catch (InvalidZipEntryException $ex) {
            // the message is already translated and carries no attacker controlled text
            admin_toastr($ex->getMessage(), 'error');
            return back();
        } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
            admin_toastr(static::storageMessage($ex), 'error');
            return back();
        }

        // install templates selected tiles.
        if ($request->has('template')) {
            $importer = new TemplateImportExport\TemplateImporter();
            try {
                $importer->importTemplate($request->input('template'));
            } catch (\Exceedone\Exment\Exceptions\StorageConversionException $ex) {
                admin_toastr(static::storageMessage($ex), 'error');
                return back();
            }
        }

        $this->tellPlugins($results);
        admin_toastr(trans('admin.save_succeeded'));
        return back();
    }

    /**
     * The message of a template import stopped by the storage of a table. A column type that cannot change on a typed
     * table: the plain sentence (nothing was written); else a table created as physical could not be initialized (no data
     * was loaded into it, 02 §16). The internal details go to the log.
     */
    protected static function storageMessage(\Exceedone\Exment\Exceptions\StorageConversionException $ex): string
    {
        \Log::warning('[Exment] template import stopped by the storage of a table: ' . $ex->getMessage());
        // refused before anything was made: the reason alone (no table to resume on the page of the conversion)
        if ($ex instanceof \Exceedone\Exment\Exceptions\StorageTypeChangeRefusedException || $ex instanceof \Exceedone\Exment\Exceptions\TemplateRefusedException) {
            return $ex->reason();
        }
        return exmtrans('custom_table.storage_mode_failed') . ' ' . $ex->reason();
    }

    /**
     * The tables the plugins of the template uploaded work on that are not there
     * (TemplatePlugins::missingTables()).
     *
     * @var array<int, array{name: string, tables: array<int, string>}>
     */
    protected array $pluginMissingTables = [];

    /**
     * Upload a template; its plugins (TemplatePlugins) are installed as the rules say: only
     * when a system administrator chose "install the plugins too" (signed ones too).
     *
     * @return array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}>
     */
    protected function uploadTemplateWithPlugins(Request $request): array
    {
        $file = $request->file('upload_template');
        if (!$file instanceof \Illuminate\Http\UploadedFile || $file->getClientOriginalExtension() !== 'zip') {
            $this->uploadTemplate($request);
            return [];
        }
        $user = \Exment::user();
        // a checkbox: [""] when it is not checked
        $withPlugins = count(array_filter((array)$request->input('with_plugins', []))) > 0
            && isset($user) && $user->hasPermission(Permission::SYSTEM);
        $importer = (new TemplateImportExport\TemplateImporter())->withPlugins($withPlugins);
        $importer->uploadTemplate($file);
        $this->pluginMissingTables = $importer->pluginMissingTables();
        return $importer->pluginResults();
    }

    /**
     * Tell what became of the plugins of the template: those installed, and those left
     * out with why (to install them by hand).
     *
     * @param array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}> $results
     */
    protected function tellPlugins(array $results): void
    {
        // the tables created as JSON because they cannot have typed columns (NewTableStorage, M3)
        $storageNotes = array_values(\Exceedone\Exment\Services\Storage\NewTableStorage::takeNotes());
        if (count($results) === 0) {
            if (count($storageNotes) > 0) {
                $this->tellWarnings([[exmtrans('custom_table.storage_mode'), $storageNotes]]);
            }
            return;
        }
        [$installed, $leftOut] = TemplateImportExport\TemplatePlugins::messages($results);
        if (count($installed) > 0) {
            admin_info(exmtrans('template.plugins_carried'), admin_html_message(implode('<br />', array_map('esc_html', $installed))));
        }
        // the warnings are flashed once: admin_warning() keeps only the last one of a request
        $warnings = [];
        if (count($leftOut) > 0) {
            $warnings[] = [exmtrans('template.plugins_left_out'), $leftOut];
        }
        // the tables they work on that are neither on the site nor in the template
        $missing = TemplateImportExport\TemplatePlugins::missingTablesMessages($this->pluginMissingTables);
        if (count($missing) > 0) {
            $warnings[] = [exmtrans('template.plugins_missing_tables'), $missing];
        }
        if (count($storageNotes) > 0) {
            $warnings[] = [exmtrans('custom_table.storage_mode'), $storageNotes];
        }
        $this->tellWarnings($warnings);
    }

    /**
     * Flash the warnings of the import as one: the first title is the title of the box, the
     * others head their lines in it.
     *
     * @param array<int, array{0: string, 1: array<int, string>}> $warnings [title, lines]
     */
    protected function tellWarnings(array $warnings): void
    {
        if (count($warnings) === 0) {
            return;
        }
        $parts = [];
        foreach ($warnings as $index => [$title, $lines]) {
            $html = implode('<br />', array_map('esc_html', $lines));
            $parts[] = $index === 0 ? $html : '<strong>' . esc_html($title) . '</strong><br />' . $html;
        }
        admin_warning($warnings[0][0], admin_html_message(implode('<br /><br />', $parts)));
    }

    /**
     * The import box: "install the plugins too" (system administrators, while the feature is
     * on and plugin uploads are allowed on the site) and the list of the plugins of the zip
     * chosen, before it is imported. With the choice, the import asks once more, with the
     * names of the plugins, before it is sent.
     */
    // @phpstan-ignore-next-line
    protected function addTemplatePlugins($form)
    {
        if (!TemplateImportExport\TemplatePlugins::enabled()) {
            return;
        }
        $user = \Exment::user();
        if (isset($user) && $user->hasPermission(Permission::SYSTEM) && config('exment.plugin_upload_enabled', true)) {
            $form->checkbox('with_plugins', exmtrans('template.with_plugins'))
                ->options([1 => exmtrans('template.with_plugins_option')])
                ->help(exmtrans('template.plugin_help.with_plugins'));
        }
        $form->html('<div id="template-plugins-preview"></div>')->plain();

        $url = admin_url('template/plugins');
        $labels = json_encode([
            'title' => exmtrans('template.plugins_carried'),
            'none' => exmtrans('template.plugins_none'),
            'name' => exmtrans('template.plugin_name'),
            'version' => exmtrans('template.plugin_version'),
            'signed' => exmtrans('template.plugin_signed'),
            'not_signed' => exmtrans('template.plugin_not_signed'),
            'invalid' => exmtrans('template.plugin_reasons.invalid'),
            'installed' => exmtrans('template.plugin_installed_version'),
            'confirm' => exmtrans('template.plugins_confirm'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        $script = <<<EOT
    var templatePlugins = [];
    $(document).off('change.templatePlugins').on('change.templatePlugins', 'input[name="upload_template"]', function(){
        var labels = $labels;
        var box = $('#template-plugins-preview').empty();
        templatePlugins = [];
        var file = this.files && this.files[0];
        if (!file || !/\.zip$/i.test(file.name)) {
            return;
        }
        var data = new FormData();
        data.append('upload_template', file);
        data.append('_token', LA.token);
        $.ajax({url: '$url', method: 'POST', data: data, processData: false, contentType: false}).done(function(res){
            if (!res || !res.plugins) {
                return;
            }
            box.append($('<label class="control-label"></label>').text(labels.title));
            if (res.plugins.length === 0) {
                box.append($('<p></p>').text(labels.none));
                return;
            }
            templatePlugins = res.plugins;
            var table = $('<table class="table table-bordered table-condensed"></table>');
            table.append($('<tr></tr>').append($('<th></th>').text(labels.name), $('<th></th>').text(labels.version), $('<th></th>').text(labels.signed), $('<th></th>').text(labels.installed)));
            $.each(res.plugins, function(i, p){
                var signed = !p.valid ? labels.invalid : (p.signed ? labels.signed : labels.not_signed);
                table.append($('<tr></tr>').append($('<td></td>').text(p.name), $('<td></td>').text(p.version), $('<td></td>').text(signed), $('<td></td>').text(p.installed || '-')));
            });
            box.append(table);
        });
    });
    // "install the plugins too" chosen: ask once more with the names of the plugins
    $(document).off('submit.templatePlugins').on('submit.templatePlugins', 'form', function(e){
        var form = $(this);
        if (form.find('#template-plugins-preview').length === 0 || form.find('input[name="with_plugins[]"]:checked').filter(function(){ return $(this).val() !== ''; }).length === 0) {
            return;
        }
        var names = $.map(templatePlugins, function(p){ return p.valid ? (p.name + ' ' + p.version) : null; });
        if (names.length === 0) {
            return;
        }
        var labels = $labels;
        if (!window.confirm(labels.confirm + "\\n\\n" + names.join("\\n"))) {
            e.preventDefault();
            e.stopImmediatePropagation();
            return false;
        }
    });
EOT;
        \Admin::script($script);
    }

    /**
     * The plugins of a template zip, before it is imported (the import page). Only while
     * the feature is on (its endpoint answers "not found" when it is off).
     *
     * @return \Illuminate\Http\JsonResponse|\Symfony\Component\HttpFoundation\Response
     */
    public function plugins(Request $request)
    {
        if (!TemplateImportExport\TemplatePlugins::enabled()) {
            return \Exceedone\Exment\Services\Features::deny(TemplateImportExport\TemplatePlugins::FEATURE, $request);
        }
        $user = \Exment::user();
        if (!isset($user) || !$user->hasPermission(Permission::SYSTEM)) {
            abort(403);
        }
        $file = $request->file('upload_template');
        if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()) {
            return response()->json(['plugins' => null]);
        }
        return response()->json(['plugins' => TemplateImportExport\TemplatePlugins::preview(strval($file->getRealPath()))]);
    }

    /**
     * delete template
     */
    // @phpstan-ignore-next-line
    public function delete(Request $request)
    {
        // Once the system is installed, deleting templates is a system-admin action.
        // (Before initialization no login user exists yet; the install/initialize wizard runs anonymously.)
        if (System::initialized()) {
            $login_user = \Exment::user();
            if (!$login_user || !$login_user->hasPermission(Permission::SYSTEM)) {
                abort(403);
            }
            // these routes are open before the login (the install): a user who has passed the
            // password but not yet the second factor is refused as by the other pages
            if (\Exceedone\Exment\Services\Auth2factor\Auth2factorService::waiting($login_user)) {
                abort(403);
            }
        }

        // install templates selected tiles.
        if ($request->has('template')) {
            $importer = new TemplateImportExport\TemplateImporter();
            $importer->deleteTemplate($request->input('template'));
        }

        return getAjaxResponse([
            'result'  => true,
            'message' => trans('admin.delete_succeeded'),
        ]);
    }
}
