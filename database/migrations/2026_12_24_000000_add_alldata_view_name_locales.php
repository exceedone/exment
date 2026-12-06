<?php

use Exceedone\Exment\Enums\ViewKindType;
use Exceedone\Exment\Model\CustomView;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The views of all the data still named as Exment names them get the name in the other languages
 * (ISS02998): on the screens in Vietnamese, the tables of the sales pack showed "全件ビュー". A name
 * somebody changed, and a language a view has already, are kept. Once: a view with its languages is
 * passed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_views')) {
            return;
        }
        $names = CustomView::alldataNames();
        if ($names === []) {
            return;
        }
        $rows = DB::table('custom_views')->where('view_kind_type', ViewKindType::ALLDATA)
            ->whereIn('view_view_name', array_values($names))->get(['id', 'view_view_name', 'options']);
        foreach ($rows as $row) {
            $options = json_decode(strval($row->options ?? ''), true);
            $options = is_array($options) ? $options : [];
            $add = array_diff_key(CustomView::alldataNameLocales(strval($row->view_view_name)), $options);
            if ($add === []) {
                continue;
            }
            DB::table('custom_views')->where('id', $row->id)->update(['options' => json_encode($options + $add, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
    }
};
