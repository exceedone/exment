<?php

namespace Exceedone\Exment\Services\Lookup;

use Exceedone\Exment\Model\System;
use Illuminate\Support\Facades\DB;

/**
 * The addresses of a postal code, and the postal codes of an address typed in part: from the
 * data kept on the server (no request leaves it: it works without the internet), or from the
 * API of Japan Post, as the administrator chose (Lookup::postalSource()).
 *
 * An item: postal_code (7 digits), prefecture, city, town, street (an office), office_name,
 * note (the part in parentheses of the data), digital_address (the API), address (all in one).
 */
class PostalSearch
{
    public const MAX_RESULTS = 30;

    /**
     * @return array<int, array<string, mixed>>
     * @throws LookupException
     */
    public static function byCode(string $input): array
    {
        $code = Lookup::normalizePostalCode($input);
        $api = Lookup::postalSource() === Lookup::SOURCE_JAPANPOST_API;
        if ($code === null) {
            // a digital address: the API only
            $digital = $api ? Lookup::normalizeDigitalAddress($input) : null;
            if ($digital === null) {
                return [];
            }
            return static::unique(static::client()->searchCode($digital));
        }
        if ($api) {
            return static::unique(static::client()->searchCode($code));
        }

        $rows = DB::table(PostalImporter::TABLE)
            ->where('import_id', intval(System::lookup_postal_import_id()))
            ->where('postal_code', $code)
            ->orderBy('kind')
            ->orderBy('id')
            ->limit(200)
            ->get();
        return static::unique($rows->map(function ($row) {
            return static::item((array)$row);
        })->all());
    }

    /**
     * The postal codes of an address typed in part (the words of it, each somewhere in the
     * prefecture, the city, the town or the office).
     *
     * @return array<int, array<string, mixed>>
     * @throws LookupException
     */
    public static function byAddress(string $input): array
    {
        $input = trim(preg_replace('/\s+/u', ' ', $input) ?? '');
        if (mb_strlen($input) < 2) {
            return [];
        }
        $input = mb_substr($input, 0, 100);
        if (Lookup::postalSource() === Lookup::SOURCE_JAPANPOST_API) {
            return array_slice(static::unique(static::client()->searchAddress($input)), 0, static::MAX_RESULTS);
        }

        // the data writes the numbers and the letters full-width
        $words = array_values(array_filter(explode(' ', mb_convert_kana($input, 'KVAs', 'UTF-8')), function ($word) {
            return $word !== '';
        }));
        // the wildcards of LIKE are taken off (the data has none): escaping them differs by database
        $words = array_values(array_filter(array_map(function ($word) {
            return str_replace(['\\', '%', '_', '％', '＿', '￥', '＼'], '', $word);
        }, array_slice($words, 0, 5)), function ($word) {
            return $word !== '';
        }));
        if (count($words) === 0) {
            return [];
        }
        $query = DB::table(PostalImporter::TABLE)->where('import_id', intval(System::lookup_postal_import_id()));
        foreach ($words as $word) {
            $query->where('search_text', 'like', '%' . $word . '%');
        }
        $rows = $query->orderBy('kind')->orderBy('postal_code')->orderBy('id')->limit(static::MAX_RESULTS * 3)->get();
        return array_slice(static::unique($rows->map(function ($row) {
            return static::item((array)$row);
        })->all()), 0, static::MAX_RESULTS);
    }

    /**
     * @throws LookupException
     */
    protected static function client(): JapanPostApiClient
    {
        $client = JapanPostApiClient::fromSettings();
        if ($client === null) {
            throw new LookupException('not_set');
        }
        return $client;
    }

    /**
     * An item from a row of the data (or of the API).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function item(array $row): array
    {
        $item = [
            'postal_code' => strval($row['postal_code'] ?? ''),
            'prefecture' => strval($row['prefecture'] ?? ''),
            'city' => strval($row['city'] ?? ''),
            'town' => strval($row['town'] ?? ''),
            'street' => strval($row['street'] ?? ''),
            'office_name' => strval($row['office_name'] ?? ''),
            'note' => strval($row['town_note'] ?? ''),
            'digital_address' => strval($row['digital_address'] ?? ''),
        ];
        $item['formatted_postal_code'] = Lookup::formatPostalCode($item['postal_code']);
        $item['address'] = $item['prefecture'] . $item['city'] . $item['town'] . $item['street'];
        return $item;
    }

    /**
     * The items without the ones that fill the same (the rows that differ by their note only).
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    protected static function unique(array $items): array
    {
        $unique = [];
        foreach ($items as $item) {
            $key = implode("\n", [$item['postal_code'], $item['address'], $item['office_name']]);
            if (!array_key_exists($key, $unique)) {
                $unique[$key] = $item;
            } elseif (strval($item['note']) !== '' && !str_contains(strval($unique[$key]['note']), strval($item['note']))) {
                $unique[$key]['note'] = mb_strimwidth(trim($unique[$key]['note'] . '、' . $item['note'], '、'), 0, 120, '…');
            }
        }
        return array_values($unique);
    }
}
