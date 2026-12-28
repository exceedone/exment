<?php

namespace Exceedone\Exment\Services\Mcp;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\UserApiKeys;

/**
 * Writing the data through MCP: the switch is the feature "Writing through MCP" (on at first; off,
 * nothing at all is written, by a system administrator either), and the tables are those opened to AI
 * as "Read and change" on the page "Tables AI can see" (AiDataFilter::tableWritable()), the same for
 * every AI. Both only narrow: the permissions of the user on the table and on the row are asked besides.
 */
class McpWriting
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const OPERATIONS = [self::CREATE, self::UPDATE];

    public const TOOLS = ['plan_rows', 'add_rows', 'list_choices'];

    /**
     * Whether something can be written: the feature is on, and there is a table to write in. Without one,
     * no AI is given the tools that write, nor asks the user for the scope.
     */
    public static function enabled(): bool
    {
        return static::switchedOn() && count(static::tables()) > 0;
    }

    /**
     * Whether the switch "Writing through MCP" is on. Off, no row is written through MCP by anyone: not
     * the work of an AI worker either (AiTaskTools).
     */
    public static function switchedOn(): bool
    {
        return Features::enabled(Features::MCP_WRITE);
    }

    /**
     * The tables written while the switch is on.
     *
     * @return array<int, CustomTable>
     */
    public static function tables(): array
    {
        $tables = [];
        foreach (CustomTable::allRecordsCache() as $table) {
            if ($table instanceof CustomTable && AiDataFilter::tableWritable($table)) {
                $tables[] = $table;
            }
        }
        return $tables;
    }

    /**
     * Whether a user may write in a table through MCP: the switch and its role groups, the tables of
     * the API key, the level of the table. The permission of the user on the table is not asked here.
     */
    public static function allows(LoginUser $user, CustomTable $table): bool
    {
        return Features::allowed(Features::MCP_WRITE, $user) && UserApiKeys::allowsTable($user, $table->table_name) && AiDataFilter::tableWritable($table);
    }

    /**
     * Whether a user may write in some table.
     */
    public static function any(LoginUser $user): bool
    {
        foreach (static::tables() as $table) {
            if (static::allows($user, $table)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The arguments of a tool that writes as the logs keep them: never the values.
     *
     * @param array<mixed> $args
     * @return array<mixed>
     */
    public static function withoutValues(string $tool, array $args): array
    {
        unset($args['confirmation']);
        if (in_array($tool, ['plan_rows', 'add_rows'], true) && array_key_exists('rows', $args)) {
            $args['rows'] = is_array($args['rows']) ? ['_count' => count($args['rows'])] : null;
        }
        return $args;
    }
}
