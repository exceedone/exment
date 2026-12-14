<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\AiFeatureRequest;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Ai\AiDataFilter;
use Exceedone\Exment\Services\Ai\AiVision;
use Exceedone\Exment\Services\AiFeatures\AiFeatureCall;
use Exceedone\Exment\Services\AiFeatures\AiOcr;
use Exceedone\Exment\Services\AiFeatures\AiOcrConsent;
use Exceedone\Exment\Services\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * AI-OCR on the form of a new row (ISS03119): the document is given to the AI (submit), then the
 * form takes the result (status): at once with a provider that answers at once, else when the AI
 * answered; the values fill the fields of the form.
 *
 * Not found while AI-OCR is off (AiOcr::enabled), and for a table "Hidden from AI". Only for the
 * people who may add rows to the table; a result only for the person who asked. The first time, the
 * person agrees that the image goes to the AI as it is (AiOcrConsent; 428 until then).
 */
class AiOcrController extends Controller
{
    /** The answer while the person has not agreed that the image goes to the AI as it is (AiOcrConsent). */
    public const CONSENT_REQUIRED = 'consent_required';

    /**
     * @return JsonResponse|\Symfony\Component\HttpFoundation\Response
     */
    public function submit(Request $request, string $tableKey)
    {
        $table = $this->table($tableKey);
        if (!($table instanceof CustomTable)) {
            return $table;
        }
        // an image cannot be masked: the first time, the person agrees that it goes to the AI as it is
        if (!AiOcrConsent::given()) {
            if (strval($request->input('consent')) !== '1') {
                return $this->error(AiOcrConsent::text(), static::CONSENT_REQUIRED, 428);
            }
            AiOcrConsent::give();
        }
        $file = $request->file('file');
        if (!($file instanceof \Illuminate\Http\UploadedFile) || !$file->isValid()
            || !AiOcr::supports(strval($file->getClientOriginalName()), intval($file->getSize()))) {
            return $this->error(static::fileInvalidText(), 'file_invalid', 422);
        }
        $path = $file->getRealPath();
        $contents = is_string($path) ? file_get_contents($path) : false;
        if (!is_string($contents)) {
            return $this->error(static::fileInvalidText(), 'file_invalid', 422);
        }
        try {
            $row = AiOcr::submit($table, $contents, strval($file->getClientOriginalName()));
        } catch (\InvalidArgumentException $e) {
            return $this->error(strval(exmtrans('ai_ocr.no_columns')), 'no_columns', 422);
        }
        if ($row->status === AiFeatureRequest::FAILED) {
            // the reason only (the message of the provider is in the send log)
            return $this->error(AiFeatureCall::failureText($row->error_code), strval($row->error_code), 422);
        }
        return response()->json(['result' => true, 'request_id' => $row->request_id, 'status' => $row->status]);
    }

    /**
     * The state of a request: processing (ask again), completed (the values, given once) or failed.
     *
     * @return JsonResponse|\Symfony\Component\HttpFoundation\Response
     */
    public function status(Request $request, string $tableKey, string $requestId)
    {
        $table = $this->table($tableKey);
        if (!($table instanceof CustomTable)) {
            return $table;
        }
        /** @var AiFeatureRequest|null $row */
        $row = AiFeatureRequest::query()
            ->where('request_id', $requestId)
            ->where('feature', AiOcr::LOG_FEATURE)
            ->where('target', $table->table_name)
            ->where('created_user_id', \Exment::getUserId())
            ->first();
        if (is_null($row)) {
            return response()->json(['result' => false, 'message' => 'not found'], 404);
        }
        $row = AiOcr::check($row);
        if ($row->isOpen()) {
            return response()->json(['result' => true, 'status' => AiFeatureRequest::PROCESSING]);
        }
        if ($row->status === AiFeatureRequest::FAILED) {
            return response()->json([
                'result' => false,
                'status' => AiFeatureRequest::FAILED,
                'code' => $row->error_code,
                'message' => AiFeatureCall::failureText($row->error_code),
            ]);
        }
        // given once: what the AI read is not kept
        $values = AiOcr::take($row, $table);
        return response()->json([
            'result' => true,
            'status' => AiFeatureRequest::COMPLETED,
            'values' => (object)$values,
            'message' => strval(exmtrans('ai_ocr.filled', ['count' => count($values)])),
        ]);
    }

    /**
     * The table, or the answer refusing it.
     *
     * @return CustomTable|\Symfony\Component\HttpFoundation\Response
     */
    protected function table(string $tableKey)
    {
        if (!Features::allowed(AiOcr::FEATURE)) {
            return Features::deny(AiOcr::FEATURE, request());
        }
        $table = CustomTable::getEloquent($tableKey);
        if (!isset($table) || !AiOcr::enabled() || AiDataFilter::tableHidden($table)) {
            return response()->json(['result' => false, 'message' => 'not found'], 404);
        }
        if ($table->enableCreate() !== true) {
            return response()->json(['result' => false, 'message' => strval(\Exceedone\Exment\Enums\ErrorCode::PERMISSION_DENY()->getMessage())], 403);
        }
        return $table;
    }

    /**
     * The text of a file not read.
     */
    public static function fileInvalidText(): string
    {
        return strval(exmtrans('ai_ocr.file_invalid', [
            'image' => bytesToHuman(AiVision::MAX_IMAGE_BYTES),
            'pdf' => bytesToHuman(AiVision::MAX_PDF_BYTES),
        ]));
    }

    protected function error(string $message, string $code, int $status): JsonResponse
    {
        return response()->json([
            'result' => false,
            'code' => $code,
            'message' => $message,
            'toastr' => $message,
        ], $status);
    }
}
