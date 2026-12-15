<?php

namespace Exceedone\Exment\Console;

use Illuminate\Console\Command;
use Exceedone\Exment\Services\SystemRequire\SystemRequireList;
use Exceedone\Exment\Enums\SystemRequireResult;
use Exceedone\Exment\Enums\SystemRequireCalledType;
use Exceedone\Exment\Services\Tuning\PlainColumnEstimate;
use Exceedone\Exment\Services\Tuning\TuningAdvice;

/**
 * The tuning report of Admin Setting > Tuning, on the command line (ISS02823).
 * For the server administrator, also where the page is kept from the administrators of the
 * sites (a SaaS: EXMENT_FEATURES_LOCKED=tuning). Only reads; it changes nothing.
 *
 *   php artisan exment:tuning --advice --json   the performance advice with the estimates of the
 *                                               regular columns (ISS03088), as counted by the job
 *                                               (exment:tuning-data): this command counts nothing
 */
class TuningCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:tuning
        {--only-warning : Show only the items that are not set}
        {--advice : Show the performance advice (the slow pages, the indexes, the regular columns with their estimates) instead}
        {--json : Print as JSON}';

    /**
     * @var string
     */
    protected $description = 'Show the tuning report (what would make this site faster). Changes nothing.';

    /**
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->initExmentCommand();
    }

    /**
     * @return int
     */
    public function handle()
    {
        if (boolval($this->option('advice'))) {
            return $this->advice(boolval($this->option('json')));
        }
        if (boolval($this->option('json'))) {
            return $this->json();
        }

        $this->line(exmtrans('tuning.command_header'));
        // OPcache and the like are the ones of the PHP of this command, not of the site
        $this->line(exmtrans('tuning.command_note'));
        $this->line('---------------------------');

        $warnings = 0;
        foreach (SystemRequireList::make(SystemRequireCalledType::TUNING)->getItems() as $check) {
            $result = $check->checkResult();
            if ($result != SystemRequireResult::OK) {
                $warnings++;
            } elseif (boolval($this->option('only-warning'))) {
                continue;
            }

            $this->line(exmtrans('system_require.item_header', ['label' => $check->getLabel(), 'text' => $check->getResultText(), 'result' => strtoupper($result)]));
            if ($result != SystemRequireResult::OK) {
                $this->comment((string) $check->getMessage());
                if (!is_null($fix = $check->getFixText())) {
                    $this->line($fix);
                }
            }
            $this->line('---------------------------');
        }

        $this->info(exmtrans('tuning.command_summary', ['count' => $warnings]));
        return 0;
    }

    /**
     * The tuning report as JSON: the items with their result.
     */
    protected function json(): int
    {
        $items = [];
        foreach (SystemRequireList::make(SystemRequireCalledType::TUNING)->getItems() as $check) {
            $result = $check->checkResult();
            if ($result == SystemRequireResult::OK && boolval($this->option('only-warning'))) {
                continue;
            }
            $items[] = [
                'item' => class_basename($check),
                'label' => strval($check->getLabel()),
                'result' => strval($result),
                'text' => strval($check->getResultText()),
                'message' => $result == SystemRequireResult::OK ? null : strval($check->getMessage()),
                'fix' => $result == SystemRequireResult::OK ? null : $check->getFixText(),
            ];
        }
        $this->line(strval(json_encode(['items' => $items], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        return 0;
    }

    /**
     * The performance advice (ISS03041), with the estimates of the regular columns (ISS03088).
     */
    protected function advice(bool $json): int
    {
        $advice = (new TuningAdvice())->toArray();
        if ($json) {
            $this->line(strval(json_encode($advice, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
            return 0;
        }

        $this->line('== ' . exmtrans('tuning.advice.header') . ' ==');
        if (!$advice['data_counted']) {
            $this->comment(exmtrans('tuning.advice.data_not_counted'));
            $this->line(exmtrans('tuning.advice.count_command'));
            return 0;
        }
        $this->line(exmtrans('tuning.advice.estimate_note', ['ago' => PlainColumnEstimate::agoText(intval(strtotime(strval($advice['data_counted_at']))))]));

        $this->line('--- ' . exmtrans('tuning.advice.regular_columns'));
        if (count($advice['regular_columns']['tables']) === 0) {
            $this->line(exmtrans('tuning.advice.none'));
        }
        foreach ($advice['regular_columns']['tables'] as $row) {
            $this->info($row['table'] . ' (' . exmtrans('tuning.advice.rows_count', ['count' => number_format($row['rows'])]) . ')');
            $estimate = $row['estimate'];
            if (!isset($estimate)) {
                $this->line('  ' . exmtrans('tuning.advice.estimate_none'));
                continue;
            }
            $gains = array_filter($estimate['operations'] ?? []);
            if (count($gains) === 0) {
                $this->line('  ' . exmtrans('tuning.advice.estimate_gain') . ': ' . exmtrans('tuning.advice.estimate_gain_none'));
            }
            foreach ($gains as $operation => $gain) {
                $this->line('  ' . exmtrans('tuning.advice.estimate_operation.' . $operation) . ': ' . PlainColumnEstimate::speedupText($gain['speedup']) . ' (' . implode(', ', $gain['columns']) . ')');
            }
            $this->line('  ' . exmtrans('tuning.advice.estimate_time') . ': ' . PlainColumnEstimate::minutesText($estimate['minutes']));
            $size = $estimate['size'];
            $this->line('  ' . exmtrans('tuning.advice.estimate_size') . ': ' . (isset($size['bytes'], $size['after_bytes'])
                ? exmtrans('tuning.advice.estimate_size_bytes', ['now' => PlainColumnEstimate::bytesText($size['bytes']), 'after' => PlainColumnEstimate::bytesText($size['after_bytes'])])
                : exmtrans('tuning.advice.estimate_size_factor', ['factor' => $size['factor']])));
            if (count($estimate['blockers'] ?? []) > 0) {
                $this->line('  ' . exmtrans('tuning.advice.estimate_blocked', ['codes' => implode(', ', $estimate['blockers'])]));
            }
        }

        $this->line('--- ' . exmtrans('tuning.advice.indexes'));
        if (count($advice['indexes']) === 0) {
            $this->line(exmtrans('tuning.advice.none'));
        }
        foreach ($advice['indexes'] as $row) {
            $this->line($row['table'] . ' / ' . $row['column'] . ' (' . exmtrans('tuning.advice.rows_count', ['count' => number_format($row['rows'])]) . ')');
        }
        foreach (['old_data', 'settings'] as $key) {
            $this->line('--- ' . exmtrans('tuning.advice.' . $key));
            if (count($advice[$key]) === 0) {
                $this->line(exmtrans('tuning.advice.none'));
            }
            foreach ($advice[$key] as $row) {
                $this->line($row['label'] . ': ' . $row['text']);
                // the lines of the fix as they are (.env, commands)
                foreach (preg_split('/\R/u', strval($row['fix'] ?? '')) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $this->line('    ' . $line);
                    }
                }
            }
        }
        return 0;
    }
}
