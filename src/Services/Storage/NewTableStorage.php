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
 */
final class NewTableStorage
{
    /** Values of EXMENT_STORAGE_NEW_TABLE_MODE. */
    public const MODE_JSON = 'json';
    public const MODE_COLUMN = 'column';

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
        $initializer->initialize($table, $actorUserId);
        return null;
    }

    /** The id of the login user, or null (the console). */
    public static function actor(): ?int
    {
        $id = \Exment::getUserId();
        return is_null($id) ? null : intval($id);
    }
}
