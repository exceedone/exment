<?php

namespace Exceedone\Exment\Services\TemplateImportExport;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CellStylePreset;
use Exceedone\Exment\Model\RoleGroup;
use Exceedone\Exment\Model\Dashboard;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\Workflow;
use Exceedone\Exment\Enums\ExportImportLibrary;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Exceptions\InvalidZipEntryException;
use Exceedone\Exment\Services\DataImportExport;
use Exceedone\Exment\Services\ZipService;
use Exceedone\Exment\Services\DataImportExport\Formats\FormatBase;
use Exceedone\Exment\Storage\Disk\TemplateDiskService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use ZipArchive;

/**
 * Import Template
 */
class TemplateImporter
{
    // @phpstan-ignore-next-line
    protected $diskService;

    /** "install the plugins too" was chosen (TemplatePlugins). */
    protected bool $withPlugins = false;

    /** From the console (exment:template-import --with-plugins). */
    protected bool $console = false;

    /**
     * What became of the plugins of the template uploaded last (TemplatePlugins::install()).
     *
     * @var array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}>
     */
    protected array $pluginResults = [];

    /**
     * @var array<int, array{name: string, tables: array<int, string>}>
     */
    protected array $pluginMissingTables = [];

    public function __construct()
    {
        $this->diskService = new TemplateDiskService();
    }

    /** @var string|null storage mode of the tables this import creates ('physical' or null/'json'); see storageModeOfImport() */
    protected $storageMode = null;

    /** @var string|null the uuid of the plugin the tables this import creates are made for (PluginTableStorage) */
    protected $creatorPlugin = null;

    /**
     * The plugin the tables this import creates are made for (the templates in the zip of a plugin). Without it, the
     * plugin whose class called the import, if any.
     */
    public function setCreatorPlugin(?string $pluginUuid): self
    {
        $this->creatorPlugin = $pluginUuid;
        return $this;
    }

    /**
     * @var bool|null whether the tables this import creates in typed columns keep no JSON copy (CLEANED); null: as the
     *                code that imports is (PhysicalOnlyDefault::forCaller: the site, or the config.json of a plugin)
     */
    protected $physicalOnly = null;

    /**
     * Whether the tables this import creates in typed columns keep no JSON copy of their single-valued columns (the
     * templates in the zip of a plugin: PhysicalOnlyDefault::forPluginConfig of its config.json). Null: the default.
     */
    public function setPhysicalOnly(?bool $physicalOnly): self
    {
        $this->physicalOnly = $physicalOnly;
        return $this;
    }

    /** @var array<string, string> notes for the administrator about the storage of the tables created, by table name */
    protected $storageNotes = [];

    /**
     * Notes for the administrator about the storage of the tables the last import created (NewTableStorage).
     *
     * @return array<string, string>
     */
    public function storageNotes(): array
    {
        return $this->storageNotes;
    }

    /**
     * The storage mode for the tables this import creates (02 §16). Existing tables keep their mode.
     */
    public function setStorageMode(?string $mode): self
    {
        $this->storageMode = $mode;
        return $this;
    }

    /**
     * The mode of the tables this import creates: the explicit setter, else the submitted form field,
     * else the default of the site (NewTableStorage: every way into import() - the screen, the console,
     * the packs, MCP - follows the same setting). The tables a plugin creates (called by a class of a plugin, or the
     * templates in the zip of a plugin) follow that setting only when the plugin says it is ready for the typed columns
     * ("storage_column_ready": true in its config.json) or asks for NewTableStorage::SITE_DEFAULT; otherwise JSON.
     */
    protected function storageModeOfImport(): string
    {
        // a plugin asked for the default of the site
        if ($this->storageMode === \Exceedone\Exment\Services\Storage\NewTableStorage::SITE_DEFAULT) {
            return \Exceedone\Exment\Services\Storage\NewTableStorage::defaultMode();
        }
        // the tables a plugin creates (its setup, its upgrade): JSON unless its config.json says it is ready for the
        // typed columns - a plugin that cannot be checked may write the JSON of its own tables straight (ISS00064 D-7)
        if (is_null($this->storageMode) && \Exceedone\Exment\Services\Storage\NewTableStorage::calledFromPlugin()) {
            return \Exceedone\Exment\Services\Storage\NewTableStorage::forCallingPlugin() === \Exceedone\Exment\Services\Storage\NewTableStorage::SITE_DEFAULT
                ? \Exceedone\Exment\Services\Storage\NewTableStorage::defaultMode()
                : \Exceedone\Exment\Enums\StorageMode::JSON;
        }
        return \Exceedone\Exment\Services\Storage\NewTableStorage::resolve($this->storageMode ?? request()->input('storage_mode_request'));
    }

    /**
     * A template imported again (or the update of a pack) must not change the type of a column of a table whose values
     * are in typed columns (PhysicalColumnLifecycle refuses it): checked for the whole template first, so that the
     * import stops before anything is written, with what to do.
     *
     * @param array<string, mixed> $json
     * @throws \Exceedone\Exment\Exceptions\StorageTypeChangeRefusedException
     */
    public static function assertNoTypeChangeOnTypedTables(array $json): void
    {
        if (!\Exceedone\Exment\Services\Storage\TableStorage::installed()) {
            return;
        }
        foreach ((array)array_get($json, 'custom_tables', []) as $tableJson) {
            if (!is_array($tableJson) || is_nullorempty(array_get($tableJson, 'table_name'))) {
                continue;
            }
            $table = CustomTable::getEloquent(strval(array_get($tableJson, 'table_name')));
            if (!($table instanceof CustomTable) || \Exceedone\Exment\Services\Storage\TableStorage::fresh($table)->isJson()) {
                continue;
            }
            foreach ((array)array_get($tableJson, 'custom_columns', []) as $columnJson) {
                if (!is_array($columnJson) || !array_key_exists('column_type', $columnJson) || is_nullorempty(array_get($columnJson, 'column_name'))) {
                    continue;
                }
                $column = \Exceedone\Exment\Model\CustomColumn::getEloquent(strval($columnJson['column_name']), $table);
                if (isset($column) && strval($columnJson['column_type']) !== strval($column->column_type)) {
                    $message = \Exceedone\Exment\Services\Storage\PhysicalColumnLifecycle::typeChangeRefusal($column, strval($column->column_type), strval($columnJson['column_type']))
                        . ' ' . strval(exmtrans('custom_column.storage_type_change_refused_import'));
                    throw new \Exceedone\Exment\Exceptions\StorageTypeChangeRefusedException($message, [
                        'table' => $table->table_name,
                        'column' => $column->column_name,
                        'reason' => 'a template would change the type of a column of a typed table',
                    ]);
                }
            }
        }
    }

