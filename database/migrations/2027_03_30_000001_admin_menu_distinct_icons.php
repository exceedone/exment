<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * No two menus of Exment with the same icon (ISS03068, after 2027_03_29_000001): the menu folded
 * shows only the icons. Four pages of the settings had the icon of another menu:
 *
 * - the settings of the safety check: fa-heartbeat, as the safety check itself (the page of every day)
 * - the menu: fa-sitemap, as the table "organization"
 * - the issuer of the documents: fa-building, as the table "base_info"
 * - the layouts of the documents: fa-file-pdf-o, in Lucide the picture of fa-file-text and
 *   fa-file-text-o (the contracts, the quotes) -> fa-columns
 *
 * And three tables of the sales pack (templates/sales_pack), the table and its menu:
 *
 * - the activities (sales_activity): fa-comments, as the group "Groupware" -> fa-address-book
 * - the quotes (sales_quote): fa-file-text-o, in Lucide the picture of the contracts -> fa-calculator
 * - the invoices (sales_invoice): fa-file-text, as the contracts (sales_contract) -> fa-money
 *
 * And two for the Lucide icons (Feature management -> "Icon set"):
 *
 * - the guests: fa-id-card-o, in Lucide the picture of fa-id-card (the employees of the HR pack,
 *   hr_employee) -> fa-street-view (a person from outside)
 * - the performance log (templates/system_logs): "fa-brands fa-blogger", no icon in Font Awesome 4
 *   nor in Lucide -> fa-area-chart
 *
 * Only an icon that is still the one Exment gave changes; an icon an administrator chose stays.
 * Running it again changes nothing.
 */
return new class extends Migration
{
    /** menu_type => menu_name => [the icon Exment gave, the new one] */
    public const ICONS = [
        'system' => [
            'safety_check_setting' => ['fa-heartbeat', 'fa-sliders'],
            'menu' => ['fa-sitemap', 'fa-bars'],
            'document_issuer' => ['fa-building', 'fa-address-card'],
            'document_layout' => ['fa-file-pdf-o', 'fa-columns'],
            'guests' => ['fa-id-card-o', 'fa-street-view'],
        ],
        'table' => [
            'system_logs' => ['fa-brands fa-blogger', 'fa-area-chart'],
        ],
    ];

    /** The tables of the packs: table_name => [the icon Exment gave, the new one] (the table and its menu) */
    public const TABLE_ICONS = [
        'sales_activity' => ['fa-comments', 'fa-address-book'],
        'sales_quote' => ['fa-file-text-o', 'fa-calculator'],
        'sales_invoice' => ['fa-file-text', 'fa-money'],
    ];

    /**
     * @return void
     */
    public function up()
    {
        $table = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($table)) {
            return;
        }
        foreach (static::ICONS as $type => $menus) {
            foreach ($menus as $name => [$from, $to]) {
                DB::table($table)->where('menu_type', $type)->where('menu_name', $name)->where('icon', $from)
                    ->update(['icon' => $to, 'updated_at' => now()]);
            }
        }
        $this->tableIcons($table);
    }

    protected function tableIcons(string $menuTable): void
    {
        foreach (static::TABLE_ICONS as $name => [$from, $to]) {
            DB::table($menuTable)->where('menu_type', 'table')->where('menu_name', $name)->where('icon', $from)
                ->update(['icon' => $to, 'updated_at' => now()]);
        }
        if (!Schema::hasTable('custom_tables')) {
            return;
        }
        $rows = DB::table('custom_tables')->whereIn('table_name', array_keys(static::TABLE_ICONS))->get(['id', 'table_name', 'options']);
        foreach ($rows as $row) {
            $options = json_decode(strval($row->options ?? ''), true);
            [$from, $to] = static::TABLE_ICONS[$row->table_name];
            if (!is_array($options) || ($options['icon'] ?? null) !== $from) {
                continue;
            }
            $options['icon'] = $to;
            DB::table('custom_tables')->where('id', $row->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        // the icons stay as they are (an administrator may have changed them after the update)
    }
};
