<?php

namespace Exceedone\Exment\Console;

use Exceedone\Exment\Services\Prepare74;
use Illuminate\Console\Command;

/**
 * Get a site of Exment 7.3 ready for 8.0 (the next major version, first called 7.4): checks the PHP
 * and the database, shows what changes in composer.json for Laravel 13 and the lines of composer
 * to run; with --write, keeps a copy of composer.json and writes the changes. It changes nothing
 * else (composer and the update are run after).
 */
class Prepare74Command extends Command
{
    use CommandTrait;

    /**
     * @var string
     */
    protected $signature = 'exment:prepare-74
        {--write : Keep a copy of composer.json, then write the changes into it}
        {--path= : The composer.json (the one of the site when not given)}';

    /**
     * The same command as exment:prepare-80: the next major version was first called 7.4 and is
     * released as 8.0 (the name exment:prepare-74 stays, the steps already written use it).
     *
     * @var array<int, string>
     */
    protected $aliases = ['exment:prepare-80'];

    /**
     * @var string
     */
    protected $description = 'Get this site ready for Exment 8.0 (also: exment:prepare-80): check the PHP and the database, change composer.json for Laravel 13';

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
        $this->line('Exment 8.0 needs PHP ' . Prepare74::PHP_MIN . ' or later and Laravel 13. / Exment 8.0 には PHP 8.3 以上と Laravel 13 が要ります。');
        $php = PHP_VERSION;
        if (!Prepare74::phpOk($php)) {
            $this->error("This PHP is $php: change the PHP of the server to 8.3 or later first, and check that Exment 7.3 runs on it. Nothing was changed.");
            $this->error("この PHP は $php です。先にサーバーの PHP を 8.3 以上にし、Exment 7.3 が動くことを確かめてください。何も変えていません。");
            $this->line('https://exment.net/docs/ja/update/v8_0_0.html');
            return 1;
        }
        $this->info("PHP $php: OK");

        // 8.0 needs MySQL 8.0 / MariaDB 10.11 / SQL Server 2016 (13.0): checked before composer.json
        // is changed, else the site gets the code of 8.0 that its database cannot run
        $database = Prepare74::database();
        if (($tooOld = Prepare74::databaseTooOld($database)) !== null) {
            foreach (explode("\n", $tooOld) as $line) {
                $this->error($line);
            }
            $this->line('https://exment.net/docs/ja/update/v8_0_0.html');
            return 1;
        }
        if (isset($database)) {
            $this->info("Database {$database['version']}: OK");
        } else {
            $this->warn('The version of the database could not be read: check that it is MySQL 8.0, MariaDB 10.11, SQL Server 2016 or later. / データベースの版を読めませんでした。MySQL 8.0・MariaDB 10.11・SQL Server 2016 以上か確かめてください。');
        }

        // the cache and broadcasting: the names of .env that 8.0 reads otherwise (CACHE_STORE / CACHE_DRIVER)
        // a .env that Dotenv refuses: nothing is told about its names
        // the file Laravel reads (.env, or the one of APP_ENV such as .env.production)
        $env = Prepare74::readEnv(app()->environmentFilePath(), ['CACHE_STORE', 'CACHE_DRIVER', 'BROADCAST_CONNECTION', 'BROADCAST_DRIVER']);
        foreach ($env === null ? [] : Prepare74::envNames($env, ['cache.default' => config('cache.default'), 'broadcasting.default' => config('broadcasting.default')]) as $line) {
            $this->warn($line);
        }

