<?php

namespace Exceedone\Exment\Services\Encryption;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Features;

/**
 * The columns kept encrypted in the database (ISS00148, stage 1).
 *
 * A column of a text type with the option "encrypted" keeps its values as EncryptedValue in
 * the json of the row: encrypted when the row is saved (encryptForSave, from the saving event
 * of CustomValue, and encryptStatement, right before the statement of every save) and
 * decrypted when the json is read (decryptValues, from its cast), so the
 * code that reads a row reads the plain value. The database, a dump and a backup hold only the
 * encrypted one; the key is not in them (DataKeys).
 *
 * The option is offered while the feature (Feature management, "encrypted_columns") is on. A
 * column already encrypted stays so when the feature is turned off: its values are still
 * decrypted to be read and encrypted when saved, until the option is turned off (which
 * converts the values back, as turning it on converts them: EncryptColumnJob).
 *
 * An encrypted value cannot be searched by a part, sorted or summed: the database sees only
 * the encrypted text. The option cannot be set with the search index, unique or multiple.
 */
class EncryptedColumns
{
    public const FEATURE = 'encrypted_columns';

    /** The column types that can be encrypted (text, not numbers, dates or references). */
    public const TYPES = [ColumnType::TEXT, ColumnType::TEXTAREA, ColumnType::EMAIL, ColumnType::URL];

    /** The options it cannot be set with. */
    public const CONFLICTS = ['index_enabled', 'unique', 'multiple_enabled'];

    public static function featureOn(): bool
    {
        return Features::enabled(static::FEATURE);
    }

    public static function supports(?string $columnType): bool
    {
        return in_array($columnType, static::TYPES, true);
    }

    /**
     * @param CustomColumn|null $column
     */
    public static function isEncrypted($column): bool
    {
        return isset($column) && static::supports($column->column_type) && boolval($column->getOption('encrypted'));
    }

    /**
     * How many last characters the masked value shows (0 to 4, default 4).
     */
    public static function visible(CustomColumn $column): int
    {
        $visible = $column->getOption('encrypted_mask_visible');
        return is_nullorempty($visible) ? 4 : max(0, min(4, intval($visible)));
    }

    /**
     * Whether the user of the request may see the plain values of the encrypted columns of a
     * table (of a record): "Show the encrypted values" of the role groups (a system
     * administrator may, as for every permission), and the record readable.
     *
     * @param mixed $id the record, null: the table
     */
    public static function canReveal(CustomTable $table, $id = null): bool
    {
        if (!$table->hasPermission([Permission::CUSTOM_VALUE_REVEAL])) {
            return false;
        }
        return !isset($id) || $table->hasPermissionData($id) === true;
    }

    /**
     * A value of an encrypted column as it is shown: "****1234". An encrypted text (a revision,
     * or a value whose key is not here) is decrypted first; one that cannot be is "cannot be read".
     *
     * @param mixed $value
     */
    public static function masked(CustomColumn $column, $value): string
    {
        if (is_nullorempty($value)) {
            return '';
        }
        $value = strval($value);
        if (EncryptedValue::isEncrypted($value)) {
            $plain = EncryptedValue::decrypt($value);
            if (!isset($plain)) {
                // the service of the keys not reached now (ISS02929), or the key is not here
                return strval(exmtrans(DataKeys::unavailable() !== null ? 'encrypted.unavailable' : 'encrypted.unreadable'));
            }
            $value = $plain;
        }
        return EncryptedValue::mask($value, static::visible($column));
    }

    /** @var bool|null set by a test: whether the save is the post of a form (null: from the request) */
    public static $formPost;

    /** @var bool the script of the buttons was added to the page */
    protected static $scriptAdded = false;

    /**
     * The script of the "show" buttons, once a page: the plain value asked for (and logged),
     * shown for a while, then masked again.
     */
    public static function revealScript(): void
    {
        if (static::$scriptAdded) {
            return;
        }
        static::$scriptAdded = true;
        $seconds = max(5, intval(config('exment.encrypted_reveal_seconds', 30))) * 1000;
        \ExmentAdminCore\Admin\Admin::script(<<<EOT
$(document).off('click.exmReveal').on('click.exmReveal', '.exm-encrypted-reveal', function (e) {
    e.preventDefault();
    e.stopPropagation();
    var \$btn = $(this), \$text = \$btn.prevAll('.exm-encrypted').first(), masked = \$text.text();
    if (\$btn.prop('disabled')) { return; }
    \$btn.prop('disabled', true);
    $.ajax({ url: \$btn.data('url'), type: 'POST', data: { _token: LA.token } }).done(function (res) {
        \$text.text(res && res.value != null ? String(res.value) : '');
        setTimeout(function () { \$text.text(masked); \$btn.prop('disabled', false); }, {$seconds});
    }).fail(function (xhr) {
        \$btn.prop('disabled', false);
        toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Error');
    });
});
EOT);
    }

