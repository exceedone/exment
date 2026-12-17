<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\DocumentLayout;
use Exceedone\Exment\Services\Document\DocumentIssues;
use Exceedone\Exment\Services\Document\DocumentLayouts;
use Exceedone\Exment\Services\Document\DocumentPrinter;
use Exceedone\Exment\Services\Document\DocumentRenderException;
use Exceedone\Exment\Services\Document\UnsavedDocument;
use Exceedone\Exment\Services\Features;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * The document buttons of the data page (forms without templates, phase F4):
 *
 * - GET  data/{table}/{id}/document/{layout}        the PDF, shown and not kept (the preview).
 *   One that cannot be made: a page that says why for a browser, JSON or text for a script.
 *   For a user who may read the record; a draft only for a user who may change the table.
 * - POST data/{table}/{id}/document/{layout}/issue  the PDF kept as an attachment of the record,
 *   with its SHA-256 (DocumentIssues). For a user who may change the record.
 *
 * The record is read through the permission of the user (a record they may not see is "not
 * found"); the layout must be of the table of the record.
 */
class DocumentLayoutDataController extends Controller
{
    /**
     * @param string $tableKey
     * @param mixed $id
     * @param string $layoutUuid
     */
    public function preview(Request $request, $tableKey, $id, $layoutUuid): Response
    {
        $found = static::find($tableKey, $id, $layoutUuid);
        if ($found instanceof Response) {
            return $found;
        }
        [$layout, $value] = $found;
        try {
            $pdf = DocumentPrinter::pdf($layout, $value, true);
        } catch (DocumentRenderException $e) {
            return static::previewRefused($request, $e, $value);
        }
        return response($pdf->content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => static::disposition('inline', $pdf->fileName),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param string $tableKey
     * @param mixed $id
     * @param string $layoutUuid
     * @return Response
     */
    public function issue(Request $request, $tableKey, $id, $layoutUuid)
    {
        $found = static::find($tableKey, $id, $layoutUuid);
        if ($found instanceof Response) {
            return $found;
        }
        [$layout, $value] = $found;
        try {
            $issue = DocumentIssues::issue($layout, $value);
        } catch (DocumentRenderException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['result' => false, 'message' => $e->getMessage(), 'toastr' => $e->getMessage()], $e->isDenied() ? 403 : 422);
            }
            admin_toastr($e->getMessage(), 'error');
            return redirect()->to($value->getUrl());
        }
        $message = strval(exmtrans('document_layout.issue.done', ['name' => $issue->file_name]));
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['result' => true, 'message' => $message, 'toastr' => $message, 'file_uuid' => $issue->file_uuid, 'sha256' => $issue->sha256], 201);
        }
        admin_toastr($message);
        return redirect()->to($value->getUrl());
    }

    /**
     * The preview of a record not saved yet (the screen where a document is written): POST
     * data/{table}/document_preview/{layout} with values (the columns of the record), children
     * ([child table => [lines]]), id (the record, when it is saved already) and format (html: the
     * HTML as JSON, for a sandboxed frame; pdf: the PDF). Nothing is saved (UnsavedDocument).
     *
     * @param string $tableKey
     * @param string $layoutUuid
     */
    public function unsaved(Request $request, $tableKey, $layoutUuid): Response
    {
        if (!DocumentLayouts::enabled()) {
            return Features::deny(DocumentLayouts::FEATURE);
        }
        $table = CustomTable::getEloquent($tableKey);
        $layout = $table instanceof CustomTable && is_uuid($layoutUuid)
            ? DocumentLayout::query()->where('uuid', $layoutUuid)->where('custom_table_id', $table->id)->first() : null;
        if (!$layout instanceof DocumentLayout) {
            return response()->json(['result' => false, 'message' => exmtrans('common.message.notfound')], 404);
        }
        $values = $request->input('values');
        $children = $request->input('children');
        $id = $request->input('id');
        $values = is_array($values) ? $values : [];
        $children = is_array($children) ? $children : [];
        $id = is_int($id) || is_string($id) ? $id : null;
        try {
            if ($request->input('format') === 'pdf') {
                $pdf = UnsavedDocument::pdf($layout, $values, $children, $id);
                return response($pdf->content, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => static::disposition('inline', $pdf->fileName),
                    'Cache-Control' => 'no-store',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
            $html = UnsavedDocument::html($layout, $values, $children, $id);
        } catch (DocumentRenderException $e) {
            return response()->json(['result' => false, 'message' => $e->getMessage()], $e->isDenied() ? 403 : 422);
        }
        return response()->json(['result' => true, 'html' => $html], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * A preview that cannot be made (no issuer yet, the seal not allowed, too many lines...): the
     * preview opens in a tab of its own, so a browser gets a page that says why, with the way to the
     * settings of the issuer when that is what is missing (not a tab with only a line of text).
     * Scripts get JSON (they ask for it) or the text as before; the status is the same (403 / 422).
     */
    protected static function previewRefused(Request $request, DocumentRenderException $e, CustomValue $value): Response
    {
        $status = $e->isDenied() ? 403 : 422;
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['result' => false, 'reason' => $e->reason(), 'message' => $e->getMessage()], $status);
        }
        if (!str_contains(strtolower(strval($request->headers->get('Accept'))), 'text/html')) {
            return response($e->getMessage(), $status, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $user = \Exment::user();
        $html = view('exment::document_layout.preview_error', [
            'reason' => $e->reason(),
            'message' => $e->getMessage(),
            'may_set_issuer' => isset($user) && $user->hasPermission(Permission::SYSTEM),
            'issuer_url' => admin_url('document_issuer'),
            'back_url' => $value->getUrl(),
        ])->render();
        return response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * The layout and the record, or the response of "not found".
     *
     * @param mixed $id
     * @return array{0: DocumentLayout, 1: CustomValue}|Response
     */
    protected static function find(string $tableKey, $id, string $layoutUuid)
    {
        if (!DocumentLayouts::enabled()) {
            return Features::deny(DocumentLayouts::FEATURE);
        }
        $notFound = response(strval(exmtrans('common.message.notfound')), 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $table = CustomTable::getEloquent($tableKey);
        if (!$table instanceof CustomTable || !is_numeric($id) || !is_uuid($layoutUuid)) {
            return $notFound;
        }
        $layout = DocumentLayout::query()->where('uuid', $layoutUuid)->where('custom_table_id', $table->id)->first();
        // read through the permission of the user: a record they may not see is not found
        $value = $table->getValueModel(intval($id));
        if (!$layout instanceof DocumentLayout || !$value instanceof CustomValue) {
            return $notFound;
        }
        return [$layout, $value];
    }

    protected static function disposition(string $type, string $fileName): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName) ?: 'document.pdf';
        return $type . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($fileName);
    }
}