    /**
     * Claim the tables this import CREATED to be made physical, right after the transaction that made them (their
     * columns are finished afterwards): their data is closed until initializeCreatedAsPhysical() publishes them, so a
     * request that writes a row meanwhile waits (503 with Retry-After) instead of leaving the table JSON. System tables
     * are not claimed (NewTableStorage::apply decides them).
     *
     * @param array<int, string> $table_names
     * @param bool $byExment the tables of a template of Exment itself (the system template at the install and the
     *                       update, the system performance log): they keep the JSON copy in 8.0.0, as the system tables
     */
    protected function claimCreatedAsPhysical(array $table_names, bool $byExment = false): void
    {
        if (empty($table_names) || $this->storageModeOfImport() !== \Exceedone\Exment\Enums\StorageMode::PHYSICAL) {
            return;
        }
        $initializer = app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class);
        if (!$initializer->isOffered()) {
            return;
        }
        foreach ($table_names as $table_name) {
            $table = static::createdTable($table_name);
            // a system table: only while it is new, decided by NewTableStorage::apply
            if (\Exceedone\Exment\Services\Storage\ConversionEligibility::isSystemTable($table)) {
                continue;
            }
            $initializer->claimNew($table, \Exceedone\Exment\Services\Storage\NewTableStorage::actor(), $this->physicalOnlyOf($byExment));
        }
        System::clearCache();
    }

    /**
     * A table this import has just created, read from the database (not the cache of the tables, which may hold the
     * list from before the import): never skipped. Not found: an error.
     *
     * @throws \Exceedone\Exment\Exceptions\StorageConversionException
     */
    protected static function createdTable(string $table_name): CustomTable
    {
        System::clearCache();
        $table = CustomTable::query()->where('table_name', $table_name)->first();
        if (!($table instanceof CustomTable)) {
            throw new \Exceedone\Exment\Exceptions\StorageConversionException('the table ' . $table_name . ' made by this import was not found', ['table' => $table_name]);
        }
        return $table;
    }

    /** Whether the tables this import creates in typed columns keep no JSON copy (null: as the caller is). */
    protected function physicalOnlyOf(bool $byExment): ?bool
    {
        // the tables Exment itself makes (its system template: information, ...) keep the copy in 8.0.0; only the tables
        // the users make (the screen, the templates and packs they import, Studio, MCP, plugins that say so) do not
        if ($byExment) {
            return \Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forcedForSystemTables();
        }
        return $this->physicalOnly ?? \Exceedone\Exment\Services\Storage\PhysicalOnlyDefault::forCaller();
    }

    /**
     * Initialize the tables this import CREATED as physical, once their columns exist (schema only; the
     * data of a template is loaded afterwards by the caller). A failure throws so that no data is loaded
     * into a table whose schema is not ready; the table stays initializing and is resumed on the conversion screen.
     *
     * @param array<int, string> $table_names
     * @param bool $byExment the tables of a template of Exment itself
     */
    protected function initializeCreatedAsPhysical(array $table_names, bool $byExment = false): void
    {
        if (empty($table_names) || $this->storageModeOfImport() !== \Exceedone\Exment\Enums\StorageMode::PHYSICAL) {
            return;
        }
        if (!app(\Exceedone\Exment\Services\Storage\PhysicalTableInitializer::class)->isOffered()) {
            throw new \Exceedone\Exment\Exceptions\StorageConversionException(\Exceedone\Exment\Services\Storage\ConversionSwitch::unavailableMessage('custom_table.storage_mode_unavailable'), []);
        }
        // every table is initialized even when one fails; the first failure is thrown at the end (a table whose
        // initialization failed is released by NewTableStorage::apply: a JSON table that takes rows)
        $failure = null;
        foreach ($table_names as $table_name) {
            // a system table too (8.0): only while it is new and empty, and it stays JSON when it cannot be initialized
            try {
                $table = static::createdTable($table_name);
                $note = \Exceedone\Exment\Services\Storage\NewTableStorage::apply($table, \Exceedone\Exment\Enums\StorageMode::PHYSICAL, \Exceedone\Exment\Services\Storage\NewTableStorage::actor(), $this->physicalOnlyOf($byExment));
            } catch (\Throwable $ex) {
                $failure = $failure ?? $ex;
                continue;
            }
            if (isset($note)) {
                $this->storageNotes[$table_name] = $note;
            }
        }
        System::clearCache();
        if (!is_null($failure)) {
            throw $failure;
        }
    }
    /**
     * Install the plugins the template carries too, signed or not (only a system
     * administrator, or the console, may: TemplatePlugins::install()).
     *
     * @return $this
     */
    public function withPlugins(bool $withPlugins, bool $console = false)
    {
        $this->withPlugins = $withPlugins;
        $this->console = $console;
        return $this;
    }

    /**
     * @return array<int, array{name: string, version: string, signed: bool, installed: bool, reason: string|null, detail: string|null}>
     */
    public function pluginResults(): array
    {
        return $this->pluginResults;
    }

    /**
     * The tables the plugins of the template work on that are neither on the site nor in the
     * template (TemplatePlugins::missingTables()).
     *
     * @return array<int, array{name: string, tables: array<int, string>}>
     */
    public function pluginMissingTables(): array
    {
        return $this->pluginMissingTables;
    }

    /**
     * get template list (get from app folder and vendor/exceedone/exment/templates)
     */
    // @phpstan-ignore-next-line
    public function getTemplates()
    {
        return array_merge($this->getUserTemplates(), $this->getLocalTemplates());
    }

    /**
     * Import template (from display. select item)
     */
    // @phpstan-ignore-next-line
    public function importTemplate($importKeys)
    {
        try {
            $importKeys = (array)$importKeys;

            $items = $this->getTemplates();
            foreach (array_filter($importKeys) as $importKey) {
                $item = collect($items)->first(function ($item) use ($importKey) {
                    $importItem = json_decode_ex($importKey, true);
                    // @phpstan-ignore-next-line
                    return array_get($item, 'template_type') == array_get($importItem, 'template_type')
                        // @phpstan-ignore-next-line
                        && array_get($item, 'template_name') == array_get($importItem, 'template_name');
                });
                if (!isset($item)) {
                    continue;
                }
                $templateName = array_get($item, 'template_name');

                $this->diskService->initDiskService($templateName);

                // if local item
                if (array_get($item, 'template_type') == 'local') {
                    $templates_path = $this->getTemplatePath();
                    if (!isset($templateName)) {
                        continue;
                    }

                    $path = "$templates_path/$templateName/config.json";

                    // If file not exists
                    if (!File::exists($path)) {
                        // TODO:Error
                    }
                    $this->importFromFile(File::get($path), [
                        'basePath' => "$templates_path/$templateName",
                    ]);
                }

                // if crowd
                if (array_get($item, 'template_type') == 'user') {
                    $this->diskService->isNeedDownload = true;
                    $this->diskService->syncFromDisk();
                    $path = path_join($this->diskService->localSyncDiskItem()->dirFullPath(), $templateName, 'config.json');

                    if (!File::exists($path)) {
                        continue;
                    }

                    $this->importFromFile(File::get($path), [
                        'basePath' => path_join($this->diskService->localSyncDiskItem()->dirFullPath(), $templateName),
                    ]);
                }
            }
        } finally {
            if (isset($this->diskService)) {
                $this->diskService->deleteTmpDirectory();
            }
        }
    }


    /**
     * Get json from zip
     */
    // @phpstan-ignore-next-line
    public function getJsonFromZip($uploadFile)
    {
        try {
            list($json, $tmpfolderpath, $fullpath, $config_path, $thumbnail_path) = $this->extractZip($uploadFile);
            return $json;
        } catch (\Exception $ex) {
            throw $ex;
        } finally {
            // delete zip
            if (isset($tmpfolderpath)) {
                File::deleteDirectory($tmpfolderpath);
            }

            if (isset($fullpath)) {
                File::delete($fullpath);
                //unlink($fullpath);
            }

            $this->diskService->deleteTmpDirectory();
        }
    }

    /**
     * Delete template (from display. select item)
     */
    // @phpstan-ignore-next-line
    public function deleteTemplate($teplate_name)
    {
        // one folder name: no separator, not "." or ".."
        if (!is_string($teplate_name)
            || $teplate_name === ''
            || $teplate_name === '.'
            || $teplate_name === '..'
            || strpos($teplate_name, '/') !== false
            || strpos($teplate_name, '\\') !== false) {
            return;
        }

        // a folder of the user template disk (the system templates are not on it). Matched
        // with the folders, not the names in config.json, so that an upload whose
        // config.json is broken can be removed too.
        $diskItem = $this->diskService->diskItem();
        $disk = $diskItem->disk();

        if (!in_array($teplate_name, $disk->directories(), true)) {
            return;
        }

        $disk->deleteDirectory($teplate_name);
    }


    /**
     * get user uploaded template list (get from storage folder)
     */
    // @phpstan-ignore-next-line
    protected function getUserTemplates()
    {
        $templates = [];

        $diskItem = $this->diskService->diskItem();
        $disk = $diskItem->disk();

        $directories = $disk->directories();
        foreach ($directories as $templates_path) {
            $path = path_join($templates_path, "config.json");
            if (!$disk->exists($path)) {
                continue;
            }

            $locale = \App::getLocale();
            try {
                // @phpstan-ignore-next-line
                $dirname = pathinfo($path)['dirname'];
                $json = json_decode_ex($disk->get($path), true);
                // merge language file
                $langpath = "$dirname/lang/$locale/lang.json";
                if ($disk->exists($langpath)) {
                    $lang = json_decode_ex($disk->get($langpath), true);
                    $json = $this->mergeTemplate($json, $lang);
                }
                // add thumbnail
                if (isset($json['thumbnail'])) {
                    $thumbnail_path = path_join($dirname, $json['thumbnail']);
                    if ($disk->exists($thumbnail_path)) {
                        $json['thumbnail_file'] = base64_encode($disk->get($thumbnail_path));
                    }
                }

                $json['template_type'] = 'user';
                $templates[] = $json;
            } catch (\Exception $exception) {
                //TODO:error handling
            }
        }

        return $templates;
    }

    /**
     * get local template list (get from storage folder)
     */
    // @phpstan-ignore-next-line
    protected function getLocalTemplates()
    {
        $templates = [];

        $templates_path = $this->getTemplatePath();
        $paths = File::glob("$templates_path/*/config.json");
        $locale = \App::getLocale();
        foreach ($paths as $path) {
            try {
                // @phpstan-ignore-next-line
                $dirname = pathinfo($path)['dirname'];
                $json = json_decode_ex(File::get($path), true);
                // merge language file
                $langpath = "$dirname/lang/$locale/lang.json";
                if (File::exists($langpath)) {
                    $lang = json_decode_ex(File::get($langpath), true);
                    $json = $this->mergeTemplate($json, $lang);
                }
                // add thumbnail
                if (isset($json['thumbnail'])) {
                    $thumbnail_fullpath = path_join($dirname, $json['thumbnail']);
                    if (File::exists($thumbnail_fullpath)) {
                        // @phpstan-ignore-next-line
                        $json['thumbnail_file'] = base64_encode(file_get_contents($thumbnail_fullpath));
                    }
                }

                $json['template_type'] = 'local';
                $templates[] = $json;
            } catch (\Exception $exception) {
                //TODO:error handling
            }
        }

        return $templates;
    }


    /**
     * Import System template (from command)
     */
    // @phpstan-ignore-next-line
    public function importSystemTemplate($is_update = false)
    {
        // get vendor folder
        $templates_base_path = exment_package_path('system_template');
        $path = "$templates_base_path/config.json";

        // If file not exists
        if (!File::exists($path)) {
            // TODO:Error
        }

        $this->importFromFile(File::get($path), [
            'system_flg' => true,
            'is_update' => $is_update,
            'basePath' => $templates_base_path,
        ]);
    }

    /**
     * System performance log: make what the log needs, only when the log is on.
     * A site that never turns the log on gets no table and no empty menu.
     *
     * - the table "System Performance Log" (and its menu under "Admin Setting") when it is not there yet
     * - with $addMenu (the log has just been turned on), its menu when the table is there but the menu is not:
     *   the update removes the menu of a log that was never used (2026_11_17_000000_remove_unused_system_logs_menu)
     *
     * @param bool $addMenu
     * @return bool true when something was made now
     */
    public static function importSystemLogsTemplateIfEnabled(bool $addMenu = false): bool
    {
        if (!boolval(System::logging_toggle_available())) {
            return false;
        }

        if (!CustomTable::where('table_name', SystemTableName::SYSTEM_LOGS)->exists()) {
            (new self())->importSystemLogsTemplate();
            return true;
        }

        if ($addMenu && !Menu::where('menu_name', SystemTableName::SYSTEM_LOGS)->where('menu_type', MenuType::TABLE)->exists()) {
            (new self())->importSystemLogsMenu();
            return true;
        }

        return false;
    }

    /**
     * Make only the menu of the template "System Performance Log" (the table is left as it is).
     *
     * @return void
     */
    protected function importSystemLogsMenu()
    {
        $templates_base_path = exment_package_path('templates/system_logs');
        $json = $this->getMergeJson(File::get("$templates_base_path/config.json"), [
            'basePath' => $templates_base_path,
        ]);

        $this->import(['admin_menu' => array_get($json, 'admin_menu', [])], true);
    }

    // @phpstan-ignore-next-line
    public function importSystemLogsTemplate($is_update = false)
    {
        // get vendor folder
        $templates_base_path = exment_package_path('templates/system_logs');
        $path = "$templates_base_path/config.json";

        // If file not exists
        if (!File::exists($path)) {
            // TODO:Error
        }

        $this->importFromFile(File::get($path), [
            'system_flg' => true,
            'is_update' => $is_update,
            'basePath' => $templates_base_path,
        ]);
    }

    /**
     * Upload template and import (from display)
     */
    // @phpstan-ignore-next-line
    public function uploadTemplate($uploadFile)
    {
        $this->pluginResults = [];
        $this->pluginMissingTables = [];
        try {
            list($json, $tmpfolderpath, $fullpath, $config_path, $thumbnail_path, $tmpDiskItem) = $this->extractZip($uploadFile);

            if (isset($config_path)) {
                // get template name
                $template_name = array_get($json, 'template_name');
                if (!isset($template_name)) {
                    // TODO:Error
                    return;
                }

                // copy to app/templates path
                $files = [
                    path_join($tmpDiskItem->dirName(), $config_path) => path_join($template_name, 'config.json')
                ];
                if (isset($thumbnail_path)) {
                    $files[path_join($tmpDiskItem->dirName(), $thumbnail_path)] = path_join($template_name, pathinfo(path_join($tmpfolderpath, $thumbnail_path))['basename']);
                }
                $this->diskService->upload($files);

                $this->importFromFile(File::get(path_join($tmpfolderpath, $config_path)), [
                    'basePath' => $tmpfolderpath,
                ]);

                // the plugins it carries are installed after the tables they work on, from a folder of
                // their own: installing a plugin uses (and deletes) the temporary folder of this second
                $pluginsPath = TemplatePlugins::stage($json, $tmpfolderpath);
            }
        } catch (\Exception $ex) {
            throw $ex;
        } finally {
            // delete zip
            if (isset($tmpfolderpath)) {
                File::deleteDirectory($tmpfolderpath);
            }

            if (isset($fullpath)) {
                File::delete($fullpath);
                //unlink($fullpath);
            }

            $this->diskService->deleteTmpDirectory();
        }

        if (isset($pluginsPath) && is_array($json)) {
            try {
                $this->pluginResults = TemplatePlugins::install($json, $pluginsPath, $this->withPlugins, $this->console);
                // the tables they work on that are not there: told, the import goes on
                $this->pluginMissingTables = TemplatePlugins::missingTables($json, $pluginsPath);
            } finally {
                File::deleteDirectory($pluginsPath);
            }
        }
    }

    /**
     * Extract zip and get json etc
     *
     * @param $uploadFile
     * @return array|null[]
     * @return array offset 0: json, 1: tmpfolderpath, 2: fullpath. 3: config_path, 4: thumbnail_path, 5:tmpDiskItem
     * @throws \Illuminate\Contracts\Filesystem\FileNotFoundException
     */
    // @phpstan-ignore-next-line
    protected function extractZip($uploadFile): array
    {
        $emptyResult = [null, null, null, null, null, null];
        $tmpDiskItem = $this->diskService->tmpDiskItem();
        $tmpDisk = $tmpDiskItem->disk();

        // store uploaded file
        $tmpfolderpath = $tmpDiskItem->dirFullPath();
        $filename = $tmpDisk->put($tmpDiskItem->dirName(), $uploadFile);
        $fullpath = $tmpDisk->path($filename);

        // zip
        $zip = new ZipArchive();
        $res = $zip->open($fullpath);
        if ($res !== true) {
            return $emptyResult;
        }

        // check every entry name before the extractTo() further down
        $zipEntryError = ZipService::validateZipEntries($zip);
        if ($zipEntryError !== null) {
            $zip->close();
            throw new InvalidZipEntryException($zipEntryError);
        }

        //Check existed file config (config.json)
        $config_path = null;
        $thumbnail_path = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $fileInfo = $zip->getNameIndex($i);
            if ($fileInfo === 'config.json') {
                $zip->extractTo($tmpfolderpath);
                // @phpstan-ignore-next-line
                $config_path = array_get($stat, 'name');
            // @phpstan-ignore-next-line
            } elseif (pathinfo($fileInfo)['filename'] === 'thumbnail') {
                // @phpstan-ignore-next-line
                $thumbnail_path = array_get($stat, 'name');
            }
        }
        $zip->close();

        //
        if (isset($config_path)) {
            // get config.json
            $json = json_decode_ex(File::get(path_join($tmpfolderpath, $config_path)), true);
            if (!isset($json)) {
                return $emptyResult;
            }
            return [$json, $tmpfolderpath, $fullpath, $config_path, $thumbnail_path, $tmpDiskItem];
        }
        return $emptyResult;
    }


    /**
     * Upload Template with plugin
     *
     * @param mixed $tmpDiskItem
     * @param string $directory
     * @param bool $keepExisting true leaves records that already exist alone,
     *                           so a plugin update does not reset them
     * @return bool|void
     */
    public function uploadTemplateWithPlugin($tmpDiskItem, $directory, bool $keepExisting = false)
    {
        $tmpDisk = $tmpDiskItem->disk();
        $tmpfolderpath = $tmpDiskItem->dirFullPath();

        $config_path = path_join($directory, "config.json");
        if (!$tmpDisk->exists($config_path)) {
            return false;
        }

        // get config.json
        $json = json_decode_ex($tmpDisk->get($config_path), true);
        if (!isset($json)) {
            return false;
        }

        // get template name
        // @phpstan-ignore-next-line
        $template_name = array_get($json, 'template_name');
        if (!isset($template_name)) {
            return false;
        }

        // get thumbnail name
        // @phpstan-ignore-next-line
        $thumbnail_name = array_get($json, 'thumbnail');
        if (isset($thumbnail_name)) {
            $thumbnail_path = path_join($directory, $thumbnail_name);
            if (!$tmpDisk->exists($thumbnail_path)) {
                $thumbnail_path = null;
            }
        }

        // copy to app/templates path
        $files = [
            $config_path => path_join($template_name, 'config.json')
        ];
        if (isset($thumbnail_path)) {
            $files[$thumbnail_path] = path_join($template_name, pathinfo($thumbnail_path)['basename']);
        }
        $this->diskService->upload($files);

        $this->importFromFile($tmpDisk->get($config_path), [
            'basePath' => $tmpfolderpath,
            'is_update' => $keepExisting,
        ]);
    }

    /**
     * upload from excel and import
     */
    // @phpstan-ignore-next-line
    public function uploadTemplateExcel($file)
    {
        // template file settings as json
        $settings = [];

        // loop for excel sheets
        $reader = IOFactory::createReader('Xlsx');
        $spreadsheet = $reader->load($file->getRealPath());

        /** @var DataImportExport\Formats\PhpSpreadSheet\PhpSpreadSheet $format */
        $format = FormatBase::getFormatClass('xlsx', ExportImportLibrary::PHP_SPREAD_SHEET, false);

        foreach (Define::TEMPLATE_IMPORT_EXCEL_SHEETNAME as $sheetname) {
            $sheet = $spreadsheet->getSheetByName($sheetname);

            // if not exists sheet, set empty array
            if (!isset($sheet)) {
                $settings[$sheetname] = [];
                continue;
            }

            $data = $format->getDataFromSheet($sheet, true, true, ['skip_excel_row_no' => 2]);
            // set config json
            $settings[$sheetname] = $data;
        }

        if (array_key_value_exists('custom_tables', $settings)) {
            foreach ($settings['custom_tables'] as &$custom_table) {
                $custom_table = array_dot_reverse($custom_table);

                if (!isset($custom_table['order']) || !is_numeric($custom_table['order'])) {
                    array_set($custom_table, 'order', 0);
                }
                $form_action_disable_flg = array_get($custom_table, 'options.form_action_disable_flg');
                if (!is_nullorempty($form_action_disable_flg)) {
                    array_set($custom_table, 'options.form_action_disable_flg', stringToArray($form_action_disable_flg));
                }
            }
        }

        // convert custom_columns to custom_tables->custom_columns
        if (array_key_exists('custom_columns', $settings) && array_key_exists('custom_tables', $settings)) {
            $custom_columns = array_get($settings, 'custom_columns');
            foreach ($custom_columns as &$custom_column) {

                // get table name
                $table_name = array_get($custom_column, 'table_name');
                // find $settings->custom_tables
                if (!isset($table_name)) {
                    continue;
                }

                if (!isset($custom_column['order']) || !is_numeric($custom_column['order'])) {
                    array_set($custom_column, 'order', 0);
                }
                // if contains select_import_column_name ans select_export_column_name, set
                if (array_key_value_exists('options.select_import_column_name', $custom_column)) {
                    $custom_column['options.select_import_table_name'] = array_get($custom_column, 'options.select_target_table_name');
                }
                if (array_key_value_exists('options.select_export_column_name', $custom_column)) {
                    $custom_column['options.select_export_table_name'] = array_get($custom_column, 'options.select_target_table_name');
                }

                // get target custom table
                foreach ($settings['custom_tables'] as &$custom_table) {
                    if ($table_name != array_get($custom_table, 'table_name')) {
                        continue;
                    }
                    // set custom_column to $custom_table
                    $target_custom_table_columns = array_get($custom_table, 'custom_columns', []);
                    // remove custom column table name
                    array_forget($custom_column, 'table_name');
                    $target_custom_table_column = array_dot_reverse($custom_column);
                    $target_custom_table_columns[] = array_dot_reverse($custom_column);
                    $custom_table['custom_columns'] = $target_custom_table_columns;
                    // jump to next column
                    break;
                }
            }
        }
        // forget custom_columns array
        array_forget($settings, 'custom_columns');

        // convert custom_column_multisettings to custom_tables->custom_column_multisettings
        if (array_key_exists('custom_column_multisettings', $settings) && array_key_exists('custom_tables', $settings)) {
            $custom_column_multisettings = array_get($settings, 'custom_column_multisettings');
            foreach ($custom_column_multisettings as &$custom_column_multisetting) {
                // get table name
                $table_name = array_get($custom_column_multisetting, 'table_name');
                // find $settings->custom_tables
                if (!isset($table_name)) {
                    continue;
                }
                // get target custom table
                foreach ($settings['custom_tables'] as &$custom_table) {
                    if ($table_name != array_get($custom_table, 'table_name')) {
                        continue;
                    }
                    // set table_label_column_name
                    $priority = 1;
                    foreach (range(1, 5) as $index) {
                        $table_label_column_name = array_get($custom_column_multisetting, "table_label_column_name_$index");
                        if (\is_nullorempty($table_label_column_name)) {
                            continue;
                        }

                        $custom_table['custom_column_multisettings'][] = [
                            'priority' => $priority++,
                            'multisetting_type' => 2,
                            'options' => [
                                'table_label_table_name' => $table_name,
                                'table_label_column_name' => $table_label_column_name,
                            ]
                        ];
                    }
                }
            }
        }
        // forget custom_column_multisettings array
        array_forget($settings, 'custom_column_multisettings');

        // convert custom_columns to custom_tables->custom_columns
        if (array_key_exists('custom_relations', $settings) && array_key_exists('custom_tables', $settings)) {
            foreach ($settings['custom_relations'] as &$custom_relation) {

                // get table name
                $table_name = array_get($custom_relation, 'parent_custom_table_name');
                // find $settings->custom_tables
                if (!isset($table_name)) {
                    continue;
                }

                // if contains select_import_column_name ans select_export_column_name, set
                if (array_key_value_exists('options.parent_import_column_name', $custom_relation)) {
                    $custom_relation['options.parent_import_table_name'] = $table_name;
                }
                if (array_key_value_exists('options.parent_export_column_name', $custom_relation)) {
                    $custom_relation['options.parent_export_table_name'] = $table_name;
                }
            }
        }

        return $settings;
    }

    /**
     * execute import from file
     */
    // @phpstan-ignore-next-line
    protected function importFromFile($jsonString, $options = [])
    {
        $options = array_merge(
            [
                'system_flg' => false,
                'is_update' => false,
                'basePath' => null,
            ],
            $options
        );
        $system_flg = $options['system_flg'];
        $is_update = $options['is_update'];
        $basePath = $options['basePath'];


        $json = $this->getMergeJson($jsonString, $options);
        $this->import($json, $system_flg, $is_update);

        if (!$is_update) {
            $locale = \App::getLocale();
            // get lang datafile
            $dataPath = path_join($basePath, 'data', $locale);

            if (File::exists($dataPath)) {
                $this->importData($dataPath);
            } else {
                $dataPath = path_join($basePath, 'data');
                // if exists, execute data copy
                if (File::exists($dataPath)) {
                    $this->importData($dataPath);
                }
            }
        }
    }

    /**
     * import data using csv, xlsx
     */
    // @phpstan-ignore-next-line
    public function importData($dataPath)
    {
        $files = File::files($dataPath);

        // get all csv files
        $files = collect($files)->filter(function ($value) {
            // @phpstan-ignore-next-line
            return in_array(pathinfo($value)['extension'], ['csv', 'xlsx']);
        });

        // loop csv file
        foreach ($files as $file) {
            $table_name = file_ext_strip(pathinfo($file)['basename']);
            $format = file_ext(pathinfo($file)['basename']);

            $custom_table = CustomTable::getEloquent($table_name);
            if (!isset($custom_table)) {
                continue;
            }

            // execute import
            $service = (new DataImportExport\DataImportExportService())
                ->importAction(new DataImportExport\Actions\Import\CustomTableAction(
                    [
                        'custom_table' => $custom_table,
                    ]
                ))
                ->format($format);
            $service->import($file->getRealPath());
        }
    }

    /**
     * execute import
     *
     * @param array $json import values
     * @param boolean $system_flg Is called from system(install or update)
     * @param boolean $is_update Is called for update
     * @return void
     */
    // @phpstan-ignore-next-line
    public function import($json, $system_flg = false, $is_update = false, $fromExcel = false)
    {
        System::clearCache();
        TemplateSuuids::reset();
        // an update that would change the type of a column of a typed table stops here, before anything is written
        // (the change itself is refused for the column, but the columns before it would be saved already)
        if ($is_update) {
            static::assertNoTypeChangeOnTypedTables($json);
        } else {
            // an update leaves the columns that are there; an import sets them
            \Exceedone\Exment\Services\SeveralToOne::assertTemplate($json);
        }

        // a column type Exment does not know: refused before anything is made (a table half made by it would stay).
        // Not for a template that carries plugins: their column types are known once they are installed, after the tables
        $knownTypesOnly = is_nullorempty(array_get($json, TemplatePlugins::CONFIG_KEY));
        foreach ($knownTypesOnly ? (array)array_get($json, 'custom_tables', []) : [] as $tableJson) {
            foreach ((array)array_get((array)$tableJson, 'custom_columns', []) as $columnJson) {
                $columnType = array_get((array)$columnJson, 'column_type');
                if (!is_nullorempty($columnType) && \Exceedone\Exment\ColumnItems\CustomItem::findItemClass(strval($columnType)) === false) {
                    throw new \Exceedone\Exment\Exceptions\TemplateRefusedException(strval(exmtrans('template.unknown_column_type', [
                        'type' => strval($columnType),
                        'column' => strval(array_get((array)$columnJson, 'column_name')),
                        'table' => strval(array_get((array)$tableJson, 'table_name')),
                    ])), []);
                }
            }
        }

        $createdTableNames = [];
        // the tables to be made physical are inserted closed to their data until they are initialized at the end
        // (NewTableStorage::claimNewRows): no request ever sees them as JSON tables that take rows
        $claim = $this->storageModeOfImport() === \Exceedone\Exment\Enums\StorageMode::PHYSICAL;
        $physicalOnly = $claim ? boolval($this->physicalOnlyOf(boolval($system_flg))) : false;
        $transaction = function () use ($json, $system_flg, $is_update, $fromExcel, &$createdTableNames) {
            // tables for default form and views
            $createDefaultTables = [];

            // Create cell style presets. -------------------------------------
            // Before anything else: a column imported below may point at one,
            // and a preset depends on nothing itself.
            foreach (array_get($json, "cell_style_presets", []) as $preset) {
                CellStylePreset::importTemplate($preset, $is_update);
            }

            // Loop by tables
            foreach (array_get($json, "custom_tables", []) as $table) {
                // Create tables. --------------------------------------------------
                $obj_table = CustomTable::importTemplate($table, $is_update, [
                    'system_flg' => $system_flg
                ]);

                if ($obj_table->wasRecentlyCreated) {
                    $createdTableNames[] = (string)$obj_table->table_name;
                }

                // if call from excel and created first, append list
                if ($fromExcel && $obj_table->wasRecentlyCreated) {
                    $createDefaultTables[] = $obj_table;
                }
            }

            // Re-Loop by tables and create columns
            foreach (array_get($json, "custom_tables", []) as $table) {
                // find tables. --------------------------------------------------
                /** @var mixed $obj_table */
                $obj_table = CustomTable::firstOrNew(['table_name' => array_get($table, 'table_name')]);
                // Create columns. --------------------------------------------------
                foreach (array_get($table, 'custom_columns', []) as $column) {
                    //
                    array_forget($column, 'options.select_target_view_suuid');
                    CustomColumn::importTemplate($column, $is_update, [
                        'system_flg' => $system_flg,
                        'parent' => $obj_table,
                    ]);
                }

                // Create columnmultis. --------------------------------------------------
                $custom_column_multisettings = array_get($table, 'custom_column_multisettings', []);
                // delete all data related custom_table before insert
                if (count($custom_column_multisettings) > 0) {
                    CustomColumnMulti::where('custom_table_id', $obj_table->id)->delete();
                }
                foreach ($custom_column_multisettings as $column) {
                    CustomColumnMulti::importTemplate($column, $is_update, [
                        'parent' => $obj_table,
                    ]);
                }
            }

            // re-loop columns. because we have to get other column id --------------------------------------------------
            foreach (array_get($json, "custom_tables", []) as $table) {
                // find tables. --------------------------------------------------
                $obj_table = CustomTable::firstOrNew(['table_name' => array_get($table, 'table_name')]);
                // get columns. --------------------------------------------------
                if (array_key_exists('custom_columns', $table)) {
                    foreach (array_get($table, 'custom_columns') as $column) {
                        CustomColumn::importTemplateLinkage($column, $is_update, [
                            'system_flg' => $system_flg,
                            'parent' => $obj_table,
                        ]);
                    }
                }
            }

            // Loop relations.
            foreach (array_get($json, "custom_relations", []) as $relation) {
                CustomRelation::importTemplate($relation, $is_update);
            }

            // loop for form. Display priorities travel in a top-level list keyed
            // by the form suuid (see TemplateExporter::setTemplateTable); a
            // template written before that carries them inside the form.
            $formPriorities = collect((array)array_get($json, "custom_form_priorities", []))->keyBy('suuid');
            foreach (array_get($json, "custom_forms", []) as $form) {
                $suuid = array_get($form, 'suuid');
                $priorities = is_nullorempty($suuid) ? null : array_get($formPriorities->get($suuid), 'custom_form_priorities');
                if (!is_null($priorities) && !array_key_exists('custom_form_priorities', $form)) {
                    $form['custom_form_priorities'] = $priorities;
                }
                CustomForm::importTemplate($form, $is_update);
            }

            // loop for view
            foreach (array_get($json, "custom_views", []) as $view) {
                CustomView::importTemplate($view, $is_update);
            }

            // re-loop columns. because we have to get other column views --------------------------------------------------
            foreach (array_get($json, "custom_tables", []) as $table) {
                // find tables. --------------------------------------------------
                $obj_table = CustomTable::firstOrNew(['table_name' => array_get($table, 'table_name')]);
                // get columns. --------------------------------------------------
                if (array_key_exists('custom_columns', $table)) {
                    foreach (array_get($table, 'custom_columns') as $column) {
                        CustomColumn::importTemplateTargetView($column, $is_update, [
                            'system_flg' => $system_flg,
                            'parent' => $obj_table,
                        ]);
                    }
                }
            }

            // loop for copy
            foreach (array_get($json, "custom_copies", []) as $copy) {
                CustomCopy::importTemplate($copy, $is_update);
            }

            // Loop for role groups.
            foreach (array_get($json, "roles", []) as $role) {
                // Create role. --------------------------------------------------
                RoleGroup::importTemplate($role, $is_update);
            }
            foreach (array_get($json, "role_groups", []) as $role) {
                // Create role. --------------------------------------------------
                RoleGroup::importTemplate($role, $is_update);
            }

            // loop for dashboard
            foreach (array_get($json, "dashboards", []) as $dashboard) {
                // Create dashboard --------------------------------------------------
                Dashboard::importTemplate($dashboard, $is_update);
            }

            // loop for menu
            if (array_key_exists('admin_menu', $json)) {
                // order by parent_name is null, not null
                $menulist = collect(array_get($json, "admin_menu"));
                // loop for parent_name is null(root), and next parent name has value
                foreach ([0, 1] as $hasname) {
                    foreach ($menulist as $menu) {
                        // Create menu. --------------------------------------------------
                        Menu::importTemplate($menu, $is_update, [
                            'hasname' => $hasname,
                        ]);
                    }
                }
                // the safety check into the group "hr" a template (the HR pack) brought, while
                // it is still where Exment put it on a site without that group (ISS03068)
                \Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller::placeMenuInGroup();
            }

            // loop for workflows (must be after custom_tables so workflow_tables can resolve custom_table_id)
            foreach (array_get($json, "workflows", []) as $workflow) {
                $imported = Workflow::importTemplate($workflow, $is_update);
                if ($imported instanceof Workflow) {
                    $imported->importTemplateDesignerLayout();
                }
            }

            // notifies: after the tables, the views and the workflows they point to
            NotifyTemplate::import(array_get($json, 'notifies', []), $is_update);

            // create default form and view
            foreach ($createDefaultTables as $createDefaultTable) {
                CustomForm::getDefault($createDefaultTable);
                CustomView::getAllData($createDefaultTable);
            }
        };
        if ($claim) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::claimNewRows($physicalOnly, function () use ($transaction) {
                \ExmentDB::transaction($transaction);
            });
        } else {
            \ExmentDB::transaction($transaction);
        }

        // a failure from here on (the tables exist, some are claimed for their initialization) releases the new tables
        // that are still closed to their data (NewTableStorage::release: back to JSON tables that take rows), so a
        // failed import never leaves a table that refuses all data; the error goes on to the screen
        try {
            // the new tables to be made physical are closed to their data from now on, until they are initialized below
            // (a row written meanwhile by a request would make the initialization refuse the table: it would stay JSON)
            $this->claimCreatedAsPhysical($createdTableNames, boolval($system_flg));

            // after transaction, execute create table etc
            foreach (array_get($json, "custom_tables", []) as $table) {
                $obj = CustomTable::getEloquent(array_get($table, 'table_name'))->importSaved($table);

                if (array_key_exists('custom_columns', $table)) {
                    foreach (array_get($table, 'custom_columns') as $column) {
                        CustomColumn::getEloquent(array_get($column, 'column_name'), $obj)->importSaved($column);
                    }
                }
            }

            // patch use_label_flg
            \Artisan::call('exment:patchdata', ['action' => 'use_label_flg']);
            \Artisan::call('exment:patchdata', ['action' => 'form_column_row_no']);

            TemplateSuuids::reset();
            System::clearCache();

            // the plugin the new tables are made for: the page of the conversion warns about them when it is not ready
            $creator = $this->creatorPlugin;
            if (is_null($creator) && \Exceedone\Exment\Services\Storage\NewTableStorage::calledFromPlugin()) {
                $plugin = \Exceedone\Exment\Services\Storage\PluginTableStorage::callingPlugin();
                $creator = $plugin ? strval($plugin->uuid) : null;
            }
            \Exceedone\Exment\Services\Storage\PluginTableStorage::recordCreator($createdTableNames, $creator);

            // tables created as physical: the schema is complete here, before any data of the template is loaded
            $this->initializeCreatedAsPhysical($createdTableNames, boolval($system_flg));
        } catch (\Throwable $ex) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::release($createdTableNames);
            throw $ex;
        }
    }

    // @phpstan-ignore-next-line
    protected function getTemplatePath()
    {
        return exment_package_path('templates');
    }

    /**
     * create model path from table name.
     */
    // @phpstan-ignore-next-line
    protected function getModelPath($tablename)
    {
        if (is_string($tablename)) {
            // "admin_menu" is the table of the model Menu. Without this, no model is found and the
            // menus of the language file are laid over the menus of the template by their POSITION,
            // menu_type and menu_name included: one more or one less line in lang.json renames
            // every menu after it. With the model, a menu is looked up by its keys
            // (Menu::$templateItems "langs": menu_type and menu_name) and only its title is taken.
            if ($tablename === 'admin_menu') {
                return \Exceedone\Exment\Model\Menu::class;
            }
            $classname = Str::studly(Str::singular($tablename));
            $fillpath = namespace_join("Exceedone", "Exment", "Model", $classname);
            if (class_exists($fillpath)) {
                return $fillpath;
            }
        }
        return null;
    }


    /**
     * Get merged json
     *
     * @param string|null $jsonString
     * @param array $options
     * @return array|void
     */
    // @phpstan-ignore-next-line
    public function getMergeJson(?string $jsonString = null, array $options = [])
    {
        $options = array_merge(
            [
                'basePath' => null,
            ],
            $options
        );
        $basePath = $options['basePath'];

        // if not $jsonString, get from system template
        if (!$jsonString) {
            $templates_path = exment_package_path('system_template');
            $paths = File::glob("$templates_path/config.json");
            $jsonString = File::get($paths[0]);
        }

        if (!$basePath) {
            $basePath = exment_package_path('system_template');
        }

        $json = json_decode_ex($jsonString, true);
        if (!isset($json)) {
            // TODO:Error
            return;
        }

        // merge language file
        $locale = \App::getLocale();
        $langpath = "$basePath/lang/$locale/lang.json";
        $original = $json;

        if (File::exists($langpath)) {
            $lang = json_decode_ex(File::get($langpath), true);
            $json = $this->mergeTemplate($json, $lang);
        }

        // the names in the other languages the template has (7.3, ISS02859)
        return is_array($original) && is_array($json) ? $this->addNameLocales($json, $original, $basePath, strval($locale)) : $json;
    }

    /**
     * The language config.json of a template is written in: the one it names ("locale": "ja", as
     * the sales pack); else Japanese when it is translated into English but not into Japanese (the
     * packs written in Japanese: lang/en, no lang/ja); else English.
     *
     * @param array<string, mixed> $config
     */
    public static function configLocale(array $config, string $dir): string
    {
        $locale = array_get($config, 'locale');
        if (is_string($locale) && preg_match('/\A[A-Za-z_]+\z/', $locale) === 1) {
            return $locale;
        }
        if (File::exists("$dir/lang/en/lang.json") && !File::exists("$dir/lang/ja/lang.json")) {
            return 'ja';
        }
        return 'en';
    }

    /**
     * The menu of the same type and name in a template (of another language), or null.
     *
     * @param array<string, mixed> $template
     * @param array<string, mixed> $menu
     * @return array<string, mixed>|null
     */
    public static function sameMenu(array $template, array $menu): ?array
    {
        foreach ((array) array_get($template, 'admin_menu', []) as $other) {
            if (is_array($other) && strval(array_get($other, 'menu_type')) === strval(array_get($menu, 'menu_type'))
                && strval(array_get($other, 'menu_name')) === strval(array_get($menu, 'menu_name'))) {
                return $other;
            }
        }
        return null;
    }

    /**
     * The menus of a template that take its names in the other languages: its groups (parent_node:
     * 「総務」 of the general affairs pack) and its custom menus (a dashboard). A menu of a table
     * follows its table, a menu of the system MenuTitle.
     *
     * @return array<int, string>
     */
    public static function namedMenuTypes(): array
    {
        return [MenuType::PARENT_NODE, MenuType::CUSTOM];
    }

    /**
     * Whether a menu of a template takes the names of the template in the other languages: a group
     * or a custom menu that MenuTitle does not answer (not "sales", "admin"...: their titles follow
     * the language files, and an update may rename them).
     *
     * @param mixed $menu
     */
    public static function takesNames($menu): bool
    {
        return is_array($menu)
            && in_array(strval(array_get($menu, 'menu_type')), static::namedMenuTypes(), true)
            && is_string(array_get($menu, 'menu_name')) && array_get($menu, 'menu_name') !== ''
            && !\Exceedone\Exment\Services\MenuTitle::knows($menu);
    }

    /**
     * Give the tables, columns, views (and the names of their columns) of a template their names in every language its
     * lang/<locale>/lang.json have (and English, the language of config.json, when the template
     * is translated), as name_locale_<locale> in their options. The names of the language of the
     * import are the names themselves. Of the menus only the groups and the custom menus
     * MenuTitle does not know (takesNames): a menu of a table follows its table, and the menus of the system follow
     * MenuTitle (so a title changed later is not overruled).
     *
     * @param array<string, mixed> $json the template, merged with the language of the import
     * @param array<string, mixed> $original config.json as it is
     * @return array<string, mixed>
     */
    protected function addNameLocales(array $json, array $original, string $basePath, string $locale): array
    {
        $files = File::glob("$basePath/lang/*/lang.json") ?: [];
        if (empty($files)) {
            return $json;
        }
        $byLocale = [];
        foreach ($files as $file) {
            $lang = json_decode_ex(File::get($file), true);
            if (is_array($lang)) {
                $byLocale[basename(dirname($file))] = $this->mergeTemplate($original, $lang);
            }
        }
        $configLocale = static::configLocale($original, $basePath);
        if (!isset($byLocale[$configLocale])) {
            $byLocale[$configLocale] = $original;
        }
        unset($byLocale[$locale]);

        $put = function (array &$item, $name, string $loc) {
            if (!is_string($name) || trim($name) === '') {
                return;
            }
            $options = array_get($item, 'options');
            $options = is_array($options) ? $options : [];
            $options[\Exceedone\Exment\Services\NameLocales::key($loc)] = $name;
            $item['options'] = $options;
        };
        // another field (description, the choices) in one language, when it is not the same
        $putField = function (array &$item, string $field, $value, $mine, string $loc) {
            if (!is_string($value) || trim($value) === '' || $value === $mine) {
                return;
            }
            $options = array_get($item, 'options');
            $options = is_array($options) ? $options : [];
            $options[\Exceedone\Exment\Services\NameLocales::fieldKey($field, $loc)] = $value;
            $item['options'] = $options;
        };
        foreach ($byLocale as $loc => $other) {
            foreach ((array) array_get($json, 'custom_tables', []) as $t => $table) {
                if (!is_array($table)) {
                    continue;
                }
                $otherTable = array_get($other, "custom_tables.$t");
                if (!is_array($otherTable) || array_get($otherTable, 'table_name') !== array_get($table, 'table_name')) {
                    continue;
                }
                $put($json['custom_tables'][$t], array_get($otherTable, 'table_view_name'), strval($loc));
                $putField($json['custom_tables'][$t], 'description', array_get($otherTable, 'description'), array_get($table, 'description'), strval($loc));
                foreach ((array) array_get($table, 'custom_columns', []) as $c => $column) {
                    $otherColumn = array_get($otherTable, "custom_columns.$c");
                    if (is_array($column) && is_array($otherColumn) && array_get($otherColumn, 'column_name') === array_get($column, 'column_name')) {
                        $put($json['custom_tables'][$t]['custom_columns'][$c], array_get($otherColumn, 'column_view_name'), strval($loc));
                        $putField($json['custom_tables'][$t]['custom_columns'][$c], 'description', array_get($otherColumn, 'description'), array_get($column, 'description'), strval($loc));
                        // the choices, when they have the same values (the texts of a language)
                        $choices = array_get($otherColumn, 'options.select_item_valtext');
                        $mine = array_get($column, 'options.select_item_valtext');
                        if (is_string($choices) && is_string($mine)
                            && \Exceedone\Exment\Model\CustomColumn::valtextKeys($choices) === \Exceedone\Exment\Model\CustomColumn::valtextKeys($mine)) {
                            $putField($json['custom_tables'][$t]['custom_columns'][$c], 'select_item_valtext', $choices, $mine, strval($loc));
                        }
                    }
                }
            }
            foreach ((array) array_get($json, 'custom_forms', []) as $f => $form) {
                $otherForm = array_get($other, "custom_forms.$f");
                if (!is_array($form) || !is_array($otherForm)) {
                    continue;
                }
                $put($json['custom_forms'][$f], array_get($otherForm, 'form_view_name'), strval($loc));
                foreach ((array) array_get($form, 'custom_form_blocks', []) as $b => $block) {
                    $otherBlock = array_get($otherForm, "custom_form_blocks.$b");
                    if (is_array($block) && is_array($otherBlock)) {
                        $put($json['custom_forms'][$f]['custom_form_blocks'][$b], array_get($otherBlock, 'form_block_view_name'), strval($loc));
                    }
                }
            }
            foreach ((array) array_get($json, 'dashboards', []) as $d => $dashboard) {
                $otherDashboard = array_get($other, "dashboards.$d");
                if (!is_array($dashboard) || !is_array($otherDashboard)) {
                    continue;
                }
                $put($json['dashboards'][$d], array_get($otherDashboard, 'dashboard_view_name'), strval($loc));
                foreach ((array) array_get($dashboard, 'dashboard_boxes', []) as $x => $box) {
                    $otherBox = array_get($otherDashboard, "dashboard_boxes.$x");
                    if (is_array($box) && is_array($otherBox)) {
                        $put($json['dashboards'][$d]['dashboard_boxes'][$x], array_get($otherBox, 'dashboard_box_view_name'), strval($loc));
                    }
                }
            }
            // the labels of the buttons of the copies (the same copy: its suuid)
            foreach ((array) array_get($json, 'custom_copies', []) as $i => $copy) {
                $otherCopy = array_get($other, "custom_copies.$i");
                if (is_array($copy) && is_array($otherCopy) && array_get($otherCopy, 'suuid') === array_get($copy, 'suuid')) {
                    $putField($json['custom_copies'][$i], 'label', array_get($otherCopy, 'options.label'), array_get($copy, 'options.label'), strval($loc));
                }
            }
            foreach ((array) array_get($json, 'custom_views', []) as $v => $view) {
                $otherView = array_get($other, "custom_views.$v");
                if (!is_array($view) || !is_array($otherView)) {
                    continue;
                }
                if (array_get($otherView, 'view_view_name') !== null) {
                    $put($json['custom_views'][$v], array_get($otherView, 'view_view_name'), strval($loc));
                }
                // the names of its columns and of its summaries (the headers of a list, the axes
                // of a chart): the same column in the same place
                foreach (['custom_view_columns', 'custom_view_summaries'] as $kind) {
                    foreach ((array) array_get($view, $kind, []) as $i => $item) {
                        $otherItem = array_get($otherView, "$kind.$i");
                        if (is_array($item) && is_array($otherItem)
                            && array_get($otherItem, 'view_column_target_name') === array_get($item, 'view_column_target_name')) {
                            $put($json['custom_views'][$v][$kind][$i], array_get($otherItem, 'view_column_name'), strval($loc));
                        }
                    }
                }
            }
            // the groups and the custom menus (the same menu: its type and its name)
            foreach ((array) array_get($json, 'admin_menu', []) as $m => $menu) {
                if (!static::takesNames($menu)) {
                    continue;
                }
                $otherMenu = static::sameMenu($other, $menu);
                if (is_array($otherMenu) && array_get($otherMenu, 'title') !== array_get($menu, 'title')) {
                    $put($json['admin_menu'][$m], array_get($otherMenu, 'title'), strval($loc));
                }
            }
        }
        return $json;
    }


    /**
     * update template json by language json.
     */
    // @phpstan-ignore-next-line
    protected function mergeTemplate($json, $langJson, $fillpath = null)
    {
        $result = [];

        foreach ($json as $key => $val) {
            $langdata = null;
            if (isset($fillpath)) {
                $langdata = $fillpath::searchLangData($val, $langJson);
            } elseif (isset($langJson[$key])) {
                $langdata = $langJson[$key];
            }

            // substitute the key which is only in template.
            if (!isset($langdata)) {
                $result[$key] = $val;
                continue;
            }

            if (is_array($json[$key]) && is_array($langdata)) {
                // if values are both array, call this method recursion
                $result[$key] = $this->mergeTemplate($json[$key], $langdata, $this->getModelPath($key));

                // if this model contains table and contains children, get the classname and call child value
                if (isset($fillpath) && property_exists($fillpath, 'templateItems') && array_has($fillpath::$templateItems, 'children')) {
                    $children = array_get($fillpath::$templateItems, 'children');
                    foreach ($children as $childkey => $childpath) {
                        if (!array_has($json[$key], $childkey)) {
                            continue;
                        }
                        if (!isset($langJson[$key]) || !array_has($langJson[$key], $childkey)) {
                            continue;
                        }
                        // call mergeTemplate for child
                        $result[$key][$childkey] = $this->mergeTemplate($json[$key][$childkey], $langJson[$key][$childkey], $childpath);
                    }
                }
            } else {
                // replace if values are both strings
                $result[$key] = $langdata;
            }
        }
        return $result;
    }
}
