<?php

namespace Exceedone\Exment\Services;

use Carbon\Carbon;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\DocumentVersion;
use Exceedone\Exment\Model\File as ExmentFile;
use Exceedone\Exment\Model\FileNode;
use Exceedone\Exment\Model\FileNodeVersion;
use Exceedone\Exment\Model\FileWorkspace;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\FileServer\Governance;
use Exceedone\Exment\Services\FileServer\Library;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * The older versions of the attachments thinned out by themselves, to make the files smaller
 * (ISS02982, stage 1), as "version history limits" of SharePoint. Off until the feature is used.
 *
 * - The policy (System "version_thinning"):
 *   - auto (recommended): the newer, the more are kept: all of the last 30 days, one an hour up to
 *     60 days, one a day up to 180 days, one a week before;
 *   - count: the newest N;
 *   - days: none older than N days (0: none is removed).
 *   The newest older version, the versions marked "keep" and at most "max" versions are always
 *   the rule: the newest and the marked ones are never removed, and no more than "max" are kept.
 * - Every night, a part of them (at most "batch"): first to the trash (not seen in the list of the
 *   versions, can be brought back), then deleted with their files after "trash_days".
 * - A preview tells first how many versions and how many bytes would go.
 * - Each night is recorded (System "version_thinning_log": when, the policy, how many, how much).
 *
 * A table (its option version_policy) and a folder of the file server (the nearest above a file)
 * may have their own policy over the one of the site: keep all, or auto / count / days (stage 2a).
 *
 * The versions of the files of the file server (file_node_versions) are thinned out by the same
 * policy (stage 2c): never the current version, nor those of a file under a legal hold or kept by
 * the retention of its workspace; their trash and their mark are the same.
 */
class VersionThinning
{
    public const FEATURE = 'version_thinning';

    public const MODES = ['auto', 'count', 'days'];

    public const DEFAULTS = [
        'mode' => 'auto',
        'count' => 10,
        'days' => 365,
        'max' => 500,
        'batch' => 2000,
        'trash_days' => 30,
        // the older versions to STANDARD_IA on S3 after these days (0: never; 90 recommended)
        'ia_days' => 0,
    ];

    /** The steps of the automatic policy: up to these days old, one version in a span of these seconds (0: all). */
    public const AUTO_STEPS = [
        [30, 0],
        [60, 3600],
        [180, 86400],
        [PHP_INT_MAX, 604800],
    ];

    /** The runs kept in the record. */
    public const LOG_ROWS = 60;

    /** The sizes of at most this many files are read for a preview (beyond: an estimate). */
    public const SIZE_SAMPLE = 2000;

    public static function enabled(): bool
    {
        return Features::enabled(static::FEATURE) && static::ready();
    }

    /**
     * The columns of the trash and of the mark are there (after the migration).
     */
    public static function ready(): bool
    {
        if (static::$ready === null) {
            static::$ready = Schema::hasTable('document_versions') && Schema::hasColumn('document_versions', 'trashed_at');
        }
        return static::$ready;
    }

    /** @var bool|null per request */
    protected static $ready = null;

    public static function reset(): void
    {
        static::$ready = null;
        static::$fileReady = null;
        static::$folderReady = null;
        static::$workspaceReady = null;
        static::$sizeReady = null;
    }

    /**
     * @return array{mode: string, count: int, days: int, max: int, batch: int, trash_days: int, ia_days: int}
     */
    public static function settings(): array
    {
        $value = System::version_thinning();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        $value = is_array($value) ? $value : [];
        return [
            'mode' => in_array($value['mode'] ?? null, static::MODES, true) ? strval($value['mode']) : static::DEFAULTS['mode'],
            'count' => max(1, min(10000, intval($value['count'] ?? static::DEFAULTS['count']))),
            'days' => max(0, min(36500, intval($value['days'] ?? static::DEFAULTS['days']))),
            'max' => max(1, min(10000, intval($value['max'] ?? static::DEFAULTS['max']))),
            'batch' => max(1, min(100000, intval($value['batch'] ?? static::DEFAULTS['batch']))),
            'trash_days' => max(1, min(3650, intval($value['trash_days'] ?? static::DEFAULTS['trash_days']))),
            'ia_days' => max(0, min(3650, intval($value['ia_days'] ?? static::DEFAULTS['ia_days']))),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        $merged = array_merge(static::settings(), array_intersect_key($values, static::DEFAULTS));
        System::version_thinning($merged);
        System::version_thinning(static::settings());
    }

    /**
     * The policy of a table or a folder (ISS02982, stage 2a) over the one of the site:
     * - inherit: the policy of the site (kept as no policy at all)
     * - keep_all: none of its versions is removed (no maximum either)
     * - auto, count, days: its own policy, with its own count, days and maximum
     */
    public const POLICY_MODES = ['inherit', 'keep_all', 'auto', 'count', 'days'];

    /**
     * A policy as it may be kept: null for "inherit" (or nothing that reads as a policy).
     *
     * @return array{mode: string, count?: int, days?: int, max?: int}|null
     */
    public static function normalizePolicy(mixed $value): ?array
    {
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: 'null', true);
        if (!is_array($value) || !in_array($value['mode'] ?? null, static::POLICY_MODES, true) || $value['mode'] === 'inherit') {
            return null;
        }
        if ($value['mode'] === 'keep_all') {
            return ['mode' => 'keep_all'];
        }
        $site = static::settings();
        return [
            'mode' => strval($value['mode']),
            // a value that is not a number is the site's (not 0, which would be the strongest)
            'count' => max(1, min(10000, intval(is_numeric($value['count'] ?? null) ? $value['count'] : $site['count']))),
            'days' => max(0, min(36500, intval(is_numeric($value['days'] ?? null) ? $value['days'] : $site['days']))),
            'max' => max(1, min(10000, intval(is_numeric($value['max'] ?? null) ? $value['max'] : $site['max']))),
        ];
    }

