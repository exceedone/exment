<?php

namespace Exceedone\Exment\Services\AiFeatures;

use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomTable;

/**
 * The send log of the features of AI (ISS03119), as the page of the guard of BYO AI shows it: the
 * last requests, with the date, the feature, the person, the table, the size, how many were masked,
 * the model and the state. Never what was sent or answered.
 */
class AiFeatureLog
{
    /** The requests shown. */
    public const ROWS = 50;

    /** The features of the log (byo_ai_feature.features.*). */
    public const FEATURES = [ByoAiOcr::LOG_FEATURE, ByoAiChat::LOG_FEATURE];

    public static function html(): string
    {
        $rows = [];
        try {
            if (AiFeatureRequest::tableExists()) {
                $rows = AiFeatureRequest::query()->orderByDesc('id')->limit(static::ROWS)->get();
            }
        } catch (\Throwable $e) {
            $rows = [];
        }
        // every record, with filters and as CSV (ByoAiRecordController)
        $link = '<p><a href="' . esc_html(admin_url('ai_usage/records')) . '" data-ai-records-link><i class="fa fa-list" aria-hidden="true"></i> '
            . esc_html(exmtrans('byo_ai_security.records.open')) . '</a></p>';
        if (count($rows) === 0) {
            return '<p class="text-muted" data-ai-feature-sent>' . esc_html(exmtrans('byo_ai_feature.sent.empty')) . '</p>' . $link;
        }
        $html = '<p class="text-muted small">' . esc_html(exmtrans('byo_ai_feature.sent.help', ['count' => static::ROWS])) . '</p>'
            . '<table class="table table-condensed" data-ai-feature-sent><thead><tr>';
        foreach (['date', 'feature', 'user', 'target', 'size', 'masked', 'model', 'status'] as $column) {
            $html .= '<th>' . esc_html(exmtrans('byo_ai_feature.sent.' . $column)) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            /** @var AiFeatureRequest $row */
            $feature = in_array($row->feature, static::FEATURES, true) ? strval(exmtrans('byo_ai_feature.features.' . $row->feature)) : strval($row->feature);
            $status = strval(exmtrans('byo_ai_feature.sent.statuses.' . (in_array($row->status, AiFeatureRequest::STATUSES, true) ? $row->status : AiFeatureRequest::PROCESSING)));
            if ($row->status === AiFeatureRequest::FAILED && !is_nullorempty($row->error_code)) {
                $status .= strval(exmtrans('ai_provider.paren', ['text' => strval($row->error_code)]));
            }
            $html .= '<tr>'
                . '<td>' . esc_html(strval($row->created_at)) . '</td>'
                . '<td>' . esc_html($feature) . '</td>'
                . '<td>' . esc_html(is_null($row->created_user_id) ? '-' : strval(getUserName(strval($row->created_user_id)))) . '</td>'
                . '<td>' . esc_html(static::targetName($row->target)) . '</td>'
                . '<td>' . esc_html(is_null($row->bytes_sent) ? '-' : bytesToHuman($row->bytes_sent)) . '</td>'
                . '<td>' . esc_html(is_null($row->masked) ? '-' : strval($row->masked)) . '</td>'
                . '<td>' . esc_html(is_nullorempty($row->model) ? '-' : strval($row->model)) . '</td>'
                . '<td>' . esc_html($status) . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table>' . $link;
    }

    protected static function targetName(?string $tableName): string
    {
        if (is_nullorempty($tableName)) {
            return '-';
        }
        $table = CustomTable::getEloquent($tableName);
        return isset($table) ? strval($table->table_view_name) : strval($tableName);
    }
}
