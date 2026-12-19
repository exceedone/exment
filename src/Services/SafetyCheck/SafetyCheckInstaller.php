<?php

namespace Exceedone\Exment\Services\SafetyCheck;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\MailKeyName;
use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\MultisettingType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomColumnMulti;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\Menu;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Line\LineInstaller;
use Exceedone\Exment\Services\Storage\ValueKey;

class SafetyCheckInstaller
{
    public const FLEX_KEY = 'safety_check';

    public static function ensureAll(): void
    {
        if (!LineInstaller::systemTemplateImported()) {
            return;
        }
        static::ensureEventTable();
        static::ensureAnswerTable();
        static::ensureMenu();
        static::ensureFlexTemplate();
        static::ensureMailTemplate();
        static::ensureChannelMailOption();
        static::ensureLabels();
    }

    /**
     * The choice columns with the stored values (what the code compares) and
     * their names on screen: column => [table, values, prefix of the lang key].
     */
    public const LABELED_COLUMNS = [
        'trigger_type' => [SafetyCheckDefine::TABLE_EVENT, [SafetyCheckDefine::TRIGGER_MANUAL, SafetyCheckDefine::TRIGGER_DRILL, SafetyCheckDefine::TRIGGER_JMA_AUTO], 'safety.trigger_type_'],
        'event_status' => [SafetyCheckDefine::TABLE_EVENT, [SafetyCheckDefine::EVENT_OPEN, SafetyCheckDefine::EVENT_CLOSED], 'safety.event_status_'],
        'answer_status' => [SafetyCheckDefine::TABLE_ANSWER, [SafetyCheckDefine::ANSWER_NOT_ANSWERED, 'safe', 'minor_injury', 'need_help'], 'safety.status_'],
        'channel' => [SafetyCheckDefine::TABLE_ANSWER, ['line', 'mail'], 'safety.channel_'],
    ];

    /**
     * "value,name" lines of a "select (value and name)" column, the names in
     * the language of the site (as the names of the columns, #2179). A value
     * not known here (one an administrator added) is its own name.
     *
     * @param string $column a key of LABELED_COLUMNS
     * @param string[]|null $values the values; the known ones when null
     */
    public static function valtext(string $column, ?array $values = null): string
    {
        [, $known, $prefix] = static::LABELED_COLUMNS[$column];
        $locale = Menu::siteLocale();
        $lines = [];
        foreach ($values ?? $known as $value) {
            $value = strval($value);
            $label = in_array($value, $known, true) ? trans('exment::exment.' . $prefix . $value, [], $locale) : $value;
            if (!is_string($label) || $label === '' || str_starts_with($label, 'exment::')) {
                $label = $value;
            }
            $lines[] = $value . ',' . $label;
        }
        return implode("\n", $lines);
    }

