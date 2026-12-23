<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\AiAgentRun;
use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Services\AiAgent\AiAgentRoles;
use Exceedone\Exment\Services\AiFeatures\AiRecords;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * The records of the calls of BYO AI (ISS03119): who, when, which feature, the model, the tokens and
 * the cost, one a line, with filters (the days, the feature, the person, the state) and as CSV.
 * Never what was sent or answered (AiRecords). Under the page of the data given to AI (ai_usage):
 * for the same people (the system administrators, "manage the AI workers" and Audit); "not found"
 * while the feature of the AI workers is off (Features).
 */
class ByoAiRecordController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('byo_ai_security.records.header'), exmtrans('byo_ai_security.records.header'), exmtrans('byo_ai_security.records.description'), 'fa-list');
    }

    /**
     * @return Content
     */
    public function index(Request $request, Content $content)
    {
        $this->allow();
        $filters = AiRecords::filters($request->all());
        $page = max(1, intval($request->get('page', 1)));
        $found = AiRecords::find($filters, AiRecords::PER_PAGE, ($page - 1) * AiRecords::PER_PAGE);
        return $this->AdminContent($content)->row(static::html($filters, $found, $page));
    }

    /**
     * The lines of the filters as CSV (MAX_CSV at most).
     *
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function export(Request $request)
    {
        $this->allow();
        $filters = AiRecords::filters($request->all());
        $rows = AiRecords::find($filters, AiRecords::MAX_CSV)['rows'];
        $name = 'ai_records_' . $filters['from']->format('Ymd') . '_' . $filters['to']->format('Ymd') . '.csv';
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            // the header: the labels of the columns of the page
            fputcsv($out, array_map(fn ($column) => AiRecords::csvCell(strval(exmtrans('byo_ai_security.records.columns.' . $column))), AiRecords::COLUMNS), ',', '"', '');
            foreach ($rows as $row) {
                $line = AiRecords::display($row);
                // a value people wrote (a name of a person, of an AI worker, of a table) never starts a formula
                fputcsv($out, array_map(fn ($value) => AiRecords::csvCell($value), array_values($line)), ',', '"', '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    protected function allow(): void
    {
        if (!AiFeatureRequest::tableExists() && !AiAgentRun::tableExists()) {
            abort(404);
        }
        if (!AiAgentRoles::canSeeRuns()) {
            abort(403);
        }
    }

    /**
     * A select of the filters.
     *
     * @param array<int|string, string> $options
     */
    protected static function select(string $name, array $options, string $value): string
    {
        $html = '<select name="' . esc_html($name) . '" class="form-control input-sm">';
        foreach ($options as $key => $label) {
            $html .= '<option value="' . esc_html(strval($key)) . '"' . (strval($key) === $value ? ' selected' : '') . '>' . esc_html($label) . '</option>';
        }
        return $html . '</select>';
    }

    /**
     * The page: the filters, the lines, the pages.
     *
     * @param array{from: \Carbon\Carbon, to: \Carbon\Carbon, feature: string|null, user: int|null, status: string|null} $filters
     * @param array{rows: array<int, array<string, mixed>>, total: int} $found
     */
    public static function html(array $filters, array $found, int $page): string
    {
        $query = [
            'from' => $filters['from']->format('Y-m-d'),
            'to' => $filters['to']->format('Y-m-d'),
            'feature' => $filters['feature'] ?? '',
            'user' => $filters['user'] ?? '',
            'status' => $filters['status'] ?? '',
        ];
        $t = fn (string $key) => esc_html(strval(exmtrans('byo_ai_security.records.' . $key)));
        $features = ['' => strval(exmtrans('byo_ai_security.records.all'))];
        foreach (AiRecords::FEATURES as $feature) {
            $features[$feature] = $feature === AiRecords::AGENT ? strval(exmtrans('byo_ai_security.records.agent')) : strval(exmtrans('byo_ai_feature.features.' . $feature));
        }
        $statuses = ['' => strval(exmtrans('byo_ai_security.records.all'))];
        foreach (AiRecords::STATUSES as $status) {
            $statuses[$status] = strval(exmtrans('byo_ai_feature.sent.statuses.' . $status));
        }
        $users = ['' => strval(exmtrans('byo_ai_security.records.all'))] + AiRecords::users($filters);

        $html = '<div class="box box-default" data-ai-records><div class="box-body">'
            . '<p class="help-block">' . $t('help') . '</p>'
            . '<form method="GET" action="' . esc_html(admin_url('ai_usage/records')) . '" class="form-inline" style="margin-bottom:10px">'
            . '<label>' . $t('from') . ' <input type="date" name="from" class="form-control input-sm" value="' . esc_html($query['from']) . '"></label> '
            . '<label>' . $t('to') . ' <input type="date" name="to" class="form-control input-sm" value="' . esc_html($query['to']) . '"></label> '
            . '<label>' . $t('feature') . ' ' . static::select('feature', $features, strval($query['feature'])) . '</label> '
            . '<label>' . $t('user') . ' ' . static::select('user', $users, strval($query['user'])) . '</label> '
            . '<label>' . $t('status') . ' ' . static::select('status', $statuses, strval($query['status'])) . '</label> '
            . '<button type="submit" class="btn btn-sm btn-primary"><i class="fa fa-search" aria-hidden="true"></i> ' . $t('search') . '</button> '
            . '<a href="' . esc_html(admin_urls_query('ai_usage', 'records.csv', $query)) . '" class="btn btn-sm btn-default" data-nopjax download data-ai-records-csv><i class="fa fa-download" aria-hidden="true"></i> CSV</a>'
            . '</form>';

        if (count($found['rows']) === 0) {
            return $html . '<p class="text-muted" data-ai-records-empty>' . $t('empty') . '</p></div></div>';
        }
        $html .= '<p class="text-muted small">' . esc_html(strval(exmtrans('byo_ai_security.records.count', ['count' => number_format($found['total'])]))) . '</p>'
            . '<div class="table-responsive"><table class="table table-condensed table-hover"><thead><tr>';
        foreach (AiRecords::COLUMNS as $column) {
            $html .= '<th>' . $t('columns.' . $column) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($found['rows'] as $row) {
            $html .= '<tr>';
            foreach (AiRecords::display($row) as $value) {
                $html .= '<td>' . esc_html($value) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';

        $pages = intval(ceil($found['total'] / AiRecords::PER_PAGE));
        if ($pages > 1) {
            $html .= '<p>';
            if ($page > 1) {
                $html .= '<a class="btn btn-sm btn-default" href="' . esc_html(admin_urls_query('ai_usage', 'records', $query + ['page' => $page - 1])) . '">' . $t('prev') . '</a> ';
            }
            $html .= '<span>' . $page . ' / ' . $pages . '</span>';
            if ($page < $pages) {
                $html .= ' <a class="btn btn-sm btn-default" href="' . esc_html(admin_urls_query('ai_usage', 'records', $query + ['page' => $page + 1])) . '">' . $t('next') . '</a>';
            }
            $html .= '</p>';
        }
        return $html . '</div></div>';
    }
}
