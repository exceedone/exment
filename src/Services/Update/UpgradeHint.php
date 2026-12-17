<?php

namespace Exceedone\Exment\Services\Update;

/**
 * The commands the screens tell the administrators to run on the server to update the site
 * (the dashboard, the login page, the security check, the system page). One place for them, so
 * every notice gives the same ones.
 */
class UpgradeHint
{
    /**
     * The command shown: php artisan exment:update. It fixes composer.json and runs composer when
     * something keeps the site from the newest version of its line (as exment:upgrade), and asks no
     * question.
     */
    public const COMMAND = 'php artisan exment:update';

    /**
     * The update to a newer version of the line (the version notices): composer brings it, then
     * exment:update (which also fixes composer.json first when needed).
     */
    public const NEW_VERSION = 'composer update -W -o && php artisan exment:update';

    /** The same with composer, for a server where exment:update cannot run composer (shown folded). */
    public const FALLBACK = 'composer config audit.ignore PKSA-2q83-1815-s24b && composer remove --no-update aacotroneo/laravel-saml2 && composer remove --dev --no-update laravel/pint && composer require --no-update "exceedone/exment:^7.3.10" "onelogin/php-saml:^4.6" "robrichards/xmlseclibs:^4.0.2" && composer update -o && php artisan exment:update';
}
