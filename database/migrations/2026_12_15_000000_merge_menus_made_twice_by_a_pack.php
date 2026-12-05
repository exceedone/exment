<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * The menus of a pack made twice (Feature management, "Sales" of 7.3.0): two installs of the pack
 * at once both made the parent of its menu and its items, at the same second. The items went
 * under the first parent (twice each), the second parent stayed empty.
 *
 * Only the menus of the packs (the menu_name of their config.json), and only rows that are the
 * same as the one kept: a menu renamed, moved or given another icon or link by an administrator
 * stays. Of two the same, the first (the smallest id) is kept. A second parent goes and its items
 * go under the first one; then the items there twice are kept once.
 */
return new class extends Migration
{
    public function up(): void
    {
        $menuTable = config('admin.database.menu_table', 'admin_menu');
        if (!Schema::hasTable($menuTable) || !Schema::hasColumn($menuTable, 'menu_type')) {
            return;
        }
        $names = $this->packMenuNames();
        if (count($names) === 0) {
            return;
        }
        $removed = 0;

        // the parents first: a second one with the same name, title and place goes, its items
        // under the first one
        $kept = [];
        foreach (DB::table($menuTable)->whereIn('menu_name', $names)->where('menu_type', 'parent_node')->orderBy('id')->get() as $row) {
            $key = implode("\x1f", [$row->parent_id, $row->menu_name, $row->title]);
            if (!isset($kept[$key])) {
                $kept[$key] = $row->id;
                continue;
            }
            DB::table($menuTable)->where('parent_id', $row->id)->update(['parent_id' => $kept[$key]]);
            DB::table($menuTable)->where('id', $row->id)->delete();
            $removed++;
        }

        // then the items: the same parent, type, name, target, link, title, icon and options
        $kept = [];
        foreach (DB::table($menuTable)->whereIn('menu_name', $names)->where('menu_type', '<>', 'parent_node')->orderBy('id')->get() as $row) {
            $key = implode("\x1f", [$row->parent_id, $row->menu_type, $row->menu_name, $row->menu_target, $row->uri, $row->title, $row->icon, strval($row->options ?? '')]);
            if (isset($kept[$key])) {
                DB::table($menuTable)->where('id', $row->id)->delete();
                $removed++;
                continue;
            }
            $kept[$key] = $row->id;
        }

        if ($removed > 0) {
            \Log::info('[Exment] the menus of a pack made twice: ' . $removed . ' removed');
            try {
                \Exceedone\Exment\Model\System::clearCache();
            } catch (\Throwable $e) {
            }
        }
    }

    public function down(): void
    {
        // the rows removed were the same as the ones kept
    }

    /**
     * The menu_name of the menus of the packs (templates/*_pack/config.json).
     *
     * @return array<int, string>
     */
    protected function packMenuNames(): array
    {
        $names = [];
        foreach (File::glob(exment_package_path('templates') . '/*_pack/config.json') ?: [] as $file) {
            $json = json_decode(strval(File::get($file)), true);
            foreach ((array)($json['admin_menu'] ?? []) as $menu) {
                if (is_array($menu) && is_string($menu['menu_name'] ?? null) && $menu['menu_name'] !== '') {
                    $names[] = $menu['menu_name'];
                }
            }
        }
        return array_values(array_unique($names));
    }
};
