<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Features;

/**
 * What of the data may go to an AI (ISS03067): every way the rows of the tables leave Exment for an
 * AI goes through here: the tools of the MCP server (also when no AI agent is used), the runs of
 * the AI agents (MCP or the server calling the AI). AI-OCR (BYO AI) fills a new row and is given no
 * row: it follows the levels of the columns (it fills those an AI may write) and not those of the
 * tables.
 *
 * - a column with the option "Not given to AI" (ai_excluded) is never given: left out of the
 *   values, of the columns of a table, of the label of a row and of the columns searched
 * - a column with the option "Read only for AI" (ai_readonly) is given, and no AI writes it, in a new
 *   row either
 * - a table is closed to AI until a system administrator opens it (ai_access), a new one too: it is
 *   as a table that is not there. "Name only" gives the names of its rows where a table an AI reads
 *   points to them (a status, a person in charge), and nothing else; "Read" gives its rows.
 *   A table nobody chose for may be opened by a feature that needs it (openByDefault())
 * - the encrypted columns (ISS00148) are treated as before: masked in the answers of MCP, left
 *   out of what an AI agent is given
 * - the texts are masked (AiMasking: personal numbers, card numbers, phone numbers, email
 *   addresses, bank accounts and the patterns of the administrators), on by default
 */
class AiDataFilter
{
    /** The option of a column: its values are never given to an AI. */
    public const COLUMN_OPTION = 'ai_excluded';

    /** The option of a column: an AI is given its values and does not write them. */
    public const READONLY_OPTION = 'ai_readonly';

    /** What an AI may do with a column of a table it reads (columnLevel()). */
    public const COLUMN_NONE = 'none';
    public const COLUMN_READ = 'read';
    public const COLUMN_WRITE = 'write';
    public const COLUMN_LEVELS = [self::COLUMN_WRITE, self::COLUMN_READ, self::COLUMN_NONE];

    /** The option of a table: what of it an AI is given (one of ACCESS_LEVELS; not set: defaultAccess()). */
    public const TABLE_OPTION = 'ai_access';

    public const ACCESS_NONE = 'none';
    public const ACCESS_NAME = 'name';
    public const ACCESS_READ = 'read';
    /** Read, and added to, changed and deleted from, as far as the user may (tableWritable()). */
    public const ACCESS_WRITE = 'write';
    /** The narrowest first. */
    public const ACCESS_LEVELS = [self::ACCESS_NONE, self::ACCESS_NAME, self::ACCESS_READ, self::ACCESS_WRITE];

    /** The column types whose values are not texts people write (numbers, dates, ids): not masked. */
    public const NOT_MASKED_TYPES = [
        ColumnType::INTEGER, ColumnType::DECIMAL, ColumnType::CURRENCY, ColumnType::DATE, ColumnType::TIME,
        ColumnType::DATETIME, ColumnType::SELECT_TABLE, ColumnType::USER, ColumnType::ORGANIZATION,
        ColumnType::YESNO, ColumnType::BOOLEAN, ColumnType::AUTO_NUMBER, ColumnType::FILE, ColumnType::IMAGE,
    ];

    /** @var array<string, callable(): bool> more features that give the data of the tables to an AI, by name (showSettingWhen()) */
    protected static array $settingShownWhen = [];

    /** @var array<string, callable(CustomTable): ?string> the tables opened while nobody chose for them, by name (openByDefault()) */
    protected static array $defaults = [];

