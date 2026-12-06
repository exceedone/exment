<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Enums\MenuType;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\Menu;

/**
 * A table put in the menu from the MCP server (ISS02962), as a table is made (TableBuilder): first
 * the plan (plan_menu: checked, nothing added), shown to the person; then add_menu with the same
 * request and the confirmation of the plan. One item of a table made by people, at the top or in
 * a folder of the menu that is there (as "add to the menu" of the table page does). A table that
 * is in the menu already is refused; nothing that is there is moved or removed. Kept in the
 * operation log.
 */
class MenuBuilder
{
    /**
     * The request as a plan (a ToolError says what is wrong).
     *
     * @param array<string, mixed> $args
     * @return array{table: string, label: string, folder: string|null}
     */
    public static function plan(CustomTable $table, array $args): array
    {
        if (in_array($table->table_name, SystemTableName::arrays(), true)) {
            throw new ToolError('The menu is changed here for the tables made by people, not for the tables of the system.');
        }
        if (Menu::query()->where('menu_type', MenuType::TABLE)->where('menu_target', $table->id)->exists()) {
            throw new ToolError("The table \"{$table->table_name}\" is in the menu already: nothing is moved here.");
        }
        $folder = $args['folder'] ?? null;
        if (isset($folder) && $folder !== '') {
            $folder = strval($folder);
            if (!static::folder($folder) instanceof Menu) {
                $names = Menu::query()->where('menu_type', MenuType::PARENT_NODE)->orderBy('id')->pluck('menu_name')->map(fn ($n) => strval($n))->all();
                throw new ToolError('folder: the name of a folder of the menu (' . (count($names) > 0 ? implode(', ', $names) : 'there is none') . '), or none for the top.');
            }
        } else {
            $folder = null;
        }
        return ['table' => strval($table->table_name), 'label' => strval($table->table_view_name), 'folder' => $folder];
    }

    /**
     * Add the item of a plan, at the end of its place, and keep it in the operation log.
     *
     * @param array{table: string, label: string, folder: string|null} $plan
     */
    public static function add(CustomTable $table, array $plan, LoginUser $user): Menu
    {
        $parent = isset($plan['folder']) ? static::folder($plan['folder']) : null;
        $parentId = $parent instanceof Menu ? intval($parent->id) : 0;
        $menu = new Menu();
        $menu->parent_id = $parentId;
        $menu->order = intval(Menu::query()->where('parent_id', $parentId)->max('order')) + 1;
        $menu->title = $table->table_view_name;
        $menu->icon = $table->getOption('icon') ?? 'fa-table';
        $menu->uri = $table->table_name;
        $menu->menu_type = MenuType::TABLE;
        $menu->menu_name = $table->table_name;
        $menu->menu_target = $table->id;
        $menu->save();
        \Exceedone\Exment\Model\System::clearCache();
        TableBuilder::log('mcp/add_menu', ['table' => $plan['table'], 'folder' => $plan['folder']], $user);
        \Exceedone\Exment\Services\SchemaUpdates::record(TableBuilder::OWNER, ['menus' => [MenuType::TABLE . ':' . $table->table_name]]);
        return $menu;
    }

    protected static function folder(string $name): ?Menu
    {
        $menu = Menu::query()->where('menu_type', MenuType::PARENT_NODE)->where('menu_name', $name)->first();
        return $menu instanceof Menu ? $menu : null;
    }
}
