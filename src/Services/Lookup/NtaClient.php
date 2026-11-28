<?php

namespace Exceedone\Exment\Services\Lookup;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The Web-API of the National Tax Agency, with the application ID of the site (a system
 * setting; an "invoice" application ID serves both):
 *
 *   the corporate number publication site, version 4 (XML, type=12)
 *     GET {houjin}/num?id=&number=<13 digits>&type=12&history=0
 *     GET {houjin}/name?id=&name=<the name, full-width>&type=12&mode=2&target=1&close=1
 *       -> <corporations><count/>...<corporation><corporateNumber/><name/><furigana/>
 *          <prefectureName/><cityName/><streetNumber/><postCode/><closeDate/><closeCause/>...
 *   the invoice issuer publication site, version 1 (JSON, type=21)
 *     GET {invoice}/num?id=&number=T<13 digits>&type=21&history=0
 *       -> {"count", "announcement": [{"registratedNumber", "name", "address",
 *          "registrationDate", "disposalDate", "expireDate", "process", ...}]}
 *
 * An error is HTTP 400 with its code and message (CSV), 403 while the ID is limited for too
 * many requests, 404 for an ID that is not registered or valid. Only the server calls them: the
 * application ID is never sent to a browser, nor written to a log (the address of a request has
 * it, so a failure of the connection is told without its message). The answers are kept in the
 * cache (config exment.lookup.cache_seconds).
 */
class NtaClient
{
    /** The candidates shown at most. */
    public const MAX_RESULTS = 30;

    public function __construct(protected string $appId)
    {
    }

    /**
     * The client of the settings.
     *
     * @throws LookupException not set
     */
    public static function fromSettings(): self
    {
        $id = Lookup::ntaAppId();
        if ($id === null) {
            throw new LookupException('not_set');
        }
        return new self($id);
    }

    public static function houjinUrl(): string
    {
        return rtrim(strval(config('exment.lookup.houjin_api_url', 'https://api.houjin-bangou.nta.go.jp/4')), '/');
    }

    public static function invoiceUrl(): string
    {
        return rtrim(strval(config('exment.lookup.invoice_api_url', 'https://web-api.invoice-kohyo.nta.go.jp/1')), '/');
    }

    /**
     * The companies of a name (a part of it) or of a corporate number.
     *
     * @return array<int, array<string, mixed>>
     * @throws LookupException
     */
    public function searchCorporations(string $query): array
    {
        $query = trim($query);
        if (Lookup::looksLikeNumber($query)) {
            $number = Lookup::normalizeCorporateNumber($query);
            if ($number === null) {
                throw new LookupException('invalid', strval(exmtrans('lookup.errors.check_digit')));
            }
            return $this->cached('num:' . $number, function () use ($number) {
                return static::corporations($this->get(static::houjinUrl() . '/num', ['number' => $number, 'type' => '12', 'history' => '0']));
            });
        }

        // the name: full-width (the search of the names written in JIS level 1 and 2 asks for it)
        $name = mb_convert_kana(preg_replace('/\s+/u', ' ', $query) ?? '', 'ASKV', 'UTF-8');
        if (mb_strlen($name) < 2) {
            throw new LookupException('invalid', strval(exmtrans('lookup.errors.name_short')));
        }
        $name = mb_substr($name, 0, 150);
        return $this->cached('name:' . $name, function () use ($name) {
            return static::corporations($this->get(static::houjinUrl() . '/name', [
                'name' => $name,
                'type' => '12',
                // a part of the name, the names in JIS level 1 and 2 (the vague search), the closed too
                'mode' => '2',
                'target' => '1',
                'close' => '1',
            ]));
        });
    }