    /**
     * Whether the settings are shown (their page, and the pages of the columns and tables): when a
     * feature that gives data to an AI is on (a setting already made is shown too; it is saved either way).
     */
    public static function settingShown(): bool
    {
        if (Features::enabled(Features::MCP) || Features::enabled(Features::AI_AGENT)) {
            return true;
        }
        foreach (static::$settingShownWhen as $shown) {
            if ($shown()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Show the settings also while another feature that gives the data of the tables to an AI is on
     * (as AiMasking::showSettingWhen()): registered in the boot() of a service provider; a name
     * registered again replaces the earlier callback.
     *
     * @param callable(): bool $shown
     */
    public static function showSettingWhen(string $name, callable $shown): void
    {
        static::$settingShownWhen[$name] = $shown;
    }

    /**
     * What of a table an AI is given while no administrator chose for it, for a feature that does not
     * work without it: ACCESS_NAME, ACCESS_READ, ACCESS_WRITE or null (not opened by this feature). What an
     * administrator chooses goes before it. A name registered again replaces the earlier callback.
     *
     * @param callable(CustomTable): ?string $default
     */
    public static function openByDefault(string $name, callable $default): void
    {
        static::$defaults[$name] = $default;
    }

    /**
     * Whether a column has the option "Not given to AI".
     *
     * @param CustomColumn|null $column
     */
    public static function columnExcluded($column): bool
    {
        return isset($column) && boolval($column->getOption(static::COLUMN_OPTION));
    }

    /**
     * What an AI may do with a column: nothing, read it, or read and write it (in the tables it may
     * write in): one of COLUMN_LEVELS.
     */
    public static function columnLevel(CustomColumn $column): string
    {
        if (static::columnExcluded($column)) {
            return static::COLUMN_NONE;
        }
        return boolval($column->getOption(static::READONLY_OPTION)) ? static::COLUMN_READ : static::COLUMN_WRITE;
    }

    /**
     * Set what an AI may do with a column (not saved here).
     */
    public static function setColumnLevel(CustomColumn $column, string $level): void
    {
        $column->setOption(static::COLUMN_OPTION, $level === static::COLUMN_NONE ? '1' : '0');
        $column->setOption(static::READONLY_OPTION, $level === static::COLUMN_READ ? '1' : '0');
    }

    /**
     * Only a system administrator gives an AI more of a column: saved by another user (who manages the
     * table), a column keeps the level it had when the new one is wider. Making it narrower is open to
     * them: they add the columns, and know first which must not be given. Asked at every save of a
     * column that is there (CustomColumn), whatever screen it is from; not without a user (a command, a job).
     */
    public static function keepColumnLevel(CustomColumn $column): void
    {
        $user = $column->exists && $column->isDirty('options') ? \Exment::user() : null;
        if (!isset($user) || $user->isAdministrator()) {
            return;
        }
        $before = (new CustomColumn())->setRawAttributes($column->getRawOriginal());
        $level = static::columnLevel($before);
        // COLUMN_LEVELS: the widest first
        if (array_search(static::columnLevel($column), static::COLUMN_LEVELS, true) < array_search($level, static::COLUMN_LEVELS, true)) {
            static::setColumnLevel($column, $level);
        }
    }

    /**
     * Only a system administrator chooses what of a table an AI is given: saved by another user, a table
     * keeps what it had, and a new one is closed. Asked at every save of a table (CustomTable), whatever
     * screen it is from; not without a user (a command, a job).
     */
    public static function keepTableLevel(CustomTable $table): void
    {
        $user = $table->isDirty('options') ? \Exment::user() : null;
        if (!isset($user) || $user->isAdministrator()) {
            return;
        }
        $before = $table->exists ? (new CustomTable())->setRawAttributes($table->getRawOriginal())->getOption(static::TABLE_OPTION) : null;
        if ($table->getOption(static::TABLE_OPTION) !== $before) {
            $table->setOption(static::TABLE_OPTION, $before);
        }
    }

    /**
     * Whether an AI may write a column (as far as the column is concerned).
     *
     * @param CustomColumn|null $column
     */
    public static function columnWritable($column): bool
    {
        return isset($column) && static::columnLevel($column) === static::COLUMN_WRITE;
    }

    /** What an AI is told that writes a column it may only read. */
    public const READONLY_MESSAGE = 'read only for AI: a person must change it on the page of the data.';

    /**
     * Whether a table may be opened to AI: those made by people, the users and the organizations
     * (not the other tables of the system).
     *
     * @param CustomTable|null $table
     */
    public static function tableChoosable($table): bool
    {
        return isset($table) && (!in_array(strval($table->table_name), SystemTableName::arrays(), true)
            || in_array(strval($table->table_name), [SystemTableName::USER, SystemTableName::ORGANIZATION], true));
    }

    /**
     * What of a table an AI is given: one of ACCESS_LEVELS (what was chosen, else the default).
     *
     * @param CustomTable|null $table
     */
    public static function tableAccess($table): string
    {
        return static::chosenAccess($table) ?? static::defaultAccess($table);
    }

    /**
     * What an administrator chose for a table, or null (nobody chose). Anything else kept there: nothing is given.
     *
     * @param CustomTable|null $table
     */
    public static function chosenAccess($table): ?string
    {
        $access = static::tableChoosable($table) ? $table->getOption(static::TABLE_OPTION) : null;
        if (is_nullorempty($access)) {
            // "Hidden from AI" (ai_hidden) before the choice of now, until it is written as "Not given" by the
            // migration: closed, whatever a feature opens by itself
            return isset($table) && boolval($table->getOption('ai_hidden')) ? static::ACCESS_NONE : null;
        }
        return is_string($access) && in_array($access, static::ACCESS_LEVELS, true) ? $access : static::ACCESS_NONE;
    }

    /**
     * What of a table an AI is given while nobody chose for it: nothing, or what a feature needs (openByDefault()).
     *
     * @param CustomTable|null $table
     */
    public static function defaultAccess($table): string
    {
        $access = static::ACCESS_NONE;
        if (!static::tableChoosable($table)) {
            return $access;
        }
        foreach (static::$defaults as $default) {
            // the widest one a feature needs
            $rank = array_search($default($table), static::ACCESS_LEVELS, true);
            if ($rank !== false && $rank > array_search($access, static::ACCESS_LEVELS, true)) {
                $access = static::ACCESS_LEVELS[$rank];
            }
        }
        return $access;
    }

    /**
     * Whether an AI does not read a table: it is as a table that is not there (not opened to AI, or
     * the names of its rows only).
     *
     * @param CustomTable|null $table
     */
    public static function tableHidden($table): bool
    {
        return isset($table) && !in_array(static::tableAccess($table), [static::ACCESS_READ, static::ACCESS_WRITE], true);
    }

    /**
     * Whether a table may be opened to be written by an AI: those made by people (not the users and
     * the organizations, which are only read).
     *
     * @param CustomTable|null $table
     */
    public static function tableWriteChoosable($table): bool
    {
        return isset($table) && !in_array(strval($table->table_name), SystemTableName::arrays(), true);
    }

    /**
     * Whether an AI may add, change and delete the rows of a table (as far as the table is concerned:
     * the level of each column and the permission of the user are asked besides). The one rule for
     * every AI that writes: MCP and the AI agents.
     *
     * @param CustomTable|null $table
     */
    public static function tableWritable($table): bool
    {
        return static::tableWriteChoosable($table) && static::tableAccess($table) === static::ACCESS_WRITE;
    }

    /**
     * Whether an AI may be given the names of the rows of a table, where another table points to them.
     *
     * @param CustomTable|null $table
     */
    public static function namesGiven($table): bool
    {
        return static::tableAccess($table) !== static::ACCESS_NONE;
    }

    /**
     * Whether a column points to the rows of a table that is closed to AI: the ids are not given.
     *
     * @param CustomColumn|null $column
     */
    public static function pointsToClosed($column): bool
    {
        if (!isset($column) || !ColumnType::isSelectTable($column->column_type)) {
            return false;
        }
        $target = $column->select_target_table;
        return $target instanceof CustomTable && !static::namesGiven($target);
    }

    /**
     * The names of the columns of a table never given to an AI ("Not given to AI"; with the
     * encrypted columns too when asked).
     *
     * @param CustomTable|null $table
     * @return array<int, string>
     */
    public static function excludedNames($table, bool $withEncrypted = false): array
    {
        if (!isset($table)) {
            return [];
        }
        $names = [];
        foreach ($table->custom_columns_cache as $column) {
            if (static::columnExcluded($column) || ($withEncrypted && EncryptedColumns::isEncrypted($column))) {
                $names[] = strval($column->column_name);
            }
        }
        return $names;
    }

    /**
     * The columns of a table an AI may know of (not "Not given to AI").
     *
     * @return array<int, CustomColumn>
     */
    public static function columns(CustomTable $table): array
    {
        $columns = [];
        foreach ($table->custom_columns_cache as $column) {
            if (!static::columnExcluded($column)) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /** What an AI is told in place of a message that names what it is not given. */
    public const HIDDEN_MESSAGE = 'refused because of data that is not given to AI: a person must do this on the page of the data.';

    /**
     * An error message as an AI is given it: one that names a column of the table "Not given to AI"
     * or a table closed to AI (by its name or its label) is replaced. Only for the messages
     * Exment makes, not for a name the AI sent itself: the answer would tell that it exists. The
     * tables of the system are the same on every site: their names ("user") tell nothing.
     */
    public static function message(string $message, CustomTable $table): string
    {
        $names = [];
        foreach ($table->custom_columns_cache as $column) {
            foreach ([$column->column_name, $column->column_view_name] as $name) {
                // the same label on a column the AI knows: it tells nothing
                $names[strval($name)] = ($names[strval($name)] ?? true) && static::columnExcluded($column);
            }
        }
        foreach (CustomTable::allRecordsCache() as $other) {
            if (in_array(strval($other->table_name), SystemTableName::arrays(), true)) {
                continue;
            }
            foreach ([$other->table_name, $other->table_view_name] as $name) {
                $names[strval($name)] = ($names[strval($name)] ?? true) && !static::namesGiven($other);
            }
        }
        // only the names that are in the message: a pattern of every table of a big site is too large
        $names = array_filter($names, fn ($name) => $name !== '' && str_contains($message, strval($name)), ARRAY_FILTER_USE_KEY);
        if (!in_array(true, $names, true)) {
            return $message;
        }
        // the longest name first: "Price" inside "Price of purchase" is not the column "Price"
        $list = array_map('strval', array_keys($names));
        usort($list, fn ($a, $b) => strlen($b) <=> strlen($a));
        $pattern = implode('|', array_map(fn ($name) => (preg_match('/\A\w/', $name) === 1 ? '(?<![A-Za-z0-9_])' : '') . preg_quote($name, '/') . (preg_match('/\w\z/', $name) === 1 ? '(?![A-Za-z0-9_])' : ''), $list));
        // a message that cannot be read is not given either
        if (preg_match_all('/' . $pattern . '/u', $message, $found) === false) {
            return static::HIDDEN_MESSAGE;
        }
        foreach ($found[0] as $name) {
            if ($names[$name] ?? false) {
                return static::HIDDEN_MESSAGE;
            }
        }
        return $message;
    }

    /**
     * The values of a row as an AI is given them: the columns "Not given to AI" left out; the
     * encrypted columns masked (MCP, as before) or left out ($dropEncrypted: the AI agents); the
     * ids of the rows of a table closed to AI left out; the texts masked (AiMasking; not the
     * numbers, dates and ids).
     *
     * @param mixed $values the json of the row
     * @return array<string, mixed>
     */
    public static function values($values, ?CustomTable $table, bool $dropEncrypted = false): array
    {
        $values = is_array($values) ? $values : [];
        if (!isset($table)) {
            return (array)AiMasking::maskValue($values);
        }
        foreach (static::excludedNames($table, $dropEncrypted) as $name) {
            unset($values[$name]);
        }
        $values = (array)EncryptedColumns::maskValues($values, $table);
        $types = [];
        foreach ($table->custom_columns_cache as $column) {
            $types[strval($column->column_name)] = $column;
            if (static::pointsToClosed($column)) {
                unset($values[strval($column->column_name)]);
            }
        }
        foreach ($values as $name => $value) {
            $column = $types[strval($name)] ?? null;
            // the masked values of the encrypted columns stay as they are
            if (isset($column) && (in_array($column->column_type, static::NOT_MASKED_TYPES, true) || EncryptedColumns::isEncrypted($column))) {
                continue;
            }
            // the name and the label of the column tell a postal code written alone
            $values[$name] = AiMasking::maskValue($value, $name . (isset($column) ? ' ' . $column->column_view_name : ''));
        }
        // how much is given to an AI (never the values)
        AiSent::row(strval($table->table_name), count($values));
        return $values;
    }

    /**
     * The names of the rows a row points to (values() has their ids only): column name => a list of
     * {id, label}. Of the tables whose names an AI may be given, and the rows the user of now may
     * see. A column of values() that points to no such row is not in it.
     *
     * @param \Closure|null $allowed fn(CustomTable): bool, a narrower choice of the tables (those of an API key)
     * @return array<string, array<int, array{id: int, label: string}>>
     */
    public static function references(CustomValue $value, ?\Closure $allowed = null): array
    {
        $table = $value->custom_table;
        if (!isset($table)) {
            return [];
        }
        $values = (array)$value->value;
        $out = [];
        foreach (static::columns($table) as $column) {
            $name = strval($column->column_name);
            if (!ColumnType::isSelectTable($column->column_type) || is_nullorempty($values[$name] ?? null) || EncryptedColumns::isEncrypted($column)) {
                continue;
            }
            $target = $column->select_target_table;
            if (!$target instanceof CustomTable || !static::namesGiven($target) || (isset($allowed) && !$allowed($target))) {
                continue;
            }
            foreach (is_array($values[$name]) ? $values[$name] : [$values[$name]] as $id) {
                // null: not there, or the user may not see it (as the page of the row: "no permission")
                $row = is_numeric($id) ? $target->getValueModel(intval($id)) : null;
                if ($row instanceof CustomValue) {
                    $out[$name][] = ['id' => intval($row->id), 'label' => static::label($row)];
                }
            }
        }
        return $out;
    }

    /**
     * The name of a user as an AI is given it: null when the users are closed to AI.
     *
     * @param mixed $id
     */
    public static function userName($id): ?string
    {
        $users = CustomTable::getEloquent(SystemTableName::USER);
        if (is_nullorempty($id) || !static::namesGiven($users) || in_array('user_name', static::excludedNames($users, true), true)) {
            return null;
        }
        return strval(static::text(strval(getUserName($id))));
    }

    /**
     * A value given to an AI with its texts masked (AiMasking).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function text($value)
    {
        return AiMasking::maskValue($value);
    }

    /**
     * The label of a row as an AI is given it: made of the label columns an AI may be given only
     * (not "Not given to AI", not encrypted, not a reference to a table closed to AI or whose
     * label has such a column). The label of the site when none of them is left out.
     */
    public static function label(CustomValue $value): string
    {
        return AiMasking::mask(static::plainLabel($value));
    }

    /**
     * The label before the masking (for a text that is masked as a whole before it is sent).
     */
    public static function plainLabel(CustomValue $value): string
    {
        $table = $value->custom_table;
        if (!isset($table)) {
            return strval($value->id);
        }
        $labelColumns = $table->getLabelColumns();
        if (is_string($labelColumns)) {
            // a format of the label (${value:column}): made by people, read as it is. Not when it has a column
            // that is not given, or may reach one of another table (${value:customer:tel}, ${parent:...})
            if (preg_match('/\$\{(parent|child)\b/', $labelColumns) === 1) {
                return '#' . strval($value->id);
            }
            foreach ($table->custom_columns_cache as $column) {
                if (str_contains($labelColumns, strval($column->column_name)) && !static::labelColumnGiven($column, 1)) {
                    return '#' . strval($value->id);
                }
            }
            return strval($value->getLabel());
        }
        $columns = static::labelColumnsOf($table, $labelColumns);
        $kept = array_values(array_filter($columns, fn ($column) => static::labelColumnGiven($column)));
        if (count($kept) === count($columns)) {
            return strval($value->getLabel());
        }
        $labels = [];
        if (boolval($table->getOption('use_label_id_flg', false))) {
            $labels[] = '#' . strval($value->id);
        }
        foreach ($kept as $column) {
            $label = $value->getValue($column, true);
            if (!empty($label)) {
                $labels[] = is_array($label) ? implode(',', array_map('strval', $label)) : strval($label);
            }
        }
        return count($labels) > 0 ? implode(' ', $labels) : '#' . strval($value->id);
    }

    /**
     * The columns the names of the rows of a table are made of, that an AI may be given.
     *
     * @return array<int, CustomColumn>
     */
    public static function nameColumns(CustomTable $table): array
    {
        $labelColumns = $table->getLabelColumns();
        // a format of the label (${value:column}): the columns are not taken apart
        return is_string($labelColumns) ? [] : array_values(array_filter(static::labelColumnsOf($table, $labelColumns), fn ($column) => static::labelColumnGiven($column)));
    }

    /**
     * The columns of the label of a table (as CustomValue::getBasicLabel takes them).
     *
     * @param mixed $labelColumns
     * @return array<int, CustomColumn>
     */
    protected static function labelColumnsOf(CustomTable $table, $labelColumns): array
    {
        if (!isset($labelColumns) || count($labelColumns) === 0) {
            $first = $table->custom_columns_cache->first();
            return $first instanceof CustomColumn ? [$first] : [];
        }
        $columns = [];
        foreach ($labelColumns as $labelColumn) {
            $column = $labelColumn instanceof CustomColumn ? $labelColumn : CustomColumn::getEloquent($labelColumn->table_label_id);
            if ($column instanceof CustomColumn) {
                $columns[] = $column;
            }
        }
        return $columns;
    }

    /**
     * Whether a column of a label may be given to an AI.
     */
    protected static function labelColumnGiven(CustomColumn $column, int $depth = 0): bool
    {
        if (static::columnExcluded($column) || EncryptedColumns::isEncrypted($column)) {
            return false;
        }
        if (!ColumnType::isSelectTable($column->column_type)) {
            return true;
        }
        // a reference: the label of the row it points to
        $target = $column->select_target_table;
        if (!$target instanceof CustomTable) {
            return true;
        }
        if (!static::namesGiven($target)) {
            return false;
        }
        if ($depth > 0) {
            // not deeper than one table: a reference of a reference is left out when it has any column left out
            return count(static::excludedNames($target, true)) === 0;
        }
        $targetLabel = $target->getLabelColumns();
        if (is_string($targetLabel)) {
            return count(static::excludedNames($target, true)) === 0;
        }
        foreach (static::labelColumnsOf($target, $targetLabel) as $targetColumn) {
            if (!static::labelColumnGiven($targetColumn, $depth + 1)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The columns of a table searched by words for an AI: those the table searches, not "Not given
     * to AI" or encrypted (a search would tell what they hold), nor a reference searched by names that
     * are not given.
     *
     * @return \Illuminate\Support\Collection<int, CustomColumn>
     */
    public static function searchColumns(CustomTable $table): \Illuminate\Support\Collection
    {
        $columns = [];
        foreach ($table->getFreewordSearchColumns() as $column) {
            if ($column instanceof CustomColumn && static::labelColumnGiven($column)) {
                $columns[] = $column;
            }
        }
        return collect($columns);
    }
}
