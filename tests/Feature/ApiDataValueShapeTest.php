<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Tests\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST api/data/{tableKey} and PUT api/data/{tableKey}/{id} answer a body
 * without columns, or with columns that are not an object, with 400 and the
 * validation error code - not with a server error.
 */
class ApiDataValueShapeTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected const TABLE = 'custom_value_edit';

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function badBodies(): array
    {
        return [
            'no value' => [[]],
            'value null' => [['value' => null]],
            'value a string' => [['value' => 'abc']],
            'value a number' => [['value' => 1]],
            'value an empty object' => [['value' => []]],
            'value a list of strings' => [['value' => ['abc', 'def']]],
            'data null' => [['data' => null]],
            'data a string' => [['data' => 'abc']],
            'data a list of strings' => [['data' => ['abc']]],
            'data a row with value null' => [['data' => [['value' => null]]]],
            'data a row with value a string' => [['data' => [['value' => 'abc']]]],
        ];
    }

    /**
     * @dataProvider badBodies
     * @param array<mixed> $body
     */
    #[DataProvider('badBodies')]
    public function testCreateRefusesABodyWithoutColumns(array $body): void
    {
        $before = $this->recordCount();

        $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), $body)
            ->assertStatus(400)
            ->assertJsonFragment(['code' => ErrorCode::VALIDATION_ERROR]);

        $this->assertSame($before, $this->recordCount());
    }

    /**
     * @dataProvider badBodies
     * @param array<mixed> $body
     */
    #[DataProvider('badBodies')]
    public function testUpdateRefusesABodyWithoutColumns(array $body): void
    {
        $data = $this->target();
        $text = array_get($data->value, 'text');

        $this->withHeaders($this->headers())
            ->putJson(admin_urls('api', 'data', static::TABLE, $data->id), $body)
            ->assertStatus(400)
            ->assertJsonFragment(['code' => ErrorCode::VALIDATION_ERROR]);

        $this->assertSame($text, array_get($data->fresh()->value, 'text'));
    }

    public function testCreateWithColumnsStillSaves(): void
    {
        $text = 'shape' . date('YmdHis');
        $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), ['value' => ['text' => $text, 'user' => 2]])
            ->assertStatus(201)
            ->assertJsonFragment(['text' => $text]);
    }

    public function testCreateOfAListStillSaves(): void
    {
        $before = $this->recordCount();
        $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), ['data' => [
                ['value' => ['text' => 'shape-a' . date('YmdHis')]],
                ['text' => 'shape-b' . date('YmdHis')],
            ]])
            ->assertStatus(200);

        $this->assertSame($before + 2, $this->recordCount());
    }

    public function testUpdateWithColumnsStillSaves(): void
    {
        $data = $this->target();
        $text = 'shape' . date('YmdHis') . '_update';

        $this->withHeaders($this->headers())
            ->putJson(admin_urls('api', 'data', static::TABLE, $data->id), ['value' => ['text' => $text]])
            ->assertStatus(200)
            ->assertJsonFragment(['text' => $text]);
    }

    /**
     * @return array<string, string>
     */
    protected function headers(): array
    {
        $token = $this->getAdminAccessToken([ApiScope::VALUE_WRITE]);
        return ['Authorization' => "Bearer $token"];
    }

    protected function recordCount(): int
    {
        return CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->count();
    }

    /**
     * @return mixed
     */
    protected function target()
    {
        return CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->orderBy('id')->first();
    }
}
