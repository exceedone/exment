<?php

namespace Exceedone\Exment\Services\Report;

use Carbon\CarbonImmutable;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/** Small, leased batches using the existing scheduler, including on sites without queue workers. */
final class ReportTasks
{
    public const FREQUENCIES = ['once', 'daily', 'weekly', 'monthly', 'monthEnd'];

    /**
     * @param list<int> $ids
     * @param array<int,string> $parameters
     */
    public static function create(int $report, int $revision, array $ids, string $frequency, CarbonImmutable $due, bool $mail, array $parameters = []): int
    {
        if (!in_array($frequency, self::FREQUENCIES, true) || count($ids) > DataSource::LIMIT) {
            throw new \InvalidArgumentException();
        }
        Reports::authorizeOutput(count($ids) !== 1, true);
        $user = \Exment::user()->getUserId();
        abort_if(DB::table('report_tasks')->where('user_id', $user)->whereNull('batch_id')->whereIn('state', ['waiting', 'running'])->count() >= 25, 429);
        if ($frequency === 'monthEnd') {
            $due = $due->lastOfMonth()->setTimeFrom($due);
        }
        return DB::table('report_tasks')->insertGetId([
            'user_id' => $user, 'report_id' => $report, 'revision' => $revision,
            'state' => 'waiting', 'frequency' => $frequency, 'due_at' => $due, 'mail' => $mail,
            'selection' => Crypt::encryptString(json_encode([$ids, $parameters], JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Keep each selection and artifact independent. In particular, totals restart
     * in each part and an access change in one part blocks its download.
     * @param list<int> $ids
     * @param array<int,string> $parameters
     */
    public static function split(Layout $layout, DataSource $source, int $report, int $revision, array $ids, array $parameters, int $size): void
    {
        Reports::authorizeOutput(true, true);
        abort_unless($size >= 1 && $size <= 100, 422);
        $user = \Exment::user()->getUserId();
        $batch = (string)Str::uuid();
        DB::transaction(static function () use ($layout, $source, $report, $revision, $ids, $parameters, $size, $user, $batch) {
            DB::table('report_designs')->where('id', $report)->where('published', $revision)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('report_tasks')->where('user_id', $user)->where('report_id', $report)
                ->whereNotNull('batch_id')->whereIn('state', ['waiting', 'running'])->exists(), 409);
            $part = 0;
            $time = now();
            $save = static function (array $keys) use (&$part, $batch, $user, $report, $revision, $parameters, $time) {
                abort_if(++$part > 2000, 422);
                DB::table('report_tasks')->insert([
                    'user_id' => $user, 'report_id' => $report, 'revision' => $revision, 'batch_id' => $batch, 'part' => $part,
                    'state' => 'waiting', 'frequency' => 'once', 'due_at' => $time, 'mail' => false,
                    'selection' => Crypt::encryptString(json_encode([$keys, $parameters], JSON_THROW_ON_ERROR)),
                    'created_at' => $time, 'updated_at' => $time,
                ]);
            };
            if ($ids) {
                foreach (array_chunk($ids, $size) as $keys) {
                    $save($keys);
                }
            } else {
                $table = $source->table($layout->definition['table']);
                $query = $table->getValueQuery()->reorder()->select(getDBTableName($table).'.id');
                $query->chunkById($size, static function ($rows) use ($save) {
                    $save(array_map('intval', $rows->pluck('id')->all()));
                }, getDBTableName($table).'.id', 'id');
            }
            abort_if(!$part, 422);
            DB::table('report_tasks')->where('batch_id', $batch)->update(['parts' => $part]);
        });
    }

    public static function next(string $frequency, CarbonImmutable $due): ?CarbonImmutable
    {
        return match ($frequency) {
            'once' => null, 'daily' => $due->addDay(),'weekly' => $due->addWeek(),
            'monthly' => $due->addMonthNoOverflow(),
            'monthEnd' => $due->addMonthNoOverflow()->lastOfMonth()->setTimeFrom($due),
            default => throw new \InvalidArgumentException(),
        };
    }

    /** @return list<stdClass> */
    public static function listing(?int $report = null, int $page = 1): array
    {
        $query = DB::table('report_tasks')->where('user_id', \Exment::user()->getUserId());
        if ($report) {
            $query->where('report_id', $report);
        }
        $tasks = (clone $query)->latest('id')->forPage($page, 100)->get(['id', 'report_id', 'revision', 'frequency', 'state', 'due_at', 'expires_at', 'artifact', 'batch_id', 'part', 'parts']);
        $batches = $tasks->pluck('batch_id')->filter()->unique()->all();
        $totals = $query->whereIn('batch_id', $batches)->select('batch_id', 'state')
            ->selectRaw('count(*) as amount')->groupBy('batch_id', 'state')->get()->groupBy('batch_id');
        foreach ($tasks as $task) {
            if ($task->batch_id) {
                $task->part = (int)$task->part;
                $task->parts = (int)$task->parts;
                $counts = $totals[$task->batch_id]->pluck('amount', 'state');
                $task->completed = (int)$counts->get('done') + (int)$counts->get('empty');
                $task->pending = (int)$counts->get('waiting') + (int)$counts->get('running');
            }
            $task->artifact = $task->artifact && now()->lt($task->expires_at);
        }
        return array_values($tasks->all());
    }

    public static function update(int $id, string $action): void
    {
        $task = self::own($id);
        if ($action === 'stopBatch') {
            abort_unless($task->batch_id, 422);
            DB::table('report_tasks')->where('user_id', $task->user_id)->where('batch_id', $task->batch_id)
                ->whereIn('state', ['running', 'waiting', 'failed'])->update(['state' => 'cancelled', 'updated_at' => now()]);
            return;
        }
        if ($action === 'retry') {
            abort_unless($task->state === 'failed', 409);
            $values = ['state' => 'waiting', 'due_at' => now()];
        } else {
            $values = ['state' => 'cancelled', 'expires_at' => now()];
        }
        abort_unless(DB::table('report_tasks')->where('id', $id)->where('state', $task->state)->update($values + ['updated_at' => now()]) === 1, 409);
    }

    private static function own(int $id): stdClass
    {
        return DB::table('report_tasks')->where('id', $id)->where('user_id', \Exment::user()->getUserId())->firstOrFail();
    }

    private static function path(string $id): string
    {
        if (!Str::isUuid($id)) {
            throw new RuntimeException();
        }
        return storage_path('app/private/report_tasks/'.$id);
    }

    /** @return array{Layout,list<array<string,mixed>>,string} */
    private static function load(stdClass $task): array
    {
        $report = DB::table('report_designs')->where('id', $task->report_id)->where('published', $task->revision)->firstOrFail();
        $source = new DataSource();
        abort_unless(isset($source->schema[$report->custom_table_id]), 403);
        $version = Reports::revision($report, (int)$task->revision);
        $layout = new Layout(json_decode($version->definition, true, 32, JSON_THROW_ON_ERROR), $source);
        abort_unless($layout->definition['table'] === (int)$report->custom_table_id, 403);
        [$ids, $parameters] = json_decode(Crypt::decryptString($task->selection), true, 4, JSON_THROW_ON_ERROR);
        Reports::authorizeOutput(!empty($task->batch_id) || count($ids) !== 1, true);
        $layout = $layout->bind($parameters, $source);
        $rows = (new ReportData($source))->load($layout, $ids, [(int)$report->id]);
        // Refuse an old file if permissions, data or a nested layout changed since it was made.
        return [$layout, $rows, hash('sha256', json_encode([$layout->definition, $layout->bands, $rows], JSON_THROW_ON_ERROR))];
    }

    public static function download(int $id): string
    {
        $task = self::own($id);
        abort_unless($task->artifact && $task->state !== 'cancelled' && now()->lt($task->expires_at), 404);
        [,,$snapshot] = self::load($task);
        abort_unless(hash_equals($task->snapshot, $snapshot), 403);
        $path = self::path($task->artifact);
        abort_unless(is_file($path), 404);
        return Crypt::decryptString((string)file_get_contents($path));
    }

    public static function run(): bool
    {
        if (!Schema::hasTable('report_tasks')) {
            return true;
        }
        $ok = true;
        foreach (DB::table('report_tasks')->whereNotNull('artifact')->where('expires_at', '<=', now())->limit(100)->get() as $task) {
            $path = self::path($task->artifact);
            if (!is_file($path) || @unlink($path)) {
                DB::table('report_tasks')->where('id', $task->id)->where('artifact', $task->artifact)->update(['artifact' => null]);
            }
        }
        if (!Features::enabled(Reports::FEATURE)) {
            return true;
        }
        DB::table('report_tasks')->where('state', 'running')->where('updated_at', '<', now()->subHour())->update(['state' => 'failed']);
        foreach (DB::table('report_tasks')->where('state', 'waiting')->where('due_at', '<=', now())->orderBy('due_at')->orderBy('id')->limit(10)->get() as $task) {
            if (!DB::table('report_tasks')->where('id', $task->id)->where('state', 'waiting')->update(['state' => 'running', 'updated_at' => now()])) {
                continue;
            }
            try {
                self::execute($task);
            } catch (\Throwable $e) {
                DB::table('report_tasks')->where('id', $task->id)->where('state', 'running')->update(['state' => 'failed', 'updated_at' => now()]);
                \Log::warning('Report export failed', ['task' => $task->id, 'type' => get_class($e)]);
                $ok = false;
            }
        }
        return $ok;
    }

    private static function execute(stdClass $task): void
    {
        $login = LoginUser::query()->where('base_user_id', $task->user_id)->firstOrFail();
        abort_unless(getModelName(SystemTableName::USER)::withoutGlobalScope(CustomValueModelScope::class)->whereKey($task->user_id)->exists(), 403);
        $key = Define::AUTHENTICATE_KEY_WEB;
        $guard = \Auth::guard($key);
        $before = $guard->user();
        $original = \Exment::getGuard();
        $file = (string)Str::uuid();
        $path = self::path($file);
        $kept = false;
        try {
            \Exment::setGuard($key);
            $guard->setUser($login);
            System::clearRequestSession();
            Features::reset();
            [$layout,$rows,$snapshot] = self::load($task);
            if ($task->batch_id && !$layout->filter($rows)) {
                DB::table('report_tasks')->where('id', $task->id)->where('state', 'running')->update(['state' => 'empty', 'updated_at' => now()]);
                return;
            }
            $pdf = (new Printer($layout))->render($rows);
            if ($pdf->size() > 16777216 || !is_dir(dirname($path)) && !@mkdir(dirname($path), 0700, true) && !is_dir(dirname($path))) {
                throw new RuntimeException();
            }
            $encrypted = Crypt::encryptString($pdf->content);
            if (file_put_contents($path, $encrypted, LOCK_EX) !== strlen($encrypted)) {
                throw new RuntimeException();
            }
            DB::transaction(static function () use ($task, $file, $snapshot, $pdf, $login) {
                $current = DB::table('report_tasks')->where('id', $task->id)->lockForUpdate()->firstOrFail();
                abort_unless($current->state === 'running', 409);
                $next = self::next($task->frequency, CarbonImmutable::parse($task->due_at));
                while ($next && $next->isPast()) {
                    $next = self::next($task->frequency, $next);
                }
                DB::table('report_tasks')->where('id', $task->id)->update([
                    'state' => $next ? 'waiting' : 'done', 'due_at' => $next ?? $task->due_at, 'snapshot' => $snapshot,
                    'artifact' => $file, 'expires_at' => now()->addDay(), 'updated_at' => now(),
                ]);
                DB::table('report_outputs')->insert([
                    'report_id' => $task->report_id, 'revision' => $task->revision, 'user_id' => $task->user_id,
                    'pages' => $pdf->pages, 'sha256' => $pdf->sha256(), 'created_at' => now(),
                ]);
                if ($task->mail) {
                    $address = $login->email;
                    abort_unless(is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false, 422);
                    Mail::raw(trans('exment::report.title'), static function ($message) use ($address, $pdf) {
                        $message->to($address)->subject(trans('exment::report.title'))->attachData($pdf->content, $pdf->fileName, ['mime' => 'application/pdf']);
                    });
                }
            });
            $kept = true;
            if ($task->artifact) {
                @unlink(self::path($task->artifact));
            }
        } finally {
            if (!$kept && is_file($path)) {
                @unlink($path);
            }
            if ($before) {
                $guard->setUser($before);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
            if ($original) {
                \Exment::setGuard($original);
            }
            Features::reset();
            System::clearRequestSession();
        }
    }
}
