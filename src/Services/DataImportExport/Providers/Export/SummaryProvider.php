<?php

namespace Exceedone\Exment\Services\DataImportExport\Providers\Export;

class SummaryProvider extends ViewProvider
{
    /**
     * A summary is its groups, not the rows of the table: read as before.
     */
    protected function batchReader(): ?ExportBatchReader
    {
        return null;
    }

    /**
     * The values of a summary are its groups and their counts and sums, whatever the type of their column: as before.
     *
     * @return array<int, int>
     */
    public function textColumnIndexes(): array
    {
        return [];
    }

    // @phpstan-ignore-next-line
    protected function appendBodyItemOptions(array $options, $index)
    {
        $options['summary'] = true;
        $options['summary_index'] = $index;
        return $options;
    }
}
