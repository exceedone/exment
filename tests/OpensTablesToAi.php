<?php

namespace Exceedone\Exment\Tests;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Ai\AiDataFilter;

/**
 * A table is closed to AI until a system administrator opens it (AiDataFilter): the tests of what an
 * AI does with the data open the tables first, and they are closed again after each test.
 */
trait OpensTablesToAi
{
    /**
     * Open every table of the test data to AI, to be read and changed.
     */
    protected function openTablesToAi(): void
    {
        $this->setAiAccess(AiDataFilter::ACCESS_WRITE);
        $this->beforeApplicationDestroyed(fn () => $this->setAiAccess(AiDataFilter::ACCESS_NONE));
    }

    /**
     * What an AI is given of some tables (all of them when none is named). ACCESS_NONE: as a table nobody chose for.
     */
    protected function setAiAccess(string $level, string ...$tables): void
    {
        $query = \DB::table('custom_tables');
        if (count($tables) > 0) {
            $query->whereIn('table_name', $tables);
        }
        foreach ($query->get(['id', 'options']) as $row) {
            $options = (array)json_decode(strval($row->options), true);
            if (($options[AiDataFilter::TABLE_OPTION] ?? AiDataFilter::ACCESS_NONE) !== $level) {
                unset($options[AiDataFilter::TABLE_OPTION]);
                $options += $level === AiDataFilter::ACCESS_NONE ? [] : [AiDataFilter::TABLE_OPTION => $level];
                \DB::table('custom_tables')->where('id', $row->id)->update(['options' => json_encode($options)]);
            }
        }
        System::clearCache();
        System::clearRequestSession();
    }
}
