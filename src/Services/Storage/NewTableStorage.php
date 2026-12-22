<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;

/**
 * The storage of a NEW table, decided in one place (ISS00064 M1) for every way a table is created:
 * the table screen (create and copy), the template import (the screen, the console, the install,
 * the templates of plugins), the packs of Feature management, Studio and MCP (create_table).
 *
 * One setting decides the default: json | column. EXMENT_STORAGE_NEW_TABLE_MODE (config
 * exment.storage_new_table_mode) when the server sets it, else the system setting storage_new_table_mode
 * (System settings; "json" until it is chosen, "column" on a new site and on a site updated to 8.0 on
 * MySQL / MariaDB: StorageDefaults). "column" takes effect only while the typed columns
 * are offered (ConversionSwitch: the server switch and the feature); otherwise every new table is JSON.
 * An existing table never changes here: only the tables a caller has just created are passed in.
 * System tables (8.0, owner 2026-12-18): the system tables a new install creates (the system template, LINE, the
 * safety check, the system performance log) follow the default of the site too; an existing system table never
 * changes (R6: it holds rows, or it is not JSON, and the screen of the conversion refuses it), and a system table
 * that cannot be initialized stays JSON instead of stopping the install (systemTableStaysJson()).
 *
 * Physical only (PhysicalOnlyDefault, 8.0): a table initialized here keeps no JSON copy of its single-valued columns
 * from the start (CLEANED) while EXMENT_STORAGE_PHYSICAL_ONLY is on (the default) on MySQL / MariaDB; the tables of a
 * plugin only when its config.json also says "storage_physical_only_ready": true. Off: they keep the copy
 * (PHYSICAL_READ), as before. The system tables always keep the copy in 8.0.0 (PHYSICAL_READ).
 *
 * M3: a new table that cannot have typed columns - over a limit of the database (columns, row size,
 * in-record size, row format) or with a single-valued column type that has no typed column - is
 * created as JSON instead of being refused. The administrator is told (the note returned and kept
 * in notes(), shown by the screen that created the table), and the storage history of the table
 * keeps it (custom_table_storage_transitions, operation created_as_json).
 */
final class NewTableStorage
{
    /** Values of EXMENT_STORAGE_NEW_TABLE_MODE. */
    public const MODE_JSON = 'json';
    public const MODE_COLUMN = 'column';

    /** Blockers of PhysicalTableInitializer::blockers() for which a NEW table is created as JSON (M3). */
    public const FALLBACK_CODES = ['too_many_columns', 'row_size_exceeded', 'inrow_size_exceeded', 'row_format_unsupported', 'unsupported_column_type'];

    /** @var array<string, string> the notes of this request, by table name (takeNotes()) */
    private static $notes = [];

    /**
     * What a plugin passes to TemplateImporter::setStorageMode() for the tables it creates to follow the default of
     * the site. A string, so that a plugin can pass it to an Exment that does not know it (it is then "not chosen":
     * the default).
     */
    public const SITE_DEFAULT = 'site_default';

    /** The namespace of the plugins (PluginBootGuard). */
    public const PLUGIN_NAMESPACE = 'App\\Plugins\\';

    /**
     * The key of the config.json of a plugin (kept in its options) by which the plugin says it is ready for the typed
     * columns: it writes its tables only through Exment (the save of a model, Exment's set-based writes), never the JSON
     * "value" straight into a table without its typed columns. Only then do the tables it creates follow the default of
     * the site. Without it they are JSON (ISS00064 D-7): a plugin that cannot be checked - one of the market, one made
     * for a customer - may write its tables straight. "storage_mode": "json" in its config.json keeps them JSON anyway.
     */
    public const PLUGIN_READY_KEY = 'storage_column_ready';

    /** The key of the config.json of a plugin (kept in its options): "json" keeps the tables of the plugin JSON. */
    public const PLUGIN_MODE_KEY = 'storage_mode';

    /**
     * Whether the code that runs now was called by a plugin (a class of App\Plugins\ on the stack).
     */
    public static function calledFromPlugin(): bool
    {
        return !is_null(static::callingPluginNamespace());
    }

