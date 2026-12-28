<?php

namespace Exceedone\Exment\Tests\Feature;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Encryption\EncryptedValue;
use Exceedone\Exment\Tests\Support\TablesOfEveryStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An encrypted column is encrypted in the JSON and in its typed column whatever saves the row, a save without events too, on
 * the three kinds of tables (ISS00148). ISOLATED test database only (makes tables).
 */
class StorageEncryptedEveryWriteTest extends FeatureTestBase
{
    use TablesOfEveryStorage;

    /** @var array<int, CustomTable> */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTablesOfEveryStorage();
        config(['exment.data_encryption_keys' => 'k1:' . base64_encode(str_repeat('a', 32))]);
        DataKeys::reset();
    }

    protected function tearDown(): void
    {
        // the tables stay (made with DDL): no value of the key of this test in them, another test looks for the keys in use
        foreach ($this->made as $table) {
            DB::table(getDBTableName($table))->delete();
            DB::table('revisions')->where('revisionable_type', $table->table_name)->delete();
        }
        EncryptedColumns::$formPost = null;
        config(['exment.data_encryption_keys' => '']);
        DataKeys::reset();
        parent::tearDown();
    }

    private function row(string $kind): CustomTable
    {
        $table = $this->makeTable($kind, 'hyb_ew_', [
            ['code', ColumnType::TEXT, ['index_enabled' => '1']],
            ['secret', ColumnType::TEXT, ['encrypted' => '1']],
            ['mail', ColumnType::EMAIL, ['encrypted' => '1']],
            ['amount', ColumnType::DECIMAL, ['decimal_digit' => '5']],
        ]);
        $this->made[] = $table;
        $this->newRow($table)->save();
        return $table;
    }

    private function newRow(CustomTable $table): CustomValue
    {
        $model = $table->getValueModel();
        $this->assertInstanceOf(CustomValue::class, $model);
        $model->setValue(['code' => 'A', 'secret' => 'SECRET-1', 'mail' => 'SECRET@example.com', 'amount' => '1.5']);
        return $model;
    }

    private function find(CustomTable $table): CustomValue
    {
        $found = $this->fresh($table->table_name)->getValueModel(1);
        $this->assertInstanceOf(CustomValue::class, $found);
        return $found;
    }

    /** @return array<int, string> the encrypted texts of the row; no plain one is anywhere in it */
    private function ciphers(CustomTable $table, int $id = 1): array
    {
        $row = (array)DB::table(getDBTableName($table))->where('id', $id)->first();
        $found = [];
        foreach ($row as $column) {
            $json = is_string($column) ? json_decode($column, true) : null;
            foreach (is_array($json) ? $json : [$column] as $value) {
                $this->assertStringNotContainsString('SECRET', is_scalar($value) ? strval($value) : '', 'plain text in the database');
                if (EncryptedValue::isEncrypted($value)) {
                    $found[] = strval($value);
                }
            }
        }
        sort($found);
        return array_values(array_unique($found));
    }

    #[DataProvider('kinds')]
    public function testASaveWithoutEventsKeepsTheEncryption(string $kind): void
    {
        $table = $this->row($kind);
        $before = $this->ciphers($table);
        $this->assertCount(2, $before);

        $writes = [
            'nothing changed' => fn (CustomValue $m) => $m->saveQuietly(),
            'the same values set' => function (CustomValue $m) {
                $m->setAttribute('value', $m->value);
                $m->saveQuietly();
            },
            'another column' => fn (CustomValue $m) => $m->setValue('code', 'B')->saveQuietly(),
            'without events' => fn (CustomValue $m) => $m::withoutEvents(fn () => $m->setValue('code', 'C')->save()),
            'twice' => function (CustomValue $m) {
                $m->setValue('code', 'D')->saveQuietly();
                $m->setValue('code', 'E')->saveQuietly();
            },
            'quietly, then with events' => function (CustomValue $m) {
                $m->setValue('code', 'F')->saveQuietly();
                $m->setValue('code', 'G')->save();
            },
        ];
        foreach ($writes as $what => $write) {
            $model = $this->find($table);
            $write($model);
            $this->assertSame($before, $this->ciphers($table), "$kind: $what");
            $this->assertSame(['SECRET-1', 'SECRET@example.com'], [$model->getValue('secret'), $model->getValue('mail')], "$kind: $what");
            $this->assertSame('SECRET-1', $this->find($table)->getValue('secret'), "$kind: $what");
        }

        // a new value, and a new row
        $model = $this->find($table);
        $model->setValue('secret', 'SECRET-2')->saveQuietly();
        $this->assertCount(2, $after = $this->ciphers($table));
        $this->assertCount(1, array_intersect($after, $before));
        $this->assertSame('SECRET-2', $this->find($table)->getValue('secret'));
        $new = $this->newRow($this->fresh($table->table_name));
        $new->saveQuietly();
        $this->assertCount(2, $this->ciphers($table, intval($new->id)));
    }

    /** the form left empty, the API and a program on a row in plain text or encrypted: kept, or emptied on purpose */
    #[DataProvider('kinds')]
    public function testAnEmptyFieldOfTheFormKeepsTheValue(string $kind): void
    {
        $table = $this->row($kind);
        $sent = [
            'the form, another field changed' => [true, ['code' => 'B', 'secret' => null, 'mail' => null], 'SECRET-1'],
            'the form, nothing changed' => [true, ['code' => 'A', 'secret' => null, 'mail' => ''], 'SECRET-1'],
            'the form, its masked value' => [true, ['code' => 'B', 'secret' => '****', 'mail' => null], 'SECRET-1'],
            'the form, a new value' => [true, ['code' => 'B', 'secret' => 'SECRET-2', 'mail' => null], 'SECRET-2'],
            'a program, another column' => [false, ['code' => 'B'], 'SECRET-1'],
            'a program, its masked value' => [false, ['code' => 'B', 'secret' => '****'], 'SECRET-1'],
            'a program, emptied' => [false, ['code' => 'B', 'secret' => null], ''],
        ];
        foreach ([true, false] as $plain) {
            foreach ($sent as $what => [$form, $values, $secret]) {
                $what = "$kind, " . ($plain ? 'plain' : 'encrypted') . " row: $what";
                $this->find($table)->setValue(['code' => 'A', 'secret' => 'SECRET-1', 'mail' => 'SECRET@example.com'])->saveQuietly();
                if ($plain) {
                    $this->makePlain($table);
                }
                EncryptedColumns::$formPost = $form;
                if ($form) {
                    $this->put(admin_urls('data', $table->table_name, 1), ['value' => $values])->assertRedirect()->assertSessionHasNoErrors();
                } else {
                    $this->find($table)->setValue($values)->save();
                }
                EncryptedColumns::$formPost = null;
                // (a save that changes nothing may write nothing: the row stays as it is, for the command)
                if (!str_contains($what, 'nothing changed')) {
                    $this->assertCount($secret === '' ? 1 : 2, $this->ciphers($table), $what);
                }
                $found = $this->find($table);
                $this->assertSame([$values['code'], $secret, 'SECRET@example.com'], [$found->getValue('code'), strval($found->getValue('secret')), $found->getValue('mail')], $what);
            }
        }
    }

    /** a row that is not converted yet: found by the command, converted by it, the history too */
    #[DataProvider('kinds')]
    public function testTheCommandFindsAndEncryptsARowInPlainText(string $kind): void
    {
        $table = $this->row($kind);
        $this->makePlain($table);
        $run = function (array $options) use ($table): PendingCommand {
            $command = $this->artisan('exment:encrypt-column', ['table' => $table->table_name] + $options);
            $this->assertInstanceOf(PendingCommand::class, $command);
            return $command;
        };

        $this->assertSame('SECRET-1', $this->find($table)->getValue('secret'));
        $run(['--check' => true])->expectsOutput("{$table->table_name}.secret: 1 rows, 0 in the history")->expectsOutput('Not encrypted: 2')->assertExitCode(0);
        $run([])->expectsOutput('Encrypted: 2')->assertExitCode(0);
        $this->assertCount(2, $this->ciphers($table));
        $this->assertSame(['SECRET-1', 'SECRET@example.com', 'A'], [$this->find($table)->getValue('secret'), $this->find($table)->getValue('mail'), $this->find($table)->getValue('code')]);
        $run(['--check' => true])->expectsOutput('Not encrypted: 0')->assertExitCode(0);

        // or by the next save that changes something: no plain text in the history either
        $this->makePlain($table);
        $last = intval(DB::table('revisions')->max('id'));
        $this->find($table)->setValue('code', 'Z')->save();
        $this->assertCount(2, $this->ciphers($table));
        $revisions = DB::table('revisions')->where('id', '>', $last)->where('revisionable_type', $table->table_name)->get(['old_value', 'new_value']);
        $this->assertCount(1, $revisions);
        $this->assertStringNotContainsString('SECRET', strval(json_encode($revisions)));
    }

    /** a row that is not converted yet, in the JSON and in the typed columns */
    private function makePlain(CustomTable $table): void
    {
        $options = [];
        foreach (['secret', 'mail'] as $name) {
            $id = $this->column($table, $name)->id;
            $options[$id] = DB::table('custom_columns')->where('id', $id)->value('options');
            DB::table('custom_columns')->where('id', $id)->update(['options->encrypted' => '0']);
        }
        $this->fresh($table->table_name);
        $model = $this->find($table);
        $model->setValue(['secret' => 'SECRET-1', 'mail' => 'SECRET@example.com', 'code' => 'A'])->saveQuietly();
        foreach ($options as $id => $json) {
            DB::table('custom_columns')->where('id', $id)->update(['options' => $json]);
        }
        $this->fresh($table->table_name);
        $this->assertStringContainsString('SECRET-1', strval(json_encode((array)DB::table(getDBTableName($table))->where('id', 1)->first())));
    }
}
