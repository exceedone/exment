<?php

use Illuminate\Database\Migrations\Migration;

/**
 * The menus of the admin pages 7.3 had without a menu (ISS03082): the alerts and the tamper
 * detection of the logs, the access by country, the document layouts and the document issuer. A
 * NEW site gets them from system_template.
 *
 * This does nothing: a site that is updated keeps its menu. These are not pages of 8.0.0; their
 * features are off until they are turned on, and turning one on makes its menu when the site has
 * none (FeatureController::ensureSystemMenu, as in 7.3). A menu added here would also bring back
 * one an administrator removed. A site that ran an earlier build of 8.0.0 keeps the menus it got.
 */
return new class extends Migration
{
    public function up(): void
    {
    }

    public function down(): void
    {
    }
};