    /**
     * The policy that applies: the one of the site with that of a table or a folder over it;
     * null when nothing may be removed (keep_all).
     *
     * @param array<string, mixed> $settings the policy of the site (settings())
     * @param array<string, mixed>|null $policy normalizePolicy()
     * @return array<string, mixed>|null
     */
    public static function effective(array $settings, ?array $policy): ?array
    {
        if (is_null($policy)) {
            return $settings;
        }
        if ($policy['mode'] === 'keep_all') {
            return null;
        }
        return array_merge($settings, $policy);
    }

    /**
     * The policy of a table (custom_tables.options.version_policy), null for "inherit".
     *
     * It reads the table each time (a save changes it):
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    public static function tablePolicy(?string $tableName): ?array
    {
        if (is_null($tableName) || $tableName === '') {
            return null;
        }
        $table = \Exceedone\Exment\Model\CustomTable::getEloquent($tableName);
        return isset($table) ? static::normalizePolicy($table->getOption('version_policy')) : null;
    }

    /**
     * Keep the policies of tables: table name => policy ("inherit" removes it).
     *
     * @param array<string, mixed> $policies
     */
    public static function saveTablePolicies(array $policies): void
    {
        foreach ($policies as $tableName => $value) {
            $table = \Exceedone\Exment\Model\CustomTable::getEloquent(strval($tableName));
            if (!isset($table)) {
                continue;
            }
            $policy = static::normalizePolicy($value);
            if (json_encode($policy) === json_encode(static::normalizePolicy($table->getOption('version_policy')))) {
                continue;
            }
            $table->setOption('version_policy', $policy);
            $table->save();
        }
    }

    /**
     * The policy of the nearest folder above a file of the file server (or of the folder itself)
     * that has one, null for "inherit" (the policy of the site).
     *
     * @param array<int, array<string, mixed>|null>|null $known folder id => its policy as found: the
     *        night passes one, so the folders above the files of one folder are read once, not once a file
     * @return array<string, mixed>|null
     */
    public static function folderPolicy(FileNode $node, ?array &$known = null): ?array
    {
        if (!static::folderPoliciesReady()) {
            return null;
        }
        // by the id first: a folder already known is not read again (a file of a known folder costs
        // no query at all)
        $id = $node->isFolder() ? intval($node->id) : intval($node->parent_id);
        $current = $node->isFolder() ? $node : null;
        $seen = [];
        $found = null;
        for ($i = 0; $i < 64 && $id > 0; $i++) {
            if (is_array($known) && array_key_exists($id, $known)) {
                $found = $known[$id];
                break;
            }
            $current = (isset($current) && intval($current->id) === $id) ? $current : FileNode::query()->find($id);
            if (!isset($current)) {
                break;
            }
            $seen[] = $id;
            $found = static::normalizePolicy($current->version_policy);
            if (!is_null($found)) {
                break;
            }
            $id = intval($current->parent_id);
            $current = null;
        }
        if (is_array($known)) {
            foreach ($seen as $id) {
                $known[$id] = $found;
            }
        }
        return $found;
    }

    /**
     * The folders of the file server have the column of the policy (after the migration).
     */
    public static function folderPoliciesReady(): bool
    {
        if (static::$folderReady === null) {
            static::$folderReady = Schema::hasTable('file_nodes') && Schema::hasColumn('file_nodes', 'version_policy');
        }
        return static::$folderReady;
    }

    /** @var bool|null per request */
    protected static $folderReady = null;

    /**
     * The policy of a workspace of the file server (file_workspaces.version_policy), null for
     * "inherit" (the site's) or before the column is there (ISS02982: the files at the top of a
     * workspace, and those under folders with no policy).
     *
     * @return array<string, mixed>|null
     */
    public static function workspacePolicy(?FileWorkspace $workspace): ?array
    {
        if (!isset($workspace) || !static::workspacePoliciesReady()) {
            return null;
        }
        return static::normalizePolicy($workspace->getAttribute('version_policy'));
    }

    /**
     * The policy for the versions of a file of the file server: the nearest folder above it that
     * has one, then its workspace, then (null) the site. $source is set to "folder", "workspace"
     * or "site".
     *
     * @param array<int, array<string, mixed>|null>|null $known as for folderPolicy()
     * @return array<string, mixed>|null
     */
    public static function fileServerPolicy(FileNode $node, ?array &$known = null, ?string &$source = null): ?array
    {
        $policy = static::folderPolicy($node, $known);
        if (!is_null($policy)) {
            $source = 'folder';
            return $policy;
        }
        $policy = static::workspacePolicy($node->workspace);
        $source = is_null($policy) ? 'site' : 'workspace';
        return $policy;
    }