    /**
     * Whether a value has the form of a masked value ("****", "****1234"): what an export or the
     * API gives. It is never written into an encrypted column.
     *
     * @param mixed $value
     */
    public static function isMaskLike($value): bool
    {
        return is_string($value) && preg_match('/^' . preg_quote(EncryptedValue::MASK, '/') . '.{0,4}$/u', $value) === 1;
    }

    /**
     * Whether a value is the sentence given for one that cannot be read (masked(): its key is not here), in any
     * language of Exment: sent back, it is never written over the value.
     *
     * @param mixed $value
     */
    public static function isUnreadableText($value): bool
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        $keys = ['encrypted.unreadable', 'encrypted.unavailable'];
        if (in_array($value, array_map(fn ($key) => strval(exmtrans($key)), $keys), true)) {
            return true;
        }
        // the languages are read only for a text that looks like it
        if (preg_match('/^[(（].+[)）]$/u', $value) !== 1) {
            return false;
        }
        foreach (glob(exment_package_path('resources/lang/*'), GLOB_ONLYDIR) ?: [] as $folder) {
            foreach ($keys as $key) {
                if ($value === strval(trans('exment::exment.' . $key, [], basename($folder)))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The masked value of what a row keeps now in a column ('' when it keeps none).
     *
     * @param mixed $stored the value of the json in the database (encrypted, or plain before the conversion)
     */
    public static function currentMask(CustomColumn $column, $stored): string
    {
        return is_nullorempty($stored) ? '' : static::masked($column, $stored);
    }

    /**
     * The errors of a save (the form, the API, an import: CustomTable::validateValue) that gives an
     * encrypted column a masked value other than the masked value it has now: it would write
     * "****" over the real value. The masked value it has now is taken as "not changed".
     *
     * @param mixed $input the values of the save (an array; anything else has no errors)
     * @param mixed $custom_value
     * @param array<string, mixed> $options
     * @return array<string, array<int, string>>
     */
    public static function maskErrors(CustomTable $table, $input, $custom_value, array $options = []): array
    {
        if (!is_array($input) || count(static::namesOf($table)) === 0) {
            return [];
        }
        $valuePrefix = boolval(array_get($options, 'addValue', true)) ? 'value.' : '';
        $errorPrefix = strval(array_get($options, 'column_name_prefix'));
        $original = [];
        if ($custom_value instanceof CustomValue && $custom_value->exists) {
            $original = json_decode_ex($custom_value->getRawOriginal('value'), true);
            $original = is_array($original) ? $original : [];
            // a table whose JSON keeps no copy of a single-valued column: the value it was loaded with is in the typed column
            if (\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($table)) {
                $original = \Exceedone\Exment\Services\Storage\PublicValueResolver::withLoadedTyped(
                    $custom_value,
                    \Exceedone\Exment\Services\Storage\Projection::decode($custom_value->getRawOriginal('value'))
                ) ?? [];
            }
        }
        $errors = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!static::isEncrypted($column) || !array_has($input, $valuePrefix . $column->column_name)) {
                continue;
            }
            $value = array_get($input, $valuePrefix . $column->column_name);
            if (!static::isMaskLike($value)) {
                continue;
            }
            if ($value === static::currentMask($column, $original[$column->column_name] ?? null)) {
                continue;
            }
            $errors[$errorPrefix . $column->column_name] = [strval(exmtrans('encrypted.masked_input'))];
        }
        return $errors;
    }

    /**
     * The json of a row as it leaves Exment (the API, MCP): the encrypted columns masked.
     *
     * @param mixed $values
     * @return mixed
     */
    public static function maskValues($values, ?CustomTable $table)
    {
        if (!is_array($values) || !isset($table)) {
            return $values;
        }
        foreach ($table->custom_columns_cache as $column) {
            if (static::isEncrypted($column) && array_key_exists($column->column_name, $values)) {
                $values[$column->column_name] = static::masked($column, $values[$column->column_name]);
            }
        }
        return $values;
    }

    /**
     * The names of the encrypted columns of a table.
     *
     * @param CustomTable|null $table
     * @return array<int, string>
     */
    public static function namesOf($table): array
    {
        if (!isset($table)) {
            return [];
        }
        $names = [];
        foreach ($table->custom_columns_cache as $column) {
            if (static::isEncrypted($column)) {
                $names[] = $column->column_name;
            }
        }
        return $names;
    }

    /**
     * The json of a row as it is read: the encrypted values decrypted. A value that cannot be
     * decrypted (its key is not here) stays as it is, so saving the row keeps it.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function decryptValues(array $values, ?CustomTable $table): array
    {
        return static::decryptNamed($values, static::namesOf($table));
    }

    /**
     * decryptValues() with the names of the encrypted columns already in hand (namesOf(), kept per table by
     * PublicValueResolver::plan for the reads of every row).
     *
     * @param array<string, mixed> $values
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    public static function decryptNamed(array $values, array $names): array
    {
        foreach ($names as $name) {
            $value = $values[$name] ?? null;
            if (EncryptedValue::isEncrypted($value)) {
                $plain = EncryptedValue::decrypt($value);
                if (isset($plain)) {
                    $values[$name] = $plain;
                }
            }
        }
        return $values;
    }

    /**
     * Encrypt the values of the encrypted columns of a row before it is written. A value that
     * did not change keeps the encrypted text it had (a new one each time would make every save
     * a change and a revision).
     */
    public static function encryptForSave(CustomValue $model): void
    {
        $names = static::namesOf($model->custom_table);
        if (count($names) === 0) {
            return;
        }
        $values = $model->value;
        if (!is_array($values)) {
            return;
        }
        $original = static::storedBefore($model);

        // the form of a record shows the value of such a column empty: left empty, it stays as it was (also
        // one that is not converted yet: it is written encrypted now)
        $keepEmpty = $model->exists && static::isFormPost();

        $changed = false;
        foreach ($names as $name) {
            $value = $values[$name] ?? null;
            $before = $original[$name] ?? null;
            if ($keepEmpty && is_nullorempty($value) && !is_nullorempty($before)) {
                $values[$name] = static::encryptedText($before, null) ?? $before;
                $changed = true;
                continue;
            }
            // a masked value (an export imported again, the API): the value stays as it was.
            // One that is not the masked value it has was refused by maskErrors; never written
            if (static::isMaskLike($value) || (!is_nullorempty($before) && static::isUnreadableText($value))) {
                if (isset($before)) {
                    $values[$name] = static::encryptedText($before, null) ?? $before;
                } else {
                    unset($values[$name]);
                }
                $changed = true;
                continue;
            }
            $encrypted = static::encryptedText($value, $before);
            if (!isset($encrypted)) {
                continue;
            }
            $values[$name] = $encrypted;
            $changed = true;
        }
        if ($changed) {
            $model->setAttribute('value', $values);
        }
    }

    /**
     * The attributes of the INSERT or UPDATE of a row, with the encrypted columns encrypted: the last step before the
     * statement, for a save without events too (saveQuietly(), withoutEvents(): encryptForSave does not run there, and
     * `value` was assigned with the plain values the row was read with). After encryptForSave there is nothing to do.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public static function encryptStatement(CustomValue $model, array $attributes): array
    {
        $json = $attributes['value'] ?? null;
        if (!is_string($json) || count(static::namesOf($model->custom_table)) === 0) {
            return $attributes;
        }
        $values = json_decode($json, true);
        if (!is_array($values)) {
            return $attributes;
        }
        $stored = static::storedValues($model, $values);
        if ($stored !== $values) {
            // the row in memory has what is written; it is still read as the plain values (the cast of `value`)
            $model->setAttribute('value', $stored);
            $attributes['value'] = $model->getAttributes()['value'];
        }
        return $attributes;
    }

    /**
     * The values of a row as the database keeps them, for a caller that writes them itself: the encrypted columns
     * encrypted (a value that did not change: with the encrypted text it has).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public static function storedValues(CustomValue $model, array $values): array
    {
        $names = static::namesOf($model->custom_table);
        if (count($names) === 0) {
            return $values;
        }
        return static::encryptNamed($values, $names, static::storedBefore($model));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<int, string> $names the encrypted columns
     * @param array<string, mixed> $original what each value is compared with (the same value keeps the text of it)
     * @return array<string, mixed>
     */
    protected static function encryptNamed(array $values, array $names, array $original): array
    {
        foreach ($names as $name) {
            if (!isset($values[$name])) {
                continue;
            }
            $value = $values[$name];
            $before = $original[$name] ?? null;
            if (isset($before) && (static::isMaskLike($value) || (!is_nullorempty($before) && static::isUnreadableText($value)))) {
                // never a masked value over the real one
                $values[$name] = static::encryptedText($before, null) ?? $before;
                continue;
            }
            $values[$name] = static::encryptedText($value, $before) ?? $value;
        }
        return $values;
    }

    /**
     * The attributes of a row for its history, with the encrypted columns encrypted, also those of a row that is not
     * converted yet. The same value as in $same gets the text of it: no change.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $same
     * @return array<string, mixed>
     */
    public static function encryptForHistory(CustomValue $model, array $attributes, array $same = []): array
    {
        $names = static::namesOf($model->custom_table);
        $values = count($names) > 0 && is_string($attributes['value'] ?? null) ? json_decode($attributes['value'], true) : null;
        if (!is_array($values)) {
            return $attributes;
        }
        $compare = is_string($same['value'] ?? null) ? json_decode($same['value'], true) : null;
        $stored = static::encryptNamed($values, $names, is_array($compare) ? $compare : []);
        if ($stored !== $values) {
            $attributes['value'] = json_encode($stored) ?: $attributes['value'];
        }
        return $attributes;
    }

    /**
     * The names of the encrypted columns of the table of a page or of the API ("admin/data/<table>/...", or "table" of a
     * tool of MCP), and of the tables under it (their rows are in its form): not kept in the log of the operations.
     *
     * @param array<mixed> $input
     * @return array<int, string>
     */
    public static function namesOfRequest(string $path, array $input = []): array
    {
        $name = preg_match('#(?:^|/)data/([^/?]+)#u', $path, $m) === 1 ? $m[1] : ($path === 'mcp' ? ($input['table'] ?? null) : null);
        if (!is_string($name) || $name === '') {
            return [];
        }
        $table = CustomTable::getEloquent($name);
        if (!($table instanceof CustomTable)) {
            return [];
        }
        $names = static::namesOf($table);
        foreach ($table->custom_relations as $relation) {
            $names = array_merge($names, static::namesOf($relation->child_custom_table));
        }
        return array_values(array_unique($names));
    }

    /**
     * The encrypted text of a value, null: nothing to encrypt (empty, or encrypted already). The value it had before
     * keeps its text.
     *
     * @param mixed $value
     * @param mixed $before the value of the row as it is in the database
     */
    protected static function encryptedText($value, $before): ?string
    {
        if (is_int($value) || is_float($value)) {
            // a number given for a text (a plugin): a text as any other
            $value = strval($value);
        }
        if (!is_string($value) || $value === '' || EncryptedValue::isEncrypted($value)) {
            return null;
        }
        if (EncryptedValue::isEncrypted($before) && !EncryptedValue::needsRotation($before) && EncryptedValue::decrypt($before) === $value) {
            return $before;
        }
        return EncryptedValue::encrypt($value);
    }

    /**
     * The values of a row as it was read from the database (the encrypted ones encrypted).
     *
     * @return array<string, mixed>
     */
    protected static function storedBefore(CustomValue $model): array
    {
        $original = json_decode_ex($model->getRawOriginal('value'), true);
        $original = is_array($original) ? $original : [];
        // a table whose JSON keeps no copy of a single-valued column: the value it was loaded with is in the typed column
        if (\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($model->custom_table)) {
            $original = \Exceedone\Exment\Services\Storage\PublicValueResolver::withLoadedTyped(
                $model,
                \Exceedone\Exment\Services\Storage\Projection::decode($model->getRawOriginal('value'))
            ) ?? [];
        }
        return $original;
    }

    /**
     * Whether the request is the post of the form of a record (not the API, not the inline edit
     * of a list, not a job).
     */
    public static function isFormPost(): bool
    {
        if (isset(static::$formPost)) {
            return static::$formPost;
        }
        $request = request();
        if (app()->runningInConsole() || is_null($request->route()) || !in_array($request->method(), ['POST', 'PUT'], true)) {
            return false;
        }
        return !\Exceedone\Exment\Services\UserApiKeys::isApiRoute($request) && $request->has('value');
    }

    /**
     * One value converted: encrypted (or encrypted again with the current key) or decrypted.
     * Null: nothing to do (or a value that cannot be decrypted, left as it is).
     *
     * @param mixed $value
     * @return string|null
     */
    public static function convertValue($value, bool $encrypt)
    {
        if ($encrypt && (is_int($value) || is_float($value))) {
            // a number written for a text
            return EncryptedValue::encrypt(strval($value));
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        if ($encrypt) {
            if (!EncryptedValue::isEncrypted($value)) {
                return EncryptedValue::encrypt($value);
            }
            if (EncryptedValue::needsRotation($value)) {
                $plain = EncryptedValue::decrypt($value);
                return isset($plain) ? EncryptedValue::encrypt($plain) : null;
            }
            return null;
        }
        return EncryptedValue::isEncrypted($value) ? EncryptedValue::decrypt($value) : null;
    }
}