    /**
     * The folder of the namespace of the plugin whose class called the code that runs now (App\Plugins\<this>\...), or
     * null when no class of a plugin is on the stack.
     */
    public static function callingPluginNamespace(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 64) as $frame) {
            $class = strval($frame['class'] ?? '');
            if (str_starts_with($class, self::PLUGIN_NAMESPACE)) {
                $rest = substr($class, strlen(self::PLUGIN_NAMESPACE));
                $pos = strpos($rest, '\\');
                return $pos === false ? $rest : substr($rest, 0, $pos);
            }
        }
        return null;
    }

    /**
     * The storage mode for the tables a plugin creates, from its config.json (or the options the installer kept of it):
     * SITE_DEFAULT when it says "storage_column_ready": true (or, as before, "storage_mode": "column"), JSON otherwise
     * and whenever it says "storage_mode": "json".
     *
     * @param array<string, mixed> $config
     */
    public static function forPluginConfig(array $config): string
    {
        $mode = strtolower(trim(strval($config[self::PLUGIN_MODE_KEY] ?? '')));
        if ($mode === self::MODE_JSON || $mode === StorageMode::JSON) {
            return StorageMode::JSON;
        }
        if (in_array($mode, [self::MODE_COLUMN, self::SITE_DEFAULT, StorageMode::PHYSICAL], true)) {
            return self::SITE_DEFAULT;
        }
        $ready = $config[self::PLUGIN_READY_KEY] ?? false;
        $ready = is_bool($ready) ? $ready : filter_var($ready, FILTER_VALIDATE_BOOLEAN);
        return $ready ? self::SITE_DEFAULT : StorageMode::JSON;
    }

    /**
     * The storage mode for the templates in the zip of a plugin (PluginInstaller): "storage_mode" of its config.json.
     *
     * The same as forPluginConfig() with "storage_mode" only (without "storage_column_ready").
     *
     * @param mixed $requested
     */
    public static function forPluginTemplates($requested): string
    {
        return static::forPluginConfig([self::PLUGIN_MODE_KEY => $requested]);
    }

    /**
     * The storage mode for the tables created by the plugin whose class called the code that runs now
     * (TemplateImporter without an explicit mode): what its config.json said (forPluginConfig), read from the
     * options of the installed plugin. A plugin that is not installed (a class of App\Plugins\ without its row): JSON.
     */
    public static function forCallingPlugin(): string
    {
        $plugin = PluginTableStorage::callingPlugin();
        return is_null($plugin) ? StorageMode::JSON : static::forPluginConfig((array)($plugin->options ?? []));
    }

    /**
     * @var array{physical_only: bool, once: bool}|null the custom_tables rows inserted now are inserted already closed
     *      to their data (initializing), for NewTableStorage::apply() to initialize them (claimNewRows)
     */
    private static $pendingClaim = null;

    /** @var array<int, array{physical_only: bool, actor: int|null}> the rows claimed by their INSERT, by spl_object_id */
    private static $claimedRows = [];

    /**
     * Insert the custom_tables rows made by $create already in the state "initializing" (storage_mode json, generation
     * 1), in the same INSERT, so that there is no time at which the new table is visible as a JSON table that takes
     * rows: every read and write of its data before apply() publishes it answers 503 with Retry-After
     * (TableInitializingException). A row written then would make the initialization refuse the table (it would stay
     * JSON). System tables are not claimed (apply() decides them). Nothing is claimed where the typed columns are not
     * offered.
     *
     * @template T
     * @param \Closure(): T $create
     * @return T
     */
    public static function claimNewRows(bool $physicalOnly, \Closure $create)
    {
        $before = static::$pendingClaim;
        $beforeNames = static::$claimedNames;
        static::$claimedNames = [];
        static::$pendingClaim = static::claimOffered() ? ['physical_only' => $physicalOnly, 'once' => false] : null;
        try {
            return $create();
        } catch (\Throwable $ex) {
            // any failure after an INSERT (a transaction that MySQL / MariaDB committed with the DDL of a column is not
            // rolled back): the tables it claimed are released, never left closed to their data
            static::release(static::$claimedNames);
            throw $ex;
        } finally {
            static::$pendingClaim = $before;
            static::$claimedNames = $beforeNames;
        }
    }

    /**
     * @var array<int, bool> the tables this request has just created and claimed for their initialization (by id): only
     *      they take column changes while initializing and are released when their creation fails. A table left
     *      initializing by another request (the page of the conversion resumes it) is not touched.
     */
    private static $beingCreated = [];

    /** A table this request has just created and claimed (claimNewRows, PhysicalTableInitializer::claimNew). */
    public static function markBeingCreated(int $tableId): void
    {
        static::$beingCreated[$tableId] = true;
    }

    /** Whether this request has just created and claimed the table. */
    public static function isBeingCreated(int $tableId): bool
    {
        return isset(static::$beingCreated[$tableId]);
    }

    /** @var array<int, string> the names of the rows claimed in the claimNewRows() that runs now */
    private static $claimedNames = [];

    /**
     * The next custom_tables row inserted (only that one) is claimed as claimNewRows() does: for a screen whose INSERT
     * happens inside a form (CustomTableController).
     */
    public static function claimNextRow(bool $physicalOnly): void
    {
        static::$pendingClaim = static::claimOffered() ? ['physical_only' => $physicalOnly, 'once' => true] : null;
    }

    /** Forget a claimNextRow() that no INSERT used (the form was not saved). */
    public static function forgetNextRow(): void
    {
        if (is_array(static::$pendingClaim) && static::$pendingClaim['once']) {
            static::$pendingClaim = null;
        }
    }

    private static function claimOffered(): bool
    {
        try {
            return TableStorage::installed() && app(PhysicalTableInitializer::class)->isOffered();
        } catch (\Throwable $ex) {
            return false;
        }
    }

    /** CustomTable "creating": a row inserted while a claim is pending is inserted initializing (claimNewRows). */
    public static function creatingRow(CustomTable $table): void
    {
        $claim = static::$pendingClaim;
        if (!is_array($claim)) {
            return;
        }
        if ($claim['once']) {
            static::$pendingClaim = null;
        }
        if (boolval($table->system_flg) || in_array((string)$table->table_name, array_values(\Exceedone\Exment\Enums\SystemTableName::toArray()), true)) {
            return;
        }
        $table->setAttribute('storage_state', StorageState::INITIALIZING);
        $table->setAttribute('storage_mode', StorageMode::JSON);
        $table->setAttribute('storage_generation', 1);
        static::$claimedRows[spl_object_id($table)] = ['physical_only' => $claim['physical_only'] && StorageDefaults::driverSupported(), 'actor' => static::actor()];
        static::$claimedNames[] = (string)$table->table_name;
    }

    /** CustomTable "created": the storage history of a row inserted initializing (what initialize() resumes from). */
    public static function createdRow(CustomTable $table): void
    {
        $key = spl_object_id($table);
        if (!isset(static::$claimedRows[$key])) {
            return;
        }
        $claim = static::$claimedRows[$key];
        unset(static::$claimedRows[$key]);
        static::markBeingCreated((int)$table->id);
        StorageAudit::record((int)$table->id, StorageState::JSON, StorageState::INITIALIZING, 0, 1,
            array_merge(['operation' => 'initialize_physical', 'claimed_at_insert' => true], $claim['physical_only'] ? ['physical_only' => true] : []), $claim['actor']);
    }

    /** The setting name of the mode in the system settings (Define::SYSTEM_SETTING_NAME_VALUE). */
    public const SETTING = 'storage_new_table_mode';

    /**
     * The configured mode of new tables: 'json' (the default) or 'column' ('physical' is read as 'column').
     * .env (EXMENT_STORAGE_NEW_TABLE_MODE) wins; else the system setting.
     */
    public static function configuredMode(): string
    {
        $env = static::envMode();
        if (!is_null($env)) {
            return $env;
        }
        try {
            $stored = \Exceedone\Exment\Model\System::storage_new_table_mode();
        } catch (\Throwable $ex) {
            // the settings cannot be read (no database yet, an install): JSON
            return self::MODE_JSON;
        }
        return static::normalize($stored) ?? self::MODE_JSON;
    }

    /**
     * The choices of the system settings.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::MODE_COLUMN => strval(exmtrans('system.storage_new_table_mode_options.column')),
            self::MODE_JSON => strval(exmtrans('system.storage_new_table_mode_options.json')),
        ];
    }

    /**
     * The help of the select "Storage mode" of the screens that create a table (create, copy, template import): what
     * the select does, and the default of this site (the one preselected, NewTableStorage::defaultMode()) and where it
     * is set, so that the words and the default shown agree.
     */
    public static function formHelp(): string
    {
        $mode = static::defaultMode() === StorageMode::PHYSICAL ? 'storage_mode_physical' : 'storage_mode_json';
        $key = is_null(static::envMode()) ? 'custom_table.storage_mode_site_default' : 'custom_table.storage_mode_site_default_env';
        return strval(exmtrans('custom_table.storage_mode_help')) . ' ' . strval(exmtrans($key, ['mode' => exmtrans('custom_table.' . $mode)]));
    }

    /** EXMENT_STORAGE_NEW_TABLE_MODE of .env, normalized; null when it is not set. */
    public static function envMode(): ?string
    {
        return static::normalize(config('exment.storage_new_table_mode'));
    }

    /**
     * 'column' or 'json' ('physical' is read as 'column', any other text as 'json'); null for nothing.
     *
     * @param mixed $value
     */
    public static function normalize($value): ?string
    {
        if (is_null($value)) {
            return null;
        }
        $mode = strtolower(trim(strval($value)));
        if ($mode === '') {
            return null;
        }
        return in_array($mode, [self::MODE_COLUMN, StorageMode::PHYSICAL], true) ? self::MODE_COLUMN : self::MODE_JSON;
    }

    /**
     * The StorageMode a new table gets when nothing else is chosen: physical when the setting says
     * column and the typed columns are offered, else JSON.
     */
    public static function defaultMode(): string
    {
        // tests only: every table the tests create is physical only (PhysicalOnlyDefault::forcedForTests)
        if (PhysicalOnlyDefault::forcedForTests()) {
            return StorageMode::PHYSICAL;
        }
        if (static::configuredMode() === self::MODE_COLUMN && app(PhysicalTableInitializer::class)->isOffered()) {
            return StorageMode::PHYSICAL;
        }
        return StorageMode::JSON;
    }

    /**
     * The StorageMode of a new table: what was chosen (the select of the screens: json or physical),
     * else the default. Any other value (none, empty) is "not chosen".
     *
     * @param mixed $requested
     */
    public static function resolve($requested): string
    {
        if ($requested === StorageMode::PHYSICAL || $requested === StorageMode::JSON) {
            return $requested;
        }
        return static::defaultMode();
    }

    /**
     * Give a table the caller has just created the mode resolved for it. JSON: nothing to do. Physical: its value
     * table is created when missing and the table is initialized (PhysicalTableInitializer), before any record can
     * be written.
     *
     * A system table (8.0): only one that is still empty and JSON is initialized (an existing one never changes),
     * and it never stops the install: not offered, a blocker or a failure leaves it JSON (the login of the site
     * depends on it; a table left "initializing" would refuse every read).
     *
     * @param bool|null $physicalOnly published without the JSON copy (CLEANED); null: as the code that creates it is
     *                                (PhysicalOnlyDefault::forCaller: the site, or the config.json of a plugin)
     * @return string|null a note for the administrator (null: nothing to tell)
     * @throws StorageConversionException physical was asked where it is not offered, or the initialization failed
     */
    public static function apply(CustomTable $table, string $mode, ?int $actorUserId = null, ?bool $physicalOnly = null): ?string
    {
        if ($mode !== StorageMode::PHYSICAL) {
            return null;
        }
        $physicalOnly = $physicalOnly ?? PhysicalOnlyDefault::forCaller();
        $system = ConversionEligibility::isSystemTable($table);
        // tests only: EXMENT_TEST_FORCE_PHYSICAL_ONLY=1 leaves the system tables as the tests have them (JSON)
        if ($system && PhysicalOnlyDefault::forcedForTests() && !PhysicalOnlyDefault::forcedForSystemTables()) {
            return null;
        }
        // 8.0.0: the system tables (users, organizations, mail templates, ...) keep the JSON copy (physical_read) even
        // where a new table is physical only; only the test mode "all" makes them so, to find their readers
        if ($system) {
            $physicalOnly = PhysicalOnlyDefault::forcedForSystemTables();
        }
        $initializer = app(PhysicalTableInitializer::class);
        if (!$initializer->isOffered()) {
            if ($system) {
                return null;
            }
            throw new StorageConversionException(ConversionSwitch::unavailableMessage('custom_table.storage_mode_unavailable'), []);
        }
        $table->createTable();
        // tests only: the value table was made physical only when it was created (PhysicalOnlyDefault::forceNewValueTable)
        if (PhysicalOnlyDefault::forcedForTests() && TableStorage::installed() && PhysicalOnlyDefault::isSettled(TableStorage::fresh($table))) {
            return null;
        }
        if ($system && !static::isNewSystemTable($table)) {
            return null;
        }

        // the columns of a table made at once (a template, a copy) have their index columns of the JSON already: the ones a
        // table without the copy does not need are taken away first, they count toward the size of its row
        $schema = app(PhysicalSchemaManager::class);
        $without = $physicalOnly && !$system && !\DB::table(getDBTableName($table))->exists() && $schema->dropNeedlessIndexColumns($table);

        // M3: over a limit of the database (or a column type without a typed column): JSON, and say so
        $blockers = $initializer->blockers($table, $system);
        if ($without && !empty($blockers)) {
            static::restoreIndexColumns($table);
        }
        $codes = array_values(array_unique(array_map(function ($b) {
            return strval($b['code'] ?? '');
        }, $blockers)));
        // a table claimed before its columns were finished (TemplateImporter::claimCreatedAsPhysical) that cannot be
        // initialized goes back to JSON (still empty: its data was refused meanwhile) rather than stay closed
        if (!empty($codes) && TableStorage::fresh($table)->state() === StorageState::INITIALIZING) {
            $initializer->cancel($table, $actorUserId);
        }
        if (!empty($codes) && empty(array_diff($codes, self::FALLBACK_CODES))) {
            return static::createdAsJson($table, $blockers, $actorUserId);
        }

        if ($system) {
            if (!empty($codes)) {
                \Log::warning('[Exment] the system table ' . $table->table_name . ' stays JSON: ' . implode(', ', $codes));
                return null;
            }
            try {
                $initializer->initialize($table, $actorUserId, true, $physicalOnly);
            } catch (\Throwable $ex) {
                static::systemTableStaysJson($table, $ex, $actorUserId);
            }
            return null;
        }

        try {
            $initializer->initialize($table, $actorUserId, false, $physicalOnly);
        } catch (\Throwable $ex) {
            if ($without) {
                static::restoreIndexColumns($table);
            }
            // a table this request has just created is not left closed to its data: back to a JSON table that takes
            // rows (the reason goes on); any other stays initializing, resumed on the page of the conversion
            static::release([(string)$table->table_name]);
            throw $ex;
        }
        return null;
    }

    /** The index columns of the JSON again on a table that stays JSON. A refusal is logged: the table is to be opened all the same. */
    private static function restoreIndexColumns(CustomTable $table): void
    {
        try {
            app(PhysicalSchemaManager::class)->restoreIndexColumns($table);
        } catch (\Throwable $ex) {
            \Log::warning("[Exment] the index columns of table {$table->id} were not made again: " . $ex->getMessage());
        }
    }

    /**
     * Release new tables left closed to their data (initializing, storage_mode json) by a creation that failed: back to
     * JSON tables that take rows, with their empty typed columns dropped (PhysicalTableInitializer::cancel); when the
     * cancel is refused (a row was written around Exment), the state alone goes back to JSON (the typed columns stay
     * as orphans, never read). Kept in the storage history. Other tables are not touched.
     *
     * @param array<int, string> $tableNames
     */
    public static function release(array $tableNames): void
    {
        foreach ($tableNames as $name) {
            try {
                \Exceedone\Exment\Model\System::clearCache();
                // from the database, not the cache of the tables
                $table = CustomTable::query()->where('table_name', $name)->first();
                if (!($table instanceof CustomTable)) {
                    continue;
                }
                $storage = TableStorage::fresh($table);
                // only a table this request has just created (another one left initializing is resumed on its page)
                if (!static::isBeingCreated((int)$table->id) || $storage->state() !== StorageState::INITIALIZING || $storage->mode() !== StorageMode::JSON) {
                    continue;
                }
                StuckInitialization::release($table, static::actor());
            } catch (\Throwable $ex) {
                \Log::warning('[Exment] the new table ' . $name . ' could not be released after a failed creation: ' . get_class($ex));
            }
        }
        \Exceedone\Exment\Model\System::clearCache();
    }

    /**
     * The default of the site for a system table the caller has just created outside a template (LINE, the safety
     * check): physical on a new 8.0 site on MySQL / MariaDB, else JSON. Nothing for an existing table.
     */
    public static function applyToNewSystemTable(CustomTable $table): void
    {
        static::apply($table, static::defaultMode(), static::actor());
    }

    /**
     * A system table that may still be initialized: JSON and no row at all (soft-deleted ones included). A system
     * table of an existing site holds rows (the users, the mail templates) or was made long ago: it never changes.
     */
    private static function isNewSystemTable(CustomTable $table): bool
    {
        try {
            if (!TableStorage::fresh($table)->isJson()) {
                return false;
            }
        } catch (\InvalidArgumentException $ex) {
            return false;
        }
        return !\Illuminate\Support\Facades\DB::table(getDBTableName($table))->exists();
    }

    /**
     * The initialization of a new system table failed: it is cancelled (the empty typed columns dropped, back to
     * JSON) and the table stays JSON, kept in its storage history and the log. When even the cancel fails, the
     * error is thrown: the table would refuse every read.
     */
    private static function systemTableStaysJson(CustomTable $table, \Throwable $ex, ?int $actorUserId): void
    {
        $storage = TableStorage::fresh($table);
        if ($storage->state() === StorageState::INITIALIZING) {
            app(PhysicalTableInitializer::class)->cancel($table, $actorUserId);
        } elseif (!$storage->isJson()) {
            throw $ex;
        }
        $storage = TableStorage::fresh($table);
        StorageAudit::record((int)$table->id, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(), [
            'operation' => 'created_as_json',
            'reasons' => ['initialize_failed'],
            'error' => get_class($ex),
        ], $actorUserId);
        \Log::warning('[Exment] the system table ' . $table->table_name . ' was created as JSON: its typed columns could not be made (' . get_class($ex) . ': ' . $ex->getMessage() . ')');
    }

    /**
     * The table stays JSON: kept in its storage history and the log, and a note for the administrator.
     *
     * @param array<int, array<string, mixed>> $blockers
     */
    private static function createdAsJson(CustomTable $table, array $blockers, ?int $actorUserId): string
    {
        $codes = array_values(array_unique(array_map(function ($b) {
            return strval($b['code'] ?? '');
        }, $blockers)));
        $storage = TableStorage::fresh($table);
        StorageAudit::record((int)$table->id, $storage->state(), $storage->state(), $storage->generation(), $storage->generation(), [
            'operation' => 'created_as_json',
            'reasons' => $codes,
            'blockers' => array_map(function ($b) {
                return array_intersect_key($b, array_flip(['code', 'column', 'message']));
            }, $blockers),
        ], $actorUserId);
        \Log::warning('[Exment] the table ' . $table->table_name . ' was created as JSON: it cannot have typed columns (' . implode(', ', $codes) . ')');

        $reasons = array_map(function ($code) {
            return exmtrans('custom_table.storage_mode_fallback_reasons.' . $code);
        }, $codes);
        $note = exmtrans('custom_table.storage_mode_fallback', [
            'table' => strval($table->table_view_name ?: $table->table_name),
            'reasons' => implode(' / ', $reasons),
        ]);
        static::$notes[strval($table->table_name)] = $note;
        return $note;
    }

    /**
     * The notes of the tables created in this request (M3), cleared: for the screen that created them.
     *
     * @return array<string, string> by table name
     */
    public static function takeNotes(): array
    {
        $notes = static::$notes;
        static::$notes = [];
        return $notes;
    }

    /** Show the notes of this request to the administrator (a warning on the next page), when there are any. */
    public static function flashNotes(): void
    {
        $notes = static::takeNotes();
        if (count($notes) > 0) {
            admin_warning(exmtrans('custom_table.storage_mode'), admin_html_message(implode('<br />', array_map('esc_html', array_values($notes)))));
        }
    }

    /** The id of the login user, or null (the console). */
    public static function actor(): ?int
    {
        $id = \Exment::getUserId();
        return is_null($id) ? null : intval($id);
    }
}
