<?php

namespace Exceedone\Exment\Services;

use Illuminate\Support\Facades\Config;

/**
 * Phones and tablets with the modern design (ISS00357, stage 4). Off until it is turned on in
 * Feature management. <body> gets "exm-mobile", and below 768px wide
 * vendor/exment/css/modern-mobile.css and vendor/exment/js/mobile-layout.js:
 * - the tables of the data lists and of the dashboard as cards (each cell with the name of its
 *   column, the check box and the buttons of a row on top);
 * - buttons, icons and fields big enough for a finger (44px);
 * - the left menu over the page, with a shade that closes it.
 * The widths of 768px and more are not changed.
 */
class MobileLayout
{
    public const FEATURE = 'mobile_layout';

    public const CLASS_NAME = 'exm-mobile';

    /** Whether the login user may use it (the feature, the modern design). */
    public static function on(): bool
    {
        try {
            return \Exment::isModernUi() && Features::allowed(static::FEATURE);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The class of <body> (config admin.layout) for the page. */
    public static function applyLayout(): void
    {
        $layout = array_values(array_diff((array) config('admin.layout', []), [static::CLASS_NAME]));
        if (static::on()) {
            $layout[] = static::CLASS_NAME;
        }
        Config::set('admin.layout', $layout);
    }
}
