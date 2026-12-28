<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Auth\UserApiKeyToken;
use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\UserApiKey;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiMasking;
use Exceedone\Exment\Services\Mcp\McpConfirmations;
use Exceedone\Exment\Services\Mcp\McpSchema;
use Exceedone\Exment\Services\Mcp\McpWriting;
use Exceedone\Exment\Services\Mcp\StrictValues;
use Exceedone\Exment\Services\Mcp\ToolError;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What guards the writing through MCP, without a database: the confirmation of a plan (one user,
 * one app, one content, once, 10 minutes), the arguments and the values an AI gives, and what the
 * logs keep.
 */
class McpWriteGuardsTest extends UnitTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'exment.site_id' => 'mcp-write-guards']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function user(int $id, int $keyId = 1): LoginUser
    {
        $user = (new LoginUser())->forceFill(['id' => $id]);
        $user->withAccessToken(new UserApiKeyToken((new UserApiKey())->forceFill(['id' => $keyId])));
        return $user;
    }

    public function testAConfirmationWorksOnce(): void
    {
        $content = ['table' => 't', 'id' => 1, 'values' => ['a' => 'x', 'b' => 'y']];
        $code = McpConfirmations::issue($this->user(1), 'update_row', $content);

        // the keys in another order are the same request
        $this->assertTrue(McpConfirmations::take($this->user(1), 'update_row', ['id' => 1, 'values' => ['b' => 'y', 'a' => 'x'], 'table' => 't'], $code));
        $this->assertFalse(McpConfirmations::take($this->user(1), 'update_row', $content, $code), 'used');
    }

    public function testAConfirmationIsForOneUserOneAppAndOneContent(): void
    {
        $content = ['table' => 't', 'rows' => [['values' => ['a' => 1]], ['values' => ['a' => 2]]]];
        $code = McpConfirmations::issue($this->user(1), 'add_rows', $content);

        $this->assertFalse(McpConfirmations::take($this->user(2), 'add_rows', $content, $code), 'another user');
        $this->assertFalse(McpConfirmations::take($this->user(1, 2), 'add_rows', $content, $code), 'another key');
        $this->assertFalse(McpConfirmations::take($this->user(1), 'update_row', $content, $code), 'another tool');
        $this->assertFalse(McpConfirmations::take($this->user(1), 'add_rows', ['table' => 'u'] + $content, $code), 'another table');
        $this->assertFalse(McpConfirmations::take($this->user(1), 'add_rows', ['rows' => array_reverse($content['rows'])] + $content, $code), 'the order of the rows counts');
        foreach ([null, '', 1, ['x'], 'made-up', str_repeat('a', 101)] as $wrong) {
            $this->assertFalse(McpConfirmations::take($this->user(1), 'add_rows', $content, $wrong));
        }

        // the wrong ones used nothing up
        $this->assertTrue(McpConfirmations::take($this->user(1), 'add_rows', $content, $code));
    }

    public function testAConfirmationEndsAfterTenMinutes(): void
    {
        $code = McpConfirmations::issue($this->user(1), 'add_rows', ['a' => 1]);
        Carbon::setTestNow(Carbon::now()->addSeconds(McpConfirmations::SECONDS + 1));
        $this->assertFalse(McpConfirmations::take($this->user(1), 'add_rows', ['a' => 1], $code));
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: bool, 3?: array<string, mixed>}>
     */
    public static function values(): array
    {
        return [
            'text' => [ColumnType::TEXT, 'abc', true],
            'empties the column' => [ColumnType::INTEGER, null, true],
            'text: true' => [ColumnType::TEXT, true, false],
            'text: a list' => [ColumnType::TEXT, ['a'], false],
            'text: masked' => [ColumnType::TEXT, 'call ' . AiMasking::MASK, false],
            'text: control characters' => [ColumnType::TEXT, "a\x00b", false],
            'whole number' => [ColumnType::INTEGER, 12, true],
            'whole number: with a unit' => [ColumnType::INTEGER, '12 yen', false],
            'whole number: 1.5' => [ColumnType::INTEGER, 1.5, false],
            'decimal' => [ColumnType::DECIMAL, '1.25', true],
            'decimal: separators' => [ColumnType::DECIMAL, '1,250', false],
            'date' => [ColumnType::DATE, '2026-12-24', true],
            'date: not one' => [ColumnType::DATE, '2026-02-30', false],
            'date: another form' => [ColumnType::DATE, '24/12/2026', false],
            'time' => [ColumnType::TIME, '09:30', true],
            'reference' => [ColumnType::SELECT_TABLE, 5, true],
            'reference: a name' => [ColumnType::SELECT_TABLE, 'Plant A', false],
            'reference: several, one taken' => [ColumnType::SELECT_TABLE, [1, 2], false],
            'reference: several' => [ColumnType::SELECT_TABLE, [1, 2], true, ['multiple_enabled' => 1]],
            'url: a script' => [ColumnType::URL, 'javascript:alert(1)', false],
            'url' => [ColumnType::URL, 'https://example.com/', true],
            'file' => [ColumnType::FILE, 'a.txt', false],
            'automatic number' => [ColumnType::AUTO_NUMBER, 1, false],
        ];
    }

    /**
     * @param mixed $value
     * @param array<string, mixed> $options
     */
    #[DataProvider('values')]
    public function testAValueHasTheTypeOfItsColumn(string $type, $value, bool $taken, array $options = []): void
    {
        $column = (new CustomColumn())->forceFill(['column_name' => 'c', 'column_type' => $type, 'options' => $options]);
        $error = StrictValues::error($column, $value);
        $taken ? $this->assertNull($error, strval($error)) : $this->assertNotNull($error);
    }

    public function testAnArgumentTheToolDoesNotHaveIsRefused(): void
    {
        $schema = ['type' => 'object', 'properties' => ['table' => ['type' => 'string'], 'id' => ['type' => 'integer'], 'values' => ['type' => 'object']], 'required' => ['table', 'id']];
        McpSchema::check($schema, ['table' => 't', 'id' => 1, 'values' => ['any' => 'x']]);

        foreach ([['table' => 't'], ['table' => 't', 'id' => 'x'], ['table' => ['t'], 'id' => 1], ['table' => 't', 'id' => 1, 'force' => true], ['table' => 't', 'id' => 1, 'values' => ['x']]] as $args) {
            try {
                McpSchema::check($schema, $args);
                $this->fail('taken: ' . json_encode($args));
            } catch (ToolError $e) {
                $this->assertStringContainsString('errors', $e->getMessage());
            }
        }
    }

    public function testTheLogsKeepNoValueAndNoConfirmation(): void
    {
        $rows = McpWriting::withoutValues('add_rows', ['table' => 't', 'rows' => [['values' => ['a' => 'secret']]], 'confirmation' => 'code']);
        $this->assertSame(['table' => 't', 'rows' => ['_count' => 1]], $rows);
    }

    public function testTheChoicesGiveDataToTheAi(): void
    {
        // the names of the rows: under the daily limits as get_data
        $this->assertTrue(AiGuard::givesRowData('list_choices'));
        $this->assertFalse(AiGuard::givesRowData('add_rows'));
        $this->assertFalse(AiGuard::givesRowData('list_tables'));
    }
}
