<?php

namespace Exceedone\Exment\Services\Update;

use Symfony\Component\Process\Process;

/**
 * What "php artisan exment:upgrade" runs outside of itself: other programs (composer, a new
 * artisan for exment:update, so that the code of the new packages is the one run), the
 * maintenance mode and the backup. The tests give one that runs nothing.
 */
class UpgradeRunner
{
    /**
     * Run a program (no shell), with its output given to $output as it comes.
     *
     * @param string[] $command
     * @param array<string, string> $env added to the environment of this process
     * @param callable(string): void|null $output
     * @param int|null $timeout seconds; null: none
     * @return int the exit code
     */
    public function run(array $command, array $env = [], ?callable $output = null, ?int $timeout = 7200): int
    {
        $process = new Process($command, SiteUpgrade::basePath(), $env, null, $timeout === null ? null : (float) $timeout);
        return $process->run(function ($type, $buffer) use ($output) {
            if (!is_null($output)) {
                $output(strval($buffer));
            }
        });
    }

    /**
     * php artisan down / up (of this site).
     */
    public function artisan(string $command): int
    {
        return \Artisan::call($command);
    }

    /**
     * The backup of Exment (the database and the files), as before an update.
     *
     * @return string|null null: taken; else why this server could not make one
     * @throws \Throwable when the backup fails
     */
    public function backup(): ?string
    {
        // on the backup page, as the one before the update from the dashboard
        return UpdateService::callBackup('before-upgrade-' . date('YmdHis'));
    }
}
