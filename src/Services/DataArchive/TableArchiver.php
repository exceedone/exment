<?php

namespace Exceedone\Exment\Services\DataArchive;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\ShareTargetType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\TemplateExportTarget;
use Exceedone\Exment\Enums\ViewType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomCopy;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\DataArchive;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\Plugin;
use Exceedone\Exment\Model\WorkflowTable;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;
use Exceedone\Exment\Services\Storage\PhysicalOnlyPlugins;
use Exceedone\Exment\Services\Storage\PhysicalTableInitializer;
use Exceedone\Exment\Services\Storage\PluginTableStorage;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\TemplateImportExport\TemplateExporter;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;
use Illuminate\Support\Facades\DB;

/**
 * A whole table in one archive (ISS02970, part 3), for a table that is not used any more:
 * - definition/config.json and definition/lang/<locale>/lang.json: the table, its columns, forms,
 *   views and notifications, as a template of Exment writes them
 * - parts/: all its rows (the deleted ones too)
 * - related/, files.ndjson.gz, blobs/: their documents, comments and files (as part 2)
 * - revisions.ndjson.gz: their history
 * The file is read again from its place, then the table is deleted (as on the page of the
 * tables). A restore makes the table again from the definition and puts everything back.
 *
 * A table that others depend on (relations, columns of other tables that select it, workflows,
 * copies, form blocks of other tables) is refused; menus, plugins, API keys, public forms and
 * dashboards that name it are told before.
 */
class TableArchiver
{
    public const PREFIX = 'wholetable:';

    public const DEFINITION = 'definition/config.json';

    public static function is(?string $source): bool
    {
        return is_string($source) && strpos($source, static::PREFIX) === 0;
    }

    public static function keyOf(string $tableName): string
    {
        return static::PREFIX . $tableName;
    }

    public static function nameOf(string $source): string
    {
        return substr($source, strlen(static::PREFIX));
    }

    // ============================================================ what depends on it

    /**
     * What depends on a table: refuse (it cannot be archived), warn (told before).
     *
     * @return array{refuse: array<int, string>, warn: array<int, string>}
     */
    public static function dependencies(CustomTable $table): array
    {
        $refuse = [];
        $warn = [];
        $t = function (string $key, array $values = []): string {
            return strval(exmtrans('data_archive.depends.' . $key, $values));
        };
        $label = function ($id): string {
            $other = CustomTable::getEloquent($id);
            return isset($other) ? strval($other->table_view_name) : '#' . strval($id);
        };

        if (boolval($table->system_flg)) {
            $refuse[] = $t('system');
        }
        foreach (CustomRelation::where('parent_custom_table_id', $table->id)->orWhere('child_custom_table_id', $table->id)->get() as $relation) {
            $other = intval($relation->parent_custom_table_id) === intval($table->id) ? $relation->child_custom_table_id : $relation->parent_custom_table_id;
            $refuse[] = $t('relation', ['table' => $label($other)]);
        }
        foreach (CustomColumn::where('column_type', ColumnType::SELECT_TABLE)->where('custom_table_id', '<>', $table->id)->get() as $column) {
            if (intval(array_get($column->options, 'select_target_table')) === intval($table->id)) {
                $refuse[] = $t('select_column', ['table' => $label($column->custom_table_id), 'column' => strval($column->column_view_name)]);
            }
        }
        if (WorkflowTable::where('custom_table_id', $table->id)->exists()) {
            $refuse[] = $t('workflow');
        }
        foreach (CustomCopy::where('from_custom_table_id', $table->id)->orWhere('to_custom_table_id', $table->id)->get() as $copy) {
            $other = intval($copy->from_custom_table_id) === intval($table->id) ? $copy->to_custom_table_id : $copy->from_custom_table_id;
            if (intval($other) !== intval($table->id)) {
                $refuse[] = $t('copy', ['table' => $label($other)]);
            }
        }
        if (\Schema::hasTable('custom_form_block_target_tables')) {
            foreach (DB::table('custom_form_block_target_tables')->where('custom_table_id', $table->id)->get() as $row) {
                $refuse[] = $t('form_block');
                break;
            }
        }

        if (Menu::where('menu_type', MenuType::TABLE)->where('menu_target', $table->id)->exists()) {
            $warn[] = $t('menu');
        }
        foreach (Plugin::all() as $plugin) {
            if (in_array($table->table_name, (array)array_get($plugin, 'options.target_tables', []), true)) {
                $warn[] = $t('plugin', ['plugin' => strval($plugin->plugin_view_name ?: $plugin->plugin_name)]);
            }
        }
        if (\Schema::hasTable('user_api_keys')) {
            $keys = 0;
            foreach (DB::table('user_api_keys')->whereNotNull('tables')->get(['tables']) as $row) {
                if (in_array($table->table_name, (array)json_decode(strval($row->tables), true), true)) {
                    $keys++;
                }
            }
            if ($keys > 0) {
                $warn[] = $t('api_keys', ['count' => $keys]);
            }
        }
        if (\Schema::hasTable('public_forms') && DB::table('public_forms')->whereIn('custom_form_id', $table->custom_forms()->pluck('id')->all())->exists()) {
            $warn[] = $t('public_form');
        }
        if (static::onDashboards($table)) {
            $warn[] = $t('dashboard');
        }
        return ['refuse' => array_values(array_unique($refuse)), 'warn' => array_values(array_unique($warn))];
    }

