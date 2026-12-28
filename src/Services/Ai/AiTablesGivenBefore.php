<?php

namespace Exceedone\Exment\Services\Ai;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;

/**
 * A table is closed to AI until a system administrator opens it (AiDataFilter::TABLE_OPTION). On a site
 * where an AI is given the tables already, they stay as they were: written once, by a migration.
 */
class AiTablesGivenBefore
{
    /**
     * A site where a feature that gives rows to an AI is on (MCP or the AI workers): the tables an AI is
     * given now stay open ("Read"), not those "Hidden from AI" nor those chosen already. A site without
     * one, and a table made later: closed until an administrator opens it. May be run again.
     *
     * @return int the tables written
     */
    public static function keep(): int
    {
        if (!Features::enabled(Features::MCP) && !Features::enabled(Features::AI_AGENT)) {
            return 0;
        }
        $count = 0;
        foreach (CustomTable::query()->get() as $table) {
            // a table a feature opens by itself (AiDataFilter::openByDefault()) is read already, or changed too:
            // it goes on by its feature
            if (!AiDataFilter::tableChoosable($table) || AiDataFilter::chosenAccess($table) !== null || !AiDataFilter::tableHidden($table)) {
                continue;
            }
            // only the option is written: the form of the table is not saved again, and the objects inside
            // stay objects (an empty one is not written as a list)
            $options = (array)json_decode(strval(\DB::table('custom_tables')->where('id', $table->id)->value('options')));
            $options[AiDataFilter::TABLE_OPTION] = AiDataFilter::ACCESS_READ;
            \DB::table('custom_tables')->where('id', $table->id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
            $count++;
        }
        if ($count > 0) {
            System::clearCache();
            System::clearRequestSession();
        }
        return $count;
    }
}
