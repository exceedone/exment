<?php

use Exceedone\Exment\Services\ClassBuilder;
use Exceedone\Exment\Services\ReplaceFormat\ReplaceFormatService;
use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Model\System;
use Exceedone\Exment\Model\File;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\ModelBase;
use Exceedone\Exment\Model\LoginUser;
use Exceedone\Exment\Enums\SystemTableName;
use Exceedone\Exment\Enums\CurrencySymbol;
use Exceedone\Exment\Enums\ErrorCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;
use Mews\Purifier\Facades\Purifier;

if (!function_exists('exmDebugLog')) {
    /**
     * Debug log
     */
    // @phpstan-ignore-next-line
    function exmDebugLog($log)
    {
        $now = Carbon::now();

        $log_string = $now->format("YmdHisv")." ".$log;

        \Log::debug($log_string);
    }
}

if (!function_exists('exmtrans')) {
    // @phpstan-ignore-next-line
    function exmtrans($key, ...$args)
    {
        if (count($args) > 0 && is_array($args[0])) {
            return trans("exment::exment.$key", $args[0]);
        }

        $trans = trans("exment::exment.$key");
        if (count($args) > 0) {
            $trans = vsprintf($trans, $args);
        }
        return $trans;
    }
}

if (!function_exists('getManualUrl')) {
    // @phpstan-ignore-next-line
    function getManualUrl($uri = null)
    {
        return \Exment::getManualUrl($uri);
    }
}

if (!function_exists('mbTrim')) {
    // @phpstan-ignore-next-line
    function mbTrim($pString)
    {
        if (is_null($pString)) {
            return null;
        }
        return preg_replace('/\A[\p{C}\p{Z}]++|[\p{C}\p{Z}]++\z/u', '', $pString);
    }
}

if (!function_exists('esc_html')) {
    /**
     * escape html
     */
    // @phpstan-ignore-next-line
    function esc_html($str)
    {
        return htmlspecialchars_ex($str, ENT_QUOTES|ENT_HTML5);
    }
}

