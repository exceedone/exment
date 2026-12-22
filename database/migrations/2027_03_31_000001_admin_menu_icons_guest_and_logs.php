<?php

use Illuminate\Database\Migrations\Migration;

/**
 * The icons of the guests and the performance log of 8.0.0 are for a NEW site only (from the
 * templates). This does nothing: a site that is updated keeps its icons (see
 * 2027_03_29_000001_admin_menu_order_and_names).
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