    /**
     * The workspaces of the file server have the column of the policy (after the migration).
     */
    public static function workspacePoliciesReady(): bool
    {
        if (static::$workspaceReady === null) {
            static::$workspaceReady = Schema::hasTable('file_workspaces') && Schema::hasColumn('file_workspaces', 'version_policy');
        }
        return static::$workspaceReady;
    }

    /** @var bool|null per request */
    protected static $workspaceReady = null;

    /**
     * The older versions kept by the policy while the feature is used: replacing a file removes
     * only those beyond "max" (the night does the rest); the setting of the server otherwise. With
     * the policy of a table or a folder ($policy, normalizePolicy()), its maximum.
     *
     * @param array<string, mixed>|null $policy
     */
    public static function replaceLimit(?array $policy = null): ?int
    {
        if (!static::enabled()) {
            return null;
        }
        // the policy of a table or a folder over the one of the site; "keep all": no maximum
        $effective = static::effective(static::settings(), $policy);
        return is_null($effective) ? PHP_INT_MAX : intval($effective['max']);
    }

    /**
     * Which versions of one attachment the policy removes.
     *
     * @param array<int, array{id: int, created_at: Carbon|string|null, keep?: bool}> $versions the older versions, the newest first
     * @param array<string, mixed> $settings mode, count, days, max (as settings())
     * @return array<int, int> the ids to remove
     */
    public static function plan(array $versions, array $settings, ?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $mode = strval($settings['mode'] ?? static::DEFAULTS['mode']);
        $count = intval($settings['count'] ?? static::DEFAULTS['count']);
        $days = intval($settings['days'] ?? static::DEFAULTS['days']);
        $max = intval($settings['max'] ?? static::DEFAULTS['max']);
        $kept = [];
        $remove = [];
        $seen = [];
        foreach (array_values($versions) as $i => $version) {
            $id = intval($version['id']);
            $at = $version['created_at'] instanceof Carbon ? $version['created_at'] : (isset($version['created_at']) ? Carbon::parse(strval($version['created_at'])) : $now);
            // the newest and the marked ones stay, whatever the policy
            if ($i === 0 || boolval($version['keep'] ?? false)) {
                $kept[] = ['id' => $id, 'fixed' => true];
                continue;
            }
            $keep = true;
            switch ($mode) {
                case 'count':
                    $keep = count($kept) < $count;
                    break;
                case 'days':
                    $keep = $days === 0 || $at->greaterThanOrEqualTo($now->copy()->subDays($days));
                    break;
                default:
                    $age = max(0, $now->getTimestamp() - $at->getTimestamp());
                    foreach (static::AUTO_STEPS as $step => [$days, $span]) {
                        if ($age > $days * 86400) {
                            continue;
                        }
                        if ($span > 0) {
                            // one in each span: the newest of it (the versions come the newest first)
                            $key = $step . ':' . intdiv($at->getTimestamp(), $span);
                            $keep = !isset($seen[$key]);
                            $seen[$key] = true;
                        }
                        break;
                    }
            }
            if ($keep) {
                $kept[] = ['id' => $id, 'fixed' => false];
            } else {
                $remove[] = $id;
            }
        }
        // at most "max": the oldest of those not fixed go
        $over = count($kept) - $max;
        for ($i = count($kept) - 1; $i >= 0 && $over > 0; $i--) {
            if (!$kept[$i]['fixed']) {
                $remove[] = $kept[$i]['id'];
                $over--;
            }
        }
        return $remove;
    }

    /**
     * How many versions the last candidates()/fileCandidates() took by whose policy: "site",
     * "table:<table name>", "folder" or "workspace" (stage 2a: the record says which policy removed them).
     *
     * @var array<string, int>
     */
    protected static array $sources = [];

    /** @param array<string, mixed>|null $policy the policy of the table or the folder, if any */
    protected static function countSource(string $key, ?array $policy): void
    {
        $key = is_null($policy) ? 'site' : $key;
        static::$sources[$key] = (static::$sources[$key] ?? 0) + 1;
    }

