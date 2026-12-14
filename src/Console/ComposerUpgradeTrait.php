<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Update\SiteUpgrade;
use Exceedone\Exment\Services\Update\UpgradeRunner;

/**
 * The steps with composer of "php artisan exment:update" (when composer.json or the packages need
 * fixing) and of "php artisan exment:upgrade": copies of composer.json and composer.lock, the
 * changes of composer.json, down, a backup of Exment, "composer update -W", then the rest of the
 * update in a new process (the code of the new packages), up. When composer fails, composer.json
 * and composer.lock are put back. The new process is told not to run composer again
 * (SiteUpgrade::NESTED_ENV).
 */
trait ComposerUpgradeTrait
{
    /**
     * The lines of what the steps will do, one line for each (shown before they start).
     *
     * @param array<int, array{kind: string, section: string, name: string, from: string, to: mixed}> $changes
     * @return string[]
     */
    protected function composerUpgradePlan(array $changes, bool $backup, bool $ignorePlatform): array
    {
        $lines = [];
        if (count($changes) > 0) {
            $lines[] = 'keep a copy of composer.json and composer.lock (' . SiteUpgrade::storagePath() . ')';
            foreach ($changes as $change) {
                $lines[] = 'composer.json: ' . SiteUpgrade::describe($change);
            }
        }
        $lines[] = 'php artisan down (maintenance)';
        if ($backup) {
            $lines[] = 'the backup of Exment (php artisan exment:backup)';
        }
        $lines[] = 'composer update -W --no-interaction --optimize-autoloader' . ($ignorePlatform ? ' --ignore-platform-reqs' : '');
        $lines[] = 'php artisan exment:update (the database, with the new code)';
        $lines[] = 'php artisan up';
        return $lines;
    }

    /**
     * Run the steps. The checks (SiteUpgrade::checks) are done before.
     *
     * @param array<int, array{kind: string, section: string, name: string, from: string, to: mixed}> $changes
     * @param string|null $new composer.json with the changes
     * @return int the exit code
     */
    protected function runComposerUpgrade(UpgradeRunner $runner, array $changes, ?string $new, bool $backup, bool $ignorePlatform): int
    {
        $path = SiteUpgrade::basePath('composer.json');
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

            if ($backup) {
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
            $arguments = array_merge($composer, ['update', '-W', '--no-interaction', '--optimize-autoloader']);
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

            // the rest of the update with the code of the new packages: a new process, which does
            // not run composer again
            $update = [PHP_BINARY, 'artisan', 'exment:update', '--force'];
            $this->line('> php artisan exment:update');
            $code = $runner->run($update, [SiteUpgrade::NESTED_ENV => '1'], fn ($buffer) => $this->output->write($buffer));
            if ($code !== 0) {
                $this->error("php artisan exment:update failed (exit code $code): the packages are new, the database is not updated yet. Fix the cause shown above, then run: php artisan exment:update");
                $this->error('パッケージは新しくなりましたが、データベースの更新に失敗しました。上の原因を直してから php artisan exment:update を実行してください。');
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

        // what is still to fix (composer could not bring it): told, not tried again
        \Exceedone\Exment\Services\SystemRequire\Security\UpgradeBlockSecurity::clear();
        foreach (SiteUpgrade::fixReasons() as $reason) {
            $this->warn('Still to fix / まだ直っていないもの: ' . $reason);
        }
        return 0;
    }
}
