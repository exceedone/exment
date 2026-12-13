<?php

namespace Exceedone\Exment\Console;

use Illuminate\Console\Command;
use Exceedone\Exment\Services\Installer\ComposerJsonUpgrade;
use Exceedone\Exment\Services\Installer\SkeletonMigrationReconciler;
use Exceedone\Exment\Services\SystemRequire\Tuning\AutoTuning;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

class UpdateCommand extends Command
{
    use CommandTrait;
    use InstallUpdateTrait;

    /**
     * The console command name.
     *
     * @var string
     */
    protected $signature = 'exment:update
        {--force : On a production site, update the database without asking (a pipe, cron, the update from the screen)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update the exment package';

    /**
     * Install directory.
     *
     * @var string
     */
    protected $directory = '';

    /**
     * Exment's views made again (ISS03024); told when the command has an output.
     */
    protected function rebuildViews(): void
    {
        try {
            \Exceedone\Exment\Database\View\SystemViews::rebuild();
            $message = 'the views of Exment were made again (' . implode(', ', \Exceedone\Exment\Database\View\SystemViews::NAMES) . ')';
            $warn = false;
        } catch (\Throwable $e) {
            $message = 'the views of Exment could not be made again: ' . $e->getMessage();
            $warn = true;
        }
        try {
            $warn ? $this->warn($message) : $this->info($message);
        } catch (\Throwable $e) {
            // no output (initDatabase() called alone)
        }
    }

    /**
     * The exit code of "migrate".
     *
     * @var int
     */
    protected $migrateExitCode = 0;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->initExmentCommand();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        // a database older than this version needs: stopped before anything is changed
        if (($tooOld = \Exceedone\Exment\Services\Installer\DatabaseRequirement::tooOld()) !== null) {
            $this->error($tooOld);
            $this->error(strval(exmtrans('install.error.database_too_old_nothing_changed')));
            return 1;
        }

        if (!$this->confirmMigrations()) {
            return 1;
        }

        // the site's composer.json after the update from 7.3 (what exment:prepare-74 of 7.3 did):
        // nothing when it is ready
        $this->upgradeComposerJson();

        // a site that had a config cache gets it again at the end (ISS02831)
        $configCached = $this->configCached();

        $this->publishStaticFiles();

        $this->createExmentBootstrapFile();

        $this->initDatabase();
        if ($this->migrateExitCode !== 0) {
            $this->error('The database was not updated (migrate ended with ' . $this->migrateExitCode . ').');
            $this->restoreConfigCache($configCached);
            return $this->migrateExitCode;
        }

        // the site is installed: the web installer stays closed even while the database is down
        try {
            if (hasTable(\Exceedone\Exment\Enums\SystemTableName::SYSTEM)) {
                \Exceedone\Exment\Services\Installer\InstalledState::markInstalled();
            }
        } catch (\Throwable $e) {
        }

        // the features the site has not decided on yet (they are off): told at the end
        try {
            $features = \Exceedone\Exment\Services\PluginDistribution\AdminNotices::newFeatures();
            if (count($features) > 0) {
                $this->warn(strval(exmtrans('plugin_distribution.notice_features', ['names' => implode(', ', $features)])));
            }
        } catch (\Throwable $e) {
            // not told
        }

        // the logs keep no input from 7.3.0 (ISS02839): said once
        try {
            if (!boolval(\Exceedone\Exment\Model\System::log_privacy_notice_shown())) {
                $this->warn(strval(exmtrans('log_management.privacy.update_notice')));
                \Exceedone\Exment\Model\System::log_privacy_notice_shown(true);
            }
        } catch (\Throwable $e) {
            // not told
        }

        // PHP whose support ends, a database older than the recommended version (ISS00171, ISS00216)
        try {
            foreach ((new \Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity())->findings() as $finding) {
                $this->warn($finding);
            }
        } catch (\Throwable $e) {
            // not told
        }

        // a SAML login setting without the library (onelogin/php-saml is only suggested from 8.0)
        if (\Exceedone\Exment\Services\Login\Saml\SamlAuth::missingForSettings()) {
            $this->warn(\Exceedone\Exment\Services\Login\Saml\SamlAuth::missingMessage());
        }

        // a newer version that "composer update" cannot reach with this site's composer.json
        foreach (\Exment::getManualUpdateNoticeLines() as $line) {
            $this->warn($line);
        }

        // the keys of the API, when missing (a site restored from a backup of an older version, a
        // site installed by a version that did not make them): without them the API stops
        $this->makePassportKeys();

        $this->restoreConfigCache($configCached);

        return 0;
    }

    /**
     * The composer.json of the site made ready for 8.0 when it is not (ComposerJsonUpgrade): each
     * change is shown and written to the log.
     */
    protected function upgradeComposerJson(): void
    {
        foreach (ComposerJsonUpgrade::run() as [$level, $text]) {
            if ($level === 'warn') {
                $this->warn($text);
            } else {
                $this->info($text);
            }
            try {
                \Log::log($level === 'warn' ? 'warning' : 'info', 'exment:update ' . $text);
            } catch (\Throwable $e) {
            }
        }
    }

