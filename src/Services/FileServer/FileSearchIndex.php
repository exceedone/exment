<?php

namespace Exceedone\Exment\Services\FileServer;

use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Meili\MeiliClientFactory;
use Exceedone\Exment\Services\Meili\MeiliConnection;
use Exceedone\Exment\Services\Meili\MeiliStatus;

/**
 * The name of the index of Meilisearch the folders and files are kept in (ISS03032).
 *
 * In its order:
 *  1. exment.file_server_meili_index (EXMENT_FILE_SERVER_MEILI_INDEX), when it is set;
 *  2. the name this site decided before (the system setting file_server_meili_index);
 *  3. decided now, once, and kept: "exment_files" (the name every site had before) when that
 *     index holds the folders and files of this site, so a site that used it goes on without a
 *     reindex; a name of this site only (MeiliConnection::siteFileIndexName()) otherwise, so two
 *     sites on one Meilisearch do not meet in one index.
 *
 * While Meilisearch cannot be asked, nothing is decided: "exment_files" is answered, as before,
 * and the question is asked again later.
 *
 * Only the name answered here is ever written to or cleared: the index of another name is never
 * touched, not even the one a site leaves behind when it takes a name of its own.
 */
class FileSearchIndex
{
    /** The name every site had before. */
    public const LEGACY = 'exment_files';

    /** How many documents of the index are compared with the folders and files of this site. */
    public const SAMPLE = 20;

    /** The seconds before Meilisearch is asked again after it could not be asked. */
    public const RETRY_SECONDS = 60;

    /**
     * @var \Closure|null for the tests: fn (): ?bool (true: "exment_files" holds the folders and
     * files of this site; false: it does not; null: not known)
     */
    public static $probe = null;

    /** @var int|null when Meilisearch could not be asked, per process */
    protected static ?int $unknownAt = null;

    public static function name(): string
    {
        $override = static::override();
        if ($override !== '') {
            return $override;
        }
        $saved = static::saved();
        if ($saved !== '') {
            return $saved;
        }
        $ours = static::legacyIsOurs();
        if ($ours === null) {
            return static::LEGACY;
        }
        $name = $ours ? static::LEGACY : MeiliConnection::siteFileIndexName();
        static::save($name);
        return $name;
    }

    /** The name set in the config or .env ('' when none): it wins over the name of the site. */
    public static function override(): string
    {
        return trim(strval(config('exment.file_server_meili_index') ?? ''));
    }

    /**
     * The name this site decided ('' when none yet). Read from the table itself: what another
     * process decided a moment ago is seen, not a value kept from before.
     */
    public static function saved(): string
    {
        try {
            return trim(strval(\DB::table(SystemTableName::SYSTEM)->where('system_name', 'file_server_meili_index')->value('system_value') ?? ''));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * From now on, the index of this site only (asked for by the administrator: php artisan
     * exment:file-server-index --site-index). The index used before is left as it is.
     */
    public static function useSiteName(): string
    {
        $name = MeiliConnection::siteFileIndexName();
        static::save($name);
        return $name;
    }

    protected static function save(string $name): void
    {
        try {
            System::file_server_meili_index($name);
        } catch (\Throwable $e) {
            \Log::warning('[FileServer] could not keep the name of the search index: ' . $e->getMessage());
        }
    }

    /**
     * Whether "exment_files" holds the folders and files of this site. Only reads.
     */
    protected static function legacyIsOurs(): ?bool
    {
        if (static::$probe instanceof \Closure) {
            $answer = (static::$probe)();
            return is_bool($answer) ? $answer : null;
        }
        if (isset(static::$unknownAt) && time() - static::$unknownAt < static::RETRY_SECONDS) {
            return null;
        }
        try {
            $index = MeiliClientFactory::make()->index(static::LEGACY);
            try {
                $stats = (array)$index->stats();
            } catch (\Throwable $e) {
                // the key was accepted and the index is not there: nothing to keep
                if (MeiliStatus::isIndexNotFound($e)) {
                    return false;
                }
                throw $e;
            }
            if (intval($stats['numberOfDocuments'] ?? 0) === 0) {
                return false;
            }
            $query = (new \Meilisearch\Contracts\DocumentsQuery())
                ->setFields(['id', 'workspace_id', 'name'])
                ->setLimit(static::SAMPLE);
            $rows = [];
            foreach ($index->getDocuments($query)->getResults() as $row) {
                $rows[] = (array)$row;
            }
            return static::sampleIsOurs($rows);
        } catch (\Throwable $e) {
            static::$unknownAt = time();
            \Log::warning('[FileServer] could not ask Meilisearch which search index to use: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Whether documents of an index are the folders and files of this site: at least half of
     * them have the id, the workspace and the name of a folder or file here. Nothing in a document
     * says which site wrote it, and the ids of two sites are the same small numbers; their
     * workspaces and names are not.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public static function sampleIsOurs(array $rows): bool
    {
        if (count($rows) === 0) {
            return false;
        }
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = intval($row['id'] ?? 0);
        }
        $nodes = FileNode::query()->whereIn('id', $ids)->get(['id', 'workspace_id', 'name'])->keyBy('id');
        $same = 0;
        foreach ($rows as $row) {
            /** @var FileNode|null $node */
            $node = $nodes->get(intval($row['id'] ?? 0));
            if (isset($node) && $node->workspace_id === intval($row['workspace_id'] ?? 0) && $node->name === strval($row['name'] ?? '')) {
                $same++;
            }
        }
        return $same > 0 && $same * 2 >= count($rows);
    }

    /** Forget what this process found (tests). */
    public static function forget(): void
    {
        static::$unknownAt = null;
    }
}
