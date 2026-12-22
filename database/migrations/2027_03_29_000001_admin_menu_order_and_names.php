<?php

use Illuminate\Database\Migrations\Migration;

/**
 * The order and the names of the menu of the settings of 8.0.0 (ISS03068) are for a NEW site only.
 * This does nothing: a site that is updated keeps the names, the icons, the order and the places
 * of its menus.
 *
 * - A new site: the migrations of an install run before the menu has a row; the installer then
 *   reads system_template, which has the arrangement of 8.0.0. Nothing to do here.
 * - A site that is updated: nothing changes. An administrator who wants the arrangement of a new
 *   site chooses it on the menu screen ("Arrange in the standard order", Services\MenuArranger).
 * - A site that ran an earlier build of 8.0.0 (this renamed, ordered and moved the menus Exment
 *   had made): it is recorded there and does not run again; its menu stays as it is now.
 *
 * The file stays for the sites that have it in their table "migrations".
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
