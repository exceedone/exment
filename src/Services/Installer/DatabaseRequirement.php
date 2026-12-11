<?php

namespace Exceedone\Exment\Services\Installer;

use Exceedone\Exment\Model\Define;
use Exceedone\Exment\Services\SystemRequire\Security\SupportedVersionSecurity;

/**
 * The database this version of Exment needs (Define::DATABASE_VERSION "min"): the web installer
 * checks it on its form (DatabaseForm); exment:install and exment:update check it here, before they
 * change anything, so an update to 8.0 on MySQL 5.7 stops with a message instead of failing half way.
 */
class DatabaseRequirement
{
    /**
     * The message when the database is older than the minimum; null when it is new enough, or
     * when it is not known (no connection: the command fails on its own then).
     */
    public static function tooOld(): ?string
    {
        $database = SupportedVersionSecurity::database();
        if (!isset($database)) {
            return null;
        }
        $min = Define::DATABASE_VERSION[$database['type']]['min'] ?? null;
        if ($min === null) {
            return null;
        }
        // "10.6.21-MariaDB-ubu2204", "8.0.36": the numbers at the start
        if (!preg_match('/^\d+(\.\d+)*/', $database['version'], $m) || version_compare($m[0], $min) >= 0) {
            return null;
        }
        return strval(exmtrans('install.error.not_require_database_version_min', [
            'min' => $min,
            'database' => Define::DATABASE_TYPE[$database['type']] ?? $database['type'],
            'current' => $database['version'],
        ]));
    }
}
