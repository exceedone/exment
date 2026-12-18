<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\ConditionType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\DataImportExport\Providers\Export\DefaultTableProvider;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\UserTimezone;
use Exceedone\Exment\Tests\TestDefine;
use ExmentAdminCore\Admin\Grid;

/**
 * The rows of a table export: the name, the type and the encryption of a custom column are worked out once per
 * column (DefaultTableProvider::exportColumnInfo) and the values of a row read once per row, not once per cell.
 * The rows are the same as the way before, cell by cell.
 */
class ExportBodyColumnInfoTest extends FeatureTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->be(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    protected function tearDown(): void
    {
        config(['exment.export_batch_size' => null]);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $args
     */
    protected function previousProvider(array $args): DefaultTableProvider
    {
        return new class ($args) extends DefaultTableProvider {
            // @phpstan-ignore-next-line
            protected function getBodyItems($record, $columns, $array_header_key = null, $view_column_type = ConditionType::SYSTEM)
            {
                $body_items = [];
                foreach ($columns as $column) {
                    if (is_array($column) || $column instanceof CustomColumn) {
                        $key = (isset($array_header_key) ? $array_header_key : "").array_get($column, 'column_name');
                    } else {
                        $key = (isset($array_header_key) ? $array_header_key : "").$column;
                    }
                    $body_items[] = $this->getBodyValue(array_get($record, $key), $column, $view_column_type, $record);
                }
                return $body_items;
            }

            // @phpstan-ignore-next-line
            protected function getBodyValue($values, $column, $view_column_type, $record)
            {
                if (is_nullorempty($values)) {
                    return null;
                }
                $convertValueFunc = function ($value, $column, $view_column_type) use ($record) {
                    if (UserTimezone::dataAsUser()) {
                        if ($view_column_type == ConditionType::COLUMN && array_get($column, 'column_type') == ColumnType::DATETIME) {
                            return UserTimezone::formatToUser($value);
                        }
                        if ($view_column_type == ConditionType::SYSTEM && in_array($column, ['created_at', 'updated_at', 'deleted_at'], true)) {
                            return UserTimezone::formatToUser($value);
                        }
                    }
                    if ($view_column_type == ConditionType::COLUMN && $column instanceof CustomColumn && EncryptedColumns::isEncrypted($column)) {
                        return EncryptedColumns::masked($column, $value);
                    }
                    if ($view_column_type == ConditionType::COLUMN) {
                        if (ColumnType::isAttachment(array_get($column, 'column_type'))) {
                            return ExmentFile::getUrl($value);
                        } elseif (ColumnType::isSelectTable(array_get($column, 'column_type'))) {
                            return $this->getSelectTableExportValue($column, $value);
                        } elseif (in_array(array_get($column, 'column_type'), [ColumnType::DECIMAL, ColumnType::CURRENCY], true)) {
                            return \Exceedone\Exment\Services\DecimalText::plainIfExponent($value);
                        }
                    } elseif ($view_column_type == ConditionType::SYSTEM && $column == 'parent_id') {
                        return $this->getParentExportValue($value, array_get($record, 'parent_type'));
                    }
                    return $value;
                };
                if (!is_array($values)) {
                    return $convertValueFunc($values, $column, $view_column_type);
                }
                return collect($values)->map(function ($value) use ($convertValueFunc, $column, $view_column_type) {
                    return $convertValueFunc($value, $column, $view_column_type);
                })->filter()->implode(",");
            }
        };
    }

    /**
     * @return array<int, mixed>
     */
    protected function rowsOf(DefaultTableProvider $provider): array
    {
        // a date and time (created_at ...) is a new Carbon for each read: compared by its value, not as the object
        return array_map(function ($row) {
            return is_array($row) ? array_map(function ($value) {
                return $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s.u e') : $value;
            }, $row) : $row;
        }, iterator_to_array($provider->rows(), false));
    }

    /**
     * @return array<string, mixed>
     */
    protected function args(CustomTable $table): array
    {
        $classname = getModelName($table);
        $grid = new Grid(new $classname());
        /** @var \ExmentAdminCore\Admin\Grid\Model $model */
        $model = $grid->model();
        $model->usePaginate(false);
        return ['custom_table' => $table, 'grid' => $grid];
    }

    public function testTheRowsAreTheSameAsBefore(): void
    {
        config(['exment.export_batch_size' => 1000]);
        $names = [
            TestDefine::TESTDATA_TABLE_NAME_ALL_COLUMNS_FORTEST,
            TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL,
            'user',
        ];
        foreach ($names as $name) {
            $table = CustomTable::getEloquent($name);
            $this->assertInstanceOf(CustomTable::class, $table, $name);

            $previous = $this->rowsOf($this->previousProvider($this->args($table)));
            $rows = $this->rowsOf(new DefaultTableProvider($this->args($table)));
            // the headers and at least one row of data
            $this->assertGreaterThan(2, count($rows), $name);
            $this->assertSame($previous, $rows, $name);

            // in the time zone of the user too (the date and times)
            $previous = UserTimezone::runData(true, function () use ($table) {
                return $this->rowsOf($this->previousProvider($this->args($table)));
            });
            $rows = UserTimezone::runData(true, function () use ($table) {
                return $this->rowsOf(new DefaultTableProvider($this->args($table)));
            });
            $this->assertSame($previous, $rows, $name . ' (time zone of the user)');
        }
    }
}
