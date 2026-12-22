<?php

use Illuminate\Database\Migrations\Migration;

/**
 * The icons of 8.0.0 (no two menus of Exment with the same icon, ISS03068) are for a NEW site
 * only: it has them from system_template, and the tables of the sales pack from the pack. This
 * does nothing: a site that is updated keeps the icons of its menus and tables (see
 * 2027_03_29_000001_admin_menu_order_and_names). A site that ran an earlier build of 8.0.0 keeps
 * what it has now.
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