    /**
     * Whether the site has a config cache (before the update clears it).
     */
    public function configCached(): bool
    {
        return is_file($this->laravel->getCachedConfigPath());
    }

    /**
     * Make the config cache again when there was one: the same routine as the tuning
     * (readable by the owner and the group only). A site without one gets none.
     */
    public function restoreConfigCache(bool $configCached): void
    {
        if (!$configCached) {
            return;
        }
        try {
            AutoTuning::cacheConfig();
            $this->info('config:cache (the site had a config cache)');
        } catch (\Throwable $e) {
            $this->warn('config:cache failed: ' . $e->getMessage());
        }
    }

    /**
     * Create tables and seed it.
     *
     * @return void
     */
    public function initDatabase()
    {
        foreach (['cache:clear', 'config:clear', 'route:clear', 'view:clear'] as $command) {
            try {
                // cache:clear empties the store: the restart signal of the queue is put back (ISS02908)
                \Exceedone\Exment\Services\QueueWorker::keepRestartSignal(function () use ($command) {
                    $this->call($command);
                });
            } catch (\Exception $ex) {
            }
        }

        // the schema as it is now (a restore in this process may have replaced it)
        \Exceedone\Exment\Services\BackupRestore\SchemaCheck::forgetProcessCaches();

        $this->prepareSkeletonMigrations();

        // asked once before (confirmMigrations): "migrate" would ask again on a production
        // site, and without a terminal its answer is "no", so the update ended with the
        // database not updated
        $this->migrateExitCode = intval($this->call('migrate', ['--force' => true]));
        if ($this->migrateExitCode !== 0) {
            return;
        }

        // Passport 13 checks client secrets with Hash::check(), so the plain secrets stored by
        // Exment v7 or earlier must be hashed once, or those API clients get a 500 on /oauth/token.
        // Only the secrets not hashed yet: passport:hash also "rehashes" a hash made with other
        // settings (another BCRYPT_ROUNDS), which cannot be done without the plain secret and
        // ends the update with "Could not verify the hashed value's configuration".
        $this->hashPlainClientSecrets();

        // Remove template import if update
        // $importer = new TemplateImporter;
        // $importer->importSystemTemplate(true);
        // the table "System Performance Log" is made only where the log is on
        // (otherwise it is made when someone turns the log on in the system setting)
        TemplateImporter::importSystemLogsTemplateIfEnabled();

        // Exment's views, made again as the current database user and with SQL SECURITY INVOKER:
        // a view made by a database user who is gone could not be read (ISS03001)
        $this->rebuildViews();

        // the cache of Exment (EXMENT_USE_CACHE) may hold the settings of before the update
        \Exceedone\Exment\Model\System::clearCache();

    }

    /**
     * On a production site (APP_ENV=production), the database is updated only when the
     * person running the command says so: --force, or "yes" at the question. Without a
     * terminal (a pipe such as "yes | php artisan exment:update", ssh without a terminal,
     * cron) nothing can be asked: the command stops before it changes anything, and says
     * to add --force.
     */
    protected function confirmMigrations(): bool
    {
        if (boolval($this->option('force')) || !$this->laravel->environment('production')) {
            return true;
        }
        if (!$this->input->isInteractive()) {
            $this->error('This site is in production (APP_ENV=production). To update its database without a terminal, run: php artisan exment:update --force');
            return false;
        }
        return $this->confirm('This site is in production (APP_ENV=production). Update its database now?');
    }

    /**
     * Run the Laravel 11+ skeleton migrations (0001_01_01_*) that find their tables already there,
     * e.g. a v6 backup restored into a fresh v7 install, so that `migrate` does not stop on them.
     *
     * @return void
     */
    protected function prepareSkeletonMigrations()
    {
        /** @var \Illuminate\Database\Migrations\Migrator $migrator */
        $migrator = $this->laravel->make('migrator');
        $migrator->setOutput($this->output);
        $reconciler = new SkeletonMigrationReconciler($migrator);

        foreach ($reconciler->reconcile() as $migration => $created) {
            $this->info("$migration: kept the existing tables" . (empty($created) ? '' : ', created ' . implode(', ', $created)));
        }
    }

    /**
     * Hash the client secrets of Passport still stored as they were typed (Exment v7.3 or
     * earlier); a secret already hashed is left as it is. An error is told, not the end of the
     * update.
     */
    protected function hashPlainClientSecrets(): void
    {
        try {
            $count = 0;
            foreach (\Laravel\Passport\Passport::client()->newQuery()->whereNotNull('secret')->cursor() as $client) {
                $secret = $client->getRawOriginal('secret');
                if (!is_string($secret) || $secret === '' || \Illuminate\Support\Facades\Hash::isHashed($secret)) {
                    continue;
                }
                $client->timestamps = false;
                $client->forceFill(['secret' => $secret])->save();
                $count++;
            }
            if ($count > 0) {
                $this->info("the secrets of {$count} API client(s) were hashed");
            }
        } catch (\Throwable $e) {
            $this->warn('the secrets of the API clients could not be hashed: ' . $e->getMessage());
        }
    }
}
