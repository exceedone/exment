<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiSent;
use Exceedone\Exment\Services\Ai\AiTableAccess;
use Exceedone\Exment\Services\DemoMode;
use Exceedone\Exment\Services\Features;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tables AI can see (Services\Ai\AiDataFilter), and the columns of them: one page for every AI
 * that is given the rows of the tables (MCP, the AI agents), opened
 * from the top of the tab "AI" of Feature management. The system administrators.
 */
class AiTablesController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('ai_tables.header'), exmtrans('ai_tables.header'), exmtrans('ai_tables.description'), 'fa-table');
    }

    /**
     * Not found while no feature that gives data to an AI is on (as the page of the masking).
     *
     * @return Content|\Symfony\Component\HttpFoundation\Response
     */
    public function index(Request $request, Content $content)
    {
        $this->abortUnlessAdministrator();
        if (!AiDataFilter::settingShown()) {
            return Features::deny(Features::AI_AGENT, $request);
        }
        $this->AdminContent($content);
        $content->row(view('exment::ai_tables.index', [
            'tables' => AiTableAccess::tables(),
            'levels' => AiTableAccess::labels(),
            'column_levels' => AiTableAccess::columnLabels(),
            'action' => admin_url('ai_tables'),
            'columns_url' => admin_url('ai_tables/columns'),
            'masking_url' => admin_url('ai_masking'),
            // how much was given to an AI, while one of those counted is on
            'usage_url' => AiSent::enabled() ? admin_url('ai_usage') : null,
            'back_url' => admin_url('feature') . '#' . Features::CATEGORY_AI,
            'read_only' => DemoMode::enabled(),
        ]));
        return $content;
    }

    /**
     * The columns of a table, asked when the table is opened on the page.
     */
    public function columns(string $tableId): JsonResponse
    {
        $this->abortUnlessAdministrator();
        $table = CustomTable::getEloquent(intval($tableId));
        if (!AiDataFilter::tableChoosable($table)) {
            abort(404);
        }
        return response()->json(['columns' => AiTableAccess::columns($table)]);
    }

    /**
     * Save what was chosen (JSON: the tables changed on the page only).
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function post(Request $request)
    {
        $this->abortUnlessAdministrator();
        if (DemoMode::enabled()) {
            admin_toastr(DemoMode::message(), 'error');
            return redirect(admin_url('ai_tables'));
        }
        $rows = $this->rows($request->input('tables'));
        if (is_null($rows)) {
            admin_toastr(exmtrans('ai_tables.invalid'), 'error');
        } else {
            AiTableAccess::save($rows);
            admin_toastr(trans('admin.save_succeeded'));
        }
        return redirect(admin_url('ai_tables'));
    }

    /**
     * What was sent, or null when any of it cannot be read (then nothing is changed).
     *
     * @param mixed $sent
     * @return array<int, array{level: string, columns: array<int, string>}>|null
     */
    protected function rows($sent): ?array
    {
        $sent = is_string($sent) && strlen($sent) <= 5000000 ? json_decode($sent, true) : null;
        if (!is_array($sent)) {
            return null;
        }
        $rows = [];
        foreach ($sent as $id => $row) {
            $level = is_array($row) ? ($row['level'] ?? null) : null;
            // '': not chosen (closed, or what a feature opens by itself)
            if ($level !== '' && !in_array($level, AiDataFilter::ACCESS_LEVELS, true)) {
                return null;
            }
            $columns = (array)($row['columns'] ?? []);
            foreach ($columns as $column) {
                if (!in_array($column, AiDataFilter::COLUMN_LEVELS, true)) {
                    return null;
                }
            }
            $rows[intval($id)] = ['level' => $level, 'columns' => $columns];
        }
        return $rows;
    }

    protected function abortUnlessAdministrator(): void
    {
        $user = \Exment::user();
        if (!isset($user) || !$user->isAdministrator()) {
            abort(403);
        }
    }
}
