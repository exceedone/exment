<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST api/data/{tableKey} and PUT api/data/{tableKey}/{id} answer a body
 * without columns, or with columns that are not an object, with 400 and the
 * validation error code - not with a server error. A file column sent without a
 * file is answered so too; sent as null, it is emptied.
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
     * What is not a file, for a file column.
     *
     * @return array<string, array{0: mixed}>
     */
    public static function notFiles(): array
    {
        return [
            'a text' => ['photo.png'],
            'a number' => [5],
            'an empty object' => [[]],
            'a name without the content' => [['name' => 'a.txt']],
            'a content that is not a text' => [['name' => 'a.txt', 'base64' => ['x']]],
            'a list of texts' => [['a.txt', 'b.txt']],
        ];
    }

    /**
     * @dataProvider notFiles
     * @param mixed $file
     */
    #[DataProvider('notFiles')]
    public function testAFileColumnWithoutAFileIsRefused($file): void
    {
        $label = strval(CustomColumn::getEloquent('file', static::TABLE)->column_view_name);
        $message = exmtrans('validation.api_file_format', ['attribute' => $label]);
        $before = $this->recordCount();

        $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), ['value' => ['text' => 'shape', 'file' => $file]])
            ->assertStatus(400)
            ->assertJsonFragment(['code' => ErrorCode::VALIDATION_ERROR])
            ->assertJsonFragment(['file' => $message]);
        // in a list: the line, and no row of the list is saved
        $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), ['data' => [['value' => ['text' => 'shape']], ['value' => ['text' => 'shape', 'file' => $file]]]])
            ->assertStatus(400)
            ->assertJsonFragment(['line_no' => 1, 'error' => ['file' => $message]]);

        $this->assertSame($before, $this->recordCount());
    }

    public function testAFileColumnSentAsNullIsEmpty(): void
    {
        $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), ['value' => ['text' => 'shape', 'file' => null]])
            ->assertStatus(201);

        $data = $this->withFile();
        $this->withHeaders($this->headers())
            ->putJson(admin_urls('api', 'data', static::TABLE, $data->id), ['value' => ['text' => 'shape-null', 'file' => null]])
            ->assertStatus(200);
        $value = $data->fresh()->value;
        $this->assertSame('shape-null', array_get($value, 'text'));
        $this->assertNull(array_get($value, 'file'));
    }

    public function testAnUpdateWithoutTheFileColumnKeepsTheFile(): void
    {
        $data = $this->withFile();
        $file = array_get($data->value, 'file');
        $this->withHeaders($this->headers())
            ->putJson(admin_urls('api', 'data', static::TABLE, $data->id), ['value' => ['text' => 'shape-keep']])
            ->assertStatus(200);
        $this->assertSame($file, array_get($data->fresh()->value, 'file'));
    }

    public function testARequiredFileColumnIsNotEmptied(): void
    {
        $data = $this->withFile();
        $file = array_get($data->value, 'file');
        $column = CustomColumn::getEloquent('file', static::TABLE);
        $column->setOption('required', '1')->save();
        \Exceedone\Exment\Model\System::clearCache();

        $this->withHeaders($this->headers())
            ->putJson(admin_urls('api', 'data', static::TABLE, $data->id), ['value' => ['text' => 'shape', 'file' => null]])
            ->assertStatus(400)
            ->assertJsonFragment(['file' => trans('validation.required', ['attribute' => $column->column_view_name])]);
        $this->assertSame($file, array_get($data->fresh()->value, 'file'));
    }

    /**
     * A record saved with a file.
     *
     * @return mixed
     */
    protected function withFile()
    {
        $id = $this->withHeaders($this->headers())
            ->postJson(admin_urls('api', 'data', static::TABLE), ['value' => ['text' => 'shape', 'file' => ['name' => 'shape.txt', 'base64' => TestDefine::FILE_BASE64]]])
            ->assertStatus(201)
            ->json('id');
        $data = CustomTable::getEloquent(static::TABLE)->getValueModel()->query()->find($id);
        $this->assertNotEmpty(array_get($data->value, 'file'));
        return $data;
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
