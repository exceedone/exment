<?php

namespace Exceedone\Exment\Controllers;

use Carbon\Carbon;
use Exceedone\Exment\Enums\Permission;
use Exceedone\Exment\Model\AiServiceRequest;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiProviderException;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\AiAgent\AiAgents;
use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceClient;
use Exceedone\Exment\Services\AiService\AiServiceException;
use Exceedone\Exment\Services\AiService\AiServiceFeatures;
use Exceedone\Exment\Services\AiService\AiServiceOcr;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * AI-OCR with the AI of exments.com on the form of a new row (ISS03119, stage 2): the document is
 * sent (submit), then the form asks for the result (status) until the AI read it; the values fill
 * the fields of the form.
 *
 * With BYO AI (stage 2b), the document is read at once by the AI of the site's own key; the form
 * takes the values the same way (status).
 *
 * Not found while AI-OCR has no AI (AiServiceFeatures::via), and for a table "Hidden from AI". Only
 * for the people who may add rows to the table; a result only for the person who asked.
 */
class AiServiceOcrController extends Controller
{
    /**
     * @return JsonResponse|\Symfony\Component\HttpFoundation\Response
     */
    public function submit(Request $request, string $tableKey)
    {
        $table = $this->table($tableKey);
        if (!($table instanceof CustomTable)) {
            return $table;
        }
        $file = $request->file('file');
        if (!($file instanceof \Illuminate\Http\UploadedFile) || !$file->isValid()
            || !AiServiceOcr::supports(strval($file->getClientOriginalName()), intval($file->getSize()))) {
            return $this->error(static::fileInvalidText(), 'file_invalid', 422);
        }
        $path = $file->getRealPath();
        $contents = is_string($path) ? file_get_contents($path) : false;
        if (!is_string($contents)) {
            return $this->error(static::fileInvalidText(), 'file_invalid', 422);
        }
        try {
            $row = AiServiceOcr::submit($table, $contents, strval($file->getClientOriginalName()));
        } catch (AiServiceException $e) {
            return $this->error($e->text(), $e->errorCode, 422, $this->buyUrl($e->errorCode, $e->buyUrl));
        } catch (AiProviderException $e) {
            // BYO AI: the reason only (the message of the provider is in the send log)
            return $this->error(static::byoFailedText('byo_' . $e->reason), 'byo_' . $e->reason, 422);
        } catch (\InvalidArgumentException $e) {
            return $this->error(strval(exmtrans('ai_service.ocr.no_columns')), 'no_columns', 422);
        }
        return response()->json(['result' => true, 'request_id' => $row->request_id, 'status' => $row->status]);
    }

    /**
     * The state of a request: pending (ask again), completed (the values, given once) or failed.
     *
     * @return JsonResponse|\Symfony\Component\HttpFoundation\Response
     */
    public function status(Request $request, string $tableKey, string $requestId)
    {
        $table = $this->table($tableKey);
        if (!($table instanceof CustomTable)) {
            return $table;
        }
        /** @var AiServiceRequest|null $row */
        $row = AiServiceRequest::query()
            ->where('request_id', $requestId)
            ->where('action_type', AiServiceOcr::ACTION_TYPE)
            ->where('target', $table->table_name)
            ->where('created_user_id', \Exment::getUserId())
            ->first();
        if (is_null($row)) {
            return response()->json(['result' => false, 'message' => 'not found'], 404);
        }
        // BYO AI reads at once: one still open was cut off (it is not asked of exments.com)
        if ($row->isOpen() && $row->via === AiServiceRequest::VIA_BYO) {
            $row->status = AiServiceRequest::FAILED;
            $row->error_code = 'byo_' . AiProviderException::API;
            $row->finished_at = Carbon::now();
            $row->save();
        }
        // the form asks often; the service only when the time of the request came (or it waited too long)
        if ($row->isOpen() && (is_null($row->next_poll_at) || Carbon::now()->greaterThanOrEqualTo($row->next_poll_at)
            || (isset($row->expires_at) && Carbon::now()->greaterThanOrEqualTo($row->expires_at)))) {
            $row = AiServiceRequests::poll($row);
        }
        if ($row->isOpen()) {
            return response()->json(['result' => true, 'status' => AiServiceRequest::PENDING]);
        }
        if ($row->status === AiServiceRequest::FAILED) {
            $code = strval($row->error_code);
            return response()->json(array_filter([
                'result' => false,
                'status' => AiServiceRequest::FAILED,
                'code' => $row->error_code,
                // the reason: a code of the contract, of the OCR of the market (error.code), or of BYO AI (byo_)
                'message' => str_starts_with($code, 'byo_') ? static::byoFailedText($code) : AiServiceOcr::failureText($code),
                'buy_url' => $this->buyUrl($code),
            ], fn ($value) => !is_null($value)));
        }
        $values = AiServiceOcr::values($row, $table);
        // given once: what the AI read is not kept
        $row->setOutput(null);
        $row->save();
        return response()->json([
            'result' => true,
            'status' => AiServiceRequest::COMPLETED,
            'values' => (object)$values,
            'message' => strval(exmtrans('ai_service.ocr.filled', ['count' => count($values)])),
        ]);
    }

