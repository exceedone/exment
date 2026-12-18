<?php

namespace Exceedone\Exment\Services\Line;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\MultisettingType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;

class LineInstaller
{
    public static function systemTemplateImported(): bool
    {
        return CustomTable::where('table_name', SystemTableName::USER)->exists();
    }

    public static function ensureAll(): void
    {
        if (!static::systemTemplateImported()) {
            return;
        }
        static::ensureFlexTemplateTable();
        static::ensureSendLogTable();
        // The "LINE" page is opened from the user menu (top right), not the side menu:
        // every user links their own account there, like the user setting page.
    }

    /**
     * Whether the user menu shows "LINE": only when the site has a LINE official account,
     * because the link code page needs its basic ID.
     */
    public static function linkAvailable(): bool
    {
        return trim((string) System::system_line_oa_basic_id()) !== '';
    }

    public const OWNED_MARKERS = [
        'line_flex_template' => ['flex_key', 'template_name', 'title', 'body_items', 'description'],
        'line_send_log'      => ['line_user_id', 'message_type', 'flex_template', 'subject', 'body', 'user', 'send_datetime', 'status', 'error_message'],
    ];

    /**
     * @param array<int, string> $featureColumns every column the feature's table has
     */
    public static function isOwnedTable(CustomTable $table, array $featureColumns): bool
    {
        if (boolval($table->system_flg)) {
            return true;
        }
        foreach ($featureColumns as $name) {
            if (!CustomColumn::getEloquent($name, $table)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A table of the feature that an install stopped in the middle of left behind (a migration that
     * failed after the table was made, before its columns were all made and it was marked as a
     * system table): not a system table, only columns of the feature (some missing), no rows. The
     * install goes on with it instead of refusing it as a table of the user.
     *
     * @param array<int, string> $featureColumns every column the feature's table has
     */
    public static function isUnfinishedTable(CustomTable $table, array $featureColumns): bool
    {
        if (boolval($table->system_flg) || static::isOwnedTable($table, $featureColumns)) {
            return false;
        }
        // the name the install gave it (in one of the languages): a table of the user of the same
        // name is not taken
        if (!static::hasInstallViewName($table)) {
            return false;
        }
        $names = CustomColumn::query()->where('custom_table_id', $table->id)->pluck('column_name')
            ->map(fn ($name) => strval($name))->all();
        if (count(array_diff($names, $featureColumns)) > 0) {
            return false;
        }
        $valueTable = 'exm__' . strval($table->suuid);
        try {
            if (\Schema::hasTable($valueTable) && \DB::table($valueTable)->exists()) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    /**
     * The keys of the names the install gives the tables of the features (UserLocale::siteText).
     */
    public const VIEW_NAME_KEYS = [
        'line_flex_template' => 'line.tables.flex_template',
        'line_send_log' => 'line.tables.send_log',
        'safety_check_event' => 'safety.event_table_view_name',
        'safety_check_answer' => 'safety.answer_table_view_name',
    ];

    /**
     * Whether the table has the name the install gives it, in one of the installed languages.
     */
    protected static function hasInstallViewName(CustomTable $table): bool
    {
        $key = static::VIEW_NAME_KEYS[strval($table->table_name)] ?? null;
        if (!isset($key)) {
            return false;
        }
        $name = strval($table->table_view_name);
        $locales = array_unique(array_merge(\Exceedone\Exment\Services\UserLocale::installed(), [strval(config('app.locale')), 'ja', 'en']));
        foreach ($locales as $locale) {
            if (strval(trans('exment::exment.' . $key, [], $locale)) === $name) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the feature's column is made in the table (read from the database: the cache of the
     * columns may not have the ones just made).
     */
    protected static function hasFeatureColumn(CustomTable $table, string $name): bool
    {
        return CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $name)->exists();
    }

    /**
     * The label of the table (its column $name), when it has none.
     */
    protected static function ensureTableLabel(CustomTable $table, string $name): void
    {
        if (CustomColumnMulti::query()->where('custom_table_id', $table->id)->where('multisetting_type', MultisettingType::TABLE_LABELS)->exists()) {
            return;
        }
        $column = CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $name)->first();
        if (!$column) {
            return;
        }
        CustomColumnMulti::create([
            'custom_table_id'   => $table->id,
            'multisetting_type' => MultisettingType::TABLE_LABELS,
            'priority'          => 1,
            'options'           => ['table_label_id' => $column->id],
        ]);
    }

    /**
     * @param array<int, string> $featureColumns every column the feature's table has
     * @throws \RuntimeException
     */
    public static function assertOwnedTable(CustomTable $table, array $featureColumns): void
    {
        if (!static::isOwnedTable($table, $featureColumns)) {
            throw new \RuntimeException(sprintf(
                'Custom table "%s" already exists but is not the LINE/safety-check feature table (not a system table and not all of: %s). Rename the existing table before installing.',
                $table->table_name,
                implode(', ', $featureColumns)
            ));
        }
    }

    /**
     * @param array<int, CustomTable> $tables
     * @throws \RuntimeException
     */
    public static function assertDroppable(array $tables): void
    {
        $ids = collect($tables)->pluck('id')->all();
        foreach ($tables as $table) {
            $hasChild = CustomRelation::where('parent_custom_table_id', $table->id)
                ->whereNotIn('child_custom_table_id', $ids)
                ->exists();
            $isSelected = CustomColumn::whereIn('options->select_target_table', [strval($table->id), intval($table->id)])
                ->whereNotIn('custom_table_id', $ids)
                ->exists();
            if ($hasChild || $isSelected) {
                throw new \RuntimeException(sprintf(
                    'Custom table "%s" is not dropped: %s',
                    $table->table_name,
                    exmtrans($hasChild ? 'custom_value.help.relation_error' : 'custom_value.help.reference_error')
                ));
            }
        }
    }

    /**
     * The side menu item of v7.0. Only for rolling back the migration
     * 2026_11_21_000000_move_line_link_menu_to_user_menu; new sites do not get it.
     */
    public static function ensureLinkMenu(): void
    {
        if (Menu::where('menu_type', MenuType::CUSTOM)->where('menu_name', 'line_link')->exists()) {
            return;
        }
        $menu = new Menu();
        $menu->parent_id   = 0;
        $menu->order       = 99;
        $menu->menu_type   = MenuType::CUSTOM;
        $menu->menu_name   = 'line_link';
        $menu->menu_target = 'line/link';
        $menu->title       = exmtrans('line.link_menu_title');
        $menu->icon        = 'fa-comments';
        $menu->uri         = 'line/link';
        $menu->save();
    }

    public static function removeLinkMenu(): void
    {
        Menu::where('menu_type', MenuType::CUSTOM)
            ->where('menu_name', 'line_link')
            ->delete();
    }

    public static function ensureFlexTemplateTable(): void
    {
        $existing = CustomTable::getEloquent('line_flex_template');
        // a table an install stopped in the middle of left behind: the install goes on with it
        if ($existing && !static::isUnfinishedTable($existing, static::OWNED_MARKERS['line_flex_template'])) {
            static::assertOwnedTable($existing, static::OWNED_MARKERS['line_flex_template']);
            static::markSystem($existing);
            static::markSystemColumns($existing, static::OWNED_MARKERS['line_flex_template']);
            return;
        }

        $columns = [
            ['flex_key', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.flex_key'),       ColumnType::TEXT,     []],
            ['template_name', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.template_name'), ColumnType::TEXT,     []],
            ['title', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.title'),       ColumnType::TEXT,     ['default' => LineFlexBuilder::defaultTitle()]],
            ['body_items', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.body_items'),       ColumnType::TEXTAREA, ['default' => LineFlexBuilder::defaultBodyItems()]],
            ['description', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.description'),           ColumnType::TEXTAREA, []],
        ];

        $table = $existing ?? CustomTable::create([
            'table_name'      => 'line_flex_template',
            'table_view_name' => \Exceedone\Exment\Services\UserLocale::siteText('line.tables.flex_template'),
            'options'         => ['search_enabled' => 1],
        ]);
        $table->createTable();

        foreach ($columns as $order => [$name, $view, $type, $extraOptions]) {
            if (static::hasFeatureColumn($table, $name)) {
                continue;
            }
            CustomColumn::create([
                'custom_table_id'  => $table->id,
                'column_name'      => $name,
                'column_view_name' => $view,
                'column_type'      => $type,
                'options'          => array_merge(['index_enabled' => 1], $extraOptions),
                'order'            => $order + 1,
            ]);
        }

        static::ensureTableLabel($table, 'template_name');

        static::markSystem($table);
        static::markSystemColumns($table, static::OWNED_MARKERS['line_flex_template']);
        // made now: the storage of the new tables of the site (8.0: typed columns on a new site)
        if (!isset($existing)) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::applyToNewSystemTable($table);
        }
    }

    public static function ensureSendLogTable(): void
    {
        $existing = CustomTable::getEloquent('line_send_log');
        // a table an install stopped in the middle of left behind: the install goes on with it
        if ($existing && !static::isUnfinishedTable($existing, static::OWNED_MARKERS['line_send_log'])) {
            static::assertOwnedTable($existing, static::OWNED_MARKERS['line_send_log']);
            static::markSystem($existing);
            static::markSystemColumns($existing, static::OWNED_MARKERS['line_send_log']);
            return;
        }

        $flexTemplate = CustomTable::getEloquent('line_flex_template');

        $columns = [
            ['line_user_id', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.line_user_id'),       ColumnType::TEXT,         ['index_enabled' => 1]],
            ['message_type', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.message_type'),       ColumnType::SELECT,       ['index_enabled' => 1, 'select_item' => "text\nflex"]],
            ['flex_template', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.flex_template_column'), ColumnType::SELECT_TABLE, ['index_enabled' => 1, 'select_target_table' => $flexTemplate ? $flexTemplate->id : null]],
            ['subject', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.subject'),                 ColumnType::TEXT,         []],
            ['body', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.body'),                 ColumnType::TEXTAREA,     []],
            ['user', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.user'),     ColumnType::USER,         ['index_enabled' => 1]],
            ['send_datetime', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.send_datetime'),             ColumnType::DATETIME,     ['index_enabled' => 1]],
            ['status', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.status'),             ColumnType::SELECT,       ['index_enabled' => 1, 'select_item' => "success\nfailed"]],
            ['error_message', \Exceedone\Exment\Services\UserLocale::siteText('line.tables.error_message'),           ColumnType::TEXTAREA,     []],
        ];

        $table = $existing ?? CustomTable::create([
            'table_name'      => 'line_send_log',
            'table_view_name' => \Exceedone\Exment\Services\UserLocale::siteText('line.tables.send_log'),
            'options'         => ['search_enabled' => 1],
        ]);
        $table->createTable();

        foreach ($columns as $order => [$name, $view, $type, $options]) {
            if (static::hasFeatureColumn($table, $name)) {
                continue;
            }
            CustomColumn::create([
                'custom_table_id'  => $table->id,
                'column_name'      => $name,
                'column_view_name' => $view,
                'column_type'      => $type,
                'options'          => $options,
                'order'            => $order + 1,
            ]);
        }

        static::markSystem($table);
        static::markSystemColumns($table, static::OWNED_MARKERS['line_send_log']);
        // made now: the storage of the new tables of the site (8.0: typed columns on a new site)
        if (!isset($existing)) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::applyToNewSystemTable($table);
        }
    }

    protected static function markSystem(CustomTable $table): void
    {
        if (boolval($table->system_flg)) {
            return;
        }
        $table->system_flg = true;
        $table->save();
        System::clearCache();
    }

    /**
     * The columns the feature made are system columns, as its table (#2160): not deleted from
     * "Custom column settings" (deleting one deletes its values of all the records). The columns a
     * user added stay deletable.
     *
     * @param array<int, string> $names
     */
    public static function markSystemColumns(CustomTable $table, array $names): void
    {
        $changed = false;
        foreach ($names as $name) {
            $column = CustomColumn::getEloquent($name, $table);
            if (!$column || boolval($column->system_flg)) {
                continue;
            }
            $column->system_flg = true;
            $column->save();
            $changed = true;
        }
        if ($changed) {
            System::clearCache();
        }
    }

    /**
     * For a site installed before #2160: the columns of the feature's tables that are there.
     */
    public static function markOwnedColumns(): void
    {
        $markers = static::OWNED_MARKERS + \Exceedone\Exment\Services\SafetyCheck\SafetyCheckInstaller::OWNED_MARKERS;
        foreach ($markers as $tableName => $names) {
            $table = CustomTable::getEloquent($tableName);
            if ($table && boolval($table->system_flg)) {
                static::markSystemColumns($table, $names);
            }
        }
    }
}
