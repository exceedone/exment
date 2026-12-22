<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\FileType;
use Exceedone\Exment\Enums\StorageMode;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\EditConflict;
use Exceedone\Exment\Services\Storage\NewTableStorage;
use Exceedone\Exment\Services\Storage\StorageDefaults;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use ExmentAdminCore\Admin\Form\Field;
use Illuminate\Support\Facades\Storage;

/**
 * The files of a record deleted with their buttons on the edit page, and then the page saved
 * (EditConflict::ofFileDelete), on tables that keep the JSON copy (PHYSICAL_READ) and that keep the
 * values in typed columns only (CLEANED). JSON tables: EditConflictFileDeleteTest.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageFileDeleteVersionTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
        if (!StorageDefaults::driverSupported()) {
            $this->markTestSkipped('MySQL / MariaDB only');
        }
        config(['queue.default' => 'sync', 'exment.storage_new_table_mode' => 'column']);
    }

    private function fresh(string $name): CustomTable
    {
        System::clearCache();
        System::clearRequestSession();
        $table = CustomTable::getEloquent($name);
        $this->assertInstanceOf(CustomTable::class, $table);
        return $table;
    }

    private function table(string $state): CustomTable
    {
        config(['exment.storage_physical_only' => $state === StorageState::CLEANED]);
        $name = 'hyb_filedel_' . substr(md5(uniqid('', true)), 0, 6);
        CustomTable::create(['table_name' => $name, 'table_view_name' => $name, 'options' => []]);
        $table = $this->fresh($name);
        /** @var class-string<\Illuminate\Database\Eloquent\Model> $modelClass */
        $modelClass = ltrim(strval(getModelName($table, true)), '\\');
        \Illuminate\Database\Eloquent\Relations\Relation::morphMap([$name => $modelClass]);
        $table->createTable();
        $this->assertNull(NewTableStorage::apply($this->fresh($name), StorageMode::PHYSICAL, 1));
        foreach (['title' => [ColumnType::TEXT, []], 'image' => [ColumnType::IMAGE, []], 'files' => [ColumnType::FILE, ['multiple_enabled' => '1']]] as $column => [$type, $options]) {
            CustomColumn::create([
                'custom_table_id' => $this->fresh($name)->id, 'column_name' => $column, 'column_view_name' => $column,
                'column_type' => $type, 'options' => $options,
            ]);
        }
        $table = $this->fresh($name);
        $this->assertSame($state, TableStorage::fresh($table)->state());
        return $table;
    }

    private function row(CustomTable $table, int $id): CustomValue
    {
        System::clearRequestSession();
        $row = $table->getValueModel()->query()->find($id);
        $this->assertInstanceOf(CustomValue::class, $row);
        return $row;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function states(): array
    {
        return ['with the copy' => [StorageState::PHYSICAL_READ], 'columns only' => [StorageState::CLEANED]];
    }

    /**
     * @dataProvider states
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('states')]
    public function testThePageIsSavedAfterItsFilesAreDeleted(string $state): void
    {
        System::data_optimistic_lock(true);
        $table = $this->table($state);
        $record = $table->getValueModel();
        $record->setValue('title', 'before')->save();
        $id = intval($record->id);
        $files = [];
        foreach (['image' => 'a.png', 'files' => 'b.txt'] as $name => $filename) {
            $column = CustomColumn::getEloquent($name, $table);
            $this->assertInstanceOf(CustomColumn::class, $column);
            $files[$name] = ExmentFile::storeAs(FileType::CUSTOM_VALUE_COLUMN, 'body', $table->table_name, $filename);
            $files[$name]->saveCustomValueAndColumn($id, $column, $table, $name !== 'files');
            $record->setValue($name, $name === 'files' ? [$files[$name]->path] : $files[$name]->path);
        }
        $record->save();

        $url = admin_url("data/{$table->table_name}/$id");
        System::clearRequestSession();
        $html = strval($this->get("$url/edit")->assertOk()->getContent());
        $this->assertSame(1, preg_match('#name="' . EditConflict::FIELD . '" value="([0-9a-f]{40})"#', $html, $match));
        $version = strval($match[1] ?? '');

        foreach ($files as $name => $file) {
            System::clearRequestSession();
            $response = $this->withHeaders([EditConflict::HEADER => $version, EditConflict::CHILDREN_HEADER => 'tables:'])
                ->put("$url/filedelete", [Field::FILE_DELETE_FLAG => $name, 'key' => $file->uuid])->assertOk();
            $this->assertNotSame($version, $response->json('updateValue.' . EditConflict::FIELD));
            $version = strval($response->json('updateValue.' . EditConflict::FIELD));
        }
        System::clearRequestSession();
        $this->put($url, [EditConflict::FIELD => $version, EditConflict::CHILDREN_FIELD => 'tables:', 'value' => ['title' => 'after']])->assertStatus(302);
        $this->assertSame(['title' => 'after'], array_filter((array)$this->row($table, $id)->value));

        // another person saves: the page is stopped
        $this->row($table, $id)->setValue('title', 'by another')->save();
        System::clearRequestSession();
        $this->put($url, [EditConflict::FIELD => $version, EditConflict::CHILDREN_FIELD => 'tables:', 'value' => ['title' => 'typed']])->assertStatus(302);
        $this->assertSame('by another', $this->row($table, $id)->value['title'] ?? null);
        Storage::disk(config('admin.upload.disk'))->delete(array_map(fn ($file) => strval($file->path), $files));
    }
}
