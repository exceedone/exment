<?php

namespace Exceedone\Exment\Services\Meili;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\QueueWorker;

/**
 * The state of the full-text search (Meilisearch) in plain words, for the settings page
 * (ISS02836): each check is ok, warn or ng, with what to do when it is not ok. Nothing here
 * changes anything; a check that cannot run says so (it never throws).
 */
class MeiliStatus
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const NG = 'ng';

    /** @var \Closure|null for the tests: fn () => [healthy(bool), stats(array|Throwable)] */
    public static $probe = null;

    /**
     * The checks in their order: sdk, host, reach, key, index, worker, pdf.
     *
     * @return array<int, array{key: string, state: string, text: string, hint: string}>
     */
    public static function checks(): array
    {
        $checks = [];
        $add = function (string $key, string $state, array $params = []) use (&$checks) {
            $checks[] = [
                'key' => $key,
                'state' => $state,
                'text' => strval(exmtrans("meili_status.check.$key.$state", $params)),
                'hint' => $state === static::OK ? '' : strval(exmtrans("meili_status.hint.$key.$state", $params)),
            ];
        };

        if (!class_exists(\Meilisearch\Client::class)) {
            $add('sdk', static::NG);
            return $checks;
        }
        $host = strval(config('meilisearch.host'));
        if ($host === '') {
            $add('host', static::NG);
            return $checks;
        }
        // the address as shown to the administrator of the site (a host of the server: hidden)
        $host = static::shownHost();
        $add('host', boolval(System::meili_global_search()) ? static::OK : static::WARN, ['host' => $host]);

        [$healthy, $stats] = static::probe();
        if (!$healthy) {
            $add('reach', static::NG, ['host' => $host]);
            return $checks;
        }
        $add('reach', static::OK, ['host' => $host]);

        if ($stats instanceof \Throwable) {
            // /health answers without the key: reading the stats is the first call that needs it
            $add('key', static::NG);
            return $checks;
        }
        $add('key', static::OK);

        $docs = intval($stats['numberOfDocuments'] ?? 0);
        $tables = static::searchableTables();
        if ($docs === 0 && $tables > 0) {
            $add('index', static::WARN, ['index' => strval(config('meilisearch.index'))]);
        } else {
            $add('index', boolval($stats['isIndexing'] ?? false) ? static::WARN . '_indexing' : static::OK, [
                'index' => strval(config('meilisearch.index')), 'docs' => number_format($docs), 'tables' => $tables,
            ]);
        }

        $worker = QueueWorker::state();
        if (\Exceedone\Exment\Services\QueueByCron::enabled()) {
            // the queue run by cron (no resident worker): said so; it needs a queue (not "sync")
            $add('worker', $worker === 'unused' ? static::WARN . '_cronsync' : match ($worker) {
                'ok' => static::OK . '_cron',
                'stale' => static::NG . '_cron',
                default => static::WARN . '_cron',
            });
        } else {
            $add('worker', match ($worker) {
                'ok' => static::OK,
                'stale' => static::NG,
                default => static::WARN, // unknown: none sent yet; unused: the queue is "sync"
            } . ($worker === 'unused' ? '_sync' : ''));
        }

        $pdf = \Exceedone\Exment\Services\FileServer\TextExtractor::pdftotextPath();
        $add('pdf', $pdf !== null ? static::OK : static::WARN);

        return $checks;
    }

    /**
     * Whether the address of Meilisearch is shown on the pages of the site: when the site set it
     * itself (the settings page), or when the operator of the server allows it
     * (exment.meili_show_host, e.g. in /etc/exment/exment.php). A host the server gives (.env, the
     * operator's file) is hidden otherwise: on a shared service it is the address of a server
     * inside, not for the administrators of the sites.
     */
    public static function hostShown(): bool
    {
        if (boolval(config('exment.meili_show_host', false))) {
            return true;
        }
        return static::siteHost() !== '';
    }

    /** The address as the pages show it: the host, or a word saying that the server sets it. */
    public static function shownHost(): string
    {
        return static::hostShown() ? strval(config('meilisearch.host')) : strval(exmtrans('meili_status.host_hidden'));
    }

    /** The address the site saved itself on the settings page ('' when none). */
    public static function siteHost(): string
    {
        try {
            return trim(strval(\DB::table(\Exceedone\Exment\Enums\SystemTableName::SYSTEM)->where('system_name', 'meili_host')->value('system_value')));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * The worst state of the checks (ng, warn, else ok).
     *
     * @param array<int, array{key: string, state: string, text: string, hint: string}> $checks
     */
    public static function overall(array $checks): string
    {
        $states = array_map(fn ($check) => explode('_', $check['state'])[0], $checks);
        return in_array(static::NG, $states, true) ? static::NG : (in_array(static::WARN, $states, true) ? static::WARN : static::OK);
    }

    /** The tables searched (full-text search on). */
    public static function searchableTables(): int
    {
        try {
            return CustomTable::searchEnabled()->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Rebuild the index: the settings of the index, then each table searched, on the queue (in the
     * request itself when the queue is "sync"). Returns how many tables were sent.
     */
    public static function reindex(): int
    {
        \Exceedone\Exment\Jobs\ApplyMeiliSettingsJob::dispatch();
        $count = 0;
        foreach (CustomTable::searchEnabled()->get() as $table) {
            \Exceedone\Exment\Jobs\ReindexMeiliTableJob::dispatchUnlessBlocking($table->table_name);
            $count++;
        }
        return $count;
    }

    /** Meilisearch answered that the index is not there (so the key was accepted). */
    public static function isIndexNotFound(\Throwable $e): bool
    {
        return $e instanceof \Meilisearch\Exceptions\ApiException && $e->httpStatus === 404 && $e->errorCode === 'index_not_found';
    }

    /**
     * Whether the server answers, and the stats of the index (or what went wrong reading them).
     *
     * @return array{0: bool, 1: array<string, mixed>|\Throwable}
     */
    protected static function probe(): array
    {
        if (static::$probe instanceof \Closure) {
            return (static::$probe)();
        }
        try {
            $client = MeiliClientFactory::make();
            $service = new MeiliSearchService($client, config('meilisearch.index'));
            if (!$service->isAvailable()) {
                return [false, new \RuntimeException('unreachable')];
            }
            try {
                return [true, (array) $client->index(config('meilisearch.index'))->stats()];
            } catch (\Throwable $e) {
                // a new server (Meilisearch Cloud) has no index yet: the key was right, the index is empty
                if (static::isIndexNotFound($e)) {
                    return [true, ['numberOfDocuments' => 0, 'isIndexing' => false]];
                }
                return [true, $e];
            }
        } catch (\Throwable $e) {
            return [false, $e];
        }
    }
}
