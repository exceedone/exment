<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A new table whose first column was indexed and added to the default view got that column
     * twice in its view of all the data (the view was made with the indexed columns, and the
     * column was added once more). Remove the second of two rows that are the same: the same
     * column of the same table in the same view of all the data, with no name and no options of
     * their own. The first row stays. Nothing else is touched, and running it again changes nothing.
     *
     * @return void
     */
    public function up()
    {
        if (!Schema::hasTable('custom_views') || !Schema::hasTable('custom_view_columns')) {
            return;
        }

        $viewIds = DB::table('custom_views')
            ->where('view_kind_type', \Exceedone\Exment\Enums\ViewKindType::ALLDATA)
            ->pluck('id');

        foreach ($viewIds->chunk(500) as $chunk) {
            $rows = DB::table('custom_view_columns')
                ->whereIn('custom_view_id', $chunk->all())
                ->where('view_column_type', \Exceedone\Exment\Enums\ConditionType::COLUMN)
                ->orderBy('id')
                ->get(['id', 'custom_view_id', 'view_column_table_id', 'view_column_target_id', 'view_column_name', 'options']);

            $seen = [];
            $remove = [];
            foreach ($rows as $row) {
                if (!$this->isPlain($row)) {
                    continue;
                }
                $key = implode('-', [$row->custom_view_id, $row->view_column_table_id, $row->view_column_target_id]);
                if (isset($seen[$key])) {
                    $remove[] = $row->id;
                    continue;
                }
                $seen[$key] = true;
            }

            foreach (array_chunk($remove, 500) as $ids) {
                DB::table('custom_view_columns')->whereIn('id', $ids)->delete();
            }
        }
    }

    /**
     * No name and no options of its own (as both rows were made).
     *
     * @param \stdClass $row
     */
    protected function isPlain(\stdClass $row): bool
    {
        if (!is_null($row->view_column_name) && $row->view_column_name !== '') {
            return false;
        }
        $options = is_string($row->options) ? json_decode($row->options, true) : $row->options;
        return empty($options);
    }

    /**
     * The rows removed were the same as the ones kept: nothing to put back.
     *
     * @return void
     */
    public function down()
    {
    }
};
