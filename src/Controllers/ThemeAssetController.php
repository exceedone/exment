<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Services\Site\Theme;
use Illuminate\Http\Request;

/**
 * The files of assets/ of the active theme (ISS03011): its stylesheets, images and fonts. Anyone
 * may read them, as the files of Exment itself: the login page uses them before a sign-in. Only
 * the active theme and its parents, only the types of Theme::ASSET_TYPES.
 */
class ThemeAssetController extends \Illuminate\Routing\Controller
{
    /**
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function show(Request $request, string $theme, string $path)
    {
        $file = Theme::assetFile($theme, $path);
        if (is_null($file)) {
            abort(404);
        }
        $type = Theme::ASSET_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))];
        $headers = [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ];
        // an SVG is a document: nothing in it runs, it loads nothing
        if (str_starts_with($type, 'image/svg')) {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        }
        return response()->file($file, $headers);
    }
}
