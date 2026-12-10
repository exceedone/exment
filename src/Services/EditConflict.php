<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Illuminate\Support\Facades\DB;

/**
 * Optimistic locking of the data (ISS02991): a save does not overwrite what another person saved
 * after the page was opened.
 *
 * - the edit page sends the version it opened (FIELD); the save stops when the record (or one of
 *   its child rows of the form, 1:n) changed since, unless the person chose "overwrite anyway"
 *   (OVERWRITE). The stop is a validation error: what was typed stays on the page
 * - the API checks only when the caller sends If-Match (the ETag of the record); 412 when it
 *   changed. A call without it saves as before
 * - the kanban and an inline edit of the list send the updated_at of the row (as before)
 * - the system setting "data_optimistic_lock" (on at first) turns it off
 * - a plugin or a script that saves from its code is not checked
 * - the encrypted columns (ISS00148): the page shows "****" for their values, before and now (the
 *   values are not revealed here); the version is a keyed hash (HMAC with APP_KEY), so the
 *   hidden field does not let anyone check a guess of a value
 */
class EditConflict
{
    /** The hidden field of the edit page: the version it opened. */
    public const FIELD = '_exment_version';

    /** The checkbox "overwrite anyway". */
    public const OVERWRITE = '_exment_overwrite';

    public static function enabled(): bool
    {
        $value = System::data_optimistic_lock();
        return is_null($value) ? true : boolval($value);
    }

    /**
     * The version of a record: its updated time and its values, and those of its child rows (1:n)
     * when $withChildren. Another save changes it, even in the same second.
     */
    public static function versionOf(CustomValue $value, bool $withChildren = true): string
    {
        $parts = [strval($value->updated_at), strval(json_encode($value->getAttribute('value'), JSON_UNESCAPED_UNICODE))];
        if ($withChildren) {
            foreach (static::childRelations($value) as $relation) {
                $child = $relation->child_custom_table_cache;
                if (!isset($child)) {
                    continue;
                }
                $rows = DB::table(getDBTableName($child))->where('parent_type', $value->custom_table->table_name)->where('parent_id', $value->id)
                    ->whereNull('deleted_at')->orderBy('id')->get(['id', 'updated_at']);
                foreach ($rows as $row) {
                    $parts[] = $child->table_name . ':' . $row->id . '@' . strval($row->updated_at);
                }
            }
        }
        // keyed: the version is in the page and the ETag, and the values hashed may be secret
        return hash_hmac('sha1', implode("\n", $parts), static::hashKey());
    }

    /**
     * The key of the version: APP_KEY (a fixed text when there is none, as in a test).
     */
    protected static function hashKey(): string
    {
        $key = config('app.key');
        return is_string($key) && $key !== '' ? $key : 'exment-edit-conflict';
    }

    /**
     * The ETag of a record for the API (weak: the record as Exment shows it).
     */
    public static function etagOf(CustomValue $value): string
    {
        return 'W/"' . static::versionOf($value, false) . '"';
    }