        $path = strval($this->option('path') ?: base_path('composer.json'));
        $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        $json = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($json)) {
            $this->error("$path cannot be read as JSON. Nothing was changed.");
            return 1;
        }

        $plan = Prepare74::plan($json);
        if (count($plan['changes']) === 0 && count($plan['removes']) === 0) {
            $this->info("$path is ready for Exment 8.0: nothing to change. / composer.json はもう 8.0 の形です。");
            $this->line('Next / 次に: composer update -W && php artisan exment:update');
            return 0;
        }

        $rows = [];
        foreach ($plan['changes'] as $change) {
            $to = $change['section'] === 'config.audit.ignore' ? '(ignored)' : $change['to'];
            $rows[] = [$change['section'], $change['package'], $change['from'] === '' ? '(none)' : $change['from'], $to];
        }
        foreach ($plan['removes'] as $remove) {
            $rows[] = [$remove['section'], $remove['package'], strval($json[$remove['section']][$remove['package']] ?? ''), '(removed)'];
        }
        $this->table(['section', 'package', 'now', 'for 8.0'], $rows);
        if (in_array(Prepare74::SAML_OLD, array_column($plan['removes'], 'package'), true)) {
            $this->line('SAML: ' . Prepare74::SAML_OLD . ' is taken out and ' . Prepare74::SAML . ' ' . Prepare74::PACKAGES[Prepare74::SAML] . ' is used (Exment 8.0 uses php-saml 4). / SAML は ' . Prepare74::SAML_OLD . ' を外し、' . Prepare74::SAML . ' ' . Prepare74::PACKAGES[Prepare74::SAML] . ' を使います（Exment 8.0 は php-saml 4 を使います）。');
        }

        foreach ($plan['changes'] as $change) {
            if ($change['section'] === 'config.platform') {
                $this->warn("composer.json has \"config\": {\"platform\": {\"php\": \"{$change['from']}\"}}: composer takes the PHP as {$change['from']} and stops on the packages of 8.0, so it is set to {$change['to']}. / composer.json の config.platform.php が {$change['from']} のため、composer が PHP を {$change['from']} とみなして止まります。{$change['to']} にします。");
            }
            if ($change['section'] === 'config.audit.ignore') {
                $this->warn('Composer 2.9 or later does not install the PDF library tecnickcom/tcpdf 6 that Exment uses (advisory ' . Prepare74::AUDIT_IGNORE . ': Exment does not use the feature it is about), so it is added to config.audit.ignore. / Composer 2.9 以上は、Exment が使う PDF のライブラリー tecnickcom/tcpdf 6 を入れません（' . Prepare74::AUDIT_IGNORE . '。Exment はこの機能を使いません）。config.audit.ignore に足します。');
            }
        }

        if (count($plan['added']) > 0) {
            $this->warn('Packages this site added: check that each supports Laravel 13 (else composer stops on it) / このサイトが足したパッケージです。Laravel 13 に対応した版か確かめてください:');
            foreach ($plan['added'] as $package) {
                $this->warn("  $package: " . strval($json['require'][$package] ?? ''));
            }
        }

        if (!boolval($this->option('write'))) {
            $this->line('');
            $this->line('Nothing was changed. To write these changes into composer.json (a copy is kept): / まだ何も変えていません。composer.json を書きかえるには（控えを残します）:');
            $this->line('  php artisan exment:prepare-74 --write');
            $this->line('Or run these lines yourself / または、次を自分で実行します:');
            foreach (Prepare74::commands($plan) as $line) {
                $this->line("  $line");
            }
            return 0;
        }

        $backup = $path . '.before-8.0-' . date('YmdHis');
        if (!@copy($path, $backup)) {
            $this->error("A copy of $path could not be made ($backup). Nothing was changed.");
            return 1;
        }
        if (@file_put_contents($path, Prepare74::encode(Prepare74::apply($json, $plan))) === false) {
            $this->error("$path could not be written. Nothing was changed (the copy: $backup).");
            return 1;
        }
        $this->info("Written: $path (the copy before: $backup) / 書きかえました（前の控え: {$backup}）");
        $this->line('Next, take a backup of the database and the folder, then run / 次に、データベースとフォルダーのバックアップを取ってから、実行します:');
        $this->line('  composer update -W');
        $this->line('  php artisan exment:update');
        $this->line("To go back / 元に戻すとき: cp $backup $path && composer update");
        return 0;
    }
}
