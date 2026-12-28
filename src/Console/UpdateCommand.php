<?php

namespace Exceedone\Exment\Console;

use Illuminate\Console\Command;
use Exceedone\Exment\Services\Encryption\ColumnConverter;
use Exceedone\Exment\Services\Encryption\DataKeys;
use Exceedone\Exment\Services\Encryption\PlainValues;
use Exceedone\Exment\Services\Installer\ComposerJsonUpgrade;
use Exceedone\Exment\Services\Installer\SkeletonMigrationReconciler;
use Exceedone\Exment\Services\Update\SiteUpgrade;
use Exceedone\Exment\Services\Update\UpgradeRunner;
use Exceedone\Exment\Services\SystemRequire\Tuning\AutoTuning;
use Exceedone\Exment\Services\TemplateImportExport\TemplateImporter;

class UpdateCommand extends Command
{
    use CommandTrait;
    use InstallUpdateTrait;
    use ComposerUpgradeTrait;

    /**
     * The console command name.
     *
     * @var string
     */
    protected $signature = 'exment:update
        {--force : Accepted for the older notes and scripts; nothing more (no question is asked)}
        {--no-composer : Never run composer (the server runs it itself); only the update of the database and the files}';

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
     * An update makes no numeric index column of a number column (column_<suuid>_n): not for the
     * tables there are, and not for a search index column the update itself makes. The site makes
     * them when it chooses, with "php artisan exment:index-numeric".
     *
     * @return int
     */
    public function handle()
    {
        $resume = \Exceedone\Exment\Services\Search\NumericIndexColumn::suspendAutoCreate();
        try {
            return $this->runUpdate();
        } finally {
            $resume();
        }
    }

    /**
     * The tables whose lists are slow until their indexes are made again: the command of each, ready to be copied.
     *
     * @param array<int, string> $tables table names
     */
    protected function tellTablesToReindex(array $tables): void
    {
        if (count($tables) === 0) {
            return;
        }
        $this->warn(strval(exmtrans('storage_conversion.update_sort_columns')));
        foreach ($tables as $table) {
            $this->line('  php artisan exment:storage-reindex ' . $table);
        }
    }

