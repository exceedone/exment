<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Model\AiAgent;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Services\Ai\AiGuard;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\AiAgent\AiAgentRoles;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * How much data was given to AI (BYO AI, ISS03067, stage 2): by the day of a month, by AI worker,
 * person, AI app and table, today against the daily limits; as CSV too. Never the data. For the
 * system administrators, "BYO AI: manage the AI workers" and Audit; "not found" while neither MCP nor
 * the AI workers are on (AiGuard::dataGuardActive).
 *
 * The stop of what is given to AI is here too, and the daily limits while the AI workers are off: their
 * pages (ai_agents, ai_guard) are "not found" then, and MCP still gives data.
 */
class AiUsageController extends AdminControllerBase
{
    /** The rows of each list of the largest. */
    public const TOP = 20;

    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_usage.header'), exmtrans('ai_usage.header'), exmtrans('ai_usage.description'), 'fa-bar-chart');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->allow();
        [$from, $to] = $this->month($request);
        $limits = AiGuard::settings()['limits'];
        $today = AiSent::totalOf();
        $data = [
            'month' => $from->format('Y-m'),
            'prev' => admin_urls_query('ai_usage', ['month' => $from->copy()->subMonth()->format('Y-m')]),
            'next' => admin_urls_query('ai_usage', ['month' => $from->copy()->addMonth()->format('Y-m')]),
            'csv' => admin_urls_query('ai_usage', 'export.csv', ['month' => $from->format('Y-m')]),
            'total' => $this->sum($from, $to, null),
            'days' => $this->sum($from, $to, 'day'),
            'agents' => $this->named($this->sum($from, $to, 'ai_agent_id', static::TOP), 'ai_agent_id'),
            'users' => $this->named($this->sum($from, $to, 'user_id', static::TOP), 'user_id'),
            'clients' => $this->sum($from, $to, 'client_name', static::TOP),
            'tables' => $this->named($this->sum($from, $to, 'table_name', static::TOP), 'table_name'),
            'today' => $today,
            'limit_site_bytes' => $limits['site_bytes'],
            'site_percent' => $limits['site_bytes'] > 0 ? min(100, intval(round($today['bytes_sent'] * 100 / $limits['site_bytes']))) : null,
            'limits' => $limits,
            // the records of the calls are of the AI workers and the features of BYO AI (Features)
            'records' => AiAgents::enabled(),
        ];
        $content = $this->AdminContent($content);
        $stopped = AiGuard::describe(AiGuard::siteStopped());
        if (AiAgentRoles::canManage()) {
            // with the AI workers off, the box itself tells what it stops
            if (AiAgents::enabled()) {
                $content->row('<p class="help-block" data-ai-usage-guard>' . esc_html(exmtrans('ai_usage.guard_help')) . '</p>');
            }
            $content->row(AiAgentController::stopBox(admin_urls('ai_usage', 'stop'), admin_urls('ai_usage', 'resume')));
        } elseif (isset($stopped)) {
            // Audit: told of the stop, without the button
            $content->row('<div class="alert alert-danger">' . esc_html($stopped) . '</div>');
        }
        if (static::limitsHere()) {
            $content->row(view('exment::ai_agent.limits', [
                'action' => admin_urls('ai_usage', 'limits'),
                'values' => ['limit_site_mb' => intdiv($limits['site_bytes'], 1048576), 'limit_user_rows' => $limits['user_rows']],
            ])->render());
        }
        return $content->row(view('exment::ai_agent.usage', $data)->render());
    }

    /**
     * Whether the daily limits are set on this page: by the system administrators, while the page of
     * the guard of BYO AI, which has them, is off with the AI workers.
     */
    protected static function limitsHere(): bool
    {
        return !AiAgents::enabled() && boolval(\Exment::user()?->hasPermission(Permission::SYSTEM));
    }

    /**
     * Stop giving data to AI on the site (AiGuard::stopAll; the request is in the operation log).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function stop(Request $request)
    {
        $reason = $request->input('reason');
        $count = AiGuard::stopAll($this->manager(), is_string($reason) ? $reason : null);
        admin_toastr(AiGuard::siteText('stopped_all', ['count' => $count]));
        return redirect(admin_url('ai_usage'));
    }

    /**
     * @return \Illuminate\Http\RedirectResponse
     */
    public function resume()
    {
        AiGuard::resumeAll($this->manager());
        admin_toastr(AiGuard::siteText('resumed_all'));
        return redirect(admin_url('ai_usage'));
    }

    /**
     * Save the daily limits of the site and of a person (that of an AI worker is kept).
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function limits(Request $request)
    {
        $this->allow();
        if (!static::limitsHere()) {
            abort(403);
        }
        $request->validate([
            'limit_site_mb' => 'required|integer|min:0|max:1000000',
            'limit_user_rows' => 'required|integer|min:0|max:100000000',
        ], [], [
            'limit_site_mb' => strval(exmtrans('ai_guard.limits.site_mb')),
            'limit_user_rows' => strval(exmtrans('ai_guard.limits.user_rows')),
        ]);
        AiGuard::saveLimits(intval($request->input('limit_site_mb')) * 1048576, AiGuard::settings()['limits']['agent_rows'], intval($request->input('limit_user_rows')));
        admin_toastr(strval(trans('admin.save_succeeded')));
        return redirect(admin_url('ai_usage'));
    }

    /**
     * Who presses the stop: a system administrator, or "BYO AI: manage the AI workers" (as on the page
     * of the AI workers); Audit only reads the page.
     */
    protected function manager(): LoginUser
    {
        $this->allow();
        $user = \Exment::user();
        if (!$user instanceof LoginUser || !AiAgentRoles::canManage($user)) {
            abort(403);
        }
        return $user;
    }

    /**
     * The counts of the month by day, as CSV.
     *
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function export(Request $request)
    {
        $this->allow();
        [$from, $to] = $this->month($request);
        $rows = DB::table(AiSent::TABLE)->whereBetween('day', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->orderBy('day')->orderBy('id')->get();
        $names = $this->agentNames();
        return response()->streamDownload(function () use ($rows, $names) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_merge(['day', 'ai_worker', 'user_id', 'channel', 'client', 'table'], AiSent::COUNTS), ',', '"', '');
            foreach ($rows as $row) {
                $line = [strval($row->day), $names[intval($row->ai_agent_id)] ?? '', intval($row->user_id), strval($row->channel), strval($row->client_name), strval($row->table_name)];
                foreach (AiSent::COUNTS as $name) {
                    $line[] = intval($row->{$name});
                }
                // no cell starts as a formula in a spreadsheet
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/\A[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v, $line), ',', '"', '');
            }
            fclose($out);
        }, 'ai_usage_' . $from->format('Y-m') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    protected function allow(): void
    {
        // with the guard of the data given to AI: MCP or the AI workers
        if (!AiGuard::dataGuardActive() || !AiSent::tableExists()) {
            abort(404);
        }
        if (!AiAgentRoles::canSeeRuns()) {
            abort(403);
        }
    }

    /**
     * The first and the last day of the month asked (this month by default).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function month(Request $request): array
    {
        $month = strval($request->get('month', ''));
        $from = preg_match('/\A\d{4}-\d{2}\z/', $month) === 1 ? Carbon::createFromFormat('Y-m-d', $month . '-01') : null;
        $from = $from instanceof Carbon ? $from->startOfDay() : Carbon::today()->startOfMonth();
        return [$from, $from->copy()->endOfMonth()->startOfDay()];
    }

    /**
     * The sums of the month, by a column (null: all), the largest first when limited.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function sum(Carbon $from, Carbon $to, ?string $by, ?int $top = null): array
    {
        $query = DB::table(AiSent::TABLE)->whereBetween('day', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->selectRaw(AiSent::SUMS_SQL);
        if (isset($by)) {
            $query->groupBy($by)->addSelect($by);
            if (isset($top)) {
                $query->orderByRaw('SUM(bytes_sent) DESC')->limit($top);
            } else {
                $query->orderBy($by);
            }
        }
        $out = [];
        foreach ($query->get() as $row) {
            $item = [];
            foreach (AiSent::COUNTS as $name) {
                $item[$name] = intval($row->{$name} ?? 0);
            }
            if (isset($by)) {
                $item['key'] = strval($row->{$by});
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * The names of the keys of the rows: the AI worker, the person (when the user is read), the table.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    protected function named(array $rows, string $by): array
    {
        $agents = $by === 'ai_agent_id' ? $this->agentNames() : [];
        foreach ($rows as &$row) {
            $key = strval($row['key']);
            switch ($by) {
                case 'ai_agent_id':
                    $row['name'] = intval($key) === 0 ? strval(exmtrans('ai_usage.no_agent')) : ($agents[intval($key)] ?? ('#' . $key));
                    break;
                case 'user_id':
                    $row['name'] = intval($key) === 0 ? '-' : AiGuard::userName(intval($key));
                    break;
                case 'table_name':
                    $table = $key === '' ? null : CustomTable::getEloquent($key);
                    $row['name'] = $key === '' ? '-' : (isset($table) ? strval($table->table_view_name) : $key);
                    break;
            }
        }
        return $rows;
    }

    /**
     * @return array<int, string>
     */
    protected function agentNames(): array
    {
        if (!AiAgent::tableExists()) {
            return [];
        }
        return AiAgent::query()->pluck('name', 'id')->map(fn ($name) => strval($name))->all();
    }
}
