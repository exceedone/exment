<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The operation log (admin_operation_log, made by admin-core) read by created_at: the nightly
     * count of the insights (the changes of the settings, the pages of the plugins) and the
     * cleaning of the old log (exment:logclear). The table only had user_id, so such a read went
     * through the whole log. Skipped when an index starting with created_at is already there (made
     * by hand, or by a later admin-core): run again, it does nothing.
     *
     * On a large site (millions of rows) adding the index can take a while (minutes) and, on some
     * databases, holds the writes of the log until it is done: run the update out of the busy hours.
     *
     * @return void
     */
    public function up()
    {
        $table = $this->table();
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'created_at') || $this->hasIndex($table)) {
            return;
        }
        try {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->index('created_at', $this->name($table));
            });
        } catch (\Throwable $e) {
            // made at the same time by another run of the update: nothing to do
            if (!$this->hasIndex($table)) {
                throw $e;
            }
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        $table = $this->table();
        if (!Schema::hasTable($table)) {
            return;
        }
        // only the index made here (not one made by hand under another name)
        foreach (Schema::getIndexes($table) as $index) {
            if (strtolower(strval($index['name'] ?? '')) === strtolower($this->name($table))) {
                Schema::table($table, function (Blueprint $blueprint) use ($table) {
                    $blueprint->dropIndex($this->name($table));
                });
                return;
            }
        }
    }

    protected function table(): string
    {
        return strval(config('admin.database.operation_log_table') ?: 'admin_operation_log');
    }

    /** The name of the index: the one Laravel would give, without the prefix of the tables. */
    protected function name(string $table): string
    {
        return $table . '_created_at_index';
    }

    /**
     * Whether an index (of any name) starts with created_at.
     *
     * @phpstan-impure
     */
    protected function hasIndex(string $table): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            $columns = array_map('strtolower', array_map('strval', (array)($index['columns'] ?? [])));
            if (($columns[0] ?? null) === 'created_at' || strtolower(strval($index['name'] ?? '')) === strtolower($this->name($table))) {
                return true;
            }
        }
        return false;
    }
};
