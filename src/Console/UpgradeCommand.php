<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Update\SiteUpgrade;
use Exceedone\Exment\Services\Update\UpgradeRunner;
use Illuminate\Console\Command;

/**
 * The site to the newest version of its line in one step: checks the PHP, composer and the files,
 * makes composer.json ready (a copy is kept), then down, a backup, "composer update -W",
 * "exment:update --force", up. When composer fails, composer.json and composer.lock are put back.
 * --dry-run shows what would be done and changes nothing.
 */
class UpgradeCommand extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:upgrade
        {--dry-run : Show the changes of composer.json and the steps; change nothing}
        {--force : Do not ask before the upgrade}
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

        if (!boolval($this->option('force')) && $this->input->isInteractive()) {
            // no terminal to answer the question (a script, cron, a pipe): say how, change nothing
            if (!static::stdinIsTerminal()) {
                $this->error('Run again with --force to proceed without the question. / 質問なしで進めるには --force を付けて実行してください。');
                return 1;
            }
            if (!$this->confirm('The site is put in maintenance, backed up and updated with composer. Go on? / メンテナンス中にし、バックアップを取り、composer でアップデートします。進めますか？')) {
                $this->line('Nothing was changed. / 何も変えていません。');
                return 1;
            }
        }

        try {
            $copies = SiteUpgrade::backupComposerFiles();
        } catch (\Throwable $e) {
            $this->error($e->getMessage() . ' Nothing was changed. / 何も変えていません。');
            return 1;
        }
        $this->line('The copies of composer.json and composer.lock / 控え: ' . implode(', ', $copies));

        if (count($changes) > 0) {
            if (!is_string($new) || @file_put_contents($path, $new) === false) {
                SiteUpgrade::restoreComposerFiles($copies);
                $this->error("$path could not be written. Nothing was changed. / composer.json を書きかえられませんでした。何も変えていません。");
                return 1;
            }
            $this->info('composer.json: written / 書きかえました');
        }

        $before = SiteUpgrade::lockedVersion();

        // a site that is in maintenance already stays so
        $wasDown = app()->isDownForMaintenance();
        try {
            if (!$wasDown) {
                $runner->artisan('down');
            }

            if (!boolval($this->option('no-backup'))) {
                $this->line('The backup of Exment / Exment のバックアップ...');
                try {
                    $note = $runner->backup();
                    if (!is_null($note)) {
                        $this->warn("The backup was not taken: $note / バックアップは取れませんでした: $note");
                    }
                } catch (\Throwable $e) {
                    SiteUpgrade::restoreComposerFiles($copies);
                    $this->error('The backup failed: ' . $e->getMessage() . ' / バックアップに失敗しました。');
                    $this->error('composer.json was put back; nothing else was changed. / composer.json を元に戻しました。ほかは変えていません。');
                    return 1;
                }
            }

            $composer = SiteUpgrade::composerCommand() ?? ['composer'];
            $arguments = array_merge($composer, ['update', '-W', '--no-interaction']);
            if ($ignorePlatform) {
                $arguments[] = '--ignore-platform-reqs';
            }
            $this->line('> ' . implode(' ', $arguments));
            $code = $runner->run($arguments, SiteUpgrade::composerEnv(), fn ($buffer) => $this->output->write($buffer));
            if ($code !== 0) {
                $failed = SiteUpgrade::restoreComposerFiles($copies);
                $this->error("composer update failed (exit code $code). / composer update に失敗しました。");
                if (count($failed) === 0) {
                    $this->error('composer.json and composer.lock were put back. / composer.json と composer.lock を元に戻しました。');
                } else {
                    $this->error('These could not be put back / 元に戻せなかったもの: ' . implode(', ', $failed));
                }
                $this->line('The folder vendor may be half updated. To put the packages back as they were / vendor が途中までの場合があります。元に戻すには:');
                foreach (SiteUpgrade::restoreSteps($copies) as $line) {
                    $this->line('  ' . $line);
                }
                return 1;
            }

            $update = [PHP_BINARY, 'artisan', 'exment:update', '--force'];
            $this->line('> php artisan exment:update --force');
            $code = $runner->run($update, [], fn ($buffer) => $this->output->write($buffer));
            if ($code !== 0) {
                $this->error("php artisan exment:update failed (exit code $code): the packages are new, the database is not updated yet. Fix the cause shown above, then run: php artisan exment:update --force");
                $this->error('パッケージは新しくなりましたが、データベースの更新に失敗しました。上の原因を直してから php artisan exment:update --force を実行してください。');
                $this->line('The copies of composer.json and composer.lock / 控え: ' . implode(', ', $copies));
                return 1;
            }
        } finally {
            if (!$wasDown) {
                $runner->artisan('up');
            }
        }

        $after = SiteUpgrade::lockedVersion();
        if (!is_null($after) && $after === $before) {
            $this->info("Exment is $after: it was the newest version of this line already. / すでにこの系の最新版 $after です。");
            if (count($changes) > 0) {
                // e.g. the SAML libraries: Exment was new already, composer.json and the packages were not
                $this->info('composer.json and the packages were updated. / composer.json とパッケージを更新しました。');
            }
        } else {
            $this->info('Exment was updated' . (is_null($after) ? '' : ': ' . ($before ?? '?') . " -> $after") . '. / アップデートが終わりました。');
        }
        return 0;
    }

    /** @var bool|null for tests: whether the input is a terminal (null: STDIN is looked at) */
    public static $stdinIsTerminalForTest = null;

    /**
     * Whether the standard input is a terminal, where the question can be answered.
     */
    protected static function stdinIsTerminal(): bool
    {
        if (!is_null(static::$stdinIsTerminalForTest)) {
            return static::$stdinIsTerminalForTest;
        }
        if (!defined('STDIN') || !function_exists('stream_isatty')) {
            return true;
        }
        return @stream_isatty(STDIN);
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
