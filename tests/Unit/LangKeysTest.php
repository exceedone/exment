<?php

namespace Exceedone\Exment\Tests\Unit;

use Exceedone\Exment\Services\UserLocale;

/**
 * Every installed language (each folder of resources/lang) has every text of ja (ISS02835).
 * As the command exment:checklang, which lists the missing keys.
 */
class LangKeysTest extends UnitTestBase
{
    public function testEveryInstalledLocaleHasTheKeysOfJa(): void
    {
        $ja = require exment_package_path('resources/lang/ja/exment.php');
        $this->assertIsArray($ja);
        $jaKeys = array_keys(array_dot($ja));

        $missing = [];
        foreach (UserLocale::installed() as $locale) {
            $path = exment_package_path("resources/lang/$locale/exment.php");
            if ($locale === 'ja' || !is_file($path)) {
                continue;
            }
            $lang = require $path;
            $this->assertIsArray($lang, "$locale/exment.php");
            $flat = array_dot($lang);
            foreach ($jaKeys as $key) {
                if (!array_key_exists($key, $flat)) {
                    $missing[$locale][] = $key;
                }
            }
        }

        $report = collect($missing)->map(function ($keys, $locale) {
            return "$locale: " . count($keys) . " missing (" . implode(', ', array_slice($keys, 0, 20)) . (count($keys) > 20 ? ', ...' : '') . ')';
        })->implode("\n");
        $this->assertEmpty($missing, "missing keys (php artisan exment:checklang lists all):\n" . $report);
    }

    /**
     * Every text the commands use (exmtrans('...'), 'exment::exment....') is in ja and en: a missing
     * one is printed as its key (exment:install printed "exment::exment.system.queue_by_cron").
     */
    public function testTheTextsOfTheCommandsAreInJaAndEn(): void
    {
        $langs = [];
        foreach (['ja', 'en'] as $locale) {
            $lang = require exment_package_path("resources/lang/$locale/exment.php");
            $this->assertIsArray($lang);
            $langs[$locale] = array_dot($lang);
        }

        $missing = [];
        $checked = 0;
        foreach (glob(exment_package_path('src/Console') . '/*.php') ?: [] as $file) {
            foreach (static::textKeys((string) file_get_contents($file)) as $key) {
                $checked++;
                foreach ($langs as $locale => $flat) {
                    if (!static::hasKey($flat, $key)) {
                        $missing[] = "$locale: $key (" . basename($file) . ')';
                    }
                }
            }
        }
        $this->assertGreaterThan(0, $checked, 'the commands use texts');
        $this->assertSame([], array_values(array_unique($missing)));
    }

    /**
     * The keys of the texts a file uses, with a constant key (not in the comments).
     *
     * @return array<int, string>
     */
    protected static function textKeys(string $code): array
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        $next = function (int $j) use ($tokens, $count): int {
            while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            return $j;
        };
        $keys = [];
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }
            $key = null;
            $at = $i;
            if ($token[0] === T_STRING && strtolower($token[1]) === 'exmtrans') {
                $j = $next($i + 1);
                if (($tokens[$j] ?? null) !== '(') {
                    continue;
                }
                $j = $next($j + 1);
                if (is_array($tokens[$j] ?? null) && $tokens[$j][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $key = substr($tokens[$j][1], 1, -1);
                    $at = $j;
                }
            } elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^[\'"]exment::exment\.(.+)[\'"]$/', $token[1], $m) === 1) {
                $key = $m[1];
            }
            // a key put together ('a.' . $b) is not checked
            if ($key === null || preg_match('/^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*$/', $key) !== 1 || ($tokens[$next($at + 1)] ?? null) === '.') {
                continue;
            }
            $keys[] = $key;
        }
        return $keys;
    }

    /**
     * @param array<string, mixed> $flat
     */
    protected static function hasKey(array $flat, string $key): bool
    {
        if (array_key_exists($key, $flat)) {
            return true;
        }
        foreach (array_keys($flat) as $name) {
            if (str_starts_with((string) $name, $key . '.')) {
                return true;
            }
        }
        return false;
    }
}
