<?php

namespace Exceedone\Exment\Services;

use Illuminate\Support\Facades\Config;

/**
 * One set of icons for the modern design (ISS00357, stage 3). Off until it is turned on in Feature
 * management; off, the icons are Font Awesome as before. On, <body> gets "exm-icons-lucide" and
 * vendor/exment/css/icons-lucide.css draws the Font Awesome names it knows with the Lucide icon of the
 * same meaning (the lines of one width); a name it does not know stays Font Awesome. Nothing in the
 * pages changes: the same "fa fa-*" classes, for the whole site. Only with the modern design.
 */
class IconSet
{
    public const FEATURE = 'icon_set';

    public const CLASS_LUCIDE = 'exm-icons-lucide';

    public const STYLESHEET = 'vendor/exment/css/icons-lucide.css';

    /** Whether the site uses it (the feature, the modern design). */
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
        $layout = array_values(array_diff((array) config('admin.layout', []), [static::CLASS_LUCIDE]));
        if (static::on()) {
            $layout[] = static::CLASS_LUCIDE;
        }
        Config::set('admin.layout', $layout);
    }
}
