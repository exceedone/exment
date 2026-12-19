<?php

namespace Exceedone\Exment\Services\Meili;

use Exceedone\Exment\Enums\ColumnType;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Jobs\ReindexMeiliTableJob;
use Exceedone\Exment\Jobs\SyncMeiliDocumentJob;
use Exceedone\Exment\Jobs\SyncMeiliReferencesJob;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomValueModelScope;
use Exceedone\Exment\Model\System;

/**
 * Decide and dispatch the Meilisearch sync job when an Exment record changes.
 */
class MeiliSync
{
    /**
     * Handle a model that was just saved/deleted: if valid, dispatch a sync job.
     *
     * @param  mixed  $model
     * @param  string  $action  'upsert' | 'delete'
     */
    public static function handle($model, string $action): void
    {
        // the text of an attachment for its search without Meilisearch (ISS02836), whatever the
        // settings of Meilisearch
        FileTextDb::handleAttachment($model, $action);

        // Disabled via config -> do nothing.
        if (!boolval(config('meilisearch.realtime_sync'))) {
            return;
        }

        // an attachment added or removed: the document of its record carries the text of its files
        self::handleAttachment($model);

        if (!self::shouldSync($model)) {
            return;
        }

        // Never let a search-sync problem break the user's save/delete:
        // with the sync queue driver the job runs inline in this request, and
        // with async drivers dispatch itself can throw (queue store down).
        try {
            SyncMeiliDocumentJob::dispatch(
                $model->custom_table->table_name,
                $model->id,
                $action
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning(
                '[Meili] sync dispatch failed: ' . $e->getMessage()
            );
        }
    }

    /**
     * Documents store the labels of linked records: when a linked record's label
     * changes, re-sync the records that point to it.
     *
     * @param  mixed  $model
     */
    public static function handleLabelChange($model): void
    {
        if (!boolval(config('meilisearch.realtime_sync')) || !($model instanceof CustomValue)) {
            return;
        }

        try {
            if (empty(self::referencingColumns($model->custom_table)) || !self::labelChanged($model)) {
                return;
            }
            // Sync driver: many linking records would be mapped inside the save request.
            if (SyncMeiliReferencesJob::wouldBlockTheCaller($model->custom_table, $model->id)) {
                \Illuminate\Support\Facades\Log::warning(
                    "[Meili] update of records linking to '{$model->custom_table->table_name}' #{$model->id} skipped: the queue connection is 'sync'."
                    . ' Run `php artisan exment:meili-index` after the change.'
                );
                ReindexMeiliTableJob::warnAdmin();
                return;
            }
            SyncMeiliReferencesJob::dispatch($model->custom_table->table_name, $model->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Meili] reference sync dispatch failed: ' . $e->getMessage());
        }
    }

    /**
     * Exment restores 1:n children with a bulk query that fires no model events.
     *
     * @param  mixed  $model
     */
    public static function handleRestoredChildren($model): void
    {
        if (!boolval(config('meilisearch.realtime_sync')) || !($model instanceof CustomValue)) {
            return;
        }

        try {
            $limit = max(1, (int) config('meilisearch.reindex_chunk_size', 500));
            foreach (CustomRelation::getRelationsByParent($model->custom_table, RelationType::ONE_TO_MANY) as $relation) {
                $child = $relation->child_custom_table;
                if (!ExmentIndexer::isIndexable($child)) {
                    continue;
                }
                $ids = getModelName($child)::query()
                    ->withoutGlobalScope(CustomValueModelScope::class)
                    ->where('parent_type', $model->custom_table->table_name)
                    ->where('parent_id', $model->id)
                    ->limit($limit + 1)
                    ->pluck('id');

                if ($ids->count() > $limit) {
                    ReindexMeiliTableJob::dispatchUnlessBlocking($child->table_name);
                    continue;
                }
                foreach ($ids as $id) {
                    SyncMeiliDocumentJob::dispatch($child->table_name, $id, 'upsert');
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Meili] restored children sync failed: ' . $e->getMessage());
        }
    }

    /**
     * Indexable tables whose indexed link columns (freeword or facet) point to $refTable.
     *
     * @param  CustomTable  $refTable
     * @return array<int,array{0:CustomTable,1:\Illuminate\Support\Collection<int,\Exceedone\Exment\Model\CustomColumn>}>
     */
    public static function referencingColumns($refTable): array
    {
        // Request session, not a static: the queue worker clears it between jobs.
        return System::requestSession('meili_referencing_columns_' . $refTable->id, function () use ($refTable) {
            $out = [];
            foreach (CustomTable::allRecords() as $table) {
                if (!ExmentIndexer::isIndexable($table)) {
                    continue;
                }
                /** @var \Illuminate\Support\Collection<int, \Exceedone\Exment\Model\CustomColumn> $freewordColumns */
                $freewordColumns = $table->getFreewordSearchColumns();
                $columns = $freewordColumns
                    ->concat(FilterConfig::equalityColumns($table))
                    ->concat(self::labelLinkColumns($table))
                    ->unique('id')
                    ->filter(fn ($c) => ColumnType::isSelectTable($c->column_type)
                        && (int) ($c->select_target_table->id ?? 0) === (int) $refTable->id)
                    ->values();
                if ($columns->isNotEmpty()) {
                    $out[] = [$table, $columns];
                }
            }
            return $out;
        });
    }

    /**
     * Columns the table's label is built from.
     *
     * A document stores the label of every record it links to, and the table's
     * own label is one of those stored values. A link column used ONLY in the
     * label definition - indexed through the label, not as a freeword or facet
     * column - was missing here, so renaming a linked record left every record
     * pointing at it holding the old name: the search answered the old name and
     * not the new one until the table was reindexed by hand.
     *
     * @param  \Exceedone\Exment\Model\CustomTable  $table
     * @return \Illuminate\Support\Collection<int,\Exceedone\Exment\Model\CustomColumn>
     */
    protected static function labelLinkColumns($table)
    {
        $labelColumns = $table->getLabelColumns();

        // A custom label format is a free string that may name any column.
        if (is_string($labelColumns)) {
            return collect($table->custom_columns_cache);
        }

        return collect($labelColumns)
            ->map(fn ($c) => \Exceedone\Exment\Model\CustomColumn::getEloquent($c->table_label_id))
            ->filter()
            ->values();
    }

    /** @var \WeakMap<CustomValue, array<string,mixed>>|null label source values before the update */
    protected static ?\WeakMap $labelBefore = null;

    /**
     * Called on "updating": by "saved", Exment has already re-saved and synced the original values.
     *
     * @param  mixed  $model
     */
    public static function rememberLabel($model): void
    {
        if (!boolval(config('meilisearch.realtime_sync')) || !($model instanceof CustomValue)) {
            return;
        }

        try {
            if (empty(self::referencingColumns($model->custom_table))) {
                return;
            }
            self::$labelBefore ??= new \WeakMap();
            // Keep the first snapshot: Exment's nested re-save sees already-synced originals.
            if (!isset(self::$labelBefore[$model])) {
                self::$labelBefore[$model] = self::labelSource($model, (array) (\Exceedone\Exment\Services\Storage\ShadowlessRead::appliesTo($model->custom_table)
                    ? $model->loadedValue()
                    : json_decode((string) $model->getRawOriginal('value'), true)));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Meili] label snapshot failed: ' . $e->getMessage());
        }
    }

    /**
     * Whether the save changed a value the label is built from.
     */
    protected static function labelChanged(CustomValue $model): bool
    {
        if (self::$labelBefore === null || !isset(self::$labelBefore[$model])) {
            return false;
        }
        $before = self::$labelBefore[$model];
        unset(self::$labelBefore[$model]);

        return $before !== self::labelSource($model, (array) $model->value);
    }

    /**
     * Values of the columns the label is built from (as CustomValue::getBasicLabel);
     * for a custom label format, which may use any column, every value under "*".
     *
     * @param  array<string,mixed>  $value
     * @return array<string,mixed>
     */
    protected static function labelSource(CustomValue $model, array $value): array
    {
        $table = $model->custom_table;
        $labelColumns = $table->getLabelColumns();
        if (is_string($labelColumns)) {
            return ['*' => $value];
        }
        $columns = empty($labelColumns) || count($labelColumns) === 0
            ? [$table->custom_columns_cache->first()]
            : $labelColumns->map(fn ($c) => \Exceedone\Exment\Model\CustomColumn::getEloquent($c->table_label_id))->all();

        $out = [];
        foreach ($columns as $column) {
            if ($column) {
                $out[$column->column_name] = array_get($value, $column->column_name);
            }
        }
        return $out;
    }

    /**
     * An attachment (a record of the table document) changes the text of the files of its record
     * (ISS00051): sync the record.
     *
     * @param  mixed  $model
     */
    public static function handleAttachment($model): void
    {
        if (!($model instanceof CustomValue) || !FileText::enabled()) {
            return;
        }
        try {
            if ($model->custom_table->table_name !== \Exceedone\Exment\Enums\SystemTableName::DOCUMENT || is_nullorempty($model->parent_type) || is_nullorempty($model->parent_id)) {
                return;
            }
            $parent = CustomTable::getEloquent($model->parent_type);
            if (!$parent || !ExmentIndexer::isIndexable($parent)) {
                return;
            }
            SyncMeiliDocumentJob::dispatch($parent->table_name, $model->parent_id, 'upsert');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Meili] sync of the record of an attachment failed: ' . $e->getMessage());
        }
    }

    /**
     * Only sync records of a search-enabled custom table that has freeword columns.
     *
     * @param  mixed  $model
     */
    public static function shouldSync($model): bool
    {
        if (!($model instanceof CustomValue)) {
            return false;
        }

        return ExmentIndexer::isIndexable($model->custom_table);
    }
}