    /**
     * Whether an If-Match of the API names the record as it is now ("*": any).
     */
    public static function matchesIfMatch(CustomValue $value, string $ifMatch): bool
    {
        $current = static::etagOf($value);
        foreach (array_map('trim', explode(',', $ifMatch)) as $tag) {
            if ($tag === '*' || $tag === $current || 'W/' . $tag === $current || $tag === substr($current, 2)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What changed since the version $opened, or null when nothing did (or the check is off).
     *
     * @return array{user: string|null, at: string|null, columns: array<int, array{column: string, label: string, before: mixed, now: mixed}>}|null
     */
    public static function conflictOf(CustomValue $value, ?string $opened, bool $withChildren = true): ?array
    {
        if (!static::enabled() || is_nullorempty($opened) || !$value->exists) {
            return null;
        }
        if (hash_equals(static::versionOf($value, $withChildren), strval($opened))) {
            return null;
        }
        return [
            'user' => static::userName($value->updated_user_id ?? null),
            'at' => isset($value->updated_at) ? $value->updated_at->format('Y-m-d H:i') : null,
            'columns' => static::changedColumns($value),
        ];
    }

    /**
     * The columns the last save of another person changed (from the revisions: the value before
     * that save and now). Empty when the table keeps no revision.
     *
     * @return array<int, array{column: string, label: string, before: mixed, now: mixed}>
     */
    public static function changedColumns(CustomValue $value): array
    {
        $revision = DB::table('revisions')->where('revisionable_type', $value->custom_table->table_name)
            ->where('revisionable_id', $value->id)->where('key', 'value')->whereNull('deleted_at')->orderByDesc('id')->first();
        if (!isset($revision)) {
            return [];
        }
        $before = json_decode(strval($revision->old_value), true);
        $now = (array)$value->getAttribute('value');
        $before = is_array($before) ? $before : [];
        $changed = [];
        foreach ($value->custom_table->custom_columns_cache as $column) {
            $name = $column->column_name;
            $old = $before[$name] ?? null;
            $new = $now[$name] ?? null;
            if (EncryptedColumns::isEncrypted($column)) {
                // compared as plain values (the revision keeps the encrypted one, a new one each
                // save), shown masked: neither the plain value nor the encrypted text on the page
                $old = static::plainOf($old);
                $new = static::plainOf($new);
                if (json_encode($old) !== json_encode($new)) {
                    $changed[] = ['column' => $name, 'label' => strval($column->column_view_name), 'before' => static::maskOf($old), 'now' => static::maskOf($new)];
                }
                continue;
            }
            if (json_encode($old) !== json_encode($new)) {
                $changed[] = ['column' => $name, 'label' => strval($column->column_view_name), 'before' => $old, 'now' => $new];
            }
        }
        return $changed;
    }

    /**
     * The plain value of an encrypted column (the text kept when it cannot be decrypted).
     *
     * @param mixed $value
     * @return mixed
     */
    protected static function plainOf($value)
    {
        if (EncryptedValue::isEncrypted($value)) {
            $plain = EncryptedValue::decrypt(strval($value));
            return $plain ?? $value;
        }
        return $value;
    }

    /**
     * "****" for a value of an encrypted column, null when it has none.
     *
     * @param mixed $value
     */
    protected static function maskOf($value): ?string
    {
        return is_nullorempty($value) ? null : EncryptedValue::MASK;
    }

    /** The session key of a conflict told to the edit page (for its next drawing). */
    public const SESSION_KEY = 'exment_edit_conflict';

    /**
     * The save was stopped: the edit page, drawn again with what was typed, shows who changed
     * what and lets the person overwrite anyway.
     *
     * @param array<string, mixed> $conflict
     */
    public static function tellThePage(CustomValue $value, array $conflict): void
    {
        try {
            session()->flash(static::SESSION_KEY, [
                'table' => $value->custom_table->table_name, 'id' => $value->id,
                'version' => static::versionOf($value), 'conflict' => $conflict,
            ]);
        } catch (\Throwable $e) {
            // no session (a command): only the error of the field
        }
    }

    /**
     * The conflict told for this record, when the page is drawn again after it.
     *
     * @param int|string $id
     * @return array<string, mixed>|null
     */
    public static function toldFor(string $tableName, $id): ?array
    {
        try {
            $told = session()->get(static::SESSION_KEY);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($told) || ($told['table'] ?? null) !== $tableName || strval($told['id'] ?? '') !== strval($id)) {
            return null;
        }
        return $told;
    }

    /**
     * The box of the edit page after a stopped save: who, when, what changed, a link to the record
     * as it is now (another tab: what was typed stays here), and "overwrite anyway".
     *
     * @param array<string, mixed> $told
     */
    public static function boxHtml(array $told, string $showUrl): string
    {
        $conflict = (array)($told['conflict'] ?? []);
        $rows = '';
        foreach ((array)($conflict['columns'] ?? []) as $column) {
            $rows .= '<tr><th>' . esc_html(strval($column['label'] ?? '')) . '</th><td>' . esc_html(static::text($column['before'] ?? null)) . '</td><td>' . esc_html(static::text($column['now'] ?? null)) . '</td></tr>';
        }
        $detail = $rows !== ''
            ? '<table class="table table-condensed" style="max-width:800px"><thead><tr><th>' . esc_html(exmtrans('custom_value.conflict.column')) . '</th><th>' . esc_html(exmtrans('custom_value.conflict.before')) . '</th><th>' . esc_html(exmtrans('custom_value.conflict.now')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            : '<p>' . esc_html(exmtrans('custom_value.conflict.no_detail')) . '</p>';
        return '<div class="callout callout-warning" id="exment-edit-conflict"><p><b>'
            . esc_html(exmtrans('custom_value.conflict.who_when', ['user' => $conflict['user'] ?? '-', 'at' => $conflict['at'] ?? '-']))
            . '</b></p><p>' . esc_html(exmtrans('custom_value.conflict.kept')) . '</p>' . $detail
            . '<p><a href="' . esc_html($showUrl) . '" target="_blank" rel="noopener">' . esc_html(exmtrans('custom_value.conflict.reload')) . '</a></p>'
            . '<div class="checkbox"><label><input type="checkbox" name="' . static::OVERWRITE . '" value="1"> ' . esc_html(exmtrans('custom_value.conflict.overwrite')) . '</label></div></div>';
    }

    /**
     * @param mixed $value
     */
    protected static function text($value): string
    {
        if (is_null($value) || $value === '') {
            return '-';
        }
        return is_scalar($value) ? strval($value) : strval(json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Kept when a person overwrote anyway.
     */
    public static function recordOverwrite(CustomValue $value, string $via): void
    {
        \Log::info('[Exment] saved over a newer version (overwrite anyway): ' . $value->custom_table->table_name . ' #' . $value->id . ' by ' . strval(\Exment::getUserId()) . ' via ' . $via);
    }

    /**
     * @return \Illuminate\Support\Collection<int, CustomRelation>
     */
    protected static function childRelations(CustomValue $value)
    {
        return CustomRelation::getRelationsByParent($value->custom_table, RelationType::ONE_TO_MANY);
    }

    /**
     * @param mixed $id
     */
    protected static function userName($id): ?string
    {
        if (!isset($id)) {
            return null;
        }
        $user = getModelName(\Exceedone\Exment\Enums\SystemTableName::USER)::find($id);
        return isset($user) ? strval($user->getLabel()) : null;
    }
}
