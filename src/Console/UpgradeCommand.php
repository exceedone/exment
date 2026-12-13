<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Update\SiteUpgrade;
use Exceedone\Exment\Services\Update\UpgradeRunner;
use Illuminate\Console\Command;

/**
 * The site to the newest version of its line in one step: checks the PHP, composer and the files,
 * makes composer.json ready (a copy is kept), then down, a backup, "composer update -W",
 * "exment:update", up. When composer fails, composer.json and composer.lock are put back.
 * --dry-run shows what would be done and changes nothing. No question: what is done is shown
 * first. Kept for the screens and notes of 7.3.11; "php artisan exment:update" does the same when
 * composer.json or the packages need fixing (ComposerUpgradeTrait).
 */
class UpgradeCommand extends Command
{
    use CommandTrait;
    use ComposerUpgradeTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:upgrade
        {--dry-run : Show the changes of composer.json and the steps; change nothing}
        {--force : Accepted for the older notes; nothing more (no question is asked)}
        {--no-backup : Do not take the backup of Exment before composer}
        {--ignore-platform-reqs : Give --ignore-platform-reqs to composer (a server without some extensions of PHP, e.g. sodium)}';

    /**
     * @var string
     */
    protected $description = 'Update Exment to the newest version of this line in one step (composer.json, composer update, exment:update)';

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
        $reason = SiteUpgrade::disabledReason();
        if (!is_null($reason)) {
            $this->error("exment:upgrade is off on this server ($reason): the updates are done by the operator of the server. / このサーバーでは exment:upgrade は使えません（{$reason}）。");
            return 1;
        }

        /** @var UpgradeRunner $runner */
        $runner = app(UpgradeRunner::class);
        $dryRun = boolval($this->option('dry-run'));
        $ignorePlatform = boolval($this->option('ignore-platform-reqs'));

        $this->line('Exment ' . SiteUpgrade::LINE . ': the update to the newest version of this line (' . SiteUpgrade::EXMENT . ') / ' . SiteUpgrade::LINE . ' の最新版へのアップデート');
        $problems = SiteUpgrade::checks($runner);

        $path = SiteUpgrade::basePath('composer.json');
        $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        $json = is_string($contents) ? json_decode($contents, true) : null;
        $changes = [];
        $new = null;
        if (is_string($contents) && is_array($json)) {
            $changes = SiteUpgrade::changes($json);
            $new = SiteUpgrade::apply($contents, $changes);
            if (count($changes) === 0) {
                $this->info('composer.json: nothing to change. / composer.json は変更不要です。');
            } else {
                $this->line('composer.json:');
                foreach ($changes as $change) {
                    $this->line('  ' . SiteUpgrade::describe($change));
                }
                if ($dryRun && is_string($new)) {
                    $this->line('');
                    foreach (SiteUpgrade::diff($contents, $new) as $line) {
                        $this->line('  ' . $line);
                    }
                }
            }
        }

        if ($dryRun) {
            $this->line('');
            $this->line('The steps / 実行する手順:');
            foreach (SiteUpgrade::commands($changes, $ignorePlatform) as $line) {
                $this->line('  ' . $line);
            }
            $this->showProblems($problems);
            $this->line('');
            $this->info('Nothing was changed (--dry-run). / 何も変えていません（--dry-run）。');
            return count($problems) > 0 ? 1 : 0;
        }

        if (count($problems) > 0) {
            $this->showProblems($problems);
            $this->error('Nothing was changed. / 何も変えていません。');
            return 1;
        }

        // no question (running the command is the choice): what is done is shown first, one line for each
        $backup = !boolval($this->option('no-backup'));
        $this->line('The steps / 実行する手順:');
        foreach ($this->composerUpgradePlan($changes, $backup, $ignorePlatform) as $line) {
            $this->line('  - ' . $line);
        }

        return $this->runComposerUpgrade($runner, $changes, $new, $backup, $ignorePlatform);
    }

    /**
     * @param array<int, array{0: string, 1: string[]}> $problems
     */
    protected function showProblems(array $problems): void
    {
        foreach ($problems as [$problem, $steps]) {
            $this->error($problem);
            foreach ($steps as $step) {
                $this->line('  ' . $step);
            }
        }
    }
}