    /**
     * The update (handle(), with no numeric index column made).
     *
     * @return int
     */
    protected function runUpdate()
    {
        // the database refuses the login (DB_PASSWORD...): one clear message, nothing changed
        if (!$this->databaseReachable()) {
            return 1;
        }

        // a database older than this version needs: stopped before anything is changed
        if (($tooOld = \Exceedone\Exment\Services\Installer\DatabaseRequirement::tooOld()) !== null) {
            $this->error($tooOld);
            $this->error(strval(exmtrans('install.error.database_too_old_nothing_changed')));
            return 1;
        }

        // no question, also on a production site: running the command is the choice (--force is
        // accepted and changes nothing). When composer.json or the packages need fixing, and
        // composer may run here: the same as exment:upgrade (composer, then this command again in
        // a new process, which does the rest)
        $upgraded = $this->upgradeWithComposerWhenNeeded();
        if (!is_null($upgraded)) {
            return $upgraded;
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

        // the indexes an older version left when their column was dropped (a table converted and brought back to JSON)
        try {
            $left = \Exceedone\Exment\Services\Storage\IndexesOfColumns::dropLeftOnUpdate();
            if ($left['dropped'] > 0) {
                $this->info(strval(exmtrans('storage_conversion.message_left_indexes', ['count' => $left['dropped']])));
            }
            $this->tellTablesToReindex($left['tables']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the indexes left without their column were not looked at (' . $e->getMessage() . ')');
        }

        // 8.0: the tables created from now on are typed columns (StorageDefaults): told at the end
        try {
            if (\Exceedone\Exment\Services\Storage\StorageDefaults::noticePending()) {
                $this->info(strval(exmtrans('system.storage_new_table_notice')));
            }
        } catch (\Throwable $e) {
            // not told
        }

        // the plugins of the site whose own SQL may find no value on a table in typed columns only: told, nothing is changed
        try {
            foreach (\Exceedone\Exment\Services\Storage\PluginValueNotices::ofTheSite() as $text) {
                $this->warn($text);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the plugins were not looked at (' . $e->getMessage() . ')');
        }

        // tables with typed columns made by a release candidate: the column their long texts are sorted by
        try {
            $this->tellTablesToReindex(app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->makeSortColumnsOnUpdate());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the columns to sort by were not made (' . $e->getMessage() . '); exment:storage-reindex makes them');
        }

        // tables with typed columns and the JSON copy: the index of their list sorted by the time of change
        try {
            foreach (app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->makeChangedTimeIndexesOnUpdate() as $left) {
                \Illuminate\Support\Facades\Log::info('storage: the list of ' . $left . ' sorted by the time of change is quicker after exment:storage-reindex ' . $left);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the indexes of the time of change were not made (' . $e->getMessage() . '); exment:storage-reindex makes them');
        }

        // the rows a save wrote in the old form while a table was converted (Services\Storage\LateRows)
        try {
            $rows = \Exceedone\Exment\Services\Storage\LateRows::lookAll(60.0);
            if ($rows > 0) {
                $this->info($rows . ' rows saved while a table was converted were written in the form of now');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the rows written late were not looked for (' . $e->getMessage() . ')');
        }

        // references given as "1.0", which a release candidate left without an id in the typed column
        try {
            $all = true;
            $cells = \Exceedone\Exment\Services\Storage\ReferenceCells::fillAll(60.0, $all);
            if ($cells > 0) {
                $this->info($cells . ' references written in another form ("1.0") are found by their id now');
            }
            if (!$all) {
                $this->warn('references written in another form ("1.0"): not all rows were reached. Run php artisan exment:storage-late-rows --references');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the references without an id were not looked for (' . $e->getMessage() . ')');
        }

        // the empty index columns of the tables without the JSON copy made by an older version: room for more columns
        try {
            app(\Exceedone\Exment\Services\Storage\StorageAutoIndexer::class)->dropNeedlessIndexColumnsOnUpdate();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('storage: the empty index columns were left (' . $e->getMessage() . ')');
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

        $this->tellEnvNames($configCached);

        // the last step: the site is updated already, whatever happens here
        $this->encryptPlainValues();

        return 0;
    }

    /** @var int the seconds the update takes at the most for the plain values (looking and encrypting) */
    protected const PLAIN_VALUES_SECONDS = 60;

    /**
     * An update asked for on a screen, or by a script with a time limit, is not cut off in the middle: less than what is left of it.
     */
    protected function secondsForPlainValues(): float
    {
        $limit = intval(ini_get('max_execution_time'));
        if ($limit <= 0) {
            return static::PLAIN_VALUES_SECONDS;
        }
        $used = microtime(true) - floatval($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        return max(0.0, min(static::PLAIN_VALUES_SECONDS, $limit - $used - 10));
    }

    /**
     * The values of the encrypted columns that are not in the encrypted form yet are converted (PlainValues): one line when
     * there were some, nothing on a site without them. The archives and the logs are not changed here. Never the end of
     * the update: what is left is told, with the command.
     */
    public function encryptPlainValues(): void
    {
        if (!boolval(config('exment.update_encrypts_plain_values', true))) {
            return;
        }
        $byHand = 'php artisan exment:encrypt-column --all';
        try {
            if (count(PlainValues::tables()) === 0) {
                return;
            }
            DataKeys::reset();
            $until = microtime(true) + $this->secondsForPlainValues();
            $start = $position = PlainValues::position();
            $tooLong = $more = [];
            $found = PlainValues::run(null, null, true, $until, $position, $tooLong);
            if ($start !== null && $position === null) {
                // from the beginning too: rows before that place may have to be converted again (another version was in use for a while)
                foreach (PlainValues::run(null, null, true, $until, $position, $more) as $name => $count) {
                    $found[$name] = ['rows' => ($found[$name]['rows'] ?? 0) + $count['rows'], 'revisions' => ($found[$name]['revisions'] ?? 0) + $count['revisions']];
                }
            }
            PlainValues::keepPosition($position);
            foreach (array_keys($tooLong + $more) as $name) {
                // every update tells them: they are looked at again, and never stop it
                $line = 'Encrypted columns: ' . ColumnConverter::tooLongLine($name, array_values(array_unique(array_merge($tooLong[$name] ?? [], $more[$name] ?? []))));
                $this->warn($line);
                \Illuminate\Support\Facades\Log::warning('exment:update ' . $line);
            }
            if (count($found) > 0) {
                $counts = array_map(fn ($name, $count) => "{$name}: {$count['rows']} rows, {$count['revisions']} in the history", array_keys($found), $found);
                $line = 'Encrypted columns: values that were not encrypted yet are encrypted now (' . implode('; ', $counts) . ')';
                $this->info($line);
                \Illuminate\Support\Facades\Log::info('exment:update ' . $line);
            }
            if ($position !== null) {
                $line = "Encrypted columns: not all rows were looked at, to keep the update short. Run \"{$byHand}\" (or the next update goes on where this one stopped).";
                $this->warn($line);
                \Illuminate\Support\Facades\Log::warning('exment:update ' . $line);
            }
        } catch (\Throwable $e) {
            $line = "The encrypted columns were not repaired: {$e->getMessage()} Later: \"{$byHand}\".";
            $this->warn($line);
            \Illuminate\Support\Facades\Log::warning('exment:update ' . $line);
        }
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
     * A name of .env that the configuration of the site does not use (CACHE_STORE / CACHE_DRIVER and the like,
     * EnvNames). With a config cache, from the cache just made again: the configuration of this process was
     * read before the update.
     */
    public function tellEnvNames(bool $configCached): void
    {
        try {
            $path = $this->laravel->getCachedConfigPath();
            $fresh = $configCached && is_file($path) ? require $path : null;
            foreach (\Exceedone\Exment\Services\EnvNames::messages(null, is_array($fresh) ? $fresh : null) as $line) {
                $this->warn($line);
            }
        } catch (\Throwable $e) {
            // not told
        }
    }

    /**
     * Whether the site has a config cache (before the update clears it).
     */
    public function configCached(): bool
    {
        return is_file($this->laravel->getCachedConfigPath());
    }

    /** @var bool|null tests: whether the server is Windows (null: PHP_OS_FAMILY) */
    public static $onWindows = null;

    /**
     * Make the config cache again when there was one: the same routine as the tuning
     * (readable by the owner and the group only). A site without one gets none; on Windows it is
     * told how to make one (PHP in threads, as Apache of XAMPP, reads .env into the environment of
     * the whole process without it, and many requests at once can see each other's values).
     */
    public function restoreConfigCache(bool $configCached): void
    {
        if (!$configCached) {
            if (static::$onWindows ?? (PHP_OS_FAMILY === 'Windows')) {
                $this->line(strval(exmtrans('command.update.config_cache_advice')));
            }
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

        try {
            $this->prepareSkeletonMigrations();
        } catch (\Exceedone\Exment\Services\Installer\SkeletonTableException $ex) {
            $this->error($ex->getMessage());
            $this->migrateExitCode = 1;
            return;
        }

        // no question: "migrate" would ask on a production site, and without a terminal its
        // answer is "no", so the update ended with the database not updated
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
     * When composer.json or the packages need fixing (SiteUpgrade::fixReasons) and composer may run
     * here: the steps of exment:upgrade (ComposerUpgradeTrait), their exit code. Null: the rest of
     * the update only, as before (nothing to fix; composer off here or not usable: said in a line).
     */
    protected function upgradeWithComposerWhenNeeded(): ?int
    {
        $reasons = SiteUpgrade::fixReasons();
        if (count($reasons) === 0) {
            return null;
        }
        $off = SiteUpgrade::updateComposerOffReason(boolval($this->option('no-composer')));
        if ($off === 'started by the upgrade') {
            // the upgrade that started this one tells what is left
            return null;
        }
        foreach ($reasons as $reason) {
            $this->warn('To fix / 直すもの: ' . $reason);
        }

        $path = SiteUpgrade::basePath('composer.json');
        $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        $json = is_string($contents) ? json_decode($contents, true) : null;
        $changes = is_array($json) ? SiteUpgrade::changes($json) : [];
        $new = is_string($contents) && is_array($json) ? SiteUpgrade::apply($contents, $changes) : null;

        if (!is_null($off)) {
            $this->warn("composer is not run by exment:update here ($off): only the update of the database and the files. The steps by hand, in the folder of the site: / ここでは exment:update は composer を実行しません（{$off}）。データベースとファイルの更新だけを行います。手で行うときは、サイトのフォルダーで次を実行してください:");
            foreach (SiteUpgrade::commands($changes) as $line) {
                $this->warn('  ' . $line);
            }
            return null;
        }

        /** @var UpgradeRunner $runner */
        $runner = app(UpgradeRunner::class);
        $problems = SiteUpgrade::checks($runner);
        if (count($problems) > 0) {
            foreach ($problems as [$problem, $steps]) {
                $this->warn($problem);
                foreach ($steps as $step) {
                    $this->warn('  ' . $step);
                }
            }
            $this->warn('composer cannot be run from here: only the update of the database and the files is done. composer.json is not changed. / ここからは composer を実行できません。データベースとファイルの更新だけを行います（composer.json は変えていません）。');
            return null;
        }

        $this->line('The steps / 実行する手順:');
        foreach ($this->composerUpgradePlan($changes, true, false) as $line) {
            $this->line('  - ' . $line);
        }
        return $this->runComposerUpgrade($runner, $changes, $new, true, false);
    }

    /**
     * Run the Laravel 11+ skeleton migrations (0001_01_01_*) that find their tables already there,
     * e.g. a v6 backup restored into a fresh v7 install, so that `migrate` does not stop on them. The other migrations of the
     * skeleton (jobs, personal_access_tokens...) too, after a backup of an older version was imported over the database.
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
