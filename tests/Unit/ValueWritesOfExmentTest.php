<?php

namespace Exceedone\Exment\Tests\Unit;

use Illuminate\Support\Facades\File;

/**
 * The query builder writes `value` of a table with typed columns to those columns too (Services\Storage\ValuePath). The
 * code of Exment that writes `value` itself says what it means: inside StorageBulkWrite::run(), which writes the typed
 * columns after it, or ValuePath::asItIs() for the JSON alone. A new place that writes `value` with the query builder is
 * looked at, and added here.
 */
class ValueWritesOfExmentTest extends UnitTestBase
{
    /** file => [what its writes run in, how many] */
    private const KNOWN = [
        'Controllers/SafetyCheckController.php' => ['StorageBulkWrite::run(', 2],
        'Services/DataMaintenance/AttachmentCleanup.php' => ['StorageBulkWrite::run(', 1],
        'Services/Encryption/ColumnConverter.php' => ['StorageBulkWrite::run(', 2],
        'Services/SafetyCheck/SafetyCheckSender.php' => ['StorageBulkWrite::run(', 1],
        'Services/Storage/LateRows.php' => ['StorageBulkWrite::run(', 2],
        'Services/Storage/ShadowCopyRunner.php' => ['ValuePath::asItIs(', 1],
        'Services/Storage/StorageCellRepair.php' => ['ValuePath::asItIs(', 1],
        'Services/Storage/StorageRowRepair.php' => ['ValuePath::asItIs(', 1], // takes the keys written around Exment out, what is shown stays; the value of the JSON is taken by a save
    ];

    public function testEveryWriteOfTheValueIsKnown(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $found = [];
        foreach (File::allFiles($src) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = strval(preg_replace('#^\s*(?:\*|//|/\*).*$#mu', '', $file->getContents()));
            $count = preg_match_all('/->(?:update|insert|insertGetId|insertOrIgnore|upsert)\(\s*\[[^\]]*?[\'"]value(?:->[^\'"]*)?[\'"]\s*(?:\.[^=\]]*)?=>/u', $code);
            $name = str_replace('\\', '/', $file->getRelativePathname());
            // the tables of the insights have a column of that name
            if ($count > 0 && !str_starts_with($name, 'Services/Insights/')) {
                $found[$name] = $count;
                $this->assertArrayHasKey($name, self::KNOWN, "$name writes value with the query builder");
                $this->assertStringContainsString(self::KNOWN[$name][0], $code, $name);
            }
        }
        ksort($found);
        $this->assertSame(array_map(fn ($known) => $known[1], self::KNOWN), $found);
    }
}
