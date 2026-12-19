<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Tests\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * The English choice "3" of the priority of the notices is "normal" (it was "usually"): in the
 * system template, and by the migration on a site installed before, while the choices are still
 * as the install gave them. Choices the site changed are kept.
 */
class InformationPriorityNormalTest extends FeatureTestBase
{
    use DatabaseTransactions;

    protected const OLD = "1,very low\n2,low\n3,usually\n4,high\n5,very high";

    protected const NEW = "1,very low\n2,low\n3,normal\n4,high\n5,very high";

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
    }

    public function testTheSystemTemplate(): void
    {
        $json = json_decode(strval(file_get_contents(dirname(__DIR__, 2) . '/system_template/config.json')), true);
        $found = null;
        foreach ($json['custom_tables'] as $table) {
            if (($table['table_name'] ?? null) !== 'information') {
                continue;
            }
            foreach ($table['custom_columns'] ?? [] as $column) {
                if (($column['column_name'] ?? null) === 'priority') {
                    $found = $column['options']['select_item_valtext'] ?? null;
                }
            }
        }
        $this->assertSame(static::NEW, $found);
    }

    public function testTheMigration(): void
    {
        $column = $this->priorityColumn();
        $options = $this->columnOptions(intval($column->id));

        // installed in Japanese: the English choices in select_item_valtext_locale_en
        $options['select_item_valtext_locale_en'] = static::OLD;
        $this->write(intval($column->id), $options);
        $this->runMigration();
        $this->assertSame(static::NEW, $this->columnOptions(intval($column->id))['select_item_valtext_locale_en'] ?? null);

        // installed in English (Windows line ends): the choices themselves
        $options['select_item_valtext'] = str_replace("\n", "\r\n", static::OLD);
        $this->write(intval($column->id), $options);
        $this->runMigration();
        $this->assertSame(str_replace("\n", "\r\n", static::NEW), $this->columnOptions(intval($column->id))['select_item_valtext'] ?? null);

        // changed by the site: kept
        $mine = "1,very low\n2,low\n3,usually\n4,high\n5,very high\n6,urgent";
        $options['select_item_valtext'] = $mine;
        $options['select_item_valtext_locale_en'] = $mine;
        $this->write(intval($column->id), $options);
        $this->runMigration();
        $after = $this->columnOptions(intval($column->id));
        $this->assertSame($mine, $after['select_item_valtext'] ?? null);
        $this->assertSame($mine, $after['select_item_valtext_locale_en'] ?? null);
    }

    /**
     * @return \stdClass
     */
    protected function priorityColumn()
    {
        $table = CustomTable::getEloquent('information');
        $this->assertNotNull($table);
        $column = DB::table('custom_columns')->where('custom_table_id', $table->id)->where('column_name', 'priority')->first();
        $this->assertNotNull($column);
        return $column;
    }

    /**
     * @return array<string, mixed>
     */
    protected function columnOptions(int $id): array
    {
        $options = json_decode(strval(DB::table('custom_columns')->where('id', $id)->value('options')), true);
        return is_array($options) ? $options : [];
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function write(int $id, array $options): void
    {
        DB::table('custom_columns')->where('id', $id)->update(['options' => json_encode($options, JSON_UNESCAPED_UNICODE)]);
    }

    /** @var mixed */
    protected $migration = null;

    protected function runMigration(): void
    {
        if ($this->migration === null) {
            $this->migration = require dirname(__DIR__, 2) . '/database/migrations/2027_04_04_000001_information_priority_normal_en.php';
        }
        $this->migration->up();
    }
}
