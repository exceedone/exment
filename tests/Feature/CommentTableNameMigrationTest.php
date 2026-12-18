<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * The name of the comment table of the system template ("Cocument" before) is put right on a site
 * that has it stored, and a name the administrators changed is kept.
 */
class CommentTableNameMigrationTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    protected function migrate(): void
    {
        $migration = require base_path('vendor/exceedone/exment/database/migrations/2027_04_05_000001_fix_comment_table_view_name.php');
        $migration->up();
    }

    public function testTheNameOfTheTemplateIsPutRight(): void
    {
        $tableId = DB::table('custom_tables')->where('table_name', 'comment')->value('id');
        $this->assertNotNull($tableId);
        DB::table('custom_tables')->where('id', $tableId)->update(['table_view_name' => 'Cocument']);
        DB::table('custom_columns')->where('custom_table_id', $tableId)->where('column_name', 'comment_detail')->update(['column_view_name' => 'Cocument detail']);

        $this->migrate();

        $this->assertSame('Comment', DB::table('custom_tables')->where('id', $tableId)->value('table_view_name'));
        $this->assertSame('Comment detail', DB::table('custom_columns')->where('custom_table_id', $tableId)->where('column_name', 'comment_detail')->value('column_view_name'));
    }

    public function testANameChangedByTheAdministratorsIsKept(): void
    {
        $tableId = DB::table('custom_tables')->where('table_name', 'comment')->value('id');
        DB::table('custom_tables')->where('id', $tableId)->update(['table_view_name' => 'Notes']);

        $this->migrate();

        $this->assertSame('Notes', DB::table('custom_tables')->where('id', $tableId)->value('table_view_name'));
    }
}