    /**
     * Whether a box of a dashboard shows a view of the table.
     */
    protected static function onDashboards(CustomTable $table): bool
    {
        $views = CustomView::withoutGlobalScopes()->where('custom_table_id', $table->id)->pluck('id')->map(function ($id) {
            return strval($id);
        })->all();
        if (count($views) === 0 || !\Schema::hasTable('dashboard_boxes')) {
            return false;
        }
        foreach (DB::table('dashboard_boxes')->get(['options']) as $box) {
            $target = strval(array_get((array)json_decode(strval($box->options), true), 'target_view_id'));
            if (in_array($target, $views, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the template of the table leaves out, kept in the manifest: the personal views (their
     * definitions go into config.json with the others; here their owners and shares), the items of
     * the menu, and whether dashboards show its views.
     *
     * @param array<string, mixed> $config the definition, the personal views are added to it
     * @return array{user_views: array<int, array<string, mixed>>, menus: array<int, array<string, mixed>>, dashboard: bool}
     */
    protected static function extras(CustomTable $table, array &$config): array
    {
        $userViews = [];
        $views = CustomView::withoutGlobalScopes()
            ->with(['custom_view_columns', 'custom_view_filters', 'custom_view_sorts', 'custom_view_summaries', 'custom_view_grid_filters'])
            ->where('custom_table_id', $table->id)->where('view_type', ViewType::USER)->orderBy('id')->get();
        $items = (array)($config['custom_views'] ?? []);
        foreach ($views as $view) {
            $items[] = $view->getTemplateExportItems(false);
            $shares = DB::table('data_share_authoritables')->where('parent_id', $view->id)->where('parent_type', ShareTargetType::VIEW()->toString())
                ->get(['authoritable_type', 'authoritable_user_org_type', 'authoritable_target_id'])->map(function ($row) {
                    return (array)$row;
                })->all();
            $userViews[] = ['suuid' => strval($view->suuid), 'name' => strval($view->view_view_name), 'user_id' => $view->created_user_id, 'shares' => $shares];
        }
        $config['custom_views'] = $items;

        $menus = DB::table((new Menu())->getTable())->where('menu_type', MenuType::TABLE)->where('menu_target', $table->id)->orderBy('id')
            ->get(['parent_id', 'order', 'title', 'icon', 'uri', 'menu_name', 'options'])->map(function ($row) {
                return (array)$row;
            })->all();

        return ['user_views' => $userViews, 'menus' => $menus, 'dashboard' => static::onDashboards($table)];
    }

    // ============================================================ the archive

    /**
     * What an archive of the table would take.
     *
     * @return array{table: string, rows: int, files: int, bytes: int, dependencies: array{refuse: array<int, string>, warn: array<int, string>}}
     */
    public static function preview(CustomTable $table): array
    {
        $db = getDBTableName($table);
        $rows = \Schema::hasTable($db) ? DB::table($db)->count() : 0;
        $files = DB::table('files')->where('parent_type', $table->table_name)->count();
        $bytes = 0;
        if ($rows > 0) {
            $sample = DB::table($db)->select(\Schema::getColumnListing('custom_values'))->limit(200)->get()->map(function ($row) {
                return (array)$row;
            })->all();
            // the whole value, as it is written (dump())
            if (\Exceedone\Exment\Services\Storage\ShadowFreeRows::lackCopy($table)) {
                $sample = \Exceedone\Exment\Services\Storage\ShadowFreeRows::withValues($table, $db, $sample);
            }
            $length = 0;
            foreach ($sample as $row) {
                $length += strlen(strval(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))) + 1;
            }
            $bytes = intval($length / max(1, count($sample)) * $rows);
        }
        return ['table' => $table->table_name, 'rows' => $rows, 'files' => $files, 'bytes' => $bytes, 'dependencies' => static::dependencies($table)];
    }

    /**
     * Archive the table and, once the file in its place holds everything, delete it.
     * $expected: the rows of the preview.
     */
    public static function archive(CustomTable $table, ?int $expected = null, ?int $userId = null): DataArchive
    {
        $dependencies = static::dependencies($table);
        if (count($dependencies['refuse']) > 0) {
            throw new ArchiveException('depends', ['reasons' => implode(' / ', $dependencies['refuse'])]);
        }
        $lock = \Cache::lock(DataArchiver::LOCK, 3600);
        if (!$lock->get()) {
            throw new ArchiveException('busy');
        }
        $source = static::keyOf($table->table_name);
        $work = null;
        $archive = null;
        try {
            $db = getDBTableName($table);
            $count = DB::table($db)->count();
            if (isset($expected) && abs($count - $expected) > max(1, intval($expected * DataArchiver::COUNT_TOLERANCE))) {
                throw new ArchiveException('changed', ['before' => $expected, 'now' => $count]);
            }
            $driver = ArchiveStore::driver();
            $uuid = (string)\Illuminate\Support\Str::uuid();
            $archive = DataArchive::create([
                'uuid' => $uuid, 'kind' => DataArchive::KIND_TABLE, 'source' => $source, 'custom_table_id' => $table->id,
                'date_column' => null, 'before' => null,
                'disk' => $driver, 'path' => ArchiveStore::pathOf($source, $uuid), 'status' => DataArchive::STATUS_WRITING,
                'exment_version' => DataArchiver::versionOf(), 'created_user_id' => $userId,
            ]);
            $work = ArchiveStore::workDir();
            $written = static::write($archive, $table, $work);
            ArchiveStore::put($driver, $written['zip'], strval($archive->path));
            if (isset(DataArchiver::$afterPut)) {
                (DataArchiver::$afterPut)($archive);
            }
            $archive->update([
                'row_count' => $written['count'], 'ids_hash' => $written['ids_hash'],
                'bytes' => filesize($written['zip']), 'sha256' => hash_file('sha256', $written['zip']),
            ]);
            DataArchiver::event($archive, $source, 'archive', $written['count'], $archive->path, $userId);

            // read again from its place: the rows, what belongs to them and the definition
            DataArchiver::verify($archive, $userId);

            // what is not in the table itself, then the table (as the page of the tables does)
            $ids = $written['ids'];
            foreach (array_chunk($ids, DataArchiver::DELETE_CHUNK) as $chunk) {
                TableRows::deleteBelonging($table, $chunk, $written['files']);
            }
            $table->delete();
            $archive->update(['status' => DataArchive::STATUS_COMPLETED, 'deleted_count' => $written['count']]);
            DataArchiver::event($archive, $source, 'delete_rows', $written['count'], 'the table ' . $table->table_name, $userId);
            return $archive->refresh();
        } catch (\Throwable $e) {
            if (isset($archive) && $archive->status !== DataArchive::STATUS_COMPLETED) {
                if (in_array($archive->status, [DataArchive::STATUS_WRITING, DataArchive::STATUS_VERIFIED], true)) {
                    try {
                        ArchiveStore::delete(strval($archive->disk), strval($archive->path));
                    } catch (\Throwable $ignore) {
                    }
                }
                $archive->update(['status' => DataArchive::STATUS_FAILED, 'message' => mb_substr($e->getMessage(), 0, 1000)]);
                DataArchiver::event($archive, $source, 'failed', null, $e->getMessage(), $userId);
            }
            throw $e;
        } finally {
            if (isset($work)) {
                ArchiveStore::removeDir($work);
            }
            $lock->release();
        }
    }

    /**
     * @return array{zip: string, count: int, ids_hash: string, ids: array<int, int|string>, files: array<string, true>}
     */
    protected static function write(DataArchive $archive, CustomTable $table, string $work): array
    {
        $zipPath = $work . '/archive.zip';
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new ArchiveException('write');
        }
        // the definition, as a template writes it
        $options = ['export_target' => [TemplateExportTarget::TABLE, TemplateExportTarget::NOTIFY], 'target_tables' => [$table->table_name]];
        $name = 'archive_' . $table->table_name;
        $config = TemplateExporter::getExportData($name, strval($table->table_view_name), '', $options);
        $lang = TemplateExporter::getExportData($name, strval($table->table_view_name), '', $options, true);
        $extras = static::extras($table, $config);
        $locale = \App::getLocale();
        $configJson = strval(json_encode($config, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $langJson = strval(json_encode($lang, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $zip->addFromString(static::DEFINITION, $configJson);
        $zip->addFromString('definition/lang/' . $locale . '/lang.json', $langJson);

        // the rows (all of them), what belongs to them, their history
        $db = getDBTableName($table);
        $columns = \Schema::getColumnListing('custom_values');
        $hash = hash_init('sha256');
        $parts = [];
        $ids = [];
        $count = 0;
        $belonging = new ArchiveBelonging($work);
        // a table whose JSON keeps no copy of the single-valued columns (CLEANED): the archive holds the whole value,
        // completed from the typed columns (the restore makes a table that keeps its values in the JSON)
        $lackCopy = \Exceedone\Exment\Services\Storage\ShadowFreeRows::lackCopy($table);
        DB::table($db)->select($columns)->orderBy('id')->chunkById(DataArchiver::PART_ROWS, function ($rows) use (&$parts, &$ids, &$count, $hash, $zip, $work, $belonging, $table, $lackCopy, $db) {
            $buffer = '';
            $chunk = [];
            $datas = [];
            foreach ($rows as $row) {
                $datas[] = (array)$row;
            }
            if ($lackCopy) {
                $datas = \Exceedone\Exment\Services\Storage\ShadowFreeRows::withValues($table, $db, $datas);
            }
            foreach ($datas as $data) {
                $buffer .= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                hash_update($hash, $data['id'] . ',');
                $chunk[] = $data['id'];
                $count++;
            }
            $name = sprintf('parts/%05d.ndjson.gz', count($parts) + 1);
            $file = $work . '/' . basename($name);
            file_put_contents($file, strval(gzencode($buffer, 6)));
            $zip->addFile($file, $name);
            $parts[] = ['name' => $name, 'rows' => count($chunk), 'sha256' => hash_file('sha256', $file)];
            $ids = array_merge($ids, $chunk);
            $belonging->add($table, $chunk);
        }, 'id');
        $revisions = '';
        $revisionCount = 0;
        foreach (DB::table('revisions')->where('revisionable_type', $table->table_name)->orderBy('id')->cursor() as $row) {
            $revisions .= json_encode((array)$row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            $revisionCount++;
        }
        $revisionsGz = strval(gzencode($revisions, 6));
        $zip->addFromString('revisions.ndjson.gz', $revisionsGz);
        $idsHash = hash_final($hash);
        $manifest = [
            'format' => DataArchiver::FORMAT, 'uuid' => $archive->uuid, 'kind' => $archive->kind, 'source' => $archive->source,
            'custom_table' => $table->table_name, 'table_view_name' => strval($table->table_view_name),
            'columns' => $columns, 'count' => $count, 'ids_hash' => $idsHash, 'exment_version' => $archive->exment_version,
            'created_at' => DataArchiver::now()->format('Y-m-d H:i:s'), 'parts' => $parts, 'locale' => $locale,
            'definition' => ['config' => hash('sha256', $configJson), 'lang' => hash('sha256', $langJson)],
            'revisions' => ['name' => 'revisions.ndjson.gz', 'rows' => $revisionCount, 'sha256' => hash('sha256', $revisionsGz)],
            'storage' => static::storageOf($table),
        ] + $extras + $belonging->close($zip);
        $zip->addFromString('manifest.json', strval(json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)));
        if (!$zip->close()) {
            throw new ArchiveException('write');
        }
        return ['zip' => $zipPath, 'count' => $count, 'ids_hash' => $idsHash, 'ids' => $ids, 'files' => $belonging->fileUuids()];
    }

    /**
     * The definition and the history are in the zip as written (with the check of DataArchiver).
     *
     * @param array<string, mixed> $manifest
     */
    public static function verify(\ZipArchive $zip, array $manifest): void
    {
        $locale = strval($manifest['locale'] ?? 'en');
        $config = $zip->getFromName(static::DEFINITION);
        $lang = $zip->getFromName('definition/lang/' . $locale . '/lang.json');
        $revisions = $zip->getFromName('revisions.ndjson.gz');
        if (!is_string($config) || !hash_equals(strval($manifest['definition']['config'] ?? ''), hash('sha256', $config))
            || !is_string($lang) || !hash_equals(strval($manifest['definition']['lang'] ?? ''), hash('sha256', $lang))
            || !is_string($revisions) || !hash_equals(strval($manifest['revisions']['sha256'] ?? ''), hash('sha256', $revisions))) {
            throw new ArchiveException('broken');
        }
    }

    /**
     * How the table keeps its values, and the plugin that created it: the template of a table has neither.
     *
     * @return array{mode: string, copy: bool, created_by_plugin: string|null}
     */
    protected static function storageOf(CustomTable $table): array
    {
        $storage = TableStorage::fresh($table);
        $creator = $table->getOption(PluginTableStorage::CREATOR_OPTION);
        return [
            'mode' => $storage->readsPhysical() ? StorageMode::PHYSICAL : StorageMode::JSON,
            'copy' => !ShadowlessQuery::appliesTo($table),
            'created_by_plugin' => is_nullorempty($creator) ? null : strval($creator),
        ];
    }

    // ============================================================ restore

    /**
     * The import that makes the table again, in the form it had (a JSON table as JSON): in typed columns where the site has
     * them, with the JSON copy when it had it, or when a plugin that does not say it works without the copy may use the table.
     * An archive that does not say the form (from 7.3, or a release candidate of 8.0): as a new table of the site, but with the
     * JSON copy; as JSON while a plugin that does not say it is ready for typed columns may use the table.
     *
     * @param array<string, mixed> $storage storageOf() of the archive
     */
    protected static function importerOf(string $name, array $storage): TemplateImporter
    {
        // the table is not there yet: the plugins are asked by its name and the plugin that created it
        $table = new CustomTable();
        $table->table_name = $name;
        $creator = $storage['created_by_plugin'] ?? null;
        $table->setOption(PluginTableStorage::CREATOR_OPTION, $creator);
        $said = isset($storage['mode']);
        $mode = $said ? strval($storage['mode']) : (PluginTableStorage::mayBeOfAPluginNotReady($table) ? StorageMode::JSON : NewTableStorage::defaultMode());
        if ($mode === StorageMode::PHYSICAL && !app(PhysicalTableInitializer::class)->isOffered()) {
            $mode = StorageMode::JSON;
        }
        $importer = (new TemplateImporter())->setStorageMode($mode);
        if (is_string($creator) && $creator !== '') {
            $importer->setCreatorPlugin($creator);
        }
        $maybe = PhysicalOnlyPlugins::maybeNotReady($table);
        $needsCopy = !$said || boolval($storage['copy'] ?? true) || count(PhysicalOnlyPlugins::notReady($table)) > 0 || count($maybe['named']) > 0 || count($maybe['unknown']) > 0;
        return $importer->setPhysicalOnly($needsCopy ? false : PhysicalOnlyDefault::enabled());
    }

    /**
     * What a restore would do: the version that wrote it, the rows, and whether a table of the same
     * name is there (then it is refused).
     *
     * @return array{version: string|null, written_at: string|null, count: int, existing: int, insert: int, missing_columns: array<int, string>, table: bool, exists: bool}
     */
    public static function restorePreview(DataArchive $archive): array
    {
        $manifest = DataArchiver::read($archive);
        $exists = CustomTable::getEloquent(static::nameOf($archive->source)) !== null;
        return [
            'version' => isset($manifest['exment_version']) ? strval($manifest['exment_version']) : null,
            'written_at' => isset($manifest['created_at']) ? strval($manifest['created_at']) : null,
            'count' => intval($manifest['count'] ?? 0), 'existing' => 0, 'insert' => $exists ? 0 : intval($manifest['count'] ?? 0),
            'missing_columns' => array_values(array_diff((array)($manifest['columns'] ?? []), \Schema::getColumnListing('custom_values'))),
            'table' => !$exists, 'exists' => $exists,
        ];
    }

    /**
     * Make the table again from the definition and put back its rows, what belonged to them and
     * their history.
     */
    public static function restore(DataArchive $archive, ?int $userId = null): int
    {
        static::$notes = [];
        $name = static::nameOf($archive->source);
        if (CustomTable::getEloquent($name) !== null) {
            throw new ArchiveException('table_exists', ['table' => $name]);
        }
        $preview = static::restorePreview($archive);
        if (count($preview['missing_columns']) > 0) {
            throw new ArchiveException('columns', ['columns' => implode(', ', $preview['missing_columns'])]);
        }
        $work = ArchiveStore::workDir();
        $inserted = 0;
        try {
            // the definition: as a template is installed
            /** @var array<string, mixed> $kept the manifest */
            $kept = [];
            DataArchiver::read($archive, null, function (\ZipArchive $zip, array $manifest) use ($work, &$kept) {
                static::verify($zip, $manifest);
                $kept = $manifest;
                $locale = strval($manifest['locale'] ?? 'en');
                $dir = $work . '/definition';
                @mkdir($dir . '/lang/' . \App::getLocale(), 0700, true);
                file_put_contents($dir . '/config.json', strval($zip->getFromName(static::DEFINITION)));
                // the names in the language it was written in, also for the language of now
                file_put_contents($dir . '/lang/' . \App::getLocale() . '/lang.json', strval($zip->getFromName('definition/lang/' . $locale . '/lang.json')));
            });
            // the rows below are put in with their typed columns (StorageBulkWrite)
            $importer = static::importerOf($name, (array)($kept['storage'] ?? []));
            $json = $importer->getMergeJson(strval(file_get_contents($work . '/definition/config.json')), ['basePath' => $work . '/definition']);
            $importer->import($json);
            \Exceedone\Exment\Model\System::clearRequestSession();
            \Exceedone\Exment\Model\System::clearCache();
            // made by the import just above (the check before the import saw none)
            /** @var CustomTable|null $table */
            $table = CustomTable::getEloquent($name);
            if (!isset($table)) {
                throw new ArchiveException('write');
            }
            $notes = static::restoreExtras($table, $kept);
            $db = getDBTableName($table);
            /** @var array<int, array<string, mixed>> $chunk the rows read, put in by the reader */
            $chunk = [];
            $put = [];
            $flush = function () use (&$chunk, &$inserted, &$put, $db) {
                if (count($chunk) > 0) {
                    $rows = $chunk;
                    // a table made in typed columns gets them from the values of the archive, as the rows put back
                    // into a table are (DataArchiver::restore); a JSON table: the INSERT as before
                    \Exceedone\Exment\Services\Storage\StorageBulkWrite::run($db, function () use ($db, $rows) {
                        return DB::table($db)->insert($rows);
                    }, null, function ($storageTable) use ($db, $rows) {
                        foreach ($rows as $row) {
                            \Exceedone\Exment\Services\Storage\StorageBulkWrite::projectRow($storageTable, $db, $row['id']);
                        }
                    }, function ($storageTable) use ($db, $rows) {
                        return \Exceedone\Exment\Services\Storage\StorageBulkWrite::insertRows($storageTable, $db, $rows);
                    });
                    $inserted += count($chunk);
                    foreach ($chunk as $row) {
                        $put[] = $row['id'];
                    }
                    $chunk = [];
                }
            };
            DataArchiver::read($archive, function (array $row) use (&$chunk, $flush) {
                $chunk[] = $row;
                if (count($chunk) >= DataArchiver::RESTORE_CHUNK) {
                    $flush();
                }
            });
            $flush();
            $parents = array_flip(array_map('strval', $put));
            DataArchiver::read($archive, null, function (\ZipArchive $zip, array $manifest) use ($table, $parents) {
                ArchiveBelonging::restore($zip, $manifest, $table, $parents);
                $lines = gzdecode(strval($zip->getFromName('revisions.ndjson.gz')));
                $rows = [];
                foreach (explode("\n", is_string($lines) ? $lines : '') as $line) {
                    $row = $line === '' ? null : json_decode($line, true);
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
                foreach (array_chunk($rows, 200) as $chunk) {
                    $there = array_flip(array_map('strval', DB::table('revisions')->whereIn('id', array_column($chunk, 'id'))->pluck('id')->all()));
                    $new = array_values(array_filter($chunk, function ($row) use ($there) {
                        return !isset($there[strval($row['id'])]);
                    }));
                    if (count($new) > 0) {
                        DB::table('revisions')->insert($new);
                    }
                }
            });
            \Exceedone\Exment\Services\Encryption\PlainValues::afterRestore($table);
            static::$notes = $notes;
            $message = count($notes) > 0 ? mb_substr(implode(' ', $notes), 0, 1000) : null;
            $archive->update(['status' => DataArchive::STATUS_RESTORED, 'restored_count' => intval($archive->restored_count) + $inserted, 'custom_table_id' => $table->id, 'message' => $message]);
            DataArchiver::event($archive, $archive->source, 'restore', $inserted, 'the table ' . $name . (isset($message) ? ': ' . $message : ''), $userId);
            return $inserted;
        } finally {
            ArchiveStore::removeDir($work);
        }
    }

    /**
     * What the last restore made or could not make again (for the page).
     *
     * @var array<int, string>
     */
    public static $notes = [];

    /**
     * After the table is made again: its personal views back to their owners, a default form and
     * view when none came back, the items of the menu, and the notice of the dashboards.
     *
     * @param array<string, mixed> $manifest
     * @return array<int, string> what to tell
     */
    protected static function restoreExtras(CustomTable $table, array $manifest): array
    {
        $notes = [];
        $t = function (string $key, array $values = []): string {
            return strval(exmtrans('data_archive.whole_notes.' . $key, $values));
        };

        // the personal views: the import made them as the one who restores; give them back
        $users = getDBTableName(CustomTable::getEloquent(SystemTableName::USER));
        foreach ((array)($manifest['user_views'] ?? []) as $kept) {
            $view = CustomView::withoutGlobalScopes()->where('custom_table_id', $table->id)->where('suuid', strval($kept['suuid'] ?? ''))->first();
            if (!isset($view)) {
                continue;
            }
            $owner = $kept['user_id'] ?? null;
            if (!isset($owner) || !DB::table($users)->where('id', $owner)->whereNull('deleted_at')->exists()) {
                $view->delete();
                $notes[] = $t('view_owner_missing', ['view' => strval($kept['name'] ?? $view->view_view_name)]);
                continue;
            }
            DB::table('custom_views')->where('id', $view->id)->update(['view_type' => ViewType::USER, 'created_user_id' => $owner, 'updated_user_id' => $owner]);
            $type = ShareTargetType::VIEW()->toString();
            DB::table('data_share_authoritables')->where('parent_id', $view->id)->where('parent_type', $type)->delete();
            foreach ((array)($kept['shares'] ?? []) as $share) {
                DB::table('data_share_authoritables')->insert(['parent_id' => $view->id, 'parent_type' => $type, 'created_at' => DataArchiver::now(), 'updated_at' => DataArchiver::now()] + array_intersect_key((array)$share, array_flip(['authoritable_type', 'authoritable_user_org_type', 'authoritable_target_id'])));
            }
        }

        // nothing came back to enter or to list the rows: the defaults, as the screen makes them
        if ($table->custom_forms()->count() === 0) {
            CustomForm::getDefault($table);
            $notes[] = $t('default_form');
        }
        if (CustomView::withoutGlobalScopes()->where('custom_table_id', $table->id)->count() === 0) {
            CustomView::getAllData($table);
            $notes[] = $t('default_view');
        }

        // the items of the menu, with the new id of the table
        $menuTable = (new Menu())->getTable();
        foreach ((array)($manifest['menus'] ?? []) as $menu) {
            $menu = (array)$menu;
            $parent = intval($menu['parent_id'] ?? 0);
            $top = $parent !== 0 && !DB::table($menuTable)->where('id', $parent)->exists();
            DB::table($menuTable)->insert([
                'parent_id' => $top ? 0 : $parent, 'order' => intval($menu['order'] ?? 0),
                'title' => $menu['title'] ?? $table->table_view_name, 'icon' => $menu['icon'] ?? null, 'uri' => $menu['uri'] ?? $table->table_name,
                'menu_type' => MenuType::TABLE, 'menu_name' => $menu['menu_name'] ?? $table->table_name, 'menu_target' => $table->id,
                'options' => $menu['options'] ?? null, 'created_at' => DataArchiver::now(), 'updated_at' => DataArchiver::now(),
            ]);
            $notes[] = $t($top ? 'menu_top' : 'menu_back');
        }

        if (boolval($manifest['dashboard'] ?? false)) {
            $notes[] = $t('dashboard');
        }
        \Exceedone\Exment\Model\System::clearCache();
        return array_values(array_unique($notes));
    }
}
