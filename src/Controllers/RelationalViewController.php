<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Services\Features;
use Exceedone\Exment\Services\RelationalView\Catalog;
use Exceedone\Exment\Services\RelationalView\Query;
use ExmentAdminCore\Admin\Layout\Content;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RelationalViewController extends AdminControllerTableBase
{
    public function __construct(?CustomTable $custom_table, Request $request)
    {
        parent::__construct($custom_table, $request);
        $this->setPageInfo(exmtrans('relational_view.title'), $custom_table?->table_view_name, '', 'fa-sitemap');
    }

    private function catalog(): Catalog
    {
        abort_unless(Features::enabled(Features::RELATIONAL_VIEWS), 404);
        abort_unless(\Exment::user() && Features::allowed(Features::RELATIONAL_VIEWS), 403);
        $catalog = new Catalog();
        abort_unless(isset($catalog->schema[$this->custom_table->id]), 403);
        return $catalog;
    }

    private function setting(): string
    {
        return 'relational_views.t' . $this->custom_table->id;
    }

    public function designer(Content $content): Content
    {
        $catalog = $this->catalog();
        return $this->AdminContent($content)->body(view('exment::relational-view.designer', [
            'schema' => $catalog->schema,
            'edges' => $catalog->edges,
            'root' => (int)$this->custom_table->id,
            'saved' => \Exment::user()->getSettingValue($this->setting(), []),
            'url' => admin_urls('view', $this->custom_table->table_name, 'relational'),
            'operators' => Query::OPERATORS,
            'messages' => exmtrans('relational_view'),
        ]));
    }

    public function run(Request $request): JsonResponse
    {
        $catalog = $this->catalog();
        $data = $request->validate([
            'action' => 'required|in:run,save,delete',
            'name' => 'required_if:action,save,delete|nullable|string|max:80',
            'definition' => 'required_unless:action,delete|array',
            'page' => 'integer|min:1|max:10000',
        ]);
        $user = \Exment::user();
        $saved = $user->getSettingValue($this->setting(), []);
        $name = trim($data['name'] ?? '');
        $id = hash('sha256', $name);
        if ($data['action'] === 'delete') {
            unset($saved[$id]);
            $user->setSettingValue($this->setting(), $saved);
            return response()->json(['saved' => $saved]);
        }
        $definition = $data['definition'];
        abort_if(strlen(json_encode($definition, JSON_THROW_ON_ERROR)) > 65536, 413);
        $query = new Query($catalog);
        try {
            $builder = $query->build((int)$this->custom_table->id, $definition);
            $rows = $builder->offset((($data['page'] ?? 1) - 1) * 50)->limit(51)->get();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => exmtrans('relational_view.invalid')], 422);
        } catch (QueryException $e) {
            report($e);
            return response()->json(['message' => exmtrans('relational_view.failed')], 422);
        }
        if ($data['action'] === 'save') {
            $saved[$id] = compact('name', 'definition');
            abort_if(count($saved) > 50, 422);
            $user->setSettingValue($this->setting(), $saved);
        }
        return response()->json([
            'labels' => $query->labels,
            'rows' => $rows->take(50)->values(),
            'more' => $rows->count() > 50,
            'saved' => $saved,
        ]);
    }
}
