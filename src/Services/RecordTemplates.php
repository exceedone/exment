<?php

namespace Exceedone\Exment\Services;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\CustomView;

/**
 * The record templates of a table (ISS02898, GitHub #808): the rows of a view the table names
 * (its option record_template_view) are templates; the page to make a new row lists them, and
 * one chosen opens "copy and create" of it (create?copy_id=), which takes its child rows (1:n)
 * too. Who may see a template is who may read its row (the scope of the data). Nothing new is
 * kept: the templates are rows of the table, the view says which. Off until the feature is on.
 */
class RecordTemplates
{
    public const FEATURE = 'record_templates';

    /** The option of the table: the id of the view of its templates. */
    public const OPTION = 'record_template_view';

    /** The templates shown at most. */
    public const MAX = 50;

    public static function enabled(): bool
    {
        return Features::allowed(static::FEATURE);
    }

    /** The view of the templates of a table (null: none, or not a view of the table). */
    public static function view(CustomTable $table): ?CustomView
    {
        $id = $table->getOption(static::OPTION);
        if (is_nullorempty($id)) {
            return null;
        }
        $view = CustomView::getEloquent($id);
        return $view instanceof CustomView && intval($view->custom_table_id) === intval($table->id) ? $view : null;
    }

    /**
     * The templates the person may read: id, label and the address of "copy and create".
     *
     * @return array<int, array{id: int, label: string, url: string}>
     */
    public static function templates(CustomTable $table): array
    {
        if (!static::enabled()) {
            return [];
        }
        $view = static::view($table);
        if (!isset($view)) {
            return [];
        }
        // the scope of the data keeps the rows the person may read
        $query = $view->filterSortModel($table->getValueModel()->query());
        $out = [];
        foreach ($query->limit(static::MAX)->get() as $row) {
            /** @var CustomValue $row */
            $out[] = ['id' => intval($row->id), 'label' => strval($row->getLabel()), 'url' => admin_urls('data', $table->table_name, 'create') . '?copy_id=' . intval($row->id)];
        }
        return $out;
    }

    /**
     * The views a table may name for its templates: id => name.
     *
     * @return array<int|string, string>
     */
    public static function viewOptions(CustomTable $table): array
    {
        return CustomView::query()->where('custom_table_id', $table->id)->orderBy('id')->pluck('view_view_name', 'id')->map('strval')->all();
    }
}
