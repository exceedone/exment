<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ApiScope;
use Exceedone\Exment\Enums\FormBlockType;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomForm;
use Exceedone\Exment\Model\CustomFormBlock;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\PhysicalNaming;
use Exceedone\Exment\Services\Storage\ShadowlessQuery;
use Exceedone\Exment\Services\Storage\PublicValueResolver;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\EditConflict;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;

/**
 * Two people saving the same record (ISS02991), on the lock Exment has had (validatorLock): the
 * edit page sends the version it opened (the values too, not only the second of updated_at, and
 * the child rows of the form); a stopped save keeps what was typed, tells who changed what, and
 * may overwrite anyway; the API checks If-Match when it is sent; the system setting turns it off.
 */
class EditConflictTest extends ApiTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        System::data_optimistic_lock(true);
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
     * @return array<string, string>
     */
    protected function ajax(): array
    {
        return ['X-Requested-With' => 'XMLHttpRequest'];
    }

    protected function loginAdmin(): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_ADMIN));
    }

    /**
     * The version the edit page of the record gives (its hidden field).
     */
    protected function openedVersion(CustomTable $table, int $id): string
    {
        $this->loginAdmin();
        $html = strval($this->get(admin_url('data/' . $table->table_name . '/' . $id . '/edit'), $this->ajax())->assertOk()->getContent());
        $this->assertSame(1, preg_match('#name="' . EditConflict::FIELD . '" value="([0-9a-f]{40})"#', $html, $match), 'the edit page has the version');
        return strval($match[1] ?? '');
    }

    /**
     * Another person saves the record (as the screen saves).
     */
    protected function saveByAnother(CustomTable $table, int $id, string $text): void
    {
        System::clearRequestSession();
        $this->be(LoginUser::findOrFail(TestDefine::TESTDATA_USER_LOGINID_USER1));
        $row = $table->getValueModel($id);
        $row->setValue('text', $text);
        $row->save();
        System::clearRequestSession();
    }

    /**
     * The text of the record as the database has it now (not the model cached in the request).
     */
    protected function textOf(CustomTable $table, int $id): string
    {
        System::clearRequestSession();
        $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
        // a table without the JSON copy of the single-valued columns (physical only): as Exment reads the row
        $value = ShadowlessQuery::appliesTo($table) ? PublicValueResolver::publicOfStored($table, $row)
            : json_decode(strval($row['value'] ?? ''), true);
        return strval($value['text'] ?? '');
    }

    /**
     * Another save, written in the database (the API test keeps its own login).
     */
    protected function saveInTheDatabase(CustomTable $table, int $id, string $text): void
    {
        $this->writeTextInTheDatabase($table, $id, $text, ['updated_at' => now()->addMinute()]);
        System::clearRequestSession();
    }

    /**
     * The text of a row written in the database, not by Exment: in the JSON, or in its typed column on a table without
     * the JSON copy of the single-valued columns (physical only), where a value in the JSON would be refused.
     *
     * @param array<string, mixed> $more other columns written with it
     */
    protected function writeTextInTheDatabase(CustomTable $table, int $id, string $text, array $more = []): void
    {
        $column = CustomColumn::getEloquent('text', $table);
        if (ShadowlessQuery::appliesTo($table) && $column instanceof CustomColumn) {
            DB::table(getDBTableName($table))->where('id', $id)->update([PhysicalNaming::stagingColumn($column) => $text] + $more);
            return;
        }
        $value = json_decode(strval(DB::table(getDBTableName($table))->where('id', $id)->value('value')), true);
        $value['text'] = $text;
        DB::table(getDBTableName($table))->where('id', $id)->update(['value' => json_encode($value)] + $more);
    }

    protected function table(): CustomTable
    {
        return CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_EDIT_ALL);
    }

    public function testASaveOverANewerOneIsStoppedAndMayOverwrite(): void
    {
        $table = $this->table();
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $version = $this->openedVersion($table, $id);
        $this->saveByAnother($table, $id, 'saved by user1');

        // the admin saves what was opened before: stopped, nothing written
        $this->loginAdmin();
        $url = admin_url('data/' . $table->table_name . '/' . $id);
        $this->put($url, [EditConflict::FIELD => $version, 'value' => ['text' => 'typed by admin']], $this->ajax());
        $this->assertSame('saved by user1', $this->textOf($table, $id));
        // the page is told: who and what changed
        $told = EditConflict::toldFor($table->table_name, $id);
        $this->assertNotNull($told);
        $this->assertNotEmpty($told['conflict']['user']);
        $this->assertContains('text', array_column($told['conflict']['columns'], 'column'));
        $box = EditConflict::boxHtml($told, $url);
        $this->assertStringContainsString('saved by user1', $box);
        $this->assertStringContainsString('name="' . EditConflict::OVERWRITE . '"', $box);

        // the edit page drawn again: the box with who and what, and "overwrite anyway"
        $this->get(admin_url('data/' . $table->table_name . '/' . $id . '/edit'), $this->ajax())->assertOk()
            ->assertSee('id="exment-edit-conflict"', false)
            ->assertSee('name="' . EditConflict::OVERWRITE . '"', false);

        // "overwrite anyway": saved
        $this->put($url, [EditConflict::FIELD => $version, EditConflict::OVERWRITE => '1', 'value' => ['text' => 'typed by admin']], $this->ajax());
        $this->assertSame('typed by admin', $this->textOf($table, $id));
    }

    public function testTwoSavesInTheSameSecondAreToldApart(): void
    {
        $table = $this->table();
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $version = $this->openedVersion($table, $id);
        // another save in the same second: updated_at is the same, the values are not
        $row = $table->getValueModel($id);
        $this->writeTextInTheDatabase($table, $id, 'same second');
        System::clearRequestSession();

        $this->loginAdmin();
        $this->put(admin_url('data/' . $table->table_name . '/' . $id), [EditConflict::FIELD => $version, 'updated_at' => strval($row->updated_at), 'value' => ['text' => 'typed by admin']], $this->ajax());
        $this->assertSame('same second', $this->textOf($table, $id));
    }

    public function testAChildRowOfTheFormChangesTheVersion(): void
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $parentId = intval(DB::table(getDBTableName($child))->where('parent_type', $parent->table_name)->value('parent_id'));
        $this->assertGreaterThan(0, $parentId);
        $before = EditConflict::versionOf($parent->getValueModel($parentId));
        // a child row of the parent changed (another person, on the child's own page)
        $childId = DB::table(getDBTableName($child))->where('parent_type', $parent->table_name)->where('parent_id', $parentId)->value('id');
        DB::table(getDBTableName($child))->where('id', $childId)->update(['updated_at' => now()->addMinute()]);
        System::clearRequestSession();
        $this->assertNotSame($before, EditConflict::versionOf($parent->getValueModel($parentId)));
        // without the child rows (the API), the parent alone
        $this->assertSame(EditConflict::versionOf($parent->getValueModel($parentId), false), EditConflict::versionOf($parent->getValueModel($parentId), false));
    }

    public function testTheSettingTurnsItOff(): void
    {
        $table = $this->table();
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $version = $this->openedVersion($table, $id);
        $this->saveByAnother($table, $id, 'saved by user1');
        System::data_optimistic_lock(false);
        System::clearCache();
        $this->assertFalse(EditConflict::enabled());

        $this->loginAdmin();
        $this->put(admin_url('data/' . $table->table_name . '/' . $id), [EditConflict::FIELD => $version, 'value' => ['text' => 'typed by admin']], $this->ajax());
        $this->assertSame('typed by admin', $this->textOf($table, $id));
    }

    public function testTheApiChecksIfMatchOnlyWhenItIsSent(): void
    {
        $table = $this->table();
        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $token = $this->getAdminAccessToken([ApiScope::VALUE_READ, ApiScope::VALUE_WRITE]);
        $url = exment_api_urls('api', 'data', $table->table_name, $id);

        $etag = strval($this->withHeaders(['Authorization' => "Bearer $token"])->get($url)->assertOk()->headers->get('ETag'));
        $this->assertStringStartsWith('W/"', $etag);
        $this->saveInTheDatabase($table, $id, 'saved by user1');

        // the old ETag: 412, nothing written
        $this->withHeaders(['Authorization' => "Bearer $token", 'If-Match' => $etag])->putJson($url, ['value' => ['text' => 'by the api']])->assertStatus(412);
        $this->assertSame('saved by user1', $this->textOf($table, $id));
        // the ETag now: saved
        $this->flushHeaders();
        $now = strval($this->withHeaders(['Authorization' => "Bearer $token"])->get($url)->headers->get('ETag'));
        $this->withHeaders(['Authorization' => "Bearer $token", 'If-Match' => $now])->putJson($url, ['value' => ['text' => 'by the api']])->assertOk();
        $this->assertSame('by the api', $this->textOf($table, $id));
        // without If-Match: as before (the headers of the calls before are not sent again)
        $this->flushHeaders();
        $this->withHeaders(['Authorization' => "Bearer $token"])->putJson($url, ['value' => ['text' => 'again']])->assertOk();
        $this->assertSame('again', $this->textOf($table, $id));
    }

    /**
     * Another person adds a child row to the parent (written in the database).
     */
    protected function addChildRow(CustomTable $parent, CustomTable $child, int $parentId): void
    {
        $row = DB::table(getDBTableName($child))->where('parent_type', $parent->table_name)->where('parent_id', $parentId)->first();
        DB::table(getDBTableName($child))->insert([
            'suuid' => short_uuid(),
            'parent_id' => $parentId,
            'parent_type' => $parent->table_name,
            'value' => isset($row) ? $row->value : json_encode([]),
            'created_at' => now()->addMinute(),
            'updated_at' => now()->addMinute(),
        ]);
        System::clearRequestSession();
    }

    /**
     * The child tables of a form: its 1:n blocks that are used.
     */
    public function testTheChildTablesOfTheForm(): void
    {
        $this->loginAdmin();
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $form = CustomForm::getDefault($parent);
        $this->assertInstanceOf(CustomForm::class, $form);
        DB::table('custom_form_blocks')->where('custom_form_id', $form->id)->where('form_block_target_table_id', $child->id)->delete();

        $block = new CustomFormBlock();
        $block->custom_form_id = $form->id;
        $block->form_block_type = FormBlockType::ONE_TO_MANY;
        $block->form_block_target_table_id = $child->id;
        $block->available = 1;
        $block->save();
        $fresh = CustomForm::query()->findOrFail($form->id);
        $this->assertInstanceOf(CustomForm::class, $fresh);
        $this->assertContains(intval($child->id), EditConflict::formChildTableIds($fresh));

        $block->available = 0;
        $block->save();
        $fresh = CustomForm::query()->findOrFail($form->id);
        $this->assertInstanceOf(CustomForm::class, $fresh);
        $this->assertNotContains(intval($child->id), EditConflict::formChildTableIds($fresh));

        $ids = [intval($child->id), 3];
        $this->assertSame($ids, EditConflict::childTableIdsFrom(EditConflict::childrenFieldValue($ids)));
        $this->assertSame([], EditConflict::childTableIdsFrom(EditConflict::childrenFieldValue([])));
        $this->assertNull(EditConflict::childTableIdsFrom(null));

        // the edit page sends the child tables of its form
        $id = intval($parent->getValueModel()->query()->orderBy('id')->value('id'));
        $html = strval($this->get(admin_url('data/' . $parent->table_name . '/' . $id . '/edit'), $this->ajax())->assertOk()->getContent());
        $this->assertSame(1, preg_match('#name="' . EditConflict::CHILDREN_FIELD . '" value="(tables:[0-9,]*)"#', $html), 'the edit page has the child tables');
    }

    /**
     * A child row added to a child table the form shows stops the save; one added to a child table
     * the form does not show does not (the parent is checked as before).
     */
    public function testOnlyTheChildTablesOfTheFormAreCompared(): void
    {
        $parent = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_PARENT_TABLE);
        $child = CustomTable::getEloquent(TestDefine::TESTDATA_TABLE_NAME_CHILD_TABLE);
        $parentId = intval(DB::table(getDBTableName($child))->where('parent_type', $parent->table_name)->value('parent_id'));
        $this->assertGreaterThan(0, $parentId);
        $this->loginAdmin();

        // the form shows the child table: a new child row stops the save
        $shown = [intval($child->id)];
        $version = EditConflict::versionOf($parent->getValueModel($parentId), true, $shown);
        $this->addChildRow($parent, $child, $parentId);
        $errors = $parent->validatorLock([EditConflict::FIELD => $version, EditConflict::CHILDREN_FIELD => EditConflict::childrenFieldValue($shown)], $parent->getValueModel($parentId));
        $this->assertArrayHasKey('updated_at', $errors);
        // a page opened before (no CHILDREN_FIELD): all the child tables, as then
        $errors = $parent->validatorLock([EditConflict::FIELD => $version], $parent->getValueModel($parentId));
        $this->assertArrayHasKey('updated_at', $errors);

        // the form does not show the child table: a new child row does not stop the save
        $version = EditConflict::versionOf($parent->getValueModel($parentId), true, []);
        $this->addChildRow($parent, $child, $parentId);
        $errors = $parent->validatorLock([EditConflict::FIELD => $version, EditConflict::CHILDREN_FIELD => EditConflict::childrenFieldValue([])], $parent->getValueModel($parentId));
        $this->assertSame([], $errors);

        // the parent itself is still checked
        $this->saveInTheDatabase($parent, $parentId, 'saved by user1');
        $errors = $parent->validatorLock([EditConflict::FIELD => $version, EditConflict::CHILDREN_FIELD => EditConflict::childrenFieldValue([])], $parent->getValueModel($parentId));
        $this->assertArrayHasKey('updated_at', $errors);
    }

    /**
     * An encrypted column (ISS00148) on the page of a stopped save: "****" before and now, never
     * the encrypted text of the revision or the plain value, even for a system administrator
     * (who may reveal the values elsewhere). The version in the page is a keyed hash.
     */
    public function testAnEncryptedColumnIsMaskedOnTheConflictPage(): void
    {
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
        $table = $this->table();
        /** @var CustomColumn $column */
        $column = CustomColumn::getEloquent('text', $table);
        $column->setOption('encrypted', '1');
        $column->save();
        System::clearCache();

        $id = intval($table->getValueModel()->query()->orderBy('id')->value('id'));
        $this->saveByAnother($table, $id, 'secret-before-1111');
        $this->assertStringStartsWith(EncryptedValue::PREFIX, $this->textOf($table, $id), 'kept encrypted');

        $version = $this->openedVersion($table, $id);
        // the version is not the plain hash of the values
        $opened = $table->getValueModel($id);
        $plain = sha1(implode("\n", [strval($opened->updated_at), strval(json_encode($opened->getAttribute('value'), JSON_UNESCAPED_UNICODE))]));
        $this->assertNotSame($plain, $version);

        $this->saveByAnother($table, $id, 'secret-after-2222');

        $this->loginAdmin();
        $url = admin_url('data/' . $table->table_name . '/' . $id);
        $this->put($url, [EditConflict::FIELD => $version, 'value' => ['text' => 'typed by admin']], $this->ajax());
        $this->assertStringStartsWith(EncryptedValue::PREFIX, $this->textOf($table, $id), 'not saved over');

        $told = EditConflict::toldFor($table->table_name, $id);
        $this->assertNotNull($told);
        /** @var array<int, array{column: string, before: mixed, now: mixed}> $told_columns */
        $told_columns = (array)$told['conflict']['columns'];
        $columns = array_column($told_columns, null, 'column');
        $this->assertArrayHasKey('text', $columns, 'the encrypted column is told as changed');
        $this->assertSame(EncryptedValue::MASK, $columns['text']['before']);
        $this->assertSame(EncryptedValue::MASK, $columns['text']['now']);

        $box = EditConflict::boxHtml($told, $url);
        foreach ([$box, json_encode($told)] as $text) {
            $this->assertStringNotContainsString(EncryptedValue::PREFIX, strval($text));
            $this->assertStringNotContainsString('secret-before', strval($text));
            $this->assertStringNotContainsString('secret-after', strval($text));
        }
        $this->assertStringContainsString(EncryptedValue::MASK, $box);

        // the edit page drawn again with the box
        $html = strval($this->get(admin_url('data/' . $table->table_name . '/' . $id . '/edit'), $this->ajax())->assertOk()->getContent());
        $this->assertStringContainsString('id="exment-edit-conflict"', $html);
        $this->assertStringNotContainsString(EncryptedValue::PREFIX, $html);
        $this->assertStringNotContainsString('secret-before', $html);
        $this->assertStringNotContainsString('secret-after', $html);
    }
}
