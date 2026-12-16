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

    // @phpstan-ignore-next-line
    abstract public function getRecords(): Collection;
}
