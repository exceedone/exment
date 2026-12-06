<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\SchemaUpdates;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

/**
 * The updates of tables and columns from a template (SchemaUpdates, ISS03036): what an update
 * would add, kept for its owner (a pack, a plugin) apart from the others, and undone only where no
 * data is. Tables are made: no transaction, the test takes them away and puts the features back.
 */
class SchemaUpdatesTest extends FeatureTestBase
{
    protected const TABLE = 'schema_updates_test';
    protected const NEW_TABLE = 'schema_updates_new';
    protected const OWNER = 'plugin:SchemaUpdatesTest';

    /** @var mixed the features of the site before the test */
    protected $features;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->features = System::features();
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        System::features($this->features);
        System::clearCache();
        System::clearRequestSession();
        Features::reset();
        parent::tearDown();
    }

    protected function dropTables(): void
    {
        CustomTable::query()->whereIn('table_name', [static::TABLE, static::NEW_TABLE])->get()->each(fn ($table) => $table->delete());
        System::clearCache();
    }

    /**
     * The template: version 1 has the table with "name"; version 2 adds "note" and "level", and a
     * new table.
     *
     * @return array<string, mixed>
     */
    protected function template(int $version): array
    {
        $columns = [['column_name' => 'name', 'column_view_name' => 'Name', 'column_type' => 'text', 'options' => ['index_enabled' => '0']]];
        $tables = [];
        if ($version >= 2) {
            $columns[] = ['column_name' => 'note', 'column_view_name' => 'Note', 'column_type' => 'textarea', 'options' => []];
            $columns[] = ['column_name' => 'level', 'column_view_name' => 'Level', 'column_type' => 'integer', 'options' => []];
            $tables[] = ['table_name' => static::NEW_TABLE, 'table_view_name' => 'New one', 'options' => [], 'custom_columns' => [
                ['column_name' => 'title', 'column_view_name' => 'Title', 'column_type' => 'text', 'options' => []],
            ]];
        }
        array_unshift($tables, ['table_name' => static::TABLE, 'table_view_name' => 'Schema test', 'options' => [], 'custom_columns' => $columns]);
        return ['custom_tables' => $tables];
    }

    /** @param array<string, mixed> $json */
    protected function import(array $json): void
    {
        app(TemplateImporter::class)->import($json, false, true);
        System::clearCache();
    }

    public function testWhatAnUpdateWouldAddAndWhatItMade(): void
    {
        $this->import($this->template(1));
        $before = SchemaUpdates::pending($this->template(2));
        $this->assertSame([static::NEW_TABLE => 'New one'], $before['tables']);
        $this->assertSame([static::TABLE => ['note' => 'Note', 'level' => 'Level']], $before['columns']);
        $this->assertSame([], SchemaUpdates::pending($this->template(1))['columns'], 'nothing more in version 1');

        $this->import($this->template(2));
        $after = SchemaUpdates::pending($this->template(2));
        $this->assertSame(['tables' => [], 'columns' => []], $after);
        $this->assertSame(['tables' => [static::NEW_TABLE], 'columns' => [static::TABLE . '.note', static::TABLE . '.level']], SchemaUpdates::made($before, $after));
    }

    public function testTheUndoRemovesOnlyWhatHoldsNoData(): void
    {
        $this->import($this->template(1));
        $before = SchemaUpdates::pending($this->template(2));
        $this->import($this->template(2));
        SchemaUpdates::record(static::OWNER, ['from' => '1', 'to' => '2'] + SchemaUpdates::made($before, SchemaUpdates::pending($this->template(2))));
        $this->assertSame('2', SchemaUpdates::last(static::OWNER)['to']);
        $this->assertNull(SchemaUpdates::last('sales_pack_of_nobody'), 'kept for its owner only');

        // a value in "level": it stays; "note" and the new table (no rows) go
        $table = CustomTable::getEloquent(static::TABLE);
        $row = $table->getValueModel();
        $row->setValue(['name' => 'x', 'level' => 3]);
        $row->save();

        $undone = SchemaUpdates::undoLast(static::OWNER);
        System::clearCache();
        $this->assertEqualsCanonicalizing([static::TABLE . '.note', static::NEW_TABLE], $undone['removed']);
        $this->assertSame([static::TABLE . '.level'], $undone['kept']);
        $this->assertSame('1', $undone['update']['from']);
        $table = CustomTable::getEloquent(static::TABLE);
        $this->assertNull(CustomColumn::getEloquent('note', $table));
        $this->assertInstanceOf(CustomColumn::class, CustomColumn::getEloquent('level', $table));
        $this->assertNull(CustomTable::getEloquent(static::NEW_TABLE));
        $this->assertNull(SchemaUpdates::last(static::OWNER), 'the update is off the list');

        // what was removed is declined for the owner
        $declined = SchemaUpdates::declined(static::OWNER);
        $this->assertTrue(SchemaUpdates::isDeclined($declined, static::TABLE, 'note'));
        $this->assertTrue(SchemaUpdates::isDeclined($declined, static::NEW_TABLE, 'title'), 'a declined table declines its columns');
        $this->assertFalse(SchemaUpdates::isDeclined($declined, static::TABLE, 'level'));
        $this->assertSame([], SchemaUpdates::declined('sales_pack'));
        $this->assertSame([], SchemaUpdates::undoLast(static::OWNER)['removed'], 'nothing more to undo');
    }

    public function testNothingMadeIsNotKept(): void
    {
        SchemaUpdates::record(static::OWNER, ['from' => '1', 'to' => '2']);
        $this->assertNull(SchemaUpdates::last(static::OWNER));
        $this->assertSame('plugin:ExmentPM', SchemaUpdates::pluginOwner('ExmentPM'));
    }
}
