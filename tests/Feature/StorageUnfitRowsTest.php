<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\StorageState;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\ValueBulkWriter;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageConversionStatus;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;
use Exceedone\Exment\Services\Storage\UnfitCells;
use Exceedone\Exment\Tests\Support\IsolatedStorageFixture;
use Exceedone\Exment\Tests\TestDefine;
use Illuminate\Support\Facades\DB;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/**
 * The rows whose values do not fit the typed columns are shown to the administrator (UnfitCells): ids, columns and
 * reasons on the page and in the CSV, never a value; a write around the validation is logged and counted.
 * ISOLATED test database only; NOT transactional (creates tables, runs DDL).
 */
class StorageUnfitRowsTest extends FeatureTestBase
{
    use IsolatedStorageFixture;

    /** 15 integer digits: decimal(22,8) holds 14 */
    private const TOO_BIG = '123456789012345.5';
    private const TOO_BIG_TOO = '987654321098765';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedStorageSetUp();
    }

    private function asAdmin(): void
    {
        app('auth')->forgetGuards();
        System::clearRequestSession();
        $this->actingAs(LoginUser::find(TestDefine::TESTDATA_USER_LOGINID_ADMIN), 'admin');
    }

    private function unfitTable(): CustomTable
    {
        return $this->newTable('hyb_unfit_' . substr(md5((string)microtime(true)), 0, 8), [
            ['amount', ColumnType::DECIMAL, []],
            ['num', ColumnType::INTEGER, []],
        ]);
    }

    /**
     * a row, and its JSON as a plugin or an SQL would write it (around the validation)
     *
     * @param array<string, mixed> $value
     */
    private function rawRow(CustomTable $table, array $value): int
    {
        $m = $table->getValueModel();
        $m->setValue(['num' => '1'])->save();
        DB::table(getDBTableName($table))->where('id', $m->id)->update(['value' => json_encode($value)]);
        return (int)$m->id;
    }

    private function toAwaitingConfirmation(CustomTable $table): void
    {
        $t = app(StorageTransitions::class);
        app(PhysicalSchemaManager::class)->provision($table);
        $t->startDualWrite($table);
        sleep(1);
        $t->startBackfill($table, $this->attestation());
        $status = app(StorageBackfill::class)->run($table, 500, 100);
        $this->assertSame(StorageRunRepository::STATUS_COMPLETED, $status['status'], (string)json_encode($status));
        $t->startVerification($table);
        $verify = app(StorageVerifier::class)->run($table, 500, 100);
        $this->assertSame(StorageRunRepository::RESULT_PASSED, $verify['result'], (string)json_encode($verify));
        $t->awaitConfirmation($table);
        sleep(1);
        System::clearCache();
    }

    /** @return array<string, mixed> */
    private function cutoverForm(CustomTable $table): array
    {
        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $form = ['confirm_l5' => '1', 'run_id' => $run->id, 'generation' => $run->generation, 'report_version' => StorageL5Report::fromRun($run)->version(), 'attest_measures' => 'isolated test database'];
        foreach (DrainAttestation::REQUIRED as $code) {
            $form['attest_' . $code] = '1';
        }
        return $form;
    }

    /** @return array<int, string> the lines of the CSV of the page */
    private function csvLines(CustomTable $table): array
    {
        $response = $this->get(admin_url("storage_conversion/{$table->id}/unfit_rows"));
        $response->assertStatus(200);
        $text = (string)$response->streamedContent();
        $this->assertStringNotContainsString('12345678901234', $text, 'no value in the CSV');
        $this->assertStringNotContainsString('98765432109876', $text, 'no value in the CSV');
        return array_values(array_filter(preg_split('/\r?\n/', $text) ?: [], function ($line) {
            return $line !== '';
        }));
    }

    /**
     * Verification of a JSON table with out-of-range values: the page lists the rows (links to the records), says
     * what the range is, and the CSV has every row - ids, columns, reasons, no value. The list is not part of the L5
     * report version, and the cutover still needs the confirmation.
     */
    public function testTheVerificationListsTheRowsAndTheCutoverStillNeedsTheConfirmation(): void
    {
        $table = $this->unfitTable();
        $fine = $this->rawRow($table, ['amount' => '12.5', 'num' => '3']);
        $big = $this->rawRow($table, ['amount' => self::TOO_BIG, 'num' => '4']);
        $bigToo = $this->rawRow($table, ['amount' => self::TOO_BIG_TOO, 'num' => '5']);
        $this->toAwaitingConfirmation($table);

        $run = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, TableStorage::fresh($table)->generation());
        $report = StorageL5Report::fromRun($run);
        $this->assertSame(2, $report->counts()['amount'][UnfitCells::OUT_OF_RANGE] ?? null, 'the L5 report counts them');

        $summary = UnfitCells::summary($table);
        $this->assertTrue($summary['complete']);
        $this->assertSame(2, $summary['out_of_range_rows']);
        $this->assertSame([$big => false, $bigToo => false], $summary['groups']['amount'][UnfitCells::OUT_OF_RANGE]['ids']);
        $this->assertArrayNotHasKey($fine, $summary['groups']['amount'][UnfitCells::OUT_OF_RANGE]['ids']);

        $this->asAdmin();
        $page = $this->get(admin_url("storage_conversion/{$table->id}"));
        $page->assertStatus(200);
        $page->assertSee(exmtrans('storage_conversion.unfit_title'));
        $page->assertSee(exmtrans('storage_conversion.check_unfit_before'));
        $page->assertSee(admin_urls('data', $table->table_name, $big), false);
        $page->assertSee(admin_urls('data', $table->table_name, $bigToo), false);
        $page->assertDontSee(admin_urls('data', $table->table_name, $fine) . '"', false);
        $page->assertSee(exmtrans('storage_conversion.unfit_range_decimal', ['integer' => '14', 'fraction' => '8']));
        $page->assertSee(exmtrans('storage_conversion.unfit_out_of_range_rows', ['count' => '2']));
        $page->assertDontSee('12345678901234');
        $page->assertDontSee('98765432109876');
        // the version on the page is that of the run: the list of rows is not part of it
        $page->assertSee($report->version());

        $lines = $this->csvLines($table);
        $this->assertSame(['id,column,reason,deleted,value', "$big,amount,out_of_range,0,", "$bigToo,amount,out_of_range,0,"], $lines);

        // the list changes nothing of the confirmation: without the box the cutover is refused
        $form = $this->cutoverForm($table);
        $without = $form;
        unset($without['confirm_l5']);
        $this->post(admin_url("storage_conversion/{$table->id}/cutover"), $without)->assertRedirect();
        System::clearCache();
        $this->assertSame(StorageState::AWAITING_CONFIRMATION, TableStorage::fresh($table)->state(), 'not confirmed: not cut over');
        $this->asAdmin();
        $this->post(admin_url("storage_conversion/{$table->id}/cutover"), $form)->assertRedirect();
        System::clearCache();
        $this->assertSame(StorageState::PHYSICAL_READ, TableStorage::fresh($table)->state(), 'confirmed: cut over');
    }

    /**
     * A table that reads the typed columns: a save and a set-based write of a value out of range are logged (table,
     * column, row id, reason; never the value), counted on the pages and listed in the CSV.
     */
    public function testAWriteOutOfRangeOnAPhysicalTableIsLoggedAndCounted(): void
    {
        $table = $this->unfitTable();
        $this->rawRow($table, ['amount' => '1.5', 'num' => '2']);
        $this->toPhysicalRead($table);
        $this->assertSame(0, UnfitCells::summary($table)['out_of_range_rows']);

        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event;
        });
        $m = $table->getValueModel();
        $m->setValue(['amount' => self::TOO_BIG, 'num' => '7'])->save();
        $saved = (int)$m->id;
        $other = $table->getValueModel();
        $other->setValue(['amount' => '2.5', 'num' => '8'])->save();
        ValueBulkWriter::setKey(getDBTableName($table), $other->id, 'amount', self::TOO_BIG_TOO);
        $bulk = (int)$other->id;

        $warnings = array_values(array_filter($logged, function (MessageLogged $event) use ($table) {
            return $event->level === 'warning' && ($event->context['table'] ?? null) === $table->table_name;
        }));
        $this->assertSame([
            ['column' => 'amount', 'id' => $saved, 'reason' => UnfitCells::OUT_OF_RANGE],
            ['column' => 'amount', 'id' => $bulk, 'reason' => UnfitCells::OUT_OF_RANGE],
        ], array_map(function (MessageLogged $event) {
            return ['column' => $event->context['column'] ?? null, 'id' => $event->context['id'] ?? null, 'reason' => $event->context['reason'] ?? null];
        }, $warnings), 'one warning per write, with the table, the column, the row id and the reason');
        foreach ($logged as $event) {
            $text = $event->message . json_encode($event->context);
            $this->assertStringNotContainsString('12345678901234', $text, 'no value in the log');
            $this->assertStringNotContainsString('98765432109876', $text, 'no value in the log');
        }
        // the value is kept and shown
        $reloaded = $table->getValueModel()->find($saved);
        $this->assertNotNull($reloaded);
        // the public value is the value the save wrote to the JSON (the save may write a decimal in the exponent
        // form, e.g. "1.2345678901235E+14"): kept as it is, not the NULL of the typed column
        $stored = json_decode((string)DB::table(getDBTableName($table))->where('id', $saved)->value('value'), true);
        $this->assertIsArray($stored);
        $this->assertNotNull($stored['amount'] ?? null);
        $public = $reloaded->value;
        $this->assertIsArray($public);
        $this->assertSame($stored['amount'], $public['amount'] ?? null);

        $summary = UnfitCells::summary($table);
        $this->assertSame(2, $summary['out_of_range_rows']);
        $this->assertSame([$saved => false, $bulk => false], $summary['groups']['amount'][UnfitCells::OUT_OF_RANGE]['ids']);
        $this->assertSame(['rows' => 2, 'complete' => true], UnfitCells::outOfRangeRowsCached($table));

        $rows = collect(app(StorageConversionStatus::class)->tables())->keyBy('id');
        $this->assertSame(2, $rows[(int)$table->id]['out_of_range']['rows'] ?? null, 'counted on the list of tables');

        $this->asAdmin();
        $page = $this->get(admin_url("storage_conversion/{$table->id}"));
        $page->assertStatus(200);
        $page->assertSee(exmtrans('storage_conversion.unfit_out_of_range_rows', ['count' => '2']));
        $page->assertSee(admin_urls('data', $table->table_name, $saved), false);
        $page->assertDontSee('12345678901234');
        $this->assertSame(['id,column,reason,deleted,value', "$saved,amount,out_of_range,0,", "$bulk,amount,out_of_range,0,"], $this->csvLines($table));
    }

    /**
     * The rows counted are those with a value its typed column does not hold (UnfitCells::NOT_HELD), as the list
     * below the count: a number out of range, a date that is none and a date before the year 1000 are three rows.
     * The warning of the log stays that of the out-of-range value.
     */
    public function testEveryValueTheColumnDoesNotHoldIsCounted(): void
    {
        $table = $this->newTable('hyb_unfit_' . substr(md5((string)microtime(true)), 0, 8), [
            ['amount', ColumnType::DECIMAL, []],
            ['due', ColumnType::DATE, []],
        ]);
        $first = $table->getValueModel();
        $first->setValue(['amount' => '1.5', 'due' => '2026-11-25'])->save();
        $this->toPhysicalRead($table);

        $ids = [];
        foreach (['big', 'no_date', 'old_date'] as $name) {
            $m = $table->getValueModel();
            $m->setValue(['amount' => '2.5', 'due' => '2026-11-26'])->save();
            $ids[$name] = (int)$m->id;
        }
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event;
        });
        $db = getDBTableName($table);
        ValueBulkWriter::setKey($db, $ids['big'], 'amount', self::TOO_BIG);
        ValueBulkWriter::setKey($db, $ids['no_date'], 'due', '2026-13-45');
        ValueBulkWriter::setKey($db, $ids['old_date'], 'due', '0099-01-01');

        $summary = UnfitCells::summary($table);
        $this->assertTrue($summary['complete']);
        $this->assertSame(3, $summary['out_of_range_rows'], 'the three rows are counted');
        $this->assertSame([$ids['big'] => false], $summary['groups']['amount'][UnfitCells::OUT_OF_RANGE]['ids'] ?? null);
        $this->assertSame([$ids['no_date'] => false, $ids['old_date'] => false], $summary['groups']['due']['invalid']['ids'] ?? null, 'a date before the year 1000 is told as not of the type');
        $this->assertSame(['rows' => 3, 'complete' => true], UnfitCells::outOfRangeRowsCached($table), 'the same count on the list of tables');

        $warnings = array_values(array_filter($logged, function (MessageLogged $event) use ($table) {
            return $event->level === 'warning' && ($event->context['table'] ?? null) === $table->table_name;
        }));
        $this->assertSame([['column' => 'amount', 'id' => $ids['big']]], array_map(function (MessageLogged $event) {
            return ['column' => $event->context['column'] ?? null, 'id' => $event->context['id'] ?? null];
        }, $warnings), 'the log warns of the out-of-range value only');
    }
}
