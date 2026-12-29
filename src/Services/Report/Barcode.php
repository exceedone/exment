<?php

namespace Exceedone\Exment\Services\Report;

use InvalidArgumentException;

final class Barcode
{
    /** @return array{string,string} TCPDF encoding and data */
    public static function encode(string $type, string $data): array
    {
        $pattern = match ($type) {
            'C128' => '/^[ -~]{1,100}$/D',
            'C39' => '~^[A-Z0-9 .$/+%-]{1,80}$~D',
            'CODABAR' => '~^[0-9$:/.+-]{1,80}$~D',
            'I25' => '/^(?:[0-9]{2}){1,40}$/D',
            'EAN8' => '/^[0-9]{7,8}$/D',
            'EAN13' => '/^[0-9]{12,13}$/D',
            'ITF-14' => '/^[0-9]{13,14}$/D',
            'GS1-128' => '/^[0-9]{2}[ -~\x1d]{1,98}$/D',
            default => throw new InvalidArgumentException(),
        };
        if (!preg_match($pattern, $data)) {
            throw new InvalidArgumentException();
        }
        if ($type === 'GS1-128') {
            // FNC1 precedes the first application identifier and separates variable-length elements.
            return ['C128', chr(241).str_replace(chr(29), chr(241), $data)];
        }
        $length = ['EAN8' => 8, 'EAN13' => 13, 'ITF-14' => 14][$type] ?? null;
        if ($length) {
            $base = substr($data, 0, $length - 1);
            $sum = 0;
            foreach (str_split(strrev($base)) as $i => $digit) {
                $sum += (int)$digit * ($i % 2 === 0 ? 3 : 1);
            }
            $full = $base.((10 - $sum % 10) % 10);
            if (strlen($data) === $length && $data !== $full) {
                throw new InvalidArgumentException();
            }
            return [$type === 'ITF-14' ? 'I25' : $type, $full];
        }
        return [$type, $data];
    }
}