    /**
     * An invoice registration number: whether it is registered now, and as whom.
     *
     * @return array{found: bool, registered: bool, number: string, name: string, address: string, registration_date: string, disposal_date: string, expire_date: string}
     * @throws LookupException
     */
    public function checkInvoice(string $number): array
    {
        $result = $this->cached('invoice:' . $number, function () use ($number) {
            $response = $this->get(static::invoiceUrl() . '/num', ['number' => $number, 'type' => '21', 'history' => '0']);
            $json = $response->json();
            if (!is_array($json) || !array_key_exists('announcement', $json)) {
                throw new LookupException('failed', 'not the answer of the invoice Web-API');
            }
            $found = null;
            foreach ((array)$json['announcement'] as $announcement) {
                if (is_array($announcement) && strtoupper(strval($announcement['registratedNumber'] ?? '')) === $number) {
                    // the latest of the number
                    if ($found === null || strval($announcement['latest'] ?? '') === '1') {
                        $found = $announcement;
                    }
                }
            }
            return [static::invoiceResult($number, $found)];
        });
        $first = $result[0] ?? [];
        return [
            'found' => boolval($first['found'] ?? false),
            'registered' => boolval($first['registered'] ?? false),
            'number' => strval($first['number'] ?? $number),
            'name' => strval($first['name'] ?? ''),
            'address' => strval($first['address'] ?? ''),
            'registration_date' => strval($first['registration_date'] ?? ''),
            'disposal_date' => strval($first['disposal_date'] ?? ''),
            'expire_date' => strval($first['expire_date'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed>|null $announcement
     * @return array{found: bool, registered: bool, number: string, name: string, address: string, registration_date: string, disposal_date: string, expire_date: string}
     */
    protected static function invoiceResult(string $number, ?array $announcement): array
    {
        if ($announcement === null) {
            return ['found' => false, 'registered' => false, 'number' => $number, 'name' => '', 'address' => '', 'registration_date' => '', 'disposal_date' => '', 'expire_date' => ''];
        }
        $today = now()->toDateString();
        $registration = strval($announcement['registrationDate'] ?? '');
        $disposal = strval($announcement['disposalDate'] ?? '');
        $expire = strval($announcement['expireDate'] ?? '');
        // registered from its date, until it is cancelled ("disposal") or it ends ("expire")
        $registered = ($registration === '' || $registration <= $today)
            && ($disposal === '' || $disposal > $today)
            && ($expire === '' || $expire > $today);
        $name = strval($announcement['name'] ?? '');
        if ($name === '') {
            $name = strval($announcement['tradeName'] ?? '');
        }
        return [
            'found' => true,
            'registered' => $registered,
            'number' => $number,
            'name' => $name,
            'address' => strval($announcement['address'] ?? ''),
            'registration_date' => $registration,
            'disposal_date' => $disposal,
            'expire_date' => $expire,
        ];
    }

    /**
     * @param array<string, string> $query
     * @throws LookupException
     */
    protected function get(string $url, array $query): Response
    {
        try {
            $response = Http::timeout(max(1, intval(config('exment.lookup.timeout', 8))))
                ->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'Exment'])
                ->get($url, array_merge(['id' => $this->appId], $query));
        } catch (\Throwable $ex) {
            // not the message: it has the address, with the application ID in it
            throw new LookupException('unreachable', strval(parse_url($url, PHP_URL_HOST)));
        }
        $status = $response->status();
        if ($status === 200) {
            return $response;
        }
        if ($status === 403) {
            throw new LookupException('limited');
        }
        if ($status === 404) {
            throw new LookupException('rejected');
        }
        if ($status === 400) {
            [$code, $message] = static::errorOf($response);
            if ($code === '180') {
                throw new LookupException('too_many');
            }
            throw new LookupException('invalid', trim($code . ' ' . $message));
        }
        throw new LookupException('failed', 'HTTP ' . $status);
    }

    /**
     * The code and the message of an error (CSV: the code, the message).
     *
     * @return array{0: string, 1: string}
     */
    public static function errorOf(Response $response): array
    {
        $body = $response->body();
        if (!mb_check_encoding($body, 'UTF-8')) {
            $converted = mb_convert_encoding($body, 'UTF-8', 'SJIS-win');
            $body = is_string($converted) ? $converted : '';
        }
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            $cells = str_getcsv($line, ',', '"', '');
            $code = trim(strval($cells[0] ?? ''));
            if (preg_match('/\A[0-9]{3,4}\z/', $code) === 1) {
                return [$code, mb_strimwidth(trim(strval($cells[1] ?? '')), 0, 200, '…')];
            }
        }
        return ['', mb_strimwidth(trim(strip_tags($body)), 0, 200, '…')];
    }

    /**
     * The companies of an answer in XML.
     *
     * @return array<int, array<string, mixed>>
     * @throws LookupException
     */
    public static function corporations(Response $response): array
    {
        $body = $response->body();
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($xml === false || $xml->getName() !== 'corporations') {
            throw new LookupException('failed', 'not the answer of the corporate number Web-API');
        }
        $items = [];
        foreach ($xml->corporation ?? [] as $corporation) {
            $text = function (string $name) use ($corporation): string {
                return trim(strval($corporation->{$name} ?? ''));
            };
            $number = $text('corporateNumber');
            if ($number === '') {
                continue;
            }
            $postal = $text('postCode');
            $address = $text('prefectureName') . $text('cityName') . $text('streetNumber');
            $items[] = [
                'number' => $number,
                'name' => $text('name'),
                'furigana' => $text('furigana'),
                'kind' => $text('kind'),
                'postal_code' => $postal === '' ? '' : Lookup::formatPostalCode($postal),
                'prefecture' => $text('prefectureName'),
                'city' => $text('cityName'),
                'street' => $text('streetNumber'),
                'address' => $address !== '' ? $address : $text('addressOutside'),
                'closed' => $text('closeDate') !== '',
                'close_date' => $text('closeDate'),
                'close_cause' => $text('closeCause'),
            ];
            if (count($items) >= static::MAX_RESULTS) {
                break;
            }
        }
        return $items;
    }

    /**
     * @param \Closure(): array<int, array<string, mixed>> $callback
     * @return array<int, array<string, mixed>>
     */
    protected function cached(string $key, \Closure $callback): array
    {
        $seconds = intval(config('exment.lookup.cache_seconds', 86400));
        $cacheKey = 'exment_lookup_nta:' . hash('sha256', $key);
        if ($seconds > 0) {
            $value = Cache::get($cacheKey);
            if (is_array($value)) {
                return $value;
            }
        }
        $value = $callback();
        if ($seconds > 0) {
            Cache::put($cacheKey, $value, $seconds);
        }
        return $value;
    }
}
