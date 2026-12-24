<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Tests\Support\DirectValueWriteScanner;
use PHPUnit\Framework\TestCase;

/**
 * 8.0 keeps the values of a table in typed columns: a write to the rows of a custom value table that does not go
 * through CustomValue::save() (DB::table(getDBTableName(...))->update/insert, JSON_SET, a raw "update ... set", a mass
 * update of Eloquent) changes the JSON and not the typed columns. Every such write in src/ must be in
 * tests/fixtures/direct-value-writes.allowlist.json with the reason it is safe (most go through StorageBulkWrite);
 * a new one fails here. The official plugins too, when EXMENT_TEST_PLUGINS_SRC names a checkout of
 * exceedone/exment-plugins (not set on CI: the core only).
 * Reads the files only: no application, no database.
 */
class DirectValueWriteScanTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function allowlist(): array
    {
        $json = json_decode((string)file_get_contents(__DIR__ . '/../fixtures/direct-value-writes.allowlist.json'), true);
        $this->assertIsArray($json, 'the allowlist is JSON');
        return $json;
    }

    /**
     * The findings against the entries of the allowlist: what is new (or more than listed), and what is listed but not
     * found any more (the list is kept exact, so that a removed write does not leave room for a new one).
     *
     * @param array<int, array{file: string, function: string, kind: string, statement: string}> $findings
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, string>
     */
    private function compare(array $findings, array $entries): array
    {
        $found = [];
        $examples = [];
        foreach ($findings as $finding) {
            $key = $finding['file'] . ' | ' . $finding['function'] . ' | ' . $finding['kind'];
            $found[$key] = ($found[$key] ?? 0) + 1;
            $examples[$key][] = $finding['statement'];
        }
        $listed = [];
        $problems = [];
        foreach ($entries as $entry) {
            $key = strval($entry['file'] ?? '') . ' | ' . strval($entry['function'] ?? '') . ' | ' . strval($entry['kind'] ?? '');
            if (trim(strval($entry['reason'] ?? '')) === '') {
                $problems[] = "no reason: $key";
            }
            $listed[$key] = ($listed[$key] ?? 0) + intval($entry['count'] ?? 1);
        }
        foreach ($found as $key => $count) {
            $known = $listed[$key] ?? 0;
            if ($count > $known) {
                $problems[] = "NEW ($count found, $known listed): $key\n      " . implode("\n      ", $examples[$key]);
            }
        }
        foreach ($listed as $key => $count) {
            $now = $found[$key] ?? 0;
            if ($now < $count) {
                $problems[] = "listed but not found ($count listed, $now found; update the allowlist): $key";
            }
        }
        return $problems;
    }

    public function testTheCoreWritesValuesOnlyThroughTheKnownPaths(): void
    {
        $root = dirname(__DIR__, 2);
        $findings = (new DirectValueWriteScanner())->scan($root, ['src']);
        $this->assertNotEmpty($findings, 'the scanner reads src/ (StorageBulkWrite itself is a finding)');
        $problems = $this->compare($findings, (array)($this->allowlist()['core'] ?? []));
        $this->assertSame([], $problems, "Writes to the rows of custom value tables around CustomValue::save():\n" . implode("\n", $problems)
            . "\nMake the write go through the save of the model or StorageBulkWrite::run (the JSON and the typed columns together),"
            . " or add it to tests/fixtures/direct-value-writes.allowlist.json with the reason it is safe.");
    }

    public function testTheOfficialPluginsWhenTheirSourceIsThere(): void
    {
        $dir = getenv('EXMENT_TEST_PLUGINS_SRC');
        if (!is_string($dir) || $dir === '' || !is_dir($dir)) {
            $this->markTestSkipped('EXMENT_TEST_PLUGINS_SRC is not set (a checkout of exceedone/exment-plugins): the core only');
        }
        $folders = [];
        foreach ((array)scandir($dir) as $name) {
            if (is_string($name) && $name !== '' && $name[0] !== '.' && is_dir($dir . DIRECTORY_SEPARATOR . $name) && !in_array($name, ['docs', 'vendor', 'node_modules'], true)) {
                $folders[] = $name;
            }
        }
        $findings = (new DirectValueWriteScanner())->scan($dir, $folders);
        $problems = $this->compare($findings, (array)($this->allowlist()['plugins'] ?? []));
        $this->assertSame([], $problems, "Writes to the rows of custom value tables in the official plugins:\n" . implode("\n", $problems));
    }

    /**
     * The patterns: a write the scanner must see whatever the layout, and what it must leave alone.
     */
    public function testTheScannerSeesTheWritesWhateverTheLayout(): void
    {
        $code = <<<'PHP'
<?php
class Probe
{
    public function direct($table)
    {
        \DB::table(getDBTableName($table))
            ->where('id', 1)
            ->update(['value->a' => 1]);
    }

    public function byVariable($table)
    {
        $name = getDBTableName($table);
        // a comment: DB::table($name)->update(['value' => 1]);
        $query = DB::table($name)->where(function ($q) {
            $q->where('id', 1);
        });
        $query->update(['updated_at' => now()]);
    }

    public function insideAClosure($table)
    {
        collect([1])->each(function ($id) use ($table) {
            DB::table(getDBTableName($table))->insert(['id' => $id]);
        });
    }

    public function raw($pdo, $t)
    {
        $pdo->prepare("UPDATE `$t` SET value = JSON_SET(value, '$.a', ?) WHERE id = ?");
    }

    public function massEloquent($table)
    {
        $table->getValueModel()->query()->where('id', 1)->update(['value' => '{}']);
    }

    public function harmless($table)
    {
        DB::table('revisions')->update(['x' => 1]);
        $label = 'update the set of rows';
        $kind = ['kind' => 'update', 'set' => 1];
        return $table->getValueModel()->query()->where('id', 1)->first();
    }
}
PHP;
        $kinds = [];
        foreach ((new DirectValueWriteScanner())->scanCode($code) as $finding) {
            $kinds[] = $finding['function'] . ' ' . $finding['kind'];
        }
        sort($kinds);
        $this->assertSame([
            'Probe::byVariable db-table-write',
            'Probe::direct db-table-write',
            'Probe::direct value-key-update',
            'Probe::insideAClosure db-table-write',
            'Probe::massEloquent value-key-update',
            'Probe::massEloquent value-model-mass',
            'Probe::raw json-function',
            'Probe::raw raw-update',
        ], $kinds);
    }
}
