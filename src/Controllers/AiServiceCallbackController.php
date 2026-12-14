<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\AiService\AiService;
use Exceedone\Exment\Services\AiService\AiServiceRequests;
use Exceedone\Exment\Services\AiService\CallbackSignature;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The callback of the AI service of exments.com (ISS03119, push): the result of a request, with
 * the same body as the polling, given to the same handler (AiServiceRequests::apply()).
 *
 * Not routed in 8.0: every site polls (AiService::callback()), the service does not sign its
 * callbacks yet. Kept for when it does; until then it answers not found anyway.
 *
 * Not found while the feature is off, or while the site polls (no secret of the callbacks). The
 * signature (X-Exment-Signature) must be good and less than 5 minutes old, and the same request_id
 * and time are taken once (CallbackSignature).
 */
class AiServiceCallbackController extends Controller
{
    public function handle(Request $request): \Illuminate\Http\JsonResponse
    {
        if (!AiService::enabled() || AiService::callback() !== AiService::CALLBACK_PUSH) {
            return response()->json(['message' => 'not found'], 404);
        }
        $secret = strval(AiService::callbackSecret());
        $body = strval($request->getContent());
        $header = strval($request->header(CallbackSignature::HEADER));
        $result = CallbackSignature::verify($header, $body, $secret);
        if ($result !== CallbackSignature::OK) {
            return response()->json(['message' => $result], 401);
        }
        $data = json_decode($body, true);
        if (!is_array($data) || !is_string($data['request_id'] ?? null) || $data['request_id'] === '') {
            return response()->json(['message' => 'bad request'], 400);
        }
        if (!CallbackSignature::remember(strval($data['request_id']), strval(CallbackSignature::timeOf($header)))) {
            return response()->json(['message' => CallbackSignature::REPLAY], 409);
        }
        $row = AiServiceRequests::handleCallback($data);
        if (is_null($row)) {
            return response()->json(['message' => 'unknown request'], 404);
        }
        return response()->json(['result' => true, 'status' => $row->status]);
    }
}
