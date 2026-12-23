<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\DataImportExport\Actions\Import\CustomTableAction;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A unique number column with a number too large for its typed column (more than 14 digits before the point of a decimal, 19
 * digits of an integer): the record that has it is found, as on a table that keeps its values as JSON.
 * ISOLATED test database only (DDL, not transactional).
 */
class StorageUniqueLargeNumberTest extends ApiTestBase
{
    use IsolatedStorageFixture;
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
    }

    private function table(string $kind): CustomTable
    {
        $unique = ['unique' => '1', 'index_enabled' => '1'];
        return $this->makeTable($kind, 'bignum', [
            ['num', ColumnType::INTEGER, $unique],
            ['dec', ColumnType::DECIMAL, $unique + ['decimal_digit' => '2']],
            ['cur', ColumnType::CURRENCY, $unique + ['decimal_digit' => '2']],
            ['memo', ColumnType::TEXT, []],
        ]);
    }

    /** @return array<string, array{0: string, 1: array<int, string>, 2: array<int, string>}> the number of the record, the same number, others */
    private static function numbers(): array
    {
        return [
            'num' => ['9223372036854775807', ['9223372036854775807'], ['9223372036854775806', '922337203685477580', '1']],
            'dec' => ['9007199254740992', ['9007199254740992', '9,007,199,254,740,992', '9007199254740992.00', '09007199254740992'], ['9007199254740993', '9007199254740992.5', '900719925474099', '-9007199254740992', '1']],
            'cur' => ['123456789012345678.5', ['123456789012345678.5', '123456789012345678.50'], ['123456789012345679.5', '123456789012345678', '1']],
        ];
    }

    #[DataProvider('kinds')]
    public function testARecordWithTheSameLargeNumberIsFound(string $kind): void
    {
        $table = $this->table($kind);
        $row = $table->getValueModel();
        $row->setValue(array_map(fn ($case) => $case[0], self::numbers()) + ['memo' => 'first'])->save();
        $id = intval($row->id);
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        foreach (self::numbers() as $name => [$stored, $same, $others]) {
            $table = $this->fresh($table->table_name);
            $this->assertSame($stored, strval($table->getValueModel($id)?->value[$name]), $name);
            foreach ($same as $number) {
                $this->assertSame([$name], array_keys($table->validatorUniques(["value.$name" => $number])), "$name $number");
                $this->assertSame([], $table->validatorUniques(["value.$name" => $number], $table->getValueModel($id)), "$name $number: the record itself");
                $sheet = [['id', "value.$name"], ['ID', $name], ['', $number]];
                $result = (new CustomTableAction(['custom_table' => $table]))->import([$table->table_name => $sheet]);
                $this->assertFalse(is_array($result) && ($result['result'] ?? false) === true, "$name $number: an import");
                System::clearRequestSession();
            }
            foreach ($others as $number) {
                $this->assertSame([], $table->validatorUniques(["value.$name" => $number]), "$name $number");
            }
            $post = fn (string $number) => $this->withHeaders(['Authorization' => "Bearer $token"])->postJson(exment_api_urls('api', 'data', $table->table_name), ['value' => [$name => $number]])->baseResponse->getStatusCode();
            $this->assertSame([400, 201], [$post($same[0]), $post($others[1])], "$name: the API");
        }
        $this->assertSame(4, $this->fresh($table->table_name)->getValueModel()->query()->count());
    }
}