if (!function_exists('esc_js_string')) {
    /**
     * A text as a JavaScript string literal (with its quotes), to put into a script: a translation or
     * a name may hold a quote, which would end a string written between quotes and stop the script of
     * the page; "<", ">", "&" and the quotes are written as \u escapes.
     *
     * @param mixed $text
     */
    function esc_js_string($text): string
    {
        $json = json_encode(strval($text), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
        return $json === false ? '""' : $json;
    }
}

if (!function_exists('admin_html_message')) {
    /**
     * A message of admin_info(), admin_success(), admin_warning(), admin_error() (and their *_once())
     * or admin_toastr() that is shown as HTML. The other messages are shown as text by exment-admin-core.
     * Escape the variable parts of $html with e() (or esc_html()).
     *
     * The HtmlString is in an array of one: each version of exment-admin-core 2 shows it as HTML.
     * One before the messages were shown as text prints the message as it is, and keeps only a
     * string or an array (an object alone is lost); the later ones show an Htmlable as it is.
     *
     * @param string|\Illuminate\Contracts\Support\Htmlable $html
     * @return mixed the message for those helpers: array<int, \Illuminate\Support\HtmlString>
     *     (mixed: the versions before say "string" for the message)
     */
    function admin_html_message($html)
    {
        if ($html instanceof \Illuminate\Contracts\Support\Htmlable) {
            $html = $html->toHtml();
        }
        return [new \Illuminate\Support\HtmlString(strval($html))];
    }
}

if (!function_exists('css_clean')) {
    /**
     * Sanitize user-supplied CSS before it is emitted inside a <style> block.
     *
     * Custom CSS (e.g. a public form's custom_css) is an intentional feature, so the CSS
     * itself is preserved. But the value MUST stay inside the <style> element: "</style"
     * is the only sequence that terminates a raw-text <style> element, so a payload such as
     * "</style><script>...</script>" would break out and become stored XSS.
     *
     * Neutralize every "</" by inserting a backslash ("<\/"). "</" never occurs in a valid
     * stylesheet outside a string, and inside a CSS string "\/" is a no-op escape for "/",
     * so legitimate CSS is unchanged while HTML/script breakout is impossible. (Same
     * technique used to escape "</script>" when embedding JSON in an inline <script>.)
     */
    // @phpstan-ignore-next-line
    function css_clean($css)
    {
        if (is_nullorempty($css)) {
            return $css;
        }
        return str_replace('</', '<\\/', $css);
    }
}

if (!function_exists('esc_script_tag')) {
    /**
     * escape only script tag
     *
     * @deprecated Please use html_clean
     */
    // @phpstan-ignore-next-line
    function esc_script_tag($html)
    {
        return html_clean($html);
    }
}

if (!function_exists('html_clean')) {
    /**
     * clean html with HTML Purifier
     */
    // @phpstan-ignore-next-line
    function html_clean($html)
    {
        if (is_nullorempty($html)) {
            return $html;
        }

        try {
            // default setting for exment
            $config = HTMLPurifier_Config::createDefault();
            $config->set('HTML.Allowed', Define::HTML_ALLOWED_DEFAULT);
            $config->set('HTML.AllowedAttributes', Define::HTML_ALLOWED_ATTRIBUTES_DEFAULT);
            $config->set('CSS.AllowedProperties', Define::CSS_ALLOWED_PROPERTIES_DEFAULT);

            // override exment setting
            if (!is_null($c = config('exment.html_allowed'))) {
                $config->set('HTML.Allowed', $c);
            }
            if (!is_null($c = config('exment.html_allowed_attributes'))) {
                $config->set('HTML.AllowedAttributes', $c);
            }
            if (!is_null($c = config('exment.css_allowed_properties'))) {
                $config->set('CSS.AllowedProperties', $c);
            }

            return Purifier::clean($html, $config);
        } catch (\Exception $ex) {
            return null;
        }
    }
}

if (!function_exists('is_nullorempty')) {
    /**
     * validate string, array, Collection and object.
     *
     * @return bool null is true, "" is true, 0 and "0" is false.
     */
    // @phpstan-ignore-next-line
    function is_nullorempty($obj)
    {
        if (is_null($obj)) {
            return true;
        }
        if (is_string($obj) && strlen_ex($obj) == 0) {
            return true;
        }
        if (is_array($obj) && count($obj) == 0) {
            return true;
        }
        if ($obj instanceof Collection && $obj->count() == 0) {
            return true;
        }
        return false;
    }
}

if (!function_exists('parseIntN')) {
    /**
     * parseInt
     * if cannot parse, return null.
     * TODO:common lib
     *
     * @param mixed $str
     * @return string|null
     */
    function parseIntN($str)
    {
        $str = str_replace(',', '', $str);

        if (is_numeric($str)) {
            return $str;
        }
        return null;
    }
}
if (!function_exists('parseFloat')) {
    /**
     * parseFloat
     */
    // @phpstan-ignore-next-line
    function parseFloat($num)
    {
        if (is_null($num)) {
            return null;
        }
        return floatval(str_replace(",", "", $num));
    }
}


if (!function_exists('floorDigit')) {
    /**
     * Truncate to decimal $digit digit.
     *
     * @param int|double|string|null $num a number, or a number as text (the value of a form)
     * @param int $digit Decimal digits
     * @param bool $display Whether to set 0 if the number of decimal places is less than the specified number of digits
     * @return double|int|string
     */
    function floorDigit($num, int $digit, bool $display = false)
    {
        if ($digit < 0) {
            $digit = 0;
        }
        // a float PHP writes in the exponent form (1.0E-8, 1.0E+20): its plain digits first. The text "1.0E-8"
        // was cut after the point as it is ("1.0E" for 2 digits), so 0.00000001 became 1.
        if (is_float($num) || is_string($num)) {
            $plain = \Exceedone\Exment\Services\Storage\CellConverter::expandExponent(strval($num));
            if ($plain !== null) {
                $num = $plain;
            }
        }
        // @phpstan-ignore-next-line
        $numPointPosition = intval(strpos($num, '.'));

        // if for display
        $result = null;
        if ($numPointPosition === 0) { //$num is an integer
            $result = $num;
        } else {
            // @phpstan-ignore-next-line
            $result = floatval(substr($num, 0, $numPointPosition + $digit + 1));
            ;
        }

        if ($display && $digit > 0) {
            $result = sprintf("%.{$digit}f", $result);
        }

        return $result;
    }
}

if (!function_exists('hex2rgb')) {
    // @phpstan-ignore-next-line
    function hex2rgb($hex)
    {
        if (substr($hex, 0, 1) == "#") {
            $hex = substr($hex, 1) ;
        }
        if (strlen_ex($hex) == 3) {
            $hex = substr($hex, 0, 1) . substr($hex, 0, 1) . substr($hex, 1, 1) . substr($hex, 1, 1) . substr($hex, 2, 1) . substr($hex, 2, 1) ;
        }
        return array_map("hexdec", [ substr($hex, 0, 2), substr($hex, 2, 2), substr($hex, 4, 2) ]) ;
    }
}

if (!function_exists('rmcomma')) {
    /**
     * remove comma
     */
    // @phpstan-ignore-next-line
    function rmcomma($value)
    {
        if (is_null($value)) {
            return null;
        }

        return str_replace(",", "", $value);
    }
}
if (!function_exists('trydecrypt')) {
    /**
     * decrypt if can, caanot return null
     */
    // @phpstan-ignore-next-line
    function trydecrypt($value)
    {
        // the forms of the secrets of now (the keys of the columns, "app:", ISS00152)
        if (is_string($value) && (\Exceedone\Exment\Services\Encryption\EncryptedValue::isEncrypted($value)
            || str_starts_with($value, \Exceedone\Exment\Services\Encryption\Secrets::APP_PREFIX))) {
            return \Exceedone\Exment\Services\Encryption\Secrets::decrypt($value);
        }
        try {
            return isset($value) ? decrypt($value) : null;
        } catch (\Exception $ex) {
            return null;
        }
    }
}

// File, path  --------------------------------------------------
if (!function_exists('exment_app_path')) {

    /**
     * Get Application exment path.
     *
     * @param string $path
     *
     * @return string
     */
    function exment_app_path($path = '')
    {
        return ucfirst(config('exment.directory', app_path('Exment'))).($path ? DIRECTORY_SEPARATOR.$path : $path);
    }
}

if (!function_exists('exment_package_path')) {

    /**
     * Get package exment path.
     *
     * @param string $path
     *
     * @return string
     */
    function exment_package_path($path = '')
    {
        $reflection = new \ReflectionClass(\Exceedone\Exment\ExmentServiceProvider::class);
        // @phpstan-ignore-next-line
        $package_path = dirname(dirname($reflection->getFileName()));

        return path_join($package_path, $path);
    }
}

if (!function_exists('admin_urls')) {
    /**
     * Join admin url paths.
     */
    // @phpstan-ignore-next-line
    function admin_urls(...$pass_array)
    {
        return admin_url(url_join($pass_array));
    }
}

if (!function_exists('admin_base_paths')) {
    /**
     * Join admin base paths.
     */
    // @phpstan-ignore-next-line
    function admin_base_paths(...$pass_array)
    {
        return admin_base_path(url_join($pass_array));
    }
}

if (!function_exists('exment_api_url')) {
    /**
     * The URL of the API or OAuth: $path starts with "api" or "oauth" ("api/mcp"). Under the
     * prefix of the API (EXMENT_API_ROUTE_PREFIX, ISS03105), which is the prefix of the
     * screens on a site that has not set it: then the same as admin_url().
     *
     * @param string $path
     * @param array<mixed> $parameters
     * @param bool|null $secure
     */
    function exment_api_url($path = '', $parameters = [], $secure = null): string
    {
        $path = strval($path);
        if (!\Exceedone\Exment\Services\Site\RoutePrefixes::apiSeparated()) {
            return strval(admin_url($path, $parameters, $secure));
        }
        // the scheme and the root as admin_url() sets them
        admin_url('', [], $secure);
        if (!isset($secure)) {
            $secure = \Request::secure() === true ? true : (config('admin.https') || config('admin.secure'));
        }
        return url(\Exceedone\Exment\Services\Site\RoutePrefixes::apiBasePath($path), $parameters, $secure);
    }
}

if (!function_exists('exment_api_urls')) {
    /**
     * Join the paths of the API (exment_api_url()): exment_api_urls('api', 'mcp').
     */
    // @phpstan-ignore-next-line
    function exment_api_urls(...$pass_array): string
    {
        return exment_api_url(url_join($pass_array));
    }
}

if (!function_exists('admin_urls_query')) {
    /**
     * Join admin url paths and query. Please set last arg
     */
    // @phpstan-ignore-next-line
    function admin_urls_query(...$pass_array)
    {
        // get last arg
        $args = func_get_args();
        $count = count($args);
        if (count($args) <= 1) {
            return admin_urls($args);
        }

        $args = collect($args);
        $query = $args->last();

        $url = admin_urls(...$args->slice(0, $count - 1)->toArray());
        return $url . '?' . http_build_query($query);
    }
}
if (!function_exists('asset_urls')) {
    /**
     * Join admin url paths.
     */
    // @phpstan-ignore-next-line
    function asset_urls(...$pass_array)
    {
        return asset(url_join(...$pass_array));
    }
}

if (!function_exists('assets_query')) {
    /**
     * Join url paths and query. Please set last arg
     */
    // @phpstan-ignore-next-line
    function assets_query(...$pass_array)
    {
        // get last arg
        $args = func_get_args();
        $count = count($args);
        if (count($args) <= 1) {
            return asset(url_join($args));
        }

        $args = collect($args);
        $query = $args->last();

        $url = asset(url_join(...$args->slice(0, $count - 1)->toArray()));
        return $url . '?' . http_build_query($query);
    }
}

if (!function_exists('public_form_base_path')) {
    /**
     * Join public form base path.
     */
    // @phpstan-ignore-next-line
    function public_form_base_path()
    {
        return config('exment.publicform_route_prefix', 'publicform');
    }
}

if (!function_exists('public_form_url')) {
    /**
     * Join public form urls.
     * "Cannot join path, because when you want to use public form, you have to set public form's uuid."
     */
    // @phpstan-ignore-next-line
    function public_form_url()
    {
        return asset(public_form_base_path());
    }
}

if (!function_exists('public_form_urls')) {
    /**
     * The URLs of every place a public form answers at: the old one ("publicform") and,
     * when it is another path, the one under the public prefix (ISS03105).
     *
     * @return string[]
     */
    function public_form_urls(): array
    {
        return array_map(function ($base) {
            return asset($base);
        }, \Exceedone\Exment\Services\Site\PublicFormPaths::bases());
    }
}

if (!function_exists('namespace_join')) {
    /**
     * Join NameSpace.
     */
    // @phpstan-ignore-next-line
    function namespace_join(...$pass_array)
    {
        return join_paths('\\', $pass_array);
    }
}

if (!function_exists('path_join')) {
    /**
     * Join FilePath.
     */
    // @phpstan-ignore-next-line
    function path_join(...$pass_array)
    {
        return join_paths('/', $pass_array);
        //return join_paths(DIRECTORY_SEPARATOR, $pass_array);
    }
}

if (!function_exists('path_join_os')) {
    /**
     * Join FilePath. consider OS SEPARATOR.
     */
    // @phpstan-ignore-next-line
    function path_join_os(...$pass_array)
    {
        return join_paths(DIRECTORY_SEPARATOR, $pass_array);
    }
}

if (!function_exists('url_join')) {
    /**
     * Join FilePath.
     */
    // @phpstan-ignore-next-line
    function url_join(...$pass_array)
    {
        return join_paths("/", $pass_array);
    }
}


if (!function_exists('join_paths')) {
    /**
     * Join path using trim_str.
     */
    // @phpstan-ignore-next-line
    function join_paths($trim_str, $pass_array)
    {
        $ret_pass   =   "";

        foreach ($pass_array as $value) {
            if (empty($value)) {
                continue;
            }

            if (is_array($value)) {
                $ret_pass = $ret_pass.$trim_str.join_paths($trim_str, $value);
            } elseif ($ret_pass == "") {
                $ret_pass   =   $value;
            } else {
                $ret_pass   =   rtrim($ret_pass, $trim_str);
                $value      =   ltrim($value, $trim_str);
                $ret_pass   =   $ret_pass.$trim_str.$value;
            }
        }
        return $ret_pass;
    }
}

if (!function_exists('storage_paths')) {
    // @phpstan-ignore-next-line
    function storage_paths(...$pass_array)
    {
        return path_join(storage_path(), ...$pass_array);
    }
}

if (!function_exists('app_paths')) {
    // @phpstan-ignore-next-line
    function app_paths(...$pass_array)
    {
        return path_join(app_path(), ...$pass_array);
    }
}

if (!function_exists('path_ltrim')) {
    /**
     * ltrim FilePath.
     *
     * @param string $path target file path.
     * @param string $ltrim removing path.
     * If contains ex. "20210312123244/Plugins/Plugin.php" and want to get "Plugins/Plugin.php", set "20210312123244".
     * @return string
     */
    function path_ltrim($path, $ltrim)
    {
        foreach (['/', '\\'] as $split) {
            $l = str_replace($split, '/', $ltrim);

            if (is_nullorempty($l)) {
                $l = $split;
            }

            if (mb_strpos($path, $l) !== 0) {
                continue;
            }

            $path = mb_substr($path, mb_strlen($ltrim));

            $path = ltrim($path, '/');
            $path = ltrim($path, '\\');
        }

        return $path;
    }
}

if (!function_exists('path_rtrim')) {
    /**
     * rtrim FilePath.
     *
     * @param string $path target file path.
     * @param string $rtrim removing path.
     * If contains ex. "20210312123244/Plugins/Plugin.php" and want to get "20210312123244/Plugins", set "Plugin.php".
     * @return string
     */
    function path_rtrim($path, $rtrim)
    {
        foreach (['/', '\\'] as $split) {
            $l = str_replace($split, '/', $rtrim);

            if (is_nullorempty($l)) {
                $l = $split;
            }

            // check mb_strpos from back.
            $mb_strpos = mb_strpos($path, $l);
            $mb_strlen = mb_strlen($path) - mb_strlen($l);
            if ($mb_strpos !== $mb_strlen) {
                continue;
            }

            // mb_substr from back.
            $path = mb_substr($path, 0, $mb_strlen);

            $path = rtrim($path, '/');
            $path = rtrim($path, '\\');
        }

        return $path;
    }
}

if (!function_exists('getFullpath')) {
    // @phpstan-ignore-next-line
    function getFullpath($filename, $disk, $mkdir = false)
    {
        if (is_string($disk)) {
            $disk = Storage::disk($disk);
        }

        $adapter = $disk->getAdapter();
        $path = \Exment::getPathPrefix($adapter, $filename);

        if ($mkdir) {
            // @phpstan-ignore-next-line
            $dirPath = pathinfo($path)['dirname'];
            \Exment::makeDirectory($dirPath);
        }
        return $path;
    }
}


if (!function_exists('mb_basename')) {
    // @phpstan-ignore-next-line
    function mb_basename($str, $suffix=null)
    {
        $tmp = preg_split('/[\/\\\\]/', $str);
        // @phpstan-ignore-next-line
        $res = end($tmp);
        if (strlen_ex($suffix)) {
            $suffix = preg_quote($suffix);
            $res = preg_replace("/({$suffix})$/u", "", $res);
        }
        return $res;
    }
}
if (!function_exists('file_ext')) {
    /**
     * get file extension
     */
    // @phpstan-ignore-next-line
    function file_ext($filename)
    {
        return preg_match('/\./', $filename) ? preg_replace('/^.*\./', '', $filename) : '';
    }
}
if (!function_exists('file_ext_strip')) {
    /**
     * Returns the file name, less the extension.
     */
    // @phpstan-ignore-next-line
    function file_ext_strip($filename)
    {
        return preg_replace('/.[^.]*$/', '', $filename);
    }
}

if (!function_exists('bytesToHuman')) {
    // @phpstan-ignore-next-line
    function bytesToHuman($bytes, $default = null)
    {
        if (is_null($bytes)) {
            return $default;
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        for ($i = 0; $bytes > 1024; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, 2) . ' ' . $units[$i];
    }
}


if (!function_exists('isMatchRequest')) {
    /**
     * Is match uri from request
     *
     * @param array|string $uris
     * @return boolean
     */
    // @phpstan-ignore-next-line
    function isMatchRequest($uris = null)
    {
        $request = app('request');

        foreach (toArray($uris) as $uri) {
            $uri = admin_base_path($uri);

            if ($uri !== '/') {
                $uri = trim($uri, '/');
            }

            if ($request->is($uri)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('deleteDirectory')) {
    /**
     * delete target directory
     */
    // @phpstan-ignore-next-line
    function deleteDirectory($disk, $path)
    {
        if (is_nullorempty($path)) {
            return;
        }
        if (is_string($disk)) {
            $disk = \Storage::disk($disk);
        }

        try {
            $directories = $disk->directories($path);
            foreach ($directories as $directory) {
                deleteDirectory($disk, $directory);
            }

            $disk->delete($disk->files($path));
            $disk->deleteDirectory($path);
        } catch (\Exception $ex) {
        }
    }
}

// date --------------------------------------------------
if (!function_exists('hasDuplicateDate')) {
    /**
     * Check dates Duplicate
     *
     * @param array|Collection $dates array of between ['start':Carbon, 'end':Carbon]
     * @return boolean Duplicate:true
     */
    // @phpstan-ignore-next-line
    function hasDuplicateDate($dates)
    {
        $dates = collect($dates);

        for ($i = 0; $i < count($dates) - 1; $i++) {
            $date = $dates->values()->get($i);
            $searchDates = $dates->slice($i + 1);

            if ($searchDates->contains(function ($searchDate) use ($date) {
                return $date['start']->lte($searchDate['end']) && $date['end']->gte($searchDate['start']);
            })) {
                return true;
            }
        }

        return false;
    }
}

// array --------------------------------------------------
if (!function_exists('array_boolval')) {
    /**
     * array_boolval
     * get array_get and return boolval
     * @return bool
     */
    // @phpstan-ignore-next-line
    function array_boolval($array, $key, $default = false): bool
    {
        if (is_string($array)) {
            $array = [$array];
        }
        $value = array_get($array, $key, $default);
        return boolval($value);
    }
}

if (!function_exists('array_keys_exists')) {
    /**
     * array_keys_exists
     * $keys contains $array, return true.
     * @param mixed $keys
     * @param mixed $array
     * @return bool
     */
    function array_keys_exists($keys, $array)
    {
        if (is_string($array)) {
            $array = [$array];
        }
        if (is_null($keys)) {
            return false;
        }
        if (!is_array($keys)) {
            $keys = [$keys];
        }
        foreach ($keys as $key) {
            if (array_key_exists($key, $array)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('array_key_value_exists')) {
    /**
     * whether has array_key and array_get
     * @param mixed $key
     * @param mixed $array
     * @return bool
     */
    function array_key_value_exists($key, $array)
    {
        if (is_null($array)) {
            return false;
        }
        if (!is_array($key)) {
            $key = [$key];
        }
        foreach ($key as $k) {
            if (!array_has($array, $k)) {
                continue;
            }
            if (!is_nullorempty(array_get($array, $k))) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('array_value_exists')) {

    /**
     * whether has array_value
     *
     * @param mixed $value
     * @param mixed $array
     * @return bool
     */
    function array_value_exists($value, $array): bool
    {
        if (is_null($array)) {
            return false;
        }
        foreach ($array as $arr) {
            if (isMatchString($arr, $value)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('array_dot_reverse')) {
    /**
     * convert dotted_array to array
     *
     * @param $array
     * @return array|null
     */
    // @phpstan-ignore-next-line
    function array_dot_reverse($array)
    {
        if (is_null($array)) {
            return null;
        }
        $array_reverse = [];
        foreach ($array as $key => $value) {
            array_set($array_reverse, $key, $value);
        }
        return $array_reverse;
    }
}

if (!function_exists('array_dot_only')) {
    /**
     * arrayonly with dot
     * @return array
     */
    // @phpstan-ignore-next-line
    function array_dot_only($array, $keys)
    {
        $newArray = [];
        foreach ((array) $keys as $key) {
            array_set($newArray, $key, array_get($array, $key));
        }
        return $newArray;
    }
}

if (!function_exists('array_remove')) {
    /**
     * array remove as "array_forget"
     */
    // @phpstan-ignore-next-line
    function array_remove(array $array, $keys)
    {
        $result = array_diff($array, toArray($keys));
        //move index
        return array_values($result);
    }
}

if (!function_exists('jsonToArray')) {
    /**
     * json to array
     *
     * @param mixed $value
     * @return mixed
     */
    function jsonToArray($value)
    {
        if (!isset($value)) {
            return [];
        }

        // convert json to array
        if (is_array($value)) {
            return $value;
        }
        // convert json to array
        // @phpstan-ignore-next-line
        if (!is_array($value) && is_json($value)) {
            return json_decode_ex($value, true);
        }
        return $value;
    }
}

if (!function_exists('stringToArray')) {
    /**
     * string(as comma): to array
     * Collection : $collect->toArray()
     *
     * @param mixed $value
     * @return array
     */
    // @phpstan-ignore-next-line
    function stringToArray($value)
    {
        if (is_nullorempty($value)) {
            return [];
        }

        // convert json to array
        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof Collection) {
            return $value->toArray();
        }

        $array = explode_ex(',', $value);

        return collect($array)->map(function ($a) {
            return trim($a);
        })->toArray();
    }
}

if (!function_exists('breakCommaToArray')) {
    /**
     * string(as Line feed code and comma): to array
     * Collection : $collect->toArray()
     *
     * @param mixed $value
     * @return array
     */
    // @phpstan-ignore-next-line
    function breakCommaToArray($value)
    {
        if (is_nullorempty($value)) {
            return [];
        }

        // convert json to array
        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof Collection) {
            return $value->toArray();
        }

        $value = str_replace(array("\r\n", "\r", "\n", ","), "\n", $value);
        $array = explode("\n", $value);

        return collect($array)->map(function ($a) {
            return trim($a);
        })->toArray();
    }
}

if (!function_exists('toArray')) {
    /**
     * Convert array. Such as casting array
     * string : casting array
     * Collection : $collect->toArray()
     *
     * @param mixed $value
     * @return ?array
     */
    // @phpstan-ignore-next-line
    function toArray($value): ?array
    {
        if (is_null($value)) {
            return null;
        }

        if (is_array($value)) {
            return $value;
        }

        if ($value instanceof Collection) {
            return $value->all();
        }

        //TODO: I think this should not call $model->toArray()...
        if ($value instanceof \Illuminate\Database\Eloquent\Model) {
            return $value->toArray();
        }

        return (array)$value;
    }
}

if (!function_exists('arrayToString')) {
    /**
     * array to string(comma) string
     *
     * @param $value
     * @return string|null
     */
    // @phpstan-ignore-next-line
    function arrayToString($value)
    {
        if (is_null($value)) {
            return null;
        }

        // convert json to array
        if (is_array($value)) {
            return implode(',', $value);
        }
        if ($value instanceof Collection) {
            return $value->implode(',');
        }

        return (string)$value;
    }
}

if (!function_exists('is_json')) {
    // @phpstan-ignore-next-line
    function is_json($string)
    {
        return is_string($string) && is_array(json_decode_ex($string, true)) && (json_last_error() == JSON_ERROR_NONE) ? true : false;
    }
}


if (!function_exists('is_vector')) {
    /**
     * whether array is vector array(not associative array)
     *
     * @param array $arr checking array
     * @return boolean
     * true: [0, 1, 2]
     * false: ['foo' => 0, 'bar' => 1]
     * false: [0 => 'foo', 1 => 'bar']
     */
    // @phpstan-ignore-next-line
    function is_vector(array $arr)
    {
        // foreach($arr as $key => $value){
        //     if($key !== $value){
        //         return false;
        //     }
        // }

        // return true;

        return array_values($arr) === $arr;
    }
}

if (!function_exists('is_list')) {
    /**
     * is value is array or Collection
     *
     * @param mixed $value
     * @return bool
     * @phpstan-assert-if-true array<mixed>|Collection<array-key, mixed> $value
     */
    function is_list($value): bool
    {
        if (is_null($value)) {
            return false;
        }

        return is_array($value) || $value instanceof Collection;
    }
}

if (!function_exists('isMatchString')) {
    /**
     * isMatch string using strcmp
     *
     * @param mixed $v1
     * @param mixed $v2
     * @return bool
     */
    function isMatchString($v1, $v2): bool
    {
        if (is_array($v1) || is_array($v2)) {
            return false;
        }
        return strcmp_ex($v1, $v2) == 0;
    }
}

if (!function_exists('isMatchDecimal')) {
    /**
     * compare decimal number
     *
     * @param mixed $v1
     * @param mixed $v2
     * @return bool
     */
    function isMatchDecimal($v1, $v2): bool
    {
        $v1 = rtrim((strpos($v1, ".") !== false ? rtrim($v1, "0") : $v1), ".");
        $v2 = rtrim((strpos($v2, ".") !== false ? rtrim($v2, "0") : $v2), ".");
        return strcmp_ex($v1, $v2) == 0;
    }
}

if (!function_exists('isMatchArray')) {
    /**
     * compare array
     *
     * @param array $v1
     * @param array $v2
     * @return bool
     */
    // @phpstan-ignore-next-line
    function isMatchArray(array $v1, array $v2): bool
    {
        if (count($v1) == count($v2)) {
            $dup = array_intersect($v1, $v2);
            return count($v1) == count($dup);
        }
        return false;
    }
}

// string --------------------------------------------------
if (!function_exists('rstrpos')) {
    /**
     * last of strpos. find from last, and return last offset.
     *
     * @param string $haystack
     * @param string $needle
     * @param integer $offset
     * @return int|false
     */
    function rstrpos(?string $haystack, ?string $needle, ?int $offset = 0)
    {
        $haystack = $haystack?? '';
        $needle = $needle?? '';

        $result = strrpos($haystack, $needle, $offset);
        if ($result === false) {
            return $result;
        }

        $strlen = strlen($haystack);
        return $result - $strlen + 1;
    }
}

if (!function_exists('make_password')) {
    // @phpstan-ignore-next-line
    function make_password($length = 16, $options = [])
    {
        $options = array_merge(
            [
                'alphabet_upper' => true,
                'alphabet_lower' => true,
                'number' => true,
                'mark' => true,
            ],
            $options
        );

        $chars = '';
        if ($options['alphabet_upper']) {
            $chars .= 'ABCDEFGHJKMNPQRSTUVWXYZ';
        }
        if ($options['alphabet_lower']) {
            $chars .= 'abcdefghjkmnpqrstuvwxyz';
        }
        if ($options['number']) {
            $chars .= '23456789';
        }
        if ($options['mark']) {
            $chars .= '!$#%_-';
        }
        $str = '';
        for ($i = 0; $i < $length; ++$i) {
            $str .= $chars[mt_rand(0, strlen_ex($chars) -1)];
        }
        return $str;
    }
}

if (!function_exists('make_randomstr')) {
    // @phpstan-ignore-next-line
    function make_randomstr($length, bool $useAlphabet = true, bool $useNumber = true)
    {
        $chars = '';
        if ($useAlphabet) {
            $chars .= "abcdefghjkmnpqrstuvwxyz";
        }
        if ($useNumber) {
            $chars .= "23456789";
        }

        $str = '';
        for ($i = 0; $i < $length; ++$i) {
            $str .= $chars[mt_rand(0, strlen_ex($chars) -1)];
        }
        return $str;
    }
}

if (!function_exists('make_uuid')) {
    // @phpstan-ignore-next-line
    function make_uuid()
    {
        // ordered by the time it is made, as the uuid (version 1) of webpatser/laravel-uuid was
        // (ISS00170: the package is not needed any more)
        return (string) \Illuminate\Support\Str::orderedUuid();
    }
}

if (!function_exists('short_uuid')) {
    /**
     * Get the short uuid (length 20)
     * @return string
     */
    function short_uuid()
    {
        return mb_substr(md5(uniqid()), 0, 20);
    }
}

if (!function_exists('is_uuid')) {
    // @phpstan-ignore-next-line
    function is_uuid($uuid): bool
    {
        // the same forms as webpatser/laravel-uuid accepted: with or without hyphens and braces,
        // "urn:uuid:" before it (ISS00170)
        return is_string($uuid) && preg_match('/^(urn:)?(uuid:)?(\{)?[0-9a-f]{8}\-?[0-9a-f]{4}\-?[0-9a-f]{4}\-?[0-9a-f]{4}\-?[0-9a-f]{12}(?(3)\}|)$/i', $uuid) === 1;
    }
}

if (!function_exists('make_licensecode')) {
    // @phpstan-ignore-next-line
    function make_licensecode()
    {
        return make_randomstr(5).'-'.make_randomstr(5).'-'.make_randomstr(5).'-'.make_randomstr(5).'-'.make_randomstr(5);
    }
}

if (!function_exists('pascalize')) {
    // @phpstan-ignore-next-line
    function pascalize($string)
    {
        // replace A to _a
        $string = preg_replace_callback('/[A-Z]/', function ($match) {
            return '_' . strtolower($match[0]);
        }, $string);
        $string = ltrim($string, '_');
        $string = strtolower($string);
        $string = str_replace('_', ' ', $string);
        $string = ucwords($string);
        $string = str_replace(' ', '', $string);
        return $string;
    }
}

if (!function_exists('get_password_rule')) {
    /**
     * get_password_rule(for validation)
     * @return array
     */
    // @phpstan-ignore-next-line
    function get_password_rule($required = true, ?LoginUser $login_user = null)
    {
        return \Exment::get_password_rule($required, $login_user);
    }
}

if (!function_exists('get_flash_input')) {
    /**
     * Get request input to flash to the session when redirecting with input. Passwords are removed.
     * Same input as withInput() flashes: input(), not all(), so that empty file inputs are not flashed as null.
     *
     * @return array<mixed>
     */
    function get_flash_input(): array
    {
        return \Illuminate\Support\Arr::except(request()->input(), Define::DONT_FLASH_INPUT_KEYS);
    }
}

if (!function_exists('get_omitted_string')) {
    /**
     * if over string length. remove text, add "..."
     *
     * @param $text
     * @param $length
     * @return mixed|string|null
     */
    // @phpstan-ignore-next-line
    function get_omitted_string($text, $length = null)
    {
        if (is_null($length)) {
            $length = config('exment.grid_mat_length', Define::GRID_MAX_LENGTH);
        }

        if (is_null($text)) {
            return $text;
        }

        if (gettype($text) != 'string') {
            return $text;
        }

        if (mb_strlen($text) <= $length) {
            return $text;
        }

        return mb_substr($text, 0, $length) . '...';
    }
}

if (!function_exists('replaceBreak')) {
    /**
     * replace new line code to <br />
     * @return string
     */
    // @phpstan-ignore-next-line
    function replaceBreak($text, $isescape = true)
    {
        return preg_replace("/\\\\r\\\\n|\\\\r|\\\\n|\\r\\n|\\r|\\n/", "<br/>", $isescape ? esc_html($text) : $text);
    }
}

if (!function_exists('replaceBreakEsc')) {
    /**
     * replace and new line code to <br />
     * @return string
     */
    // @phpstan-ignore-next-line
    function replaceBreakEsc($text)
    {
        return preg_replace("/\\\\r\\\\n|\\\\r|\\\\n|\\r\\n|\\r|\\n/", "<br/>", esc_html($text));
    }
}

if (!function_exists('replaceBrTag')) {
    /**
     * replace <br /> to new line code
     * @return string
     */
    // @phpstan-ignore-next-line
    function replaceBrTag($text)
    {
        return preg_replace("/<br *\/>/u", "\n", $text);
    }
}

if (!function_exists('explodeBreak')) {
    /**
     * explode new line code
     * @return array
     */
    // @phpstan-ignore-next-line
    function explodeBreak($text)
    {
        return explode_ex("\r\n", preg_replace("/\\\\r\\\\n|\\\\r|\\\\n|\\r\\n|\\r|\\n/", "\r\n", $text));
    }
}

if (!function_exists('getYesNo')) {
    /**
     * get yes no label
     * @return string
     */
    // @phpstan-ignore-next-line
    function getYesNo($value): string
    {
        return boolval($value) ? 'YES' : 'NO';
    }
}

// Laravel, laravel-admin --------------------------------------------------
if (!function_exists('getModelName')) {
    /**
     * Get custom_value's model fullpath.
     * this function contains flow creating eloquent class dynamically.
     *
     * @param $obj
     * @param $get_name_only
     * @return string|null
     */
    // @phpstan-ignore-next-line
    function getModelName($obj, $get_name_only = false)
    {
        if ($obj instanceof CustomValue) {
            $table = $obj->custom_table;
            $suuid = $table->suuid;
        } elseif ($obj instanceof CustomTable) {
            $suuid = $obj->suuid;
        } elseif ($obj instanceof CustomColumn) {
            $suuid = CustomTable::getEloquent($obj)->suuid;
        } elseif (is_numeric($obj) || is_string($obj)) {
            // get all table info
            $table = CustomTable::recordsCacheBy([is_numeric($obj) ? 'id' : 'table_name'], [$obj])->first();
            if (is_null($table)) {
                // not found by the index: check all the records, and read them again if not found (as before)
                $table = CustomTable::allRecordsCache(function ($table) use ($obj) {
                    if (is_numeric($obj)) {
                        return array_get($table, 'id') == $obj;
                    }
                    return array_get($table, 'table_name') == $obj;
                })->first();
            }

            // $table = collect($tables)->first(function ($table) use ($obj) {
            //     if (is_numeric($obj)) {
            //         return array_get($table, 'id') == $obj;
            //     }
            //     return array_get($table, 'table_name') == $obj;
            // });
            $suuid = array_get($table, 'suuid');
        }

        if (!isset($suuid)) {
            return null;
        }

        $namespace = namespace_join("Exceedone", "Exment", "Model");
        $className = "Class_{$suuid}";
        $fillpath = namespace_join($namespace, $className);

        // if the model doesn't defined, and $get_name_only is false
        // create class dynamically.
        if (!$get_name_only && !class_exists($fillpath)) {
            $table = CustomTable::findBySuuid($suuid);
            if (!is_null($table)) {
                $table->createTable();
                ClassBuilder::createCustomValue($namespace, $className, $fillpath, $table, $obj);
            }
        }

        return "\\".$fillpath;
    }
}

if (!function_exists('canConnection')) {
    /**
     * whether database canConnection
     * @return bool
     */
    function canConnection()
    {
        // a command (artisan): a database host that does not answer fails within
        // exment.db_connect_timeout seconds, not after the timeout of the OS; checked once in the
        // command (a failure is kept by ConnectTimeout, also when the request session is cleared)
        if (app()->runningInConsole() && !System::hasRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE)
            && \Exceedone\Exment\Database\ConnectTimeout::probeOnce() !== null) {
            System::setRequestSession(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE, false);
            return false;
        }

        // Use session. Not request session
        return System::cache(Define::SYSTEM_KEY_SESSION_CAN_CONNECTION_DATABASE, function () {
            // get all table names
            return \ExmentDB::canConnection();
        }, true);
    }
}

if (!function_exists('hasTable')) {
    /**
     * whether database has table
     * *CANNOT USE if create table dynamic (ex. install)
     * @param string $table_name *only table name
     * @return bool
     */
    function hasTable(string $table_name): bool
    {
        // a command (artisan) whose check of the database failed (canConnection()): no table, at
        // once. Asked, each connection waited for the timeout of the OS (the schedule of the
        // plugins asks while the command boots)
        if (app()->runningInConsole() && \Exceedone\Exment\Database\ConnectTimeout::failed() !== null) {
            return false;
        }

        // kept from one request to the next under the version of the schema (SchemaColumns).
        // Through the connection's own schema builder, so it follows whichever driver is configured
        // (MySQL, MariaDB, SQL Server) and its socket / SSL / read-write settings (e.g. the TLS CA AWS
        // RDS needs with require_secure_transport=ON); scoped to the connection's own schema and
        // unqualified (with no arguments Laravel 12 lists every schema on the server as
        // "schema.table", and on a shared multi-tenant server would read other tenants' databases).
        try {
            return in_array($table_name, \Exceedone\Exment\Services\SchemaColumns::tables(), true);
        } catch (\Throwable $e) {
            // before the install the database of .env is not the site's yet (the defaults
            // of the zip, before the database step): not an error of the site
            // a cached config is an installed site; else .env tells (as the Initialize middleware)
            // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
            if (app()->configurationIsCached() || boolval(env('EXMENT_INITIALIZE', false))) {
                \Log::error('Error fetching table names: ' . $e->getMessage());
            } else {
                \Log::debug('Error fetching table names (not installed yet): ' . $e->getMessage());
            }
            // no table for the rest of the request, as before
            System::setRequestSession(Define::SYSTEM_KEY_SESSION_ALL_DATABASE_TABLE_NAMES, []);
            return false;
        }
    }
}

if (!function_exists('hasColumn')) {
    /**
     * whether database has column using table
     *
     * @param string $table_name *only table name string. not object
     * @param string $column_name *only column name string. not object
     * @return bool
     */
    function hasColumn($table_name, $column_name)
    {
        // kept from one request to the next under the version of the schema (SchemaColumns)
        return in_array($column_name, \Exceedone\Exment\Services\SchemaColumns::listing(strval($table_name)));
    }
}

if (!function_exists('getDBTableName')) {
    /**
     * Get database table name.
     *
     * @param string|CustomTable|array $obj
     * @param bool $isThrow if true and not has database, throwing
     * @return string
     * @throws Exception
     */
    // @phpstan-ignore-next-line
    function getDBTableName($obj, $isThrow = true)
    {
        $obj = CustomTable::getEloquent($obj);
        if (!isset($obj) && $isThrow) {
            throw new Exception('table name is not found. please tell system administrator.');
        }
        return 'exm__'.array_get($obj, 'suuid');
    }
}

if (!function_exists('getEndpointName')) {
    /**
     * get endpoint name.
     *
     * @param mixed $obj
     * @return string|null
     */
    function getEndpointName($obj)
    {
        // if model
        if ($obj instanceof ModelBase) {
            $ref = new \ReflectionClass(get_class($obj));
            return snake_case($ref->getShortName());
        }
        return null;
    }
}

if (!function_exists('getCurrencySymbolLabel')) {
    /**
     * Get Currency Sybmol. ex. $, ￥, ...
     */
    // @phpstan-ignore-next-line
    function getCurrencySymbolLabel($currencySymbol, $html = false, $value = null)
    {
        $currencySymbol = CurrencySymbol::getEnum($currencySymbol);
        if (is_null($currencySymbol)) {
            return $value;
        }

        $currencyOption = $currencySymbol->getOption();

        $symbol = $html ? array_get($currencyOption, 'html') : array_get($currencyOption, 'text');

        if (isset($currencyOption)) {
            if (array_get($currencyOption, 'type') == 'before') {
                $text = "$symbol$value";
            } else {
                $text = "$value$symbol";
            }
            return $text;
        }
        return null;
    }
}

if (!function_exists('replaceTextFromFormat')) {
    /**
     * Replace value from format. ex. ${value:user_name} to user_name's value
     *
     * @deprecated Please use ReplaceFormatService::replaceTextFromFormat
     */
    // @phpstan-ignore-next-line
    function replaceTextFromFormat($format, $custom_value = null, $options = [])
    {
        return ReplaceFormatService::replaceTextFromFormat($format, $custom_value, $options);
    }
}

// Database Difinition --------------------------------------------------
if (!function_exists('shouldPassThrough')) {
    // @phpstan-ignore-next-line
    function shouldPassThrough($initialize = false)
    {
        if ($initialize) {
            $excepts = [
                'initialize',
                'install',
                'template/search',
            ];
        } else {
            $excepts = [
                'auth/login',
                'auth/logout',
                'saml/login',
                'saml/logout',
                'auth/reset',
                'auth/forget',
                'initialize',
                'template/search',
            ];
        }

        return isMatchRequest($excepts);
    }
}

if (!function_exists('getTransArray')) {
    /**
     * Create Associative array translated
     */
    // @phpstan-ignore-next-line
    function getTransArray($array, $base_key, $isExment = true)
    {
        if ($array instanceof \MyCLabs\Enum\Enum) {
            $array = array_flatten($array::toArray());
        }
        $associative_array = [];
        foreach ($array as $key) {
            $associative_array[$key] = $isExment ? exmtrans("$base_key.$key") : trans("$base_key.$key");
        }
        return $associative_array;
    }
}

if (!function_exists('getTransArrayValue')) {
    /**
     * Create Associative array translated
     */
    // @phpstan-ignore-next-line
    function getTransArrayValue($array, $base_key, $isExment = true)
    {
        $associative_array = [];
        foreach ($array as $key => $value) {
            $associative_array[$key] = $isExment ? exmtrans("$base_key.$value") : trans("$base_key.$value");
        }
        return $associative_array;
    }
}

// laravel-admin --------------------------------------------------

if (! function_exists('abortJson')) {
    /**
     * abort response as json.
     * *Have to return object.
     *
     * @param  \Symfony\Component\HttpFoundation\Response|int     $code
     * @param  string|array|ErrorCode  $message
     * @param  ErrorCode  $errorCode
     * @return \Symfony\Component\HttpFoundation\Response
     */
    // @phpstan-ignore-next-line
    function abortJson($code, $message = null, $errorCode = null)
    {
        $result = [];
        if (!is_null($message)) {
            if (is_string($message)) {
                $result['message'] = $message;
            } elseif ($message instanceof ErrorCode) {
                $result['code'] = $message->getValue();
                $result['message'] = $message->getMessage();
            } elseif (is_array($message)) {
                $result = $message;
            }
        }

        if (!is_null($errorCode)) {
            $result['code'] = $errorCode->getValue();
        }

        // @phpstan-ignore-next-line
        return response()->json($result, $code);
    }
}

if (!function_exists('getAjaxResponse')) {
    /**
     * get ajax response.
     * using plugin, copy, data import, etc...
     *
     * @return \Symfony\Component\HttpFoundation\Response Response for ajax json
     */
    // @phpstan-ignore-next-line
    function getAjaxResponse($results)
    {
        if ($results instanceof \Illuminate\Http\Response) {
            return $results;
        }
        if (is_bool($results)) {
            $results = ['result' => $results];
        }
        $results = array_merge([
            'result' => true,
            'toastr' => null,
            'swal' => null,
            'swaltext' => null,
            'errors' => [],
            'pjaxmodal' => false,

            // response as file download
            'fileBase64' => null,
            'fileContentType' => null,
            'fileName' => null,
        ], $results);

        if (isset($results['swaltext']) && !isset($results['swal'])) {
            $results['swal'] = $results['result'] === true ? exmtrans('common.success') : exmtrans('common.error');
        }

        return response()->json($results, $results['result'] === true ? 200 : 400);
    }
}

if (!function_exists('downloadFile')) {
    /**
     * download file.
     * Support large file
     */
    // @phpstan-ignore-next-line
    function downloadFile($path, $disk)
    {
        $driver = $disk->getDriver();
        $type = $driver->mimeType($path);
        $stream = $driver->readStream($path);

        // get page name
        $name = rawurlencode(mb_basename($path));

        if (ob_get_level()) {
            ob_end_clean();
        }
        return response()->stream(
            function () use ($stream) {
                fpassthru($stream);
            },
            200,
            [
                'Content-Type' => $type,
                'Content-disposition' => "attachment; filename*=UTF-8''$name",
            ]
        );
    }
}

if (!function_exists('getPagerOptions')) {
    /**
     * get pager select options
     */
    // @phpstan-ignore-next-line
    function getPagerOptions($addEmpty = false, $counts = Define::PAGER_GRID_COUNTS)
    {
        $options = [];

        if ($addEmpty) {
            $options[0] = exmtrans("custom_view.pager_count_default");
        }
        foreach ($counts as $count) {
            $options[$count] = $count. ' ' . trans('admin.entries');
        }
        return $options;
    }
}


// Excel --------------------------------------------------
if (!function_exists('getDataFromSheet')) {
    /**
     * get Data from excel sheet
     */
    // @phpstan-ignore-next-line
    function getDataFromSheet($sheet, $keyvalue = false, $isGetMerge = false)
    {
        return \Exment::getDataFromSheet($sheet, $keyvalue, $isGetMerge);
    }
}

if (!function_exists('getCellValue')) {
    /**
     * get cell value
     */
    // @phpstan-ignore-next-line
    function getCellValue($cell, $sheet, $isGetMerge = false)
    {
        return \Exment::getCellValue($cell, $sheet, $isGetMerge);
    }
}

if (!function_exists('getCellAlphabet')) {
    /**
     */
    // @phpstan-ignore-next-line
    function getCellAlphabet($no)
    {
        $alphabet = "ZABCDEFGHIJKLMNOPQRSTUVWXY";
        $columnStr = '';
        $m = 0;

        do {
            $m = $no % 26;
            $columnStr = substr($alphabet, $m, 1) . $columnStr;
            $no = floor($no / 26);
        } while (0 < $no && $m != 0);

        return $columnStr;
    }
}


if (!function_exists('getUserName')) {
    /**
     * Get database user name.
     *
     * @param string|CustomValue $id
     * @param $link
     * @param $addAvatar
     * @return array|\Illuminate\Contracts\Foundation\Application|\Illuminate\Contracts\Translation\Translator|mixed|string|null
     */
    // @phpstan-ignore-next-line
    function getUserName($id, $link = false, $addAvatar = false)
    {
        if (is_nullorempty($id)) {
            return null;
        }

        if ($id instanceof CustomValue) {
            $user = $id;
        } else {
            // a list shows the same user in many cells: a deleted one is read once (ISS00413)
            $user = CustomTable::getEloquent(SystemTableName::USER)->getValueModelWithTrashedForDisplay($id);
        }

        if (!isset($user)) {
            if (CustomTable::getEloquent(SystemTableName::USER)->hasCustomValueInDBForDisplay($id)) {
                return exmtrans('common.message.no_permission');
            }
            return null;
        }
        if ($user->trashed()) {
            return exmtrans('common.trashed_user');
        }

        if ($link) {
            return $user->getUrl([
                'tag' => true,
                'add_avatar' => $addAvatar,
            ]);
        }
        return $user->getLabel();
    }
}

if (!function_exists('admin_exclusion_path')) {
    /**
     * Get admin exclusion url.
     * Ex. admin/data/testtable to data/testtable
     *
     * @param string $path
     *
     * @return string
     */
    function admin_exclusion_path($path = '')
    {
        $path = trim($path, '/');

        $prefix = trim(config('admin.route.prefix'), '/');

        if (starts_with($path, $prefix)) {
            $path = substr($path, strlen_ex($prefix));
        }

        return trim($path, '/');
    }

    if (!function_exists('unicode_decode')) {

        /**
         * Get admin exclusion url.
         * Ex. admin/data/testtable to data/testtable
         *
         * @param string $str
         * @return string|null
         */
        function unicode_decode($str)
        {
            return preg_replace_callback("/\\\\u([0-9a-zA-Z]{4})/", function ($matches) {
                $char = mb_convert_encoding(pack("H*", $matches[1]), "UTF-8", "UTF-16");
                return $char;
            }, $str);
        }
    }

    if (!function_exists('unicode_encode')) {
        /**
         * Get admin exclusion url.
         * Ex. admin/data/testtable to data/testtable
         *
         * @param string $str
         * @return string|null
         */
        function unicode_encode($str)
        {
            return preg_replace_callback("/((?:[^\x09\x0A\x0D\x20-\x7E]{3})+)/", function ($matches) {
                $char = mb_convert_encoding($matches[1], "UTF-16", "UTF-8");
                $escaped = "";
                for ($i = 0, $l = strlen_ex($char); $i < $l; $i += 2) {
                    $escaped .=  "\u" . sprintf("%02x%02x", ord($char[$i]), ord($char[$i+1]));
                }
                return $escaped;
            }, $str);
        }
    }

    if (!function_exists('json_list_item')) {
        /**
         * One value of a multiple-value column as it reads in the stored list on MariaDB /
         * SQL Server (ExmentDB::isUseUnicodeMultipleColumn): as json_encode wrote it — every
         * non-ASCII character as \uXXXX, "/" as "\/" — without the quotes the list search
         * drops (whereInArrayString). unicode_encode() escapes 3-byte characters only, so
         * "café" or "東京/大阪" would never match.
         *
         * @param mixed $value
         * @return mixed  the escaped text; anything that is no scalar as given
         */
        function json_list_item($value)
        {
            if (!is_scalar($value)) {
                return $value;
            }
            $json = json_encode((string) $value);
            return $json === false ? $value : str_replace('"', '', substr($json, 1, -1));
        }
    }

    if (!function_exists('json_decode_ex')) {
        /**
         * Wrapper for json_decode that throws when an error occurs.
         *
         * @param array|string|null $json    JSON data to parse
         * @param bool   $assoc   When true, returned objects will be converted
         *                        into associative arrays.
         * @param int    $depth   User specified recursion depth.
         * @param int    $options Bitmask of JSON decode options.
         *
         * @return object|array|string|int|float|bool|null
         */
        // @phpstan-ignore-next-line
        function json_decode_ex($json, bool $assoc = false, int $depth = 512, int $options = 0)
        {
            if (is_null($json) || is_array($json)) {
                return $json;
            }

            // @phpstan-ignore-next-line
            return json_decode($json, $assoc, $depth, $options);
        }
    }

    if (!function_exists('convert_to_valid_filename')) {
        /**
         * Replace characters that cannot be used in filename
         *
         * @param string $filename The filename to be sanitized
         * @return string The sanitized filename
         */
        function convert_to_valid_filename(string $filename): string
        {
            $from = ['/', ':', '*', '?', '"', '<', '>', '|'];
            $to = ['_', '_', '_', '_', '_', '[', ']', '_'];
    
            $patterns = array_map(function($val) {
                return '#\\'.$val.'#';
            }, $from);
    
            // Replace characters that cannot be used in filename
            $validName = preg_replace($patterns, $to, $filename);
            
            // Truncate the filename if it exceeds 255 characters
            if (strlen($validName) > 255) {
                $validName = substr($validName, 0, 255);
            }
            return $validName;
        }
    }
}

if (!function_exists('html_image')) {
    function html_image($path, $alt = '', $attributes = [])
    {
        $src = asset($path);
        $attrString = '';
        foreach ($attributes as $key => $value) {
            $attrString .= " {$key}=\"{$value}\"";
        }
        return "<img src=\"{$src}\" alt=\"{$alt}\"{$attrString}>";
    }
}