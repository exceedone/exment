<?php

namespace Exceedone\Exment\Services\DataImportExport\Actions\Export;

use Exceedone\Exment\Services\DataImportExport\Providers\Export;

class ViewAction extends CustomTableAction
{
    // @phpstan-ignore-next-line
    protected $custom_view;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->custom_table = array_get($args, 'custom_table');

        $this->custom_view = array_get($args, 'custom_view');

        $this->grid = array_get($args, 'grid');
    }

    /**
     * The provider of the view (datalist() and datalistLazy() of CustomTableAction).
     *
     * @return array<int, Export\ProviderBase>
     */
    protected function providers(): array
    {
        return [$this->mainProvider()];
    }


    /**
     * The provider of the first sheet: the rows of the view.
     */
    protected function mainProvider(): Export\DefaultTableProvider
    {
        return $this->getProvider();
    }

    // @phpstan-ignore-next-line
    protected function getProvider()
    {
        return new Export\ViewProvider([
            'custom_table' => $this->custom_table,
            'custom_view' => $this->custom_view,
            'grid' => $this->grid
        ]);
    }
}
