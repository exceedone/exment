<?php
/**
 * ONLY on the branch feature/hybrid-storage-v7.3, ONLY on a test site: bench_order (made by
 * bench_seed.php) converted to the plain columns, the steps the conversion screen takes
 * (provision, dual-write, backfill, verify, cutover), with the time of each. Conversion is
 * turned on for this process only (the branch keeps it off on every site).
 *
 *   php bench_convert.php [table=bench_order] [index=1]
 *     index  1: then the automatic indexes (StorageAutoIndexer), one at a time
 */

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Storage\ConversionAvailability;
use Exceedone\Exment\Services\Storage\CutoverConfirmation;
use Exceedone\Exment\Services\Storage\DrainAttestation;
use Exceedone\Exment\Services\Storage\PhysicalSchemaManager;
use Exceedone\Exment\Services\Storage\StorageAutoIndexer;
use Exceedone\Exment\Services\Storage\StorageBackfill;
use Exceedone\Exment\Services\Storage\StorageL5Report;
use Exceedone\Exment\Services\Storage\StorageRunRepository;
use Exceedone\Exment\Services\Storage\StorageTransitions;
use Exceedone\Exment\Services\Storage\StorageVerifier;
use Exceedone\Exment\Services\Storage\TableStorage;

require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (app()->environment('production') && getenv('BENCH_CONVERT_ANYWAY') !== '1') {
    fwrite(STDERR, "refused: APP_ENV is production (a test site only; BENCH_CONVERT_ANYWAY=1 to go on)\n");
    exit(2);
}
\Auth::guard('admin')->login(\Exceedone\Exment\Model\LoginUser::findOrFail(1));
$args = [];
foreach (array_slice($argv, 1) as $a) {
    [$k, $v] = array_pad(explode('=', $a, 2), 2, '1');
    $args[$k] = $v;
}
$name = $args['table'] ?? 'bench_order';
$app->instance(ConversionAvailability::class, new class () implements ConversionAvailability {
    public function isAvailable(): bool
    {
        return true;
    }

    public function missing(): array
    {
        return [];
    }
});
$t0 = microtime(true);
$lap = $t0;
$say = function (string $m) use ($t0, &$lap) {
    $now = microtime(true);
    echo sprintf("[%7.1fs +%6.1fs] %s\n", $now - $t0, $now - $lap, $m);
    $lap = $now;
};
$table = CustomTable::getEloquent($name);
$storage = fn () => TableStorage::fresh((int)$table->id);
$attestNow = fn () => new DrainAttestation('bench', new \DateTimeImmutable(), array_fill_keys(DrainAttestation::REQUIRED, true), 'test site; no other writer');

$manager = app(PhysicalSchemaManager::class);
$transitions = app(StorageTransitions::class);
$manager->provision($table);
$say('provisioned (columns added)');
$transitions->startDualWrite($table);
$say('dual-write');
sleep(1); // the attestation is of after the start of dual-write
$transitions->startBackfill($table, $attestNow());
do {
    $st = app(StorageBackfill::class)->run($table, StorageBackfill::maxBatch(), 50);
    echo '  backfill ' . json_encode(array_intersect_key($st, array_flip(['status', 'counts']))) . "\n";
} while (($st['status'] ?? '') === StorageRunRepository::STATUS_RUNNING && !($st['idle'] ?? false));
$say('backfilled');
$transitions->startVerification($table);
do {
    $st = app(StorageVerifier::class)->run($table, StorageVerifier::maxBatch(), 50);
} while (($st['status'] ?? '') === StorageRunRepository::STATUS_RUNNING && !($st['idle'] ?? false));
$verify = StorageRunRepository::latest((int)$table->id, StorageRunRepository::KIND_VERIFY, $storage()->generation());
$say('verified: ' . ($verify->result ?? '?'));
if (($verify->result ?? '') !== StorageRunRepository::RESULT_PASSED) {
    echo json_encode(StorageRunRepository::counts($verify)), "\n";
    exit(1);
}
$transitions->awaitConfirmation($table);
$report = StorageL5Report::fromRun($verify);
sleep(1);
$transitions->cutover($table, new CutoverConfirmation((int)\Exment::getUserId(), (int)$verify->id, $storage()->generation(), $report->version(), new \DateTimeImmutable()), $attestNow());
System::clearCache();
$say('cutover: ' . $storage()->state() . ' / ' . $storage()->mode());
if (($args['index'] ?? '1') === '1') {
    // the branch needs a budget for the automatic indexes (none by default): this process only
    config(['exment.storage_auto_index_budget' => intval($args['budget'] ?? 40)]);
    for ($i = 0; $i < 40; $i++) {
        $r = app(StorageAutoIndexer::class)->runOnce(CustomTable::getEloquent((int)$table->id, true));
        echo '  index ' . json_encode($r) . "\n";
        if (intval($r['remaining'] ?? 0) <= 0) {
            break;
        }
    }
    $say('auto indexes');
}
System::clearCache();