    /**
     * The versions the policy would remove now (at most $limit): id => file uuid.
     *
     * @param array<string, mixed>|null $settings
     * @param array<string, mixed>|null $tablePolicies table name => policy, to count before they are saved
     * @return array<int, string>
     */
    public static function candidates(?array $settings = null, ?int $limit = null, ?Carbon $now = null, ?array $tablePolicies = null): array
    {
        $settings = $settings ?? static::settings();
        $out = [];
        $own = [];
        // the policy of the table of an attachment (stage 2a); $tablePolicies: to count before saving
        $policies = [];
        $policyOf = function (?string $table) use (&$policies, &$own, $tablePolicies, $settings) {
            $table = strval($table);
            if (!array_key_exists($table, $policies)) {
                $policy = !is_null($tablePolicies) && array_key_exists($table, $tablePolicies) ? static::normalizePolicy($tablePolicies[$table]) : static::tablePolicy($table);
                $policies[$table] = static::effective($settings, $policy);
                $own[$table] = $policy;
            }
            return $policies[$table];
        };
        $documentIds = DocumentVersion::query()->whereNull('trashed_at')
            ->groupBy('document_id')->havingRaw('COUNT(*) > 1')->orderBy('document_id')->pluck('document_id');
        foreach ($documentIds->chunk(200) as $chunk) {
            $rows = DocumentVersion::query()->whereNull('trashed_at')->whereIn('document_id', $chunk->all())
                ->orderBy('document_id')->orderByDesc('version_no')->get(['id', 'document_id', 'file_uuid', 'created_at', 'keep']);
            $tables = static::tablesOfDocuments($chunk->all());
            foreach ($rows->groupBy('document_id') as $documentId => $versions) {
                $table = $tables[intval($documentId)] ?? null;
                $effective = $policyOf($table);
                if (is_null($effective)) {
                    continue;
                }
                $list = $versions->map(fn (DocumentVersion $v) => ['id' => intval($v->id), 'created_at' => $v->created_at, 'keep' => boolval($v->keep)])->values()->all();
                $uuids = $versions->pluck('file_uuid', 'id');
                foreach (static::plan($list, $effective, $now) as $id) {
                    $out[$id] = strval($uuids[$id]);
                    static::countSource('table:' . strval($table), $own[strval($table)] ?? null);
                    if (isset($limit) && count($out) >= $limit) {
                        return $out;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The tables of attachments: document id => table name (an attachment no longer there: none).
     *
     * @param array<int, mixed> $documentIds
     * @return array<int, string>
     */
    protected static function tablesOfDocuments(array $documentIds): array
    {
        try {
            $model = getModelName(\Exceedone\Exment\Enums\SystemTableName::DOCUMENT);
            return $model::query()->withoutGlobalScopes()->whereIn('id', $documentIds)->pluck('parent_type', 'id')
                ->mapWithKeys(fn ($type, $id) => [intval($id) => strval($type)])->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * The older versions of the files of the file server the policy would remove now (at most
     * $limit): id => size (ISS02982, stage 2c). The current version of a file is never one, nor
     * the versions of a file under a legal hold or still kept by the retention of its workspace.
     *
     * @param array<string, mixed>|null $settings
     * @return array<int, int>
     */
    public static function fileCandidates(?array $settings = null, ?int $limit = null, ?Carbon $now = null): array
    {
        if (!static::fileServerReady()) {
            return [];
        }
        $settings = $settings ?? static::settings();
        $out = [];
        $known = [];
        // the current one and the newest older one always stay: a file with 3 versions or more
        $nodeIds = FileNodeVersion::query()->whereNull('trashed_at')
            ->groupBy('node_id')->havingRaw('COUNT(*) > 2')->orderBy('node_id')->pluck('node_id');
        foreach ($nodeIds->chunk(200) as $chunk) {
            $nodes = FileNode::query()->with('workspace')->whereIn('id', $chunk->all())->get()->keyBy('id');
            $rows = FileNodeVersion::query()->whereNull('trashed_at')->whereIn('node_id', $chunk->all())
                ->orderBy('node_id')->orderByDesc('version_no')->get(['id', 'node_id', 'size', 'created_at', 'keep']);
            foreach ($rows->groupBy('node_id') as $nodeId => $versions) {
                /** @var FileNode|null $node */
                $node = $nodes->get($nodeId);
                $workspace = isset($node) ? $node->workspace : null;
                if (!isset($node, $workspace) || Governance::isHeld($workspace, $node) || Governance::retainedUntil($workspace, $node) !== null) {
                    continue;
                }
                // the policy of the nearest folder above (stage 2a), then of the workspace
                $source = 'site';
                $folderPolicy = static::fileServerPolicy($node, $known, $source);
                $effective = static::effective($settings, $folderPolicy);
                if (is_null($effective)) {
                    continue;
                }
                $older = $versions->filter(fn (FileNodeVersion $v) => intval($v->id) !== intval($node->current_version_id));
                $list = $older->map(fn (FileNodeVersion $v) => ['id' => intval($v->id), 'created_at' => $v->created_at, 'keep' => boolval($v->keep)])->values()->all();
                $sizes = $older->pluck('size', 'id');
                foreach (static::plan($list, $effective, $now) as $id) {
                    $out[$id] = intval($sizes[$id]);
                    static::countSource($source, $folderPolicy);
                    if (isset($limit) && count($out) >= $limit) {
                        return $out;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The versions of the file server have the columns of the trash and of the mark (after the migration).
     */
    public static function fileServerReady(): bool
    {
        if (static::$fileReady === null) {
            static::$fileReady = Schema::hasTable('file_node_versions') && Schema::hasColumn('file_node_versions', 'trashed_at');
        }
        return static::$fileReady;
    }

    /** @var bool|null per request */
    protected static $fileReady = null;

    /**
     * What the policy would remove now: versions, attachments and bytes (an estimate past SIZE_SAMPLE
     * files); the versions of the file server apart (their sizes are kept, nothing estimated).
     *
     * @param array<string, mixed>|null $settings
     * @param array<string, mixed>|null $tablePolicies table name => policy, to count before they are saved
     * @return array{versions: int, documents: int, bytes: int, estimated: bool, nights: int, file_versions: int, files: int, file_bytes: int}
     */
    public static function preview(?array $settings = null, ?Carbon $now = null, ?array $tablePolicies = null): array
    {
        $settings = $settings ?? static::settings();
        $candidates = static::candidates($settings, null, $now, $tablePolicies);
        $count = count($candidates);
        $sample = array_slice($candidates, 0, static::SIZE_SAMPLE, true);
        $bytes = static::bytes(array_values($sample));
        $documents = $count === 0 ? 0 : DocumentVersion::query()->whereIn('id', array_keys($candidates))->distinct()->count('document_id');
        $fileCandidates = static::fileCandidates($settings, null, $now);
        $files = count($fileCandidates) === 0 ? 0 : FileNodeVersion::query()->whereIn('id', array_keys($fileCandidates))->distinct()->count('node_id');
        return [
            'versions' => $count,
            'documents' => $documents,
            'bytes' => $count > count($sample) && count($sample) > 0 ? intval($bytes / count($sample) * $count) : $bytes,
            'estimated' => $count > count($sample),
            'nights' => intval(ceil(($count + count($fileCandidates)) / max(1, intval($settings['batch'] ?? static::DEFAULTS['batch'])))),
            'file_versions' => count($fileCandidates),
            'files' => $files,
            'file_bytes' => intval(array_sum($fileCandidates)),
        ];
    }

    /**
     * Thin out (to the trash, at most "batch" in all: the attachments first, then the file
     * server), then empty the trash of the days past.
     *
     * @return array{trashed: int, bytes: int, purged: int, file_trashed: int, file_bytes: int, file_purged: int, ia: int}
     */
    public static function run(?int $by = null, ?Carbon $now = null): array
    {
        $now = $now ?? Carbon::now();
        $at = $now->format('Y-m-d H:i:s');
        $settings = static::settings();
        static::$sources = [];
        $candidates = static::candidates($settings, $settings['batch'], $now);
        $bytes = static::bytes(array_values($candidates));
        foreach (array_chunk(array_keys($candidates), 500) as $ids) {
            DocumentVersion::query()->whereIn('id', $ids)->whereNull('trashed_at')->update(['trashed_at' => $at]);
        }
        $left = $settings['batch'] - count($candidates);
        $fileCandidates = $left > 0 ? static::fileCandidates($settings, $left, $now) : [];
        foreach (array_chunk(array_keys($fileCandidates), 500) as $ids) {
            FileNodeVersion::query()->whereIn('id', $ids)->whereNull('trashed_at')->update(['trashed_at' => $at]);
        }
        $purged = static::purge($settings, $now);
        $filePurged = static::purgeFiles($settings, $now);
        // the older versions to a cheaper storage class on S3 (stage 2d)
        $ia = static::moveToIa($settings, $now);
        $result = [
            'trashed' => count($candidates), 'bytes' => $bytes, 'purged' => $purged,
            'file_trashed' => count($fileCandidates), 'file_bytes' => intval(array_sum($fileCandidates)), 'file_purged' => $filePurged,
            'ia' => $ia,
        ];
        if ($result['trashed'] > 0 || $purged > 0 || $result['file_trashed'] > 0 || $filePurged > 0 || $ia > 0 || isset($by)) {
            // by whose policy (stage 2a): the site's, a table's, a folder's
            static::record(array_merge($result, ['at' => $at, 'mode' => $settings['mode'], 'by' => $by, 'sources' => static::$sources]));
        }
        // the storage page (stage 2b): the sizes not known yet, a part each night, then the count
        static::fillSizes();
        static::makeStats($now);
        return $result;
    }

    /**
     * Delete for good the versions in the trash for more than "trash_days" (their files too).
     *
     * @param array<string, mixed>|null $settings
     */
    public static function purge(?array $settings = null, ?Carbon $now = null): int
    {
        $settings = $settings ?? static::settings();
        $before = ($now ?? Carbon::now())->copy()->subDays(intval($settings['trash_days']));
        $versions = DocumentVersion::query()->whereNotNull('trashed_at')->where('trashed_at', '<', $before->format('Y-m-d H:i:s'))
            ->orderBy('id')->limit(intval($settings['batch']))->get();
        foreach ($versions as $version) {
            DocumentVersionService::deleteVersion($version);
        }
        return $versions->count();
    }

    /**
     * The same for the versions of the file server: the bytes, the thumbnail and the preview go too.
     *
     * @param array<string, mixed>|null $settings
     */
    public static function purgeFiles(?array $settings = null, ?Carbon $now = null): int
    {
        if (!static::fileServerReady()) {
            return 0;
        }
        $settings = $settings ?? static::settings();
        $before = ($now ?? Carbon::now())->copy()->subDays(intval($settings['trash_days']));
        $versions = FileNodeVersion::query()->whereNotNull('trashed_at')->where('trashed_at', '<', $before->format('Y-m-d H:i:s'))
            ->orderBy('id')->limit(intval($settings['batch']))->get();
        foreach ($versions as $version) {
            Library::deleteVersionFiles($version);
            $version->delete();
        }
        return $versions->count();
    }

    /**
     * Bring the versions in the trash back (of one attachment, or all: the file server too).
     */
    public static function restore(?int $documentId = null, ?int $by = null): int
    {
        $query = DocumentVersion::query()->whereNotNull('trashed_at');
        if (isset($documentId)) {
            $query->where('document_id', $documentId);
        }
        $count = $query->update(['trashed_at' => null]);
        if (!isset($documentId) && static::fileServerReady()) {
            $count += FileNodeVersion::query()->whereNotNull('trashed_at')->update(['trashed_at' => null]);
        }
        if ($count > 0) {
            static::record(['at' => Carbon::now()->format('Y-m-d H:i:s'), 'mode' => 'restore', 'trashed' => 0, 'bytes' => 0, 'purged' => 0, 'restored' => $count, 'by' => $by]);
        }
        return $count;
    }

    /**
     * The versions in the trash now (the attachments, the file server), and the day the oldest
     * of them is deleted.
     *
     * @return array{count: int, file_count: int, next_purge: string|null}
     */
    public static function trash(): array
    {
        $query = DocumentVersion::query()->whereNotNull('trashed_at');
        $count = (clone $query)->count();
        $oldest = (clone $query)->min('trashed_at');
        $fileCount = 0;
        if (static::fileServerReady()) {
            $files = FileNodeVersion::query()->whereNotNull('trashed_at');
            $fileCount = (clone $files)->count();
            $fileOldest = (clone $files)->min('trashed_at');
            if (isset($fileOldest) && (!isset($oldest) || strval($fileOldest) < strval($oldest))) {
                $oldest = $fileOldest;
            }
        }
        return [
            'count' => $count,
            'file_count' => $fileCount,
            'next_purge' => isset($oldest) ? Carbon::parse(strval($oldest))->addDays(static::settings()['trash_days'])->toDateString() : null,
        ];
    }

    /**
     * Mark a version "keep" (never removed by the policy) or not: of an attachment, or of a file
     * of the file server.
     *
     * @param DocumentVersion|FileNodeVersion $version
     */
    public static function mark($version, bool $keep): void
    {
        $version->keep = $keep;
        $version->save();
    }

    /** The sizes of the older versions read at most this many at a time (fillSizes()). */
    public const SIZE_FILL = 5000;

    /** The months kept in the record of what went (version_thinning_monthly). */
    public const MONTHS = 24;

    /**
     * The older versions of the attachments have the column of their size (after the migration).
     */
    public static function sizeReady(): bool
    {
        if (static::$sizeReady === null) {
            static::$sizeReady = Schema::hasTable('document_versions') && Schema::hasColumn('document_versions', 'size');
        }
        return static::$sizeReady;
    }

    /** @var bool|null per request */
    protected static $sizeReady = null;

    /**
     * The size of the older versions not known yet (made before the column), a part at a time:
     * read from the disk (a file not there: 0). The number filled.
     */
    public static function fillSizes(?int $limit = null): int
    {
        if (!static::sizeReady()) {
            return 0;
        }
        $versions = DocumentVersion::query()->whereNull('size')->orderBy('id')->limit($limit ?? static::SIZE_FILL)->get(['id', 'file_uuid']);
        foreach ($versions as $version) {
            DocumentVersion::query()->whereKey($version->id)->update(['size' => static::bytes([strval($version->file_uuid)])]);
        }
        return $versions->count();
    }

    /**
     * The storage the older versions take (stage 2b): in all, by table, by workspace of the file
     * server and by user (who made the version, the 50 largest), and how many sizes are not known
     * yet. Made every night after the thinning, or on the page; kept in version_thinning_stats.
     *
     * @return array<string, mixed>
     */
    public static function makeStats(?Carbon $now = null): array
    {
        $stats = ['at' => ($now ?? Carbon::now())->format('Y-m-d H:i:s'), 'documents' => ['versions' => 0, 'bytes' => 0, 'unknown' => 0, 'trash' => 0, 'trash_bytes' => 0], 'files' => ['versions' => 0, 'bytes' => 0, 'trash' => 0, 'trash_bytes' => 0], 'tables' => [], 'workspaces' => [], 'users' => []];
        $users = [];
        if (static::sizeReady()) {
            $live = DocumentVersion::query()->whereNull('trashed_at');
            $stats['documents']['versions'] = (clone $live)->count();
            $stats['documents']['bytes'] = intval((clone $live)->sum('size'));
            $stats['documents']['unknown'] = (clone $live)->whereNull('size')->count();
            $trash = DocumentVersion::query()->whereNotNull('trashed_at');
            $stats['documents']['trash'] = (clone $trash)->count();
            $stats['documents']['trash_bytes'] = intval((clone $trash)->sum('size'));
            $documentTable = (new (getModelName(\Exceedone\Exment\Enums\SystemTableName::DOCUMENT))())->getTable();
            $rows = \DB::table('document_versions as v')->join($documentTable . ' as d', 'd.id', '=', 'v.document_id')
                ->whereNull('v.trashed_at')->groupBy('d.parent_type')
                ->selectRaw('d.parent_type as name, COUNT(*) as versions, COALESCE(SUM(v.size), 0) as bytes')->get();
            foreach ($rows as $row) {
                $table = \Exceedone\Exment\Model\CustomTable::getEloquent(strval($row->name));
                $stats['tables'][] = ['name' => strval($row->name), 'label' => isset($table) ? strval($table->table_view_name) : strval($row->name), 'versions' => intval($row->versions), 'bytes' => intval($row->bytes)];
            }
            foreach (DocumentVersion::query()->whereNull('trashed_at')->groupBy('created_user_id')->selectRaw('created_user_id, COUNT(*) as versions, COALESCE(SUM(size), 0) as bytes')->get() as $row) {
                $key = intval($row->created_user_id);
                $users[$key] = ['versions' => intval($row->getAttribute('versions')), 'bytes' => intval($row->getAttribute('bytes'))];
            }
        }
        if (static::fileServerReady()) {
            // the older versions only: not the current one of a file
            $older = FileNodeVersion::query()->join('file_nodes', 'file_nodes.id', '=', 'file_node_versions.node_id')
                ->whereColumn('file_nodes.current_version_id', '<>', 'file_node_versions.id');
            $live = (clone $older)->whereNull('file_node_versions.trashed_at');
            $stats['files']['versions'] = (clone $live)->count();
            $stats['files']['bytes'] = intval((clone $live)->sum('file_node_versions.size'));
            $trash = (clone $older)->whereNotNull('file_node_versions.trashed_at');
            $stats['files']['trash'] = (clone $trash)->count();
            $stats['files']['trash_bytes'] = intval((clone $trash)->sum('file_node_versions.size'));
            $rows = (clone $live)->groupBy('file_nodes.workspace_id')
                ->selectRaw('file_nodes.workspace_id as workspace_id, COUNT(*) as versions, COALESCE(SUM(file_node_versions.size), 0) as bytes')->get();
            $names = \Exceedone\Exment\Model\FileWorkspace::query()->whereIn('id', $rows->pluck('workspace_id')->all())->pluck('name', 'id');
            foreach ($rows as $row) {
                $stats['workspaces'][] = ['id' => intval($row->getAttribute('workspace_id')), 'label' => strval($names[$row->getAttribute('workspace_id')] ?? '#' . $row->getAttribute('workspace_id')), 'versions' => intval($row->getAttribute('versions')), 'bytes' => intval($row->getAttribute('bytes'))];
            }
            foreach ((clone $live)->groupBy('file_node_versions.created_user_id')->selectRaw('file_node_versions.created_user_id as created_user_id, COUNT(*) as versions, COALESCE(SUM(file_node_versions.size), 0) as bytes')->get() as $row) {
                $key = intval($row->getAttribute('created_user_id'));
                $users[$key] = ['versions' => ($users[$key]['versions'] ?? 0) + intval($row->getAttribute('versions')), 'bytes' => ($users[$key]['bytes'] ?? 0) + intval($row->getAttribute('bytes'))];
            }
        }
        foreach (['tables', 'workspaces'] as $key) {
            usort($stats[$key], fn ($a, $b) => $b['bytes'] <=> $a['bytes']);
        }
        uasort($users, fn ($a, $b) => $b['bytes'] <=> $a['bytes']);
        foreach (array_slice($users, 0, 50, true) as $id => $row) {
            $stats['users'][] = ['id' => $id, 'versions' => $row['versions'], 'bytes' => $row['bytes']];
        }
        System::version_thinning_stats($stats);
        return $stats;
    }

    /**
     * The storage of the last count ([] before the first).
     *
     * @return array<string, mixed>
     */
    public static function stats(): array
    {
        $value = System::version_thinning_stats();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        return is_array($value) ? $value : [];
    }

    /**
     * What went by month: YYYY-MM => versions to the trash, their bytes, versions deleted for
     * good, versions brought back (the newest first, at most MONTHS).
     *
     * @return array<string, array<string, int>>
     */
    public static function monthly(): array
    {
        $value = System::version_thinning_monthly();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        $value = is_array($value) ? array_filter($value, 'is_array') : [];
        krsort($value);
        return $value;
    }

    /**
     * @param array<string, mixed> $row a row of the record
     */
    protected static function addToMonth(array $row): void
    {
        $month = substr(strval($row['at'] ?? date('Y-m-d')), 0, 7);
        $months = static::monthly();
        $now = $months[$month] ?? ['trashed' => 0, 'bytes' => 0, 'purged' => 0, 'restored' => 0];
        $now['trashed'] += intval($row['trashed'] ?? 0) + intval($row['file_trashed'] ?? 0);
        $now['bytes'] += intval($row['bytes'] ?? 0) + intval($row['file_bytes'] ?? 0);
        $now['purged'] += intval($row['purged'] ?? 0) + intval($row['file_purged'] ?? 0);
        $now['restored'] += intval($row['restored'] ?? 0);
        $months[$month] = $now;
        krsort($months);
        System::version_thinning_monthly(array_slice($months, 0, static::MONTHS, true));
    }

    /** The storage class of the older versions on S3 (stage 2d). */
    public const IA_CLASS = 'STANDARD_IA';

    /** Smaller objects are not moved: STANDARD_IA charges 128 KB for any object. */
    public const IA_MIN_BYTES = 131072;

    /** @var callable|null fn(string $disk, string $path): bool — moves an object (tests) */
    protected static $mover = null;

    /**
     * Move the objects another way (a test), or back to S3 itself (null).
     */
    public static function useMover(?callable $mover): void
    {
        static::$mover = $mover;
    }

    /**
     * The adapter of S3 of a disk, null when it is not S3.
     */
    protected static function s3Adapter(string $disk): ?\Exceedone\Exment\Storage\Adapter\ExmentAdapterS3
    {
        try {
            $adapter = Storage::disk($disk)->getAdapter();
            return $adapter instanceof \Exceedone\Exment\Storage\Adapter\ExmentAdapterS3 ? $adapter : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Whether the files of the attachments are on S3 (the setting of the storage class is shown).
     */
    public static function onS3(): bool
    {
        return !is_null(static::$mover) || !is_null(static::s3Adapter(strval(config('admin.upload.disk'))));
    }

    /**
     * Move an object to the storage class (true when it was moved).
     */
    protected static function moveObject(string $disk, string $path): bool
    {
        if (!is_null(static::$mover)) {
            return boolval(call_user_func(static::$mover, $disk, $path));
        }
        $adapter = static::s3Adapter($disk);
        if (is_null($adapter)) {
            return false;
        }
        $adapter->moveToInfrequentAccess($path);
        return true;
    }

    /**
     * The older versions made more than "ia_days" days ago, of 128 KB or more, not in the trash,
     * moved to STANDARD_IA on S3 (at most $limit; 0 days: none). The current version of a file
     * stays where it is. Each one is marked, so it is not moved again. The number moved.
     *
     * @param array<string, mixed>|null $settings
     */
    public static function moveToIa(?array $settings = null, ?Carbon $now = null, ?int $limit = null): int
    {
        $settings = $settings ?? static::settings();
        $days = intval($settings['ia_days'] ?? 0);
        if ($days <= 0 || !static::onS3() || !Schema::hasColumn('document_versions', 'storage_class')) {
            return 0;
        }
        $limit = $limit ?? intval($settings['batch']);
        $before = ($now ?? Carbon::now())->copy()->subDays($days)->format('Y-m-d H:i:s');
        $moved = 0;
        $disk = strval(config('admin.upload.disk'));
        $versions = DocumentVersion::query()->whereNull('trashed_at')->whereNull('storage_class')->where('created_at', '<', $before)
            ->where('size', '>=', static::IA_MIN_BYTES)->orderBy('id')->limit($limit)->get(['id', 'file_uuid']);
        foreach ($versions as $version) {
            $file = ExmentFile::getData(strval($version->file_uuid));
            if (isset($file) && static::moveObject($disk, strval($file->path))) {
                DocumentVersion::query()->whereKey($version->id)->update(['storage_class' => static::IA_CLASS]);
                $moved++;
            }
        }
        if (static::fileServerReady() && Schema::hasColumn('file_node_versions', 'storage_class') && $moved < $limit) {
            $fileDisk = \Exceedone\Exment\Model\Define::DISKNAME_ADMIN;
            $rows = FileNodeVersion::query()->join('file_nodes', 'file_nodes.id', '=', 'file_node_versions.node_id')
                ->whereColumn('file_nodes.current_version_id', '<>', 'file_node_versions.id')
                ->whereNull('file_node_versions.trashed_at')->whereNull('file_node_versions.storage_class')
                ->where('file_node_versions.created_at', '<', $before)->where('file_node_versions.size', '>=', static::IA_MIN_BYTES)
                ->orderBy('file_node_versions.id')->limit($limit - $moved)->get(['file_node_versions.id', 'file_node_versions.path']);
            foreach ($rows as $row) {
                if (static::moveObject($fileDisk, strval($row->path))) {
                    FileNodeVersion::query()->whereKey($row->id)->update(['storage_class' => static::IA_CLASS]);
                    $moved++;
                }
            }
        }
        return $moved;
    }

    /**
     * The words of the "sources" of a row of the record: "site 12, Contracts 3, folders 2".
     *
     * @param array<string, mixed> $row
     */
    public static function sourcesText(array $row): string
    {
        $parts = [];
        foreach ((array)($row['sources'] ?? []) as $key => $count) {
            $key = strval($key);
            if (str_starts_with($key, 'table:')) {
                $table = CustomTable::getEloquent(substr($key, 6));
                $label = isset($table) ? strval($table->table_view_name) : substr($key, 6);
            } else {
                $label = exmtrans('version_thinning.source_' . (in_array($key, ['folder', 'workspace'], true) ? $key : 'site'));
            }
            $parts[] = $label . ' ' . intval($count);
        }
        return implode(', ', $parts);
    }

    /**
     * @return array<int, array<string, mixed>> the newest first
     */
    public static function log(): array
    {
        $value = System::version_thinning_log();
        $value = is_string($value) ? json_decode($value, true) : json_decode(json_encode($value) ?: '[]', true);
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $row
     */
    protected static function record(array $row): void
    {
        $log = static::log();
        array_unshift($log, $row);
        System::version_thinning_log(array_slice($log, 0, static::LOG_ROWS));
        static::addToMonth($row);
        \Log::info('version thinning', $row);
    }

    /**
     * The sizes of the files (a file not found counts 0).
     *
     * @param array<int, string> $uuids
     */
    public static function bytes(array $uuids): int
    {
        $total = 0;
        $disk = Storage::disk(config('admin.upload.disk'));
        foreach (array_chunk($uuids, 500) as $chunk) {
            foreach (ExmentFile::query()->whereIn('uuid', $chunk)->get() as $file) {
                try {
                    $total += intval($disk->size(strval($file->path)));
                } catch (\Throwable $e) {
                    // not there any more
                }
            }
        }
        return $total;
    }
}
