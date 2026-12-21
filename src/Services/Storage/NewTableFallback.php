<?php

namespace Exceedone\Exment\Services\Storage;

use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Model\CustomTable;
use Illuminate\Support\Facades\DB;

/**
 * Why a table asked for with typed columns was created as JSON (NewTableStorage M3: over a limit of the database,
 * or a column type without a typed column), for the screens of the table: the table settings and the page of its
 * storage. The note of the request that created it (NewTableStorage::flashNotes) is shown once, and not at all when
 * no screen made the table (a template of a plugin, a pack, Studio, MCP, the console); this one stays while the
 * table is JSON and its storage history ends with that creation (custom_table_storage_transitions, operation
 * created_as_json), in the language of the reader.
 */
final class NewTableFallback
{
    /** The note, or null when the table was not created as JSON in place of typed columns (or changed since). */
    public static function note(CustomTable $table): ?string
    {
        $reasons = static::reasons($table);
        if ($reasons === null) {
            return null;
        }
        return strval(exmtrans('custom_table.storage_mode_fallback', [
            'table' => strval($table->table_view_name ?: $table->table_name),
            'reasons' => implode(' / ', array_map(function ($code) {
                $key = 'custom_table.storage_mode_fallback_reasons.' . $code;
                return trans()->has('exment::exment.' . $key) ? strval(exmtrans($key)) : $code;
            }, $reasons)),
        ])) . ' ' . strval(exmtrans('custom_table.storage_mode_fallback_kept'));
    }

    /**
     * The reasons (codes of NewTableStorage::FALLBACK_CODES) of the creation as JSON, or null.
     *
     * @return array<int, string>|null
     */
    public static function reasons(CustomTable $table): ?array
    {
        if (!TableStorage::installed() || TableStorage::fresh($table)->mode() !== StorageMode::JSON) {
            return null;
        }
        try {
            if (!DB::connection()->getSchemaBuilder()->hasTable('custom_table_storage_transitions')) {
                return null;
            }
            $last = DB::table('custom_table_storage_transitions')->where('custom_table_id', $table->id)->orderByDesc('id')->first();
        } catch (\Throwable $ex) {
            return null;
        }
        if (is_null($last)) {
            return null;
        }
        $details = json_decode(strval($last->attestation ?? ''), true);
        if (!is_array($details) || ($details['operation'] ?? null) !== 'created_as_json') {
            return null;
        }
        $reasons = array_values(array_filter(array_map('strval', (array)($details['reasons'] ?? []))));
        return count($reasons) > 0 ? $reasons : null;
    }
}
