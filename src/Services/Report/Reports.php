<?php

namespace Exceedone\Exment\Services\Report;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Features;
use Illuminate\Support\Facades\DB;

final class Reports
{
    public const FEATURE = 'report_designer';

    public static function available(CustomTable $table): bool
    {
        return Features::allowed(self::FEATURE) && !$table->system_flg && $table->hasPermission()
            && $table->hasPermission(Permission::CUSTOM_VALUE_EXPORT);
    }

    /** @return list<object> */
    public static function listing(DataSource $source): array
    {
        $reports = [];
        $query = DB::table('report_designs as d')
            ->leftJoin('report_revisions as r', static function ($join) {
                $join->on('r.report_id', '=', 'd.id')->on('r.revision', '=', 'd.published');
            })->select('d.*', 'r.name as published_name', 'r.prompts')->orderBy('d.name');
        foreach ($query->get() as $report) {
            $meta = $source->schema[$report->custom_table_id] ?? null;
            if (!$meta || (!$meta['edit'] && !$report->published)) {
                continue;
            }
            if (!$meta['edit']) {
                $report->revision = $report->published;
                $report->name = $report->published_name;
            }
            $report->prompts = json_decode($report->prompts ?? '[]', true, 4, JSON_THROW_ON_ERROR);
            $reports[] = $report;
        }
        return $reports;
    }

    public static function revision(\stdClass $report, int $revision): \stdClass
    {
        $version = DB::table('report_revisions')->where('report_id', $report->id)->where('revision', $revision)->first();
        abort_unless(isset($version), 404);
        return $version;
    }

    /** @param array<string,mixed> $data */
    public static function change(DataSource $source, array $data): int
    {
        $table = (int)$data['table'];
        abort_unless($source->schema[$table]['edit'] ?? false, 403);
        $action = $data['action'];
        if ($action === 'save') {
            $layout = new Layout($data['definition'], $source);
            abort_unless($layout->definition['table'] === $table, 422);
            (new ReportData($source))->load($layout, [], [(int)($data['id'] ?? 0)], true);
        }
        return DB::transaction(static function () use ($action, $data, $table) {
            $id = (int)($data['id'] ?? 0);
            $revision = 0;
            if ($id) {
                $report = DB::table('report_designs')->where('id', $id)->lockForUpdate()->first();
                abort_unless($report && (int)$report->custom_table_id === $table, 404);
                $revision = (int)$report->revision;
                abort_unless($revision === (int)($data['revision'] ?? 0), 409);
            } else {
                abort_unless($action === 'save', 422);
            }
            if ($action === 'delete') {
                DB::table('report_revisions')->where('report_id', $id)->delete();
                DB::table('report_designs')->where('id', $id)->delete();
            } elseif ($action === 'save') {
                $attributes = ['name' => $data['name'], 'revision' => ++$revision, 'updated_at' => now()];
                if ($id) {
                    DB::table('report_designs')->where('id', $id)->update($attributes);
                } else {
                    $id = DB::table('report_designs')->insertGetId($attributes + ['custom_table_id' => $table, 'created_at' => now()]);
                }
                DB::table('report_revisions')->insert([
                    'report_id' => $id, 'revision' => $revision, 'name' => $data['name'],
                    'output_event' => ($data['definition']['event'] ?? '') ?: null,
                    'prompts' => json_encode(Layout::prompts($data['definition']), JSON_THROW_ON_ERROR),
                    'definition' => json_encode($data['definition'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'user_id' => \Exment::user()->getUserId(), 'created_at' => now(),
                ]);
            } else {
                DB::table('report_designs')->where('id', $id)->update([
                    'published' => $action === 'publish' ? $revision : null, 'updated_at' => now(),
                ]);
            }
            return $id;
        });
    }
}
