<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\System;
use Exceedone\Exment\Services\Lookup\Lookup;
use Exceedone\Exment\Services\Lookup\LookupException;
use Exceedone\Exment\Services\Lookup\NtaClient;
use Exceedone\Exment\Services\Lookup\PostalSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The searches of the form of a record (address_lookup.js), for the users logged in, a few a
 * minute (the route): the addresses of a postal code, the postal codes of an address, the
 * companies of a name or a corporate number. The features guard them (Middleware\FeatureGuard:
 * 404 while one is not used). The browser gets the answer only: the application ID and the
 * secrets stay on the server.
 *
 *   GET webapi/postal_lookup/code?q=1000001
 *   GET webapi/postal_lookup/address?q=千代田区千代田
 *   GET webapi/corporate_lookup/search?q=国税商事
 */
class LookupController extends Controller
{
    public function postalCode(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            if (Lookup::postalSource() === Lookup::SOURCE_LOCAL && intval(System::lookup_postal_import_id()) <= 0) {
                throw new LookupException('no_data');
            }
            return PostalSearch::byCode(mb_substr(strval($request->query('q')), 0, 40));
        });
    }

    public function postalAddress(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            if (Lookup::postalSource() === Lookup::SOURCE_LOCAL && intval(System::lookup_postal_import_id()) <= 0) {
                throw new LookupException('no_data');
            }
            return PostalSearch::byAddress(strval($request->query('q')));
        });
    }

    public function corporate(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $query = mb_substr(trim(strval($request->query('q'))), 0, 150);
            if ($query === '') {
                return [];
            }
            return NtaClient::fromSettings()->searchCorporations($query);
        });
    }

    /**
     * @param \Closure(): array<int, array<string, mixed>> $search
     */
    protected function answer(\Closure $search): JsonResponse
    {
        try {
            return response()->json(['result' => true, 'items' => $search()]);
        } catch (LookupException $ex) {
            // the reason only: the detail of a service may say more than a user needs
            \Log::notice('[Exment] lookup: ' . $ex->getMessage());
            $status = in_array($ex->reason, ['invalid', 'too_many'], true) ? 422 : 503;
            return response()->json(['result' => false, 'message' => Lookup::errorMessage($ex)], $status);
        }
    }
}
