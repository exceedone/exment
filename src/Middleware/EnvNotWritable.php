<?php

namespace Exceedone\Exment\Middleware;

use Exceedone\Exment\Services\Installer\AppKey;
use Illuminate\Http\Request;

/**
 * A site not installed yet whose .env cannot be written (AppKey::ensure could not keep the key it
 * made): each request would have a key of its own, so the session and the form token would not
 * last, and the install screens would only come back to themselves. This page says why and what
 * to do instead, and nothing else runs.
 *
 * First of the global middleware: before the session and the cookies (no cookie is set, nothing
 * needs APP_KEY), and no view (storage may not be writable either).
 */
class EnvNotWritable
{
    /** The languages of Exment (resources/lang). */
    public const LOCALES = ['ja', 'en', 'de', 'es', 'ko', 'vi', 'zh_CN'];

    /**
     * @return mixed
     */
    public function handle(Request $request, \Closure $next)
    {
        if (!is_string(AppKey::$notWritten)) {
            return $next($request);
        }
        return static::response($request);
    }

    /**
     * 200, not 500: a web server in front (IIS with its error pages, a proxy that replaces the
     * pages of errors) would show its own page of a 500 instead of this one. no-store: the page is
     * gone as soon as .env is writable. The page says where .env is in words only: anyone may open
     * it before the install, and the full path is in the log (AppKey).
     */
    public static function response(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $locale = static::locale($request);
        $t = function (string $key) use ($locale): string {
            return e(strval(trans('exment::exment.install.env_not_writable.' . $key, [], $locale)));
        };
        $html = '<!DOCTYPE html>' . "\n"
            . '<html lang="' . e(str_replace('_', '-', $locale)) . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex">'
            . '<title>' . $t('title') . '</title>'
            . '<style>body{font-family:sans-serif;max-width:760px;margin:40px auto;padding:0 16px;line-height:1.7;color:#333}'
            . 'h1{font-size:1.4em}code{background:#f4f4f4;padding:2px 6px;word-break:break-all}li{margin:8px 0}</style>'
            . '</head><body>'
            . '<h1>' . $t('title') . '</h1>'
            . '<p>' . $t('text') . '</p>'
            . '<p>' . $t('path') . '</p>'
            . '<p>' . $t('todo') . '</p>'
            . '<ol><li>' . $t('writable') . '</li>'
            . '<li>' . $t('key_generate') . ' <code>php artisan key:generate</code></li></ol>'
            . '<p>' . $t('reload') . '</p>'
            . '</body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The language of the browser among Exment's (no session yet), else the one of the site.
     */
    protected static function locale(Request $request): string
    {
        $default = strval(config('app.locale', 'en'));
        $locales = array_values(array_unique(array_merge(in_array($default, static::LOCALES, true) ? [$default] : [], static::LOCALES)));
        if ($request->headers->has('Accept-Language')) {
            $preferred = $request->getPreferredLanguage($locales);
            if (is_string($preferred) && in_array($preferred, static::LOCALES, true)) {
                return $preferred;
            }
        }
        return in_array($default, static::LOCALES, true) ? $default : 'en';
    }
}