    /**
     * The table, or the answer refusing it.
     *
     * @return CustomTable|\Symfony\Component\HttpFoundation\Response
     */
    protected function table(string $tableKey)
    {
        if (!AiService::enabled() && !AiAgents::enabled()) {
            return Features::deny(AiService::FEATURE, request());
        }
        $table = CustomTable::getEloquent($tableKey);
        if (!isset($table) || is_null(AiServiceFeatures::via(AiServiceFeatures::OCR)) || AiDataFilter::tableHidden($table)) {
            return response()->json(['result' => false, 'message' => 'not found'], 404);
        }
        if ($table->enableCreate() !== true) {
            return response()->json(['result' => false, 'message' => strval(\Exceedone\Exment\Enums\ErrorCode::PERMISSION_DENY()->getMessage())], 403);
        }
        return $table;
    }

    /**
     * The text of a file not read, for the AI used now.
     */
    public static function fileInvalidText(): string
    {
        if (AiServiceFeatures::via(AiServiceFeatures::OCR) === AiServiceFeatures::BYO) {
            return strval(exmtrans('ai_service.ocr.file_invalid_byo', [
                'image' => bytesToHuman(AiVision::MAX_IMAGE_BYTES),
                'pdf' => bytesToHuman(AiVision::MAX_PDF_BYTES),
            ]));
        }
        return strval(exmtrans('ai_service.ocr.file_invalid', ['max' => '20MB']));
    }

    /**
     * The text of a reading of BYO AI that failed (byo_ and the reason).
     */
    public static function byoFailedText(string $code): string
    {
        $reason = substr($code, 4);
        $key = in_array($reason, ['not_installed', 'no_key', 'auth', 'timeout', 'connection', 'rate_limit', 'unavailable', 'daily_limit'], true) ? $reason : 'api';
        return strval(exmtrans('ai_service.ocr.byo_errors.' . $key));
    }

    /**
     * The page to buy credits, for a system administrator when the credits ran out: the one the
     * service gave with the error, else the one of the site kept from the connection test.
     */
    protected function buyUrl(string $code, ?string $given = null): ?string
    {
        if ($code !== AiServiceException::INSUFFICIENT_CREDITS) {
            return null;
        }
        $user = \Exment::user();
        if (!isset($user) || !$user->hasPermission(Permission::SYSTEM)) {
            return null;
        }
        if (!is_null($given)) {
            return $given;
        }
        try {
            $site = AiServiceClient::make()->cachedSite();
        } catch (\Throwable $e) {
            return null;
        }
        $credits = is_array($site) && is_array($site['credits'] ?? null) ? $site['credits'] : [];
        $url = $credits['buy_url'] ?? null;
        return is_string($url) ? AiServiceClient::safeUrl($url) : null;
    }

    protected function error(string $message, string $code, int $status, ?string $buyUrl = null): JsonResponse
    {
        return response()->json(array_filter([
            'result' => false,
            'code' => $code,
            'message' => $message,
            'toastr' => $message,
            'buy_url' => $buyUrl,
        ], fn ($value) => !is_null($value)), $status);
    }
}
