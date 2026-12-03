<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentDelivery;
use Exceedone\Exment\Model\DocumentIssue;
use Exceedone\Exment\Services\Document\DocumentDeliveries;
use Exceedone\Exment\Services\Document\DocumentIssues;
use Exceedone\Exment\Services\Document\DocumentRenderException;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Http\Request;

/**
 * Sending the issued documents of a record by mail (ISS02990, S5), from its data page:
 * - GET  data/{table}/{id}/document_delivery                          the documents issued, their sendings
 * - POST data/{table}/{id}/document_delivery/{issue}                  send one (a user who may change the record)
 * - POST data/{table}/{id}/document_delivery/{issue}/{delivery}/revoke stop a link now
 * While the feature document_delivery is off: 404. A record the user may not see: 404.
 */
class DocumentDeliveryController extends AdminControllerBase
{
    public function __construct()
    {
        $this->setPageInfo(exmtrans('document_delivery.header'), exmtrans('document_delivery.header'), exmtrans('document_delivery.description'), 'fa-envelope-o');
    }

    /**
     * @param mixed $id
     */
    protected static function record(string $tableKey, $id): CustomValue
    {
        if (!DocumentDeliveries::enabled()) {
            abort(404);
        }
        $table = CustomTable::getEloquent($tableKey);
        $value = isset($table) ? $table->getValueModel($id) : null;
        if (!$value instanceof CustomValue || $value->enableAccess() !== true) {
            abort(404);
        }
        return $value;
    }

    /**
     * @param mixed $issueId
     */
    protected static function issueOf(CustomValue $value, $issueId): DocumentIssue
    {
        /** @var DocumentIssue|null $issue */
        $issue = DocumentIssue::query()->whereKey($issueId)
            ->where('custom_table_id', $value->custom_table->id)->where('custom_value_id', $value->id)->first();
        if (!isset($issue)) {
            abort(404);
        }
        return $issue;
    }

    /**
     * @param mixed $id
     */
    public function list(Request $request, Content $content, string $tableKey, $id): Content
    {
        $value = static::record($tableKey, $id);
        // the addresses of the receivers and when they opened: for who may send, not every viewer
        if (!DocumentIssues::mayIssue($value)) {
            abort(403);
        }
        $this->AdminContent($content);
        $content->row(view('exment::document_delivery.index', [
            'value' => $value,
            'issues' => DocumentIssues::ofValue($value),
            'deliveries' => DocumentDeliveries::ofValue($value)->groupBy('document_issue_id'),
            'mayIssue' => DocumentIssues::mayIssue($value),
            'base' => admin_urls('data', $value->custom_table->table_name, $value->id, 'document_delivery'),
            'days' => DocumentDeliveries::DAYS,
        ]));
        return $content;
    }

    /**
     * @param mixed $id
     * @param mixed $issueId
     */
    public function send(Request $request, string $tableKey, $id, $issueId): \Illuminate\Http\RedirectResponse
    {
        $value = static::record($tableKey, $id);
        $issue = static::issueOf($value, $issueId);
        $request->validate([
            'to_email' => 'required|string|max:256',
            'to_name' => 'nullable|string|max:256',
            'cc' => 'nullable|string|max:2000',
            'subject' => 'nullable|string|max:512',
            'days' => 'nullable|integer|min:1|max:' . DocumentDeliveries::MAX_DAYS,
        ]);
        $back = admin_urls('data', $value->custom_table->table_name, $value->id, 'document_delivery');
        try {
            $cc = preg_split('/[\s,;]+/', strval($request->get('cc', ''))) ?: [];
            DocumentDeliveries::send($issue, strval($request->get('to_email')), $request->get('to_name'), $cc, $request->get('subject'),
                intval($request->get('days', DocumentDeliveries::DAYS)));
            admin_toastr(exmtrans('document_delivery.sent', ['email' => strval($request->get('to_email'))]));
        } catch (DocumentRenderException|\InvalidArgumentException $e) {
            admin_toastr($e->getMessage(), 'error');
        }
        return redirect()->to($back);
    }

    /**
     * @param mixed $id
     * @param mixed $issueId
     * @param mixed $deliveryId
     */
    public function revoke(Request $request, string $tableKey, $id, $issueId, $deliveryId): \Illuminate\Http\RedirectResponse
    {
        $value = static::record($tableKey, $id);
        $issue = static::issueOf($value, $issueId);
        if (!DocumentIssues::mayIssue($value)) {
            abort(403);
        }
        /** @var DocumentDelivery $delivery */
        $delivery = DocumentDelivery::query()->whereKey($deliveryId)->where('document_issue_id', $issue->id)->firstOrFail();
        DocumentDeliveries::revoke($delivery);
        admin_toastr(exmtrans('document_delivery.revoked'));
        return redirect()->to(admin_urls('data', $value->custom_table->table_name, $value->id, 'document_delivery'));
    }
}
