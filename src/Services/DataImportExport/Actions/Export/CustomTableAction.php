<?php

namespace Exceedone\Exment\Services\DataImportExport\Actions\Export;

use Exceedone\Exment\Services\DataImportExport\Providers\Export;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Enums\RelationType;

class CustomTableAction extends ExportActionBase implements ActionInterface
{
    /**
     * target custom table
     */
    // @phpstan-ignore-next-line
    protected $custom_table;

    /**
     * custom_table's relations
     */
    // @phpstan-ignore-next-line
    protected $relations;

    /**
     * laravel-admin grid
     */
    // @phpstan-ignore-next-line
    protected $grid;

    /**
     * Whether appending setting
     *
     * @var bool
     */
    protected $add_setting = true;

    /**
     * Whether appending relation
     *
     * @var bool
     */
    protected $add_relation = true;

    /**
     * Whether appending the comments of the data
     *
     * @var bool
     */
    protected $add_comment = false;

    // @phpstan-ignore-next-line
    public function __construct($args = [])
    {
        $this->custom_table = array_get($args, 'custom_table');

        // get relations
        $this->relations = CustomRelation::getRelationsByParent($this->custom_table);

        $this->grid = array_get($args, 'grid');

        $this->add_setting = array_get($args, 'add_setting', true);
        $this->add_relation = array_get($args, 'add_relation', true);
        $this->add_comment = boolval(array_get($args, 'add_comment', false));
    }

    /**
     * The providers of datalistLazy(), whose counts are known once their rows were written.
     *
     * @var array<int, Export\ProviderBase>
     */
    protected $lazyProviders = [];

    // @phpstan-ignore-next-line
    public function datalist()
    {
        $datalist = [];
        foreach ($this->providers() as $provider) {
            if (!$provider->isOutput()) {
                continue;
            }

            $datalist[] = ['name' => $provider->name(), 'outputs' => $provider->data(), 'textColumns' => $provider->textColumnIndexes()];
            $this->count .= $provider->getCount();
        }

        return $datalist;
    }

    /**
     * The same list as datalist(), but "outputs" gives the rows one at a time as the file is
     * written (ProviderBase::rows()): the rows of a large table are never all in memory.
     * getCount() is right once the file was written.
     *
     * @return array<int, array{name: mixed, outputs: iterable<int, mixed>, textColumns: array<int, int>}>
     */
    public function datalistLazy(): array
    {
        $datalist = [];
        $this->lazyProviders = [];
        foreach ($this->providers() as $provider) {
            if (!$provider->isOutput()) {
                continue;
            }

            $datalist[] = ['name' => $provider->name(), 'outputs' => $provider->rows(), 'textColumns' => $provider->textColumnIndexes()];
            $this->lazyProviders[] = $provider;
        }

        return $datalist;
    }

    /**
     * The size of the first sheet (the data of the table or of the view) before the export:
     * [rows, columns], or null when it is not known before the rows are read.
     *
     * @return array{0: int, 1: int}|null
     */
    public function estimateSize(): ?array
    {
        $provider = $this->mainProvider();
        return $provider->isOutput() ? $provider->estimateSize() : null;
    }

    /**
     * The name of the table of the export (the log of a refused export).
     */
    public function exportTableName(): ?string
    {
        $name = $this->custom_table->table_name ?? null;
        return is_null($name) ? null : strval($name);
    }

    /**
     * The provider of the first sheet: the data of the table.
     */
    protected function mainProvider(): Export\DefaultTableProvider
    {
        return new Export\DefaultTableProvider([
            'custom_table' => $this->custom_table,
            'grid' => $this->grid
        ]);
    }

    // @phpstan-ignore-next-line
    public function getCount()
    {
        $count = $this->count;
        foreach ($this->lazyProviders as $provider) {
            $count .= $provider->getCount();
        }
        return $count;
    }

    /**
     * The providers of the export: the table, its child tables, the comments, the settings.
     *
     * @return array<int, Export\ProviderBase>
     */
    protected function providers(): array
    {
        $providers = [];

        // get default data
        $providers[] = $this->mainProvider();


        if (boolval($this->add_relation)) {
            foreach ($this->relations as $relation) {
                // if n:n, create as RelationPivotTable
                if ($relation->relation_type == RelationType::MANY_TO_MANY) {
                    $providers[] = new Export\RelationPivotTableProvider(
                        [
                            'relation' => $relation,
                            'grid' => $this->grid
                        ]
                    );
                } else {
                    $providers[] = new Export\DefaultTableProvider(
                        [
                            'custom_table' => $relation->child_custom_table,
                            'grid' => $this->grid,
                            'parent_table' => $this->custom_table->table_name,
                        ]
                    );
                }
            }
        }

        // the comments of the data, only if the table uses the comments
        if ($this->add_comment && boolval($this->custom_table->getOption('comment_flg') ?? true)) {
            $providers[] = new Export\CommentProvider([
                'custom_table' => $this->custom_table,
                'grid' => $this->grid,
            ]);
        }

        if (boolval($this->add_setting)) {
            $providers[] = new Export\DefaultTableSettingProvider(
                [
                    'custom_table' => $this->custom_table,
                ]
            );
        }

        return $providers;
    }

    // @phpstan-ignore-next-line
    public function filebasename()
    {
        return $this->custom_table->table_view_name;
    }
}
