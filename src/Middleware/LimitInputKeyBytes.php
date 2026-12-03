<?php

namespace Exceedone\Exment\Middleware;

use Closure;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Refuses a request whose input keys are too large in all, before Laravel's TrimStrings and
 * ConvertEmptyStringsToNull read them (CVE-2026-142612, GHSA-8h64-cpq2-9h2g).
 *
 * Those middleware walk the input and build "prefix.key" for every value. A JSON body with one
 * huge key over many values makes that string again and again: a small request costs a lot of CPU
 * and memory. Laravel 12.74.0 counts the bytes of the keys and stops at 20 MB
 * (TransformsRequest::$maxKeyBytes); Laravel 10 has no fix, so the same count is made here, first.
 * It only adds lengths, and builds no string.
 */
class LimitInputKeyBytes
{
    /** The limit of the keys of one request, in bytes: Laravel 12.74.0's. */
    public const MAX_KEY_BYTES = 20 * 1024 * 1024;

    /** @var int the bytes counted so far for the request */
    protected int $keyBytes = 0;

    /**
     * @param Request $request
     * @param Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $this->keyBytes = 0;
        // the bags TransformsRequest::clean() walks, in its order
        $this->countBag($request->query);
        if ($request->isJson()) {
            $this->countBag($request->json());
        } elseif ($request->request !== $request->query) {
            $this->countBag($request->request);
        }

        return $next($request);
    }

    protected function countBag(ParameterBag $bag): void
    {
        $this->countArray($bag->all(), 0);
    }

    /**
     * The bytes TransformsRequest::cleanArray() would build: for every key, the length of its
     * prefix ("a.b.") and of the key; a nested array goes on with the prefix "prefix + key + .".
     *
     * @param array<mixed> $data
     */
    protected function countArray(array $data, int $prefixLength): void
    {
        foreach ($data as $key => $value) {
            $keyLength = strlen((string) $key);
            $this->keyBytes += $prefixLength + $keyLength;
            if ($this->keyBytes > static::MAX_KEY_BYTES) {
                throw new PostTooLargeException('The cumulative size of the input keys is too large.');
            }
            if (is_array($value)) {
                $this->countArray($value, $prefixLength + $keyLength + 1);
            }
        }
    }
}
