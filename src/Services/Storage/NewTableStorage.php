<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Exceptions\StorageConversionException;
use Exceedone\Exment\Model\CustomTable;

/**
 * The storage of a NEW table, decided in one place (ISS00064 M1) for every way a table is created:
 * the table screen (create and copy), the template import (the screen, the console, the install,
 * the templates of plugins), the packs of Feature management, Studio and MCP (create_table).
 *
 * One setting decides the default: EXMENT_STORAGE_NEW_TABLE_MODE = json | column (config
 * exment.storage_new_table_mode, "json" by default). "column" takes effect only while the typed columns
 * are offered (ConversionSwitch: the server switch and the feature); otherwise every new table is JSON.
 * An existing table never changes here: only the tables a caller has just created are passed in.
 * System tables always stay JSON (R6).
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

    /** The configured mode of new tables: 'json' (the default) or 'column' ('physical' is read as 'column'). */
    public static function configuredMode(): string
    {
        $mode = strtolower(trim(strval(config('exment.storage_new_table_mode', self::MODE_JSON))));
        return in_array($mode, [self::MODE_COLUMN, StorageMode::PHYSICAL], true) ? self::MODE_COLUMN : self::MODE_JSON;
    }

    /**
     * The StorageMode a new table gets when nothing else is chosen: physical when the setting says
     * column and the typed columns are offered, else JSON.
     */
    public static function defaultMode(): string
    {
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
     * Give a table the caller has just created the mode resolved for it. JSON (or a system table):
     * nothing to do. Physical: its value table is created when missing and the table is initialized
     * (PhysicalTableInitializer), before any record can be written.
     *
     * @return string|null a note for the administrator (null: nothing to tell)
     * @throws StorageConversionException physical was asked where it is not offered, or the initialization failed
     */
    public static function apply(CustomTable $table, string $mode, ?int $actorUserId = null): ?string
    {
        if ($mode !== StorageMode::PHYSICAL || ConversionEligibility::isSystemTable($table)) {
            return null;
        }
        $initializer = app(PhysicalTableInitializer::class);
        if (!$initializer->isOffered()) {
            throw new StorageConversionException(exmtrans('custom_table.storage_mode_unavailable'), []);
        }
        $table->createTable();

        // M3: over a limit of the database (or a column type without a typed column): JSON, and say so
        $blockers = $initializer->blockers($table);
        $codes = array_values(array_unique(array_map(function ($b) {
            return strval($b['code'] ?? '');
        }, $blockers)));
        if (!empty($codes) && empty(array_diff($codes, self::FALLBACK_CODES))) {
            return static::createdAsJson($table, $blockers, $actorUserId);
        }

        $initializer->initialize($table, $actorUserId);
        return null;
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
