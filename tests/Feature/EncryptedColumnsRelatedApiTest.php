<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * The data API reading a record with its related records (children=1, parents=1): the encrypted
 * columns (ISS00148) of the related tables are given masked, as those of the record itself.
 */
class EncryptedColumnsRelatedApiTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
    }

    /**
     * Only the table of the related records has the encrypted column: the record read has none.
     */
    protected function encrypt(string $table_name): void
    {
        /** @var CustomColumn $column */
        $column = CustomColumn::getEloquent('text', CustomTable::getEloquent($table_name));
        $column->setOption('encrypted', '1');
        $column->save();
        System::clearCache();
    }

    protected function tearDown(): void
    {
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        System::clearCache();
        parent::tearDown();
    }

    /**
     * @return array{0: CustomValue, 1: CustomValue} the parent and one of its children, with encrypted values
     */
    protected function prepare(): array
    {
        /** @var CustomValue $parent */
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE)->getValueModel()->withoutGlobalScopes()->orderBy('id')->first();
        /** @var CustomValue|null $child */
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE)->getValueModel()->withoutGlobalScopes()
            ->where('parent_id', $parent->id)->orderBy('id')->first();
        $this->assertNotNull($child);
        $parent->setValue('text', 'parent-secret-1111')->save();
        $child->setValue('text', 'child-secret-2222')->save();
        System::clearRequestSession();
        return [$parent, $child];
    }

    public function testChildrenAreMasked(): void
    {
        $this->encrypt(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        list($parent) = $this->prepare();
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $body = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE, $parent->id . '?children=1'))
            ->assertStatus(200)
            ->getContent();
        $this->assertStringNotContainsString('child-secret', strval($body));
        $this->assertStringContainsString('****2222', strval($body));
        // the record read has no encrypted column
        $this->assertStringContainsString('parent-secret-1111', strval($body));
    }

    public function testParentsAreMasked(): void
    {
        $this->encrypt(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        list(, $child) = $this->prepare();
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ]);
        $body = $this->withHeaders(['Authorization' => "Bearer $token"])
            ->get(exment_api_urls('api', 'data', TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE, $child->id . '?parents=1'))
            ->assertStatus(200)
            ->getContent();
        $this->assertStringNotContainsString('parent-secret', strval($body));
        $this->assertStringContainsString('****1111', strval($body));
        // the record read has no encrypted column
        $this->assertStringContainsString('child-secret-2222', strval($body));
    }
}
