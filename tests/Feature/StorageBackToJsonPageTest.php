<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Jobs\StorageConversionJob;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\StorageJobProgress;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnavailableConversion;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * A table with typed columns only is taken back to JSON by the buttons of its conversion page alone, without a command on the
 * server: the JSON copy is written back, then the steps that were there. Every value stays.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageBackToJsonPageTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->initAllTest();
        $this->setUpTablesOfEveryStorage();
    }

    /** @return array{0: CustomTable, 1: array<int, mixed>} the table and its values */
    private function table(): array
    {
        $table = $this->makeTable('only', 'hyb_back_', [['title', ColumnType::TEXT, ['index_enabled' => '1']], ['state', ColumnType::SELECT, ['select_item' => "a\nb", 'index_enabled' => '1']], ['days', ColumnType::INTEGER, []]]);
        foreach ([1, 2, 3] as $i) {
            $table->getValueModel()->setValue(['title' => "title $i", 'state' => 'a', 'days' => strval($i)])->save();
        }
        return [$table, $this->values($table)];
    }

    /** @return array<int, mixed> */
    private function values(CustomTable $table): array
    {
        return $this->fresh($table->table_name)->getValueModel()->query()->orderBy('id')->get()->map(function ($row) {
            $value = (array)$row->value;
            ksort($value);
            return $value;
        })->all();
    }

    private function state(CustomTable $table): string
    {
        return strval(TableStorage::fresh($table)->state());
    }

    /** @param array<string, string> $more */
    private function press(CustomTable $table, string $step, array $more = [], bool $attested = true): string
    {
        $form = ['confirm_table_name' => $table->table_name] + $more;
        foreach ($attested ? DrainAttestation::REQUIRED : [] as $code) {
            $form["attest_$code"] = '1';
        }
        $this->fresh($table->table_name);
        session()->forget('toastr');
        $this->post(admin_url("storage_conversion/{$table->id}/$step"), $form + ($attested ? ['attest_measures' => 'nobody works'] : []))->assertRedirect();
        $said = session('toastr');
        return implode(' ', $said ? (array)$said->get('message') : []);
    }

    private function page(CustomTable $table): string
    {
        $this->fresh($table->table_name);
        return strval($this->get(admin_url("storage_conversion/{$table->id}"))->assertOk()->getContent());
    }

    public function testTheButtonsTakeATableBackToJson(): void
    {
        [$table, $values] = $this->table();
        $page = $this->page($table);
        $this->assertStringContainsString("/{$table->id}/rehydrate\"", $page);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.action_rehydrate')), $page);
        $this->assertStringContainsString(e(exmtrans('storage_conversion.preflight_physical')), $page);
        $this->assertStringNotContainsString(e(exmtrans('storage_conversion.preflight_blocked')), $page);

        // what is asked before (nothing else writes) is asked here too
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.attest_incomplete')), $this->press($table, 'rehydrate', [], false));
        $this->assertSame(StorageState::CLEANED, $this->state($table));

        $this->press($table, 'rehydrate');
        $this->assertSame(StorageState::PHYSICAL_READ, $this->state($table));
        $this->assertSame($values, $this->values($table));
        $this->assertStringNotContainsString("/{$table->id}/rehydrate\"", $this->page($table));

        // what was written back is verified already: the next step does not ask to accept the JSON unseen
        foreach (['rollback' => StorageState::DUALWRITE, 'cancel' => StorageState::PROVISIONED, 'cleanup' => StorageState::PROVISIONED, 'deprovision' => StorageState::JSON] as $step => $state) {
            $said = $this->press($table, $step);
            $this->assertSame($state, $this->state($table), "$step: $said");
            $this->assertSame($values, $this->values($table), $step);
        }
        $this->assertStringNotContainsString("/{$table->id}/rehydrate\"", $this->page($table));
        $this->fresh($table->table_name)->getValueModel()->setValue(['title' => 'new', 'state' => 'b'])->save();
        $this->assertCount(4, $this->values($table));
    }

    /** A plugin wrote another value into the JSON with its own SQL: the button says which record and what to do, and changes nothing */
    public function testTheButtonSaysWhichRecordHasAnotherValue(): void
    {
        [$table] = $this->table();
        $db = getDBTableName($table);
        $id = intval(\DB::table($db)->min('id'));
        \DB::statement("update `$db` set `value` = JSON_SET(coalesce(`value`, '{}'), '\$.\"title\"', 'another') where `id` = ?", [$id]);
        $rows = fn () => \DB::table($db)->orderBy('id')->get()->map(fn ($row) => (array)$row)->all();
        $before = $rows();
        $said = $this->press($table, 'rehydrate');
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.message_json_written_around', ['rows' => "$id (title)",
            'command' => "php artisan exment:storage-clean {$table->table_name} --repair --take=typed --rows=$id --dry-run"])), $said);
        // on the page too, the command alone in its line, to copy it
        $this->assertStringContainsString("user-select: all;\">php artisan exment:storage-clean {$table->table_name} --repair --take=typed --rows=$id --dry-run</code>", $this->page($table));
        $this->assertStringNotContainsString('sc-refused', $this->page($table));
        $this->assertSame(StorageState::CLEANED, $this->state($table));
        $this->assertSame($before, $rows());
    }

    /** The physical columns are turned off: the way back is still there, and the JSON has to be accepted (no verification runs) */
    public function testTheWayBackWithoutTheFeature(): void
    {
        [$table, $values] = $this->table();
        $this->app->instance(ConversionAvailability::class, new UnavailableConversion());
        $this->press($table, 'rehydrate');
        $this->assertSame(StorageState::PHYSICAL_READ, $this->state($table));
        $this->press($table, 'rollback');
        $this->assertSame(StorageState::PHYSICAL_READ, $this->state($table), 'not verified, not accepted');
        $this->press($table, 'rollback', ['accept_json_as_source' => '1']);
        $this->assertSame(StorageState::DUALWRITE, $this->state($table));
        $this->assertSame($values, $this->values($table));
    }

    /** With a queue worker: a job of its own, once */
    public function testTheStepWaitsInTheQueueOnce(): void
    {
        [$table, $values] = $this->table();
        config(['queue.default' => 'database']);
        Queue::fake();
        $this->press($table, 'rehydrate');
        Queue::assertPushed(StorageConversionJob::class, fn ($job) => $job->operation === StorageConversionJob::OP_REHYDRATE);
        $this->assertSame(StorageState::REHYDRATING, $this->state($table));
        $this->assertSame($values, $this->values($table));
        $this->assertStringContainsString(strval(exmtrans('storage_conversion.job_already_queued')), $this->press($table, 'rehydrate'));
        Queue::assertPushed(StorageConversionJob::class, 1);
    }

    /** The job is gone in the middle: the values are there, the page offers to go on, and it does */
    public function testARunThatStoppedGoesOn(): void
    {
        [$table, $values] = $this->table();
        app(StorageTransitions::class)->startRehydrate($table);
        $this->assertNull(StorageJobProgress::status(intval($table->id)));
        $this->assertSame($values, $this->values($table));
        $this->assertStringContainsString(e(exmtrans('storage_conversion.action_rehydrate_again')), $this->page($table));
        $this->press($table, 'rehydrate', [], false);
        $this->assertSame(StorageState::PHYSICAL_READ, $this->state($table));
        $this->assertSame($values, $this->values($table));
    }

    /** Many records and no queue worker: said with the command, and nothing changes */
    public function testATableTooLargeForOneRequest(): void
    {
        [$table] = $this->table();
        $db = getDBTableName($table);
        for ($i = 0; $i < 10; $i++) {
            DB::table($db)->insert(array_map(fn ($n) => ['suuid' => "bk{$i}_$n", 'value' => '{}', 'created_at' => now(), 'updated_at' => now()], range(1, 1000)));
        }
        $this->assertStringContainsString("exment:storage-clean {$table->table_name} --rehydrate", $this->press($table, 'rehydrate'));
        $this->assertSame(StorageState::CLEANED, $this->state($table));
    }
}