    /**
     * The choice columns a site made before #2179 ("select", which shows the
     * stored value such as safe or mail) become "select (value and name)"
     * with the same values: what is stored does not change.
     */
    public static function ensureLabels(): void
    {
        $changed = false;
        foreach (static::LABELED_COLUMNS as $name => [$tableName]) {
            $table = CustomTable::getEloquent($tableName);
            if (!$table) {
                continue;
            }
            $column = CustomColumn::getEloquent($name, $table);
            if (!$column || $column->column_type !== ColumnType::SELECT) {
                continue;
            }
            $values = preg_split('/\r?\n/', (string) array_get($column->options, 'select_item'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $values = array_values(array_unique(array_filter(array_map('trim', $values), function ($value) {
                return $value !== '';
            })));
            $column->column_type = ColumnType::SELECT_VALTEXT;
            $column->setOption('select_item_valtext', static::valtext($name, $values));
            $column->save();
            $changed = true;
        }
        if ($changed) {
            System::clearCache();
        }
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: array<string, mixed>}> [column_name, view_name, column_type, options]
     */
    protected static function eventColumns(): array
    {
        return [
            ['title',        exmtrans('safety.col_title'),        ColumnType::TEXT,     ['index_enabled' => 1]],
            ['trigger_type', exmtrans('safety.col_trigger_type'), ColumnType::SELECT_VALTEXT, ['index_enabled' => 1, 'select_item_valtext' => static::valtext('trigger_type')]],
            ['event_status', exmtrans('safety.col_event_status'), ColumnType::SELECT_VALTEXT, ['index_enabled' => 1, 'select_item_valtext' => static::valtext('event_status')]],
            ['triggered_at', exmtrans('safety.col_triggered_at'), ColumnType::DATETIME, ['index_enabled' => 1]],
            ['jma_event_id', exmtrans('safety.col_jma_event_id'), ColumnType::TEXT,     ['index_enabled' => 1]],
            ['quake_time',   exmtrans('safety.col_quake_time'),   ColumnType::DATETIME, []],
            ['quake_info',   exmtrans('safety.col_quake_info'),   ColumnType::TEXTAREA, []],
            ['target_count', exmtrans('safety.col_target_count'), ColumnType::INTEGER,  []],
            ['sent_count',   exmtrans('safety.col_sent_count'),   ColumnType::INTEGER,  []],
            ['resent_at',    exmtrans('safety.col_resent_at'),    ColumnType::DATETIME, []],
        ];
    }

    public const OWNED_MARKERS = [
        SafetyCheckDefine::TABLE_EVENT  => ['title', 'trigger_type', 'event_status', 'triggered_at', 'jma_event_id', 'quake_time', 'quake_info', 'target_count', 'sent_count', 'resent_at'],
        SafetyCheckDefine::TABLE_ANSWER => ['event', 'user', 'answer_status', 'comment', 'answered_at', 'channel', 'unlinked_flg'],
    ];

    public static function ensureEventTable(): void
    {
        $existing = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        // a table an install stopped in the middle of left behind: the install goes on with it
        if ($existing && !LineInstaller::isUnfinishedTable($existing, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_EVENT])) {
            LineInstaller::assertOwnedTable($existing, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_EVENT]);
            static::ensureColumns($existing, static::eventColumns());
            static::markSystem($existing);
            LineInstaller::markSystemColumns($existing, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_EVENT]);
            return;
        }
        $table = $existing ?? CustomTable::create([
            'table_name'      => SafetyCheckDefine::TABLE_EVENT,
            'table_view_name' => exmtrans('safety.event_table_view_name'),
            'options'         => ['search_enabled' => 1],
        ]);
        $table->createTable();
        static::ensureColumns($table, static::eventColumns());
        $titleColumn = CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', 'title')->first();
        $labelled = CustomColumnMulti::query()->where('custom_table_id', $table->id)->where('multisetting_type', MultisettingType::TABLE_LABELS)->exists();
        if ($titleColumn && !$labelled) {
            CustomColumnMulti::create([
                'custom_table_id'   => $table->id,
                'multisetting_type' => MultisettingType::TABLE_LABELS,
                'priority'          => 1,
                'options'           => ['table_label_id' => $titleColumn->id],
            ]);
        }
        static::markSystem($table);
        LineInstaller::markSystemColumns($table, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_EVENT]);
        // made now: the storage of the new tables of the site (8.0: typed columns on a new site)
        if (!isset($existing)) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::applyToNewSystemTable($table);
        }
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: array<string, mixed>}> [column_name, view_name, column_type, options]
     */
    protected static function answerColumns(): array
    {
        $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        return [
            ['event',         exmtrans('safety.col_event'),         ColumnType::SELECT_TABLE, ['index_enabled' => 1, 'select_target_table' => $eventTable ? $eventTable->id : null]],
            ['user',          exmtrans('safety.col_user'),          ColumnType::USER,         ['index_enabled' => 1]],
            ['answer_status', exmtrans('safety.col_answer_status'), ColumnType::SELECT_VALTEXT, ['index_enabled' => 1, 'select_item_valtext' => static::valtext('answer_status'), 'default' => SafetyCheckDefine::ANSWER_NOT_ANSWERED]],
            ['comment',       exmtrans('safety.col_comment'),       ColumnType::TEXTAREA,     []],
            ['answered_at',   exmtrans('safety.col_answered_at'),   ColumnType::DATETIME,     []],
            ['channel',       exmtrans('safety.col_channel'),       ColumnType::SELECT_VALTEXT, ['select_item_valtext' => static::valtext('channel')]],
            ['unlinked_flg',  exmtrans('safety.col_unlinked_flg'),  ColumnType::YESNO,        []],
        ];
    }

    public static function ensureAnswerTable(): void
    {
        $existing = CustomTable::getEloquent(SafetyCheckDefine::TABLE_ANSWER);
        // a table an install stopped in the middle of left behind: the install goes on with it
        if ($existing && !LineInstaller::isUnfinishedTable($existing, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_ANSWER])) {
            LineInstaller::assertOwnedTable($existing, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_ANSWER]);
            static::ensureColumns($existing, static::answerColumns());
            static::markSystem($existing);
            LineInstaller::markSystemColumns($existing, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_ANSWER]);
            return;
        }

        $table = $existing ?? CustomTable::create([
            'table_name'      => SafetyCheckDefine::TABLE_ANSWER,
            'table_view_name' => exmtrans('safety.answer_table_view_name'),
            'options'         => ['search_enabled' => 1],
        ]);
        $table->createTable();
        static::ensureColumns($table, static::answerColumns());
        static::markSystem($table);
        LineInstaller::markSystemColumns($table, static::OWNED_MARKERS[SafetyCheckDefine::TABLE_ANSWER]);
        // made now: the storage of the new tables of the site (8.0: typed columns on a new site)
        if (!isset($existing)) {
            \Exceedone\Exment\Services\Storage\NewTableStorage::applyToNewSystemTable($table);
        }
    }

    /** The order of the menu at the top, on a site without the group "hr" (50): right after it. */
    public const TOP_ORDER = 51;

    /** The icon of the menu (its settings have another one: the menu folded shows only the icons). */
    public const ICON = 'fa-heartbeat';

    public static function ensureMenu(): void
    {
        if (Menu::where('menu_type', MenuType::CUSTOM)->where('menu_name', 'safety_check')->exists()) {
            return;
        }
        // the page of every day (sending, the answers), not a setting (ISS03068): in the group
        // "hr" (HR & General affairs) when the site has it, else at the top after where that group goes
        $group = Menu::where('menu_type', MenuType::PARENT_NODE)->where('menu_name', 'hr')->first();

        $menu = new Menu();
        $menu->parent_id   = $group ? $group->id : 0;
        $menu->order       = $group ? intval(Menu::where('parent_id', $group->id)->max('order')) + 1 : static::TOP_ORDER;
        $menu->menu_type   = MenuType::CUSTOM;
        $menu->menu_name   = 'safety_check';
        $menu->menu_target = 'safety_check';
        $menu->title       = exmtrans('safety.menu_title');
        $menu->icon        = static::ICON;
        $menu->uri         = 'safety_check';
        $menu->save();
    }

    /**
     * The menu into the group "hr" (HR & General affairs) when the site got that group after the
     * menu was made (e.g. the HR pack imported later, ISS03068). Only while the menu is still where
     * Exment put it on a site without the group: at the top, in its order, with its name and its
     * icon. A menu an administrator moved, ordered, renamed or gave another icon stays.
     *
     * @return bool whether it moved
     */
    public static function placeMenuInGroup(): bool
    {
        $menu = Menu::where('menu_type', MenuType::CUSTOM)->where('menu_name', 'safety_check')->orderBy('id')->first();
        $group = Menu::where('menu_type', MenuType::PARENT_NODE)->where('menu_name', 'hr')->orderBy('id')->first();
        if (!isset($menu) || !isset($group)) {
            return false;
        }
        if (intval($menu->parent_id) !== 0 || intval($menu->order) !== static::TOP_ORDER || strval($menu->icon) !== static::ICON) {
            return false;
        }
        if (!in_array(strval($menu->title), static::defaultTitles(), true)) {
            return false;
        }
        $menu->parent_id = $group->id;
        $menu->order = intval(Menu::where('parent_id', $group->id)->max('order')) + 1;
        $menu->save();
        return true;
    }

    /**
     * The names Exment gives the menu, in every language.
     *
     * @return string[]
     */
    protected static function defaultTitles(): array
    {
        $titles = [];
        foreach (\Exceedone\Exment\Services\MenuTitle::locales() as $locale) {
            $title = trans('exment::exment.safety.menu_title', [], $locale);
            if (is_string($title) && $title !== '' && !str_starts_with($title, 'exment::')) {
                $titles[] = $title;
            }
        }
        return array_values(array_unique($titles));
    }

    public static function removeMenu(): void
    {
        Menu::where('menu_type', MenuType::CUSTOM)
            ->where('menu_name', 'safety_check')
            ->delete();
    }

    public static function removeAll(): void
    {
        $tables = [];
        foreach ([SafetyCheckDefine::TABLE_ANSWER, SafetyCheckDefine::TABLE_EVENT] as $tableName) {
            $table = CustomTable::getEloquent($tableName);
            if ($table && LineInstaller::isOwnedTable($table, static::OWNED_MARKERS[$tableName])) {
                $tables[] = $table;
            }
        }
        // before removing anything, so a refused rollback leaves the feature whole
        LineInstaller::assertDroppable($tables);

        static::removeMenu();

        if (CustomTable::getEloquent('line_flex_template')) {
            getModelName('line_flex_template')::withoutGlobalScopes()
                ->where(ValueKey::of('line_flex_template', 'flex_key'), static::FLEX_KEY)
                ->forceDelete();
        }

        if (CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)) {
            getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScopes()
                ->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::SAFETY_CHECK_MAIL)
                ->forceDelete();
        }

        foreach ($tables as $table) {
            $table->system_flg = false;
            $table->save();
            $table->dropTable();
            $table->delete();
        }

        System::clearCache();
    }

    public static function ensureFlexTemplate(): void
    {
        $existing = getModelName('line_flex_template')::withoutGlobalScopes()
            ->where(ValueKey::of('line_flex_template', 'flex_key'), static::FLEX_KEY)->first();
        if ($existing) {
            return;
        }

        $tmpl = CustomTable::getEloquent('line_flex_template')->getValueModel();
        $tmpl->setValue([
            'flex_key'      => static::FLEX_KEY,
            'template_name' => exmtrans('safety.flex_template_name'),
            'title'         => '${title}',
            'body_items'    => '',
            'description'   => exmtrans('safety.flex_template_desc'),
        ])->save();
    }

    public static function ensureMailTemplate(): void
    {
        $existing = getModelName(SystemTableName::MAIL_TEMPLATE)::withoutGlobalScopes()
            ->where(ValueKey::of(SystemTableName::MAIL_TEMPLATE, 'mail_key_name'), MailKeyName::SAFETY_CHECK_MAIL)->first();
        if ($existing) {
            return;
        }

        CustomTable::getEloquent(SystemTableName::MAIL_TEMPLATE)->getValueModel()->setValue([
            'mail_key_name'      => MailKeyName::SAFETY_CHECK_MAIL,
            'mail_view_name'     => exmtrans('safety.mail_template_view_name'),
            'mail_template_type' => 'body',
            'mail_subject'       => exmtrans('safety.mail_subject'),
            'mail_body'          => exmtrans('safety.mail_body'),
        ])->save();
    }

    public static function ensureChannelMailOption(): void
    {
        $answerTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_ANSWER);
        if (!$answerTable) {
            return;
        }
        $channel = CustomColumn::getEloquent('channel', $answerTable);
        if (!$channel) {
            return;
        }
        // "select (value and name)" from #2179: "mail,Mail"
        $valtext = $channel->column_type === ColumnType::SELECT_VALTEXT;
        $key = $valtext ? 'select_item_valtext' : 'select_item';
        $items = preg_split('/\r?\n/', (string) array_get($channel->options, $key), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $values = array_map(function ($item) use ($valtext) {
            return trim($valtext ? explode(',', $item, 2)[0] : $item);
        }, $items);
        if (in_array('mail', $values, true)) {
            return;
        }
        $items[] = $valtext ? static::valtext('channel', ['mail']) : 'mail';
        $channel->setOption($key, implode("\n", $items));
        $channel->save();
    }

    public static function ensureSentCountLabel(): void
    {
        $eventTable = CustomTable::getEloquent(SafetyCheckDefine::TABLE_EVENT);
        if (!$eventTable) {
            return;
        }
        $sentCount = CustomColumn::getEloquent('sent_count', $eventTable);
        if (!$sentCount || $sentCount->column_view_name === exmtrans('safety.col_sent_count')) {
            return;
        }
        $sentCount->column_view_name = exmtrans('safety.col_sent_count');
        $sentCount->save();
    }

    /**
     * @param array<int, array{0: string, 1: string, 2: string, 3: array<string, mixed>}> $columns [column_name, view_name, column_type, options]
     */
    protected static function ensureColumns(CustomTable $table, array $columns): void
    {
        foreach ($columns as $order => [$name, $view, $type, $options]) {
            // from the database: the cache of the columns may not have the ones just made
            if (CustomColumn::query()->where('custom_table_id', $table->id)->where('column_name', $name)->exists()) {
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
}
