<?php

namespace Exceedone\Exment\Services\DataImportExport\Providers\Export;

use Illuminate\Support\Collection;

abstract class ProviderBase
{
    /**
     * Whether this output is as template
     */
    // @phpstan-ignore-next-line
    protected $template = false;

    /**
     * data's count
     *
     * @var integer
     */
    protected $count = 0;

    /**
     * Create a new exporter instance.
     */
    public function __construct()
    {
        $this->template = boolval(app('request')->query('temp'));
    }

    /**
     * get data name
     */
    // @phpstan-ignore-next-line
    abstract public function name();

    /**
     * get data
     */
    // @phpstan-ignore-next-line
    abstract public function data();

    /**
     * The rows of data(), one at a time. The writer of the export asks for them as it writes,
     * so a provider that reads its records in batches (DefaultTableProvider) never holds them all.
     *
     * @return iterable<int, mixed>
     */
    public function rows(): iterable
    {
        yield from $this->data();
    }

    /**
     * is output this sheet
     *
     * @return boolean
     */
    public function isOutput()
    {
        return true;
    }

    // @phpstan-ignore-next-line
    public function getCount()
    {
        return $this->count;
    }

    /**
     * The columns of the sheet (0: the first) whose values are texts: written as text cells, never as numbers. A text
     * column holding "-0", "+5" or "0.00005" is exported as it is ("0", "5" or a number cell would change the text
     * when the file is imported again). The other columns have the type of their values, as before.
     *
     * @return array<int, int>
     */
    public function textColumnIndexes(): array
    {
        return [];
    }

    /**
     * Whether the values of a column type are texts (textColumnIndexes): the text columns, the values of a select
     * and the auto numbers. Not the numbers, the dates, yes/no, the ids of the selected data, users and organizations.
     *
     * @param mixed $column_type
     */
    public static function isTextColumnType($column_type): bool
    {
        return in_array($column_type, [
            \Exceedone\Exment\Enums\ColumnType::TEXT,
            \Exceedone\Exment\Enums\ColumnType::TEXTAREA,
            \Exceedone\Exment\Enums\ColumnType::EDITOR,
            \Exceedone\Exment\Enums\ColumnType::URL,
            \Exceedone\Exment\Enums\ColumnType::EMAIL,
            \Exceedone\Exment\Enums\ColumnType::SELECT,
            \Exceedone\Exment\Enums\ColumnType::SELECT_VALTEXT,
            \Exceedone\Exment\Enums\ColumnType::AUTO_NUMBER,
        ], true);
    }

    // @phpstan-ignore-next-line
    abstract public function getRecords(): Collection;
}
