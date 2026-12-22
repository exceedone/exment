<?php

namespace Exceedone\Exment\Controllers;

use Exceedone\Exment\ColumnItems\CustomColumns\Editor;
use Exceedone\Exment\Enums\ColumnType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Exceedone\Exment\Model\CustomTable;
use Exceedone\Exment\Model\CustomColumn;
use Exceedone\Exment\Model\ColumnQueryKey;
use Exceedone\Exment\Services\Encryption\EncryptedColumns;
use Exceedone\Exment\Services\Storage\TypedComparison;
use Exceedone\Exment\Model\CustomRelation;
use Exceedone\Exment\Model\CustomView;
use Exceedone\Exment\Model\CustomValue;
use Exceedone\Exment\Model\Linkage;
use Exceedone\Exment\Enums\SearchType;
use Exceedone\Exment\Enums\ValueType;
use Exceedone\Exment\Enums\ErrorCode;
use Exceedone\Exment\Enums\RelationType;
use Exceedone\Exment\Enums\SystemTableName;
use Validator;

/**
 * Api about target table's data.
 * *THIS TRAIT defines called as api, webapi, AND publicformapi. And contains table key and id*
 */
trait ApiDataTrait
{
    use ApiTrait;

    /**
     * find data by id
     * use select Changedata
     * @param mixed $id
     * @param \Closure|null $found called with the record read, before it is changed for the answer
     * @return mixed
     */
    protected function _dataFind(Request $request, $id, ?\Closure $found = null)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            /** @phpstan-ignore-next-line */
            return abortJson(403, trans('admin.deny'), $code);
        }

        $query = $this->custom_table->getValueQuery();

        // set query
        $this->setQueryInfo($query);

        /** @phpstan-ignore-next-line */
        $model = $query->where('id', $id)->first();
        // not contains data, return empty data.
        if (!isset($model)) {
            $code = $this->custom_table->getNoDataErrorCode($id);
            if ($code == ErrorCode::PERMISSION_DENY) {
                /** @phpstan-ignore-next-line */
                return abortJson(403, $code);
            } else {
                // nodata
                /** @phpstan-ignore-next-line */
                return abortJson(400, $code);
            }
        }

        // @phpstan-ignore-next-line
        if (($code = $model->enableAccess()) !== true) {
            /** @phpstan-ignore-next-line */
            return abortJson(403, trans('admin.deny'), $code);
        }

        if (isset($found)) {
            $found($model);
        }

        /** @phpstan-ignore-next-line */
        return $this->modifyAfterGetValue($request, $model);
    }

    /**
     * get table columns data. seletcting column, and search.
     *
     * @param Request $request
     * @param string $column_name
     * @return false|string|Response
     */
    protected function _columnData(Request $request, $column_name)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            /** @phpstan-ignore-next-line */
            return abortJson(403, $code);
        }

        $query = $request->get('query');
        /** @phpstan-ignore-next-line */
        $custom_column = CustomColumn::getEloquent($column_name, $this->custom_table->table_name);

        $list = [];

        /** @phpstan-ignore-next-line */
        if ($custom_column->index_enabled) {
            // search column and pluck key (no qualifier: the same name for both)
            $column_name = ColumnQueryKey::index($custom_column)->expression();
            $list = $this->custom_table->searchValue($query, [
                'searchColumns' => collect([$column_name]),
            /** @phpstan-ignore-next-line */
            ])->pluck($column_name)->unique()->toArray();
            // read from a typed column: the text a JSON table gives ("12.5", "1"), not "12.50000000" and 1
            $type = TypedComparison::typeOf($column_name);
            if ($type !== null) {
                $list = array_map(function ($value) use ($type) {
                    return TypedComparison::text($type, $value);
                }, $list);
            }
        }
        return json_encode($list);
    }


    /**
     * find match data for select ajax
     * @param Request $request
     * @return mixed
     */
    protected function _dataSelect(Request $request)
    {
        $paginator = $this->executeQuery($request, 10);
        if (!isset($paginator)) {
            return [];
        }

        if (!($paginator instanceof \Illuminate\Pagination\LengthAwarePaginator)) {
            return $paginator;
        }
        // if call as select ajax, return id and text array
        $paginator->getCollection()->transform(function ($value) {
            return [
                'id' => $value->id,
                /** @phpstan-ignore-next-line */
                'text' => $value->label,
            ];
        });

        return $paginator;
    }


    /**
     * get selected id's children values
     * *parent_select_table_id(required) : The select_table of the parent column(Changed by user) that executed Linkage. .
     * *child_select_table_id(required) : The select_table of the child column(Linkage target column) that executed Linkage.
     * *child_column_id(required) : Called Linkage target column.
     * *search_type(required) : 1:n, n:n or select_table.
     * *q(required) : id that user selected.
     */
    // @phpstan-ignore-next-line
    protected function _relatedLinkage(Request $request)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            /** @phpstan-ignore-next-line */
            return abortJson(403, $code);
        }

        // get parent and child table, column
        $parent_select_table_id = $request->get('parent_select_table_id');
        $child_select_table_id = $request->get('child_select_table_id');
        $child_column_id = $request->get('child_column_id');

        $child_column = CustomColumn::getEloquent($child_column_id);
        $child_select_table = CustomTable::getEloquent($child_select_table_id);
        if (!isset($child_column) || !isset($child_select_table) || !isset($parent_select_table_id)) {
            return [];
        }

        // get search target column
        $searchType = $request->get('search_type');
        if ($searchType == SearchType::SELECT_TABLE) {
            $searchColumns = $child_select_table->getSelectTableColumns($parent_select_table_id);
        }

        // get selected custom_value id(q)
        $q = $request->get('q');

        // get children items
        $options = [
            'paginate' => false,
            'maxCount' => null,
            'getLabel' => true,
            'searchColumns' => $searchColumns ?? null,
            /** @phpstan-ignore-next-line */
            'target_view' => CustomView::getEloquent($child_column->getOption('select_target_view')),
            'display_table' => $request->get('display_table_id'),
            'all' => $child_column->isGetAllUserOrganization(),
        ];
        $datalist = $this->custom_table->searchRelationValue($searchType, $q, $child_select_table, $options);
        return collect($datalist)->map(function ($data) {
            /** @phpstan-ignore-next-line */
            return ['id' => $data->id, 'text' => $data->label];
        });
    }

    /**
     * Modify logic for getting value
     * @param Request $request
     * @param Collection|\Illuminate\Pagination\AbstractPaginator|CustomValue $target
     * @param $options
     * @return array|CustomValue|\Illuminate\Pagination\LengthAwarePaginator|mixed|void
     */
    // @phpstan-ignore-next-line
    protected function modifyAfterGetValue(Request $request, $target, $options = [])
    {
        // who read or listed the data (ISS02905): a list is one row
        if (isset($this->custom_table)) {
            if ($target instanceof \Illuminate\Pagination\LengthAwarePaginator) {
                \Exceedone\Exment\Services\LogManagement\DataAccessLogs::listed($this->custom_table);
            } elseif ($target instanceof \Exceedone\Exment\Model\CustomValue) {
                \Exceedone\Exment\Services\LogManagement\DataAccessLogs::read($this->custom_table, $target->id);
            }
        }

        $options = array_merge(
            [
                'makeHidden' => true,
            ],
            $options
        );

        // for paginate logic
        if ($target instanceof \Illuminate\Pagination\AbstractPaginator) {
            $options = array_merge(
                [
                    'appends' => [],
                ],
                $options
            );

            $appends = array_merge(
                $request->all([
                    'label',
                    'count',
                    'page',
                    'valuetype',
                    'q',
                    'id',
                    'target_view_id',
                    'children',
                    'parents',
                    'total',
                ]),
                $options['appends']
            );

            if (boolval($options['makeHidden'])) {
                /** @phpstan-ignore-next-line Call to an undefined method Illuminate\Pagination\LengthAwarePaginator::makeHidden(). */
                $results = $target->makeHidden($this->custom_table->getMakeHiddenArray());

                // if need to convert to custom values, call setSelectTableValues, for performance
                $valuetype = $request->get('valuetype', ValueType::PURE_VALUE);
                if (ValueType::isRegetApiCustomValue($valuetype)) {
                    $this->custom_table->setSelectTableValues($results);
                }

                $results->map(function ($result) use ($request) {
                    $this->modifyCustomValue($request, $result);
                });
                // $results is the collection of the paginator itself (makeHidden changes the models in place
                // and returns the same collection), so there is nothing to set back. Setting it as the
                // property "value" made a dynamic property: a deprecation warning for every list (PHP 8.2+).
            }

            // set appends
            /** @phpstan-ignore-next-line */
            if (!is_nullorempty($appends)) {
                $target->appends($appends);
            }

            return $target;
        }
        // as single model
        elseif ($target instanceof CustomValue) {
            /** @phpstan-ignore-next-line */
            $editor_cols = CustomColumn::where('custom_table_id', $this->custom_table->id)->where('column_type', ColumnType::EDITOR)->get();
            foreach($editor_cols as $col) {
                /** @phpstan-ignore-next-line */
                $val = $target->getValue($col->column_name);
                /** @phpstan-ignore-next-line */
                $target->setValue($col->column_name, Editor::replaceImgUrl($val, ['dirName' => true]));
            }
            /** @phpstan-ignore-next-line */
            if (boolval($options['makeHidden'])) {
                $target = $target->makeHidden($this->custom_table->getMakeHiddenArray());
                return $this->modifyCustomValue($request, $target);
            }

            return $target;
        }
    }


    /**
     * Modify cystom value result
     *
     * @param Request $request
     * @param CustomValue|array|mixed $custom_value
     * @param bool $recursive if true, this is $recursive, so not call children
     * @return mixed
     */
    protected function modifyCustomValue(Request $request, $custom_value, $recursive = false)
    {
        // append label
        if ($this->isAppendLabel($request)) {
            $custom_value->append('label');
        }

        // Change relation key name
        /** @phpstan-ignore-next-line */
        if (!$recursive && $request->has('children') && boolval($request->get('children'))) {
            $custom_value = $this->modifyChildrenValue($request, $custom_value);
        }

        // Change relation key name
        if (!$recursive && $request->has('parents') && boolval($request->get('parents'))) {
            $custom_value = $this->modifyParentsValue($request, $custom_value);
        }

        // convert to custom values
        $valuetype = $request->get('valuetype');
        if ($request->has('valuetype') && ValueType::isRegetApiCustomValue($valuetype)) {
            $custom_value->setValueDirectly($custom_value->getValues(ValueType::getEnum($valuetype), ['asApi' => true]));
        }

        // the encrypted columns are given masked (ISS00148): the plain value only by .../reveal/{column}
        // the table of the value itself: a child or a parent (children=1, parents=1) is of another table
        if ($custom_value instanceof CustomValue && count(EncryptedColumns::namesOf($custom_value->custom_table)) > 0) {
            $custom_value->setValueDirectly(EncryptedColumns::maskValues($custom_value->value, $custom_value->custom_table));
        }

        /** @phpstan-ignore-next-line */
        if ($request->has('dot') && boolval($request->get('dot'))) {
            $custom_value = array_dot($custom_value->toArray());
        }

        return $custom_value;
    }

    /**
     * Check whether use label
     *
     * @return bool if use, return true
     */
    protected function isAppendLabel(Request $request)
    {
        if ($request->has('label')) {
            /** @phpstan-ignore-next-line */
            return boolval($request->get('label', false));
        }

        /** @phpstan-ignore-next-line */
        if (boolval(config('exment.api_append_label', false))) {
            return true;
        }

        return false;
    }


    // @phpstan-ignore-next-line
    protected function executeQuery(Request $request, $count = null)
    {
        if (($code = $this->custom_table->enableAccess()) !== true) {
            /** @phpstan-ignore-next-line */
            return abortJson(403, $code);
        }

        /** @phpstan-ignore-next-line */
        $validator = Validator::make($request->all(), [
            'q' => 'required',
        ]);
        if ($validator->fails()) {
            /** @phpstan-ignore-next-line */
            return abortJson(400, [
                'errors' => $this->getErrorMessages($validator)
            ], ErrorCode::VALIDATION_ERROR());
        }

        // filtered query
        $q = $request->get('q');

        if (!isset($count)) {
            if (($count = $this->getCount($request)) instanceof Response) {
                return $count;
            }
        }

        // get expand value
        $expand = $request->get('expand');
        // get custom_view
        $custom_view = CustomView::getEloquent(array_get($expand, 'target_view_id'));

        // get target column if exists
        $column_id = array_get($expand, 'column_id') ?? $request->get('column_id');
        $column = CustomColumn::getEloquent($column_id);

        ///// If set linkage, filter relation.
        // get children table id
        $relationColumn = null;
        /** @phpstan-ignore-next-line */
        if (array_key_value_exists('linkage_column_id', $expand)) {
            $linkage_column_id = array_get($expand, 'linkage_column_id');
            $linkage_column = CustomColumn::getEloquent($linkage_column_id);

            // get linkage (parent) selected custom_value id
            $linkage_value_id = array_get($expand, 'linkage_value_id');

            if (isset($linkage_value_id)) {
                $relationColumn = Linkage::getLinkage($linkage_column, $column);
            }
        }

        // select_table autocomplete via Meilisearch (simple case only:
        // no linkage, no view filter). On error -> null -> fall back to searchValue.
        // Behind its own flag, off by default: Meilisearch matches by word prefix
        // and tolerates typos, the MySQL path matches the stored value with LIKE,
        // so turning this on changes what every select box offers.
        if (boolval(config('meilisearch.select_table'))
            && boolval(config('meilisearch.global_search'))
            && class_exists(\Meilisearch\Client::class)
            // An unbuilt index answers "no results" instead of failing, so the
            // select box would silently offer nothing (see ExmentIndexer).
            && \Exceedone\Exment\Services\Meili\ExmentIndexer::indexIsBuilt()
            && empty($relationColumn)
            && empty(array_get($expand, 'target_view_id'))
            && !in_array($this->custom_table->table_name, [SystemTableName::USER, SystemTableName::ORGANIZATION], true)) {
            $paginator = $this->searchSelectByMeilisearch($q, $count, $request);
            if ($paginator !== null) {
                return $this->modifyAfterGetValue($request, $paginator, [
                    'appends' => ['q' => $q, 'count' => $count],
                ]);
            }
        }

        $getLabel = $this->isAppendLabel($request);
        $paginator = $this->custom_table->searchValue($q, [
            'paginate' => true,
            'simplePaginate' => $this->withoutTotal($request),
            // one order, each match once on its page (ISS02907)
            'stableOrder' => true,
            'makeHidden' => true,
            'target_view' => $custom_view,
            'maxCount' => $count,
            'getLabel' => $getLabel,
            'relationColumn' => $relationColumn,
            'relationColumnValue' => $linkage_value_id ?? null,
            'display_table' => $request->get('display_table_id'),
            'all' => $column ? $column->isGetAllUserOrganization() : false,
            /** @phpstan-ignore-next-line */
            'withChildren' => boolval($request->get('children')) ? CustomRelation::getRelationsByParent($this->custom_table) : null,
        ]);

        /** @phpstan-ignore-next-line */
        return $this->modifyAfterGetValue($request, $paginator, [
            'appends' => [
                'q' => $q,
                'count' => $count,
            ]
        ]);
    }

    /**
     * select_table autocomplete with a SINGLE Meilisearch query.
     * Returns a LengthAwarePaginator of CustomValues (like searchValue), or null
     * whenever Meilisearch cannot answer authoritatively - the caller then falls
     * back to searchValue (MySQL). Models are loaded through the global scope,
     * so record permission still applies.
     *
     * @param string $q
     * @param int|null $count
     * @param Request $request
     * @return \Illuminate\Pagination\LengthAwarePaginator<int,\Exceedone\Exment\Model\CustomValue>|null
     */
    protected function searchSelectByMeilisearch($q, $count, Request $request)
    {
        try {
            $custom_table = $this->custom_table;

            // A table outside the indexing criteria has no document at all, so
            // Meili could only ever answer "no results".
            if (!\Exceedone\Exment\Services\Meili\ExmentIndexer::isIndexable($custom_table)) {
                return null;
            }

            $perPage = max(1, (int) ($count ?: 10));
            $page = (int) $request->input('page', 1);
            if ($page < 1) {
                $page = 1;
            }

            $service = new \Exceedone\Exment\Services\Meili\MeiliSearchService(
                \Exceedone\Exment\Services\Meili\MeiliClientFactory::make(),
                config('meilisearch.index')
            );

            $cap = max(1, min(
                (int) config('meilisearch.permission_scan_cap', 1000),
                $perPage * 20
            ));
            // Autocomplete must not match on a linked label this user cannot
            // read: the suggestions alone would confirm it exists.
            $result = $service->searchTablePaginated(
                $q,
                $custom_table->table_name,
                $cap,
                1,
                [],
                null,
                \Exceedone\Exment\Services\Meili\GlobalSearch\ReadableAttributes::forTable($custom_table)
            );
            $candidateIds = $result['ids'];
            if (empty($candidateIds)) {
                return null;
            }

            // Paging and the total below are computed over this list alone. When
            // Meilisearch matched more than it returned, the total and the last
            // pages would stop at the cap (select2 stops loading more, the API
            // reports a wrong total), so leave large result sets to searchValue.
            if (!\Exceedone\Exment\Services\Meili\MeiliSearchService::isCompleteCandidateSet(
                count($candidateIds),
                $cap,
                $service->maxTotalHits(),
                $result['total']
            )) {
                return null;
            }

            $accessibleIds = getModelName($custom_table)::whereIn('id', $candidateIds)->pluck('id')->all();
            $paged = \Exceedone\Exment\Services\Meili\MeiliSearchService::pageAccessibleIds(
                $candidateIds,
                $accessibleIds,
                $page,
                $perPage
            );

            // Must be an Eloquent Collection (has makeHidden) because modifyAfterGetValue calls makeHidden().
            $models = new Collection();
            if (!empty($paged['pageIds'])) {
                $query = getModelName($custom_table)::whereIn('id', $paged['pageIds']);
                // Same eager loads the MySQL path gets through searchValue(): without
                // them the response silently drops workflow_value, which only appears
                // in the JSON when the relation is loaded.
                $custom_table->setQueryWith($query);
                $loaded = $query->get()->keyBy('id');
                foreach ($paged['pageIds'] as $id) {
                    $m = $loaded->get($id);
                    if ($m) {
                        $models->push($m);
                    }
                }
            }

            return new \Illuminate\Pagination\LengthAwarePaginator(
                $models,
                $paged['total'],
                $perPage,
                $page,
                ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]
            );
        } catch (\Throwable $e) {
            // Falling back is silent for the user; without this the cause of a
            // permanently MySQL-served autocomplete is nowhere to be found.
            \Illuminate\Support\Facades\Log::warning(
                '[Meili] select_table fallback to MySQL: ' . $e->getMessage()
            );
            return null;
        }
    }


    /**
     * Set query
     * (1)Get children.
     *
     * @param mixed $query
     * @return mixed $query
     */
    protected function setQueryInfo($query)
    {
        $request = request();
        /** @phpstan-ignore-next-line */
        if ($request->has('children') && boolval($request->get('children'))) {
            $relations = CustomRelation::getRelationsByParent($this->custom_table);
            foreach ($relations as $relation) {
                $query->with($relation->getRelationName());
            }
        }
        if ($request->has('parents') && boolval($request->get('parents'))) {
            $relations = CustomRelation::getRelationsByChild($this->custom_table);
            foreach ($relations as $relation) {
                $query->with($relation->getRelationName());
            }
        }

        return $query;
    }

    /**
     * Modify children values (exclude virtual columns from children values)
     *
     * @param Request $request
     * @return CustomValue $custom_value
     */
    // @phpstan-ignore-next-line
    protected function modifyChildrenValue(Request $request, $custom_value)
    {
        $relations = CustomRelation::getRelationsByParent($this->custom_table);

        $results = [];
        foreach ($relations as $relation) {
            // If getted relation name, change key name
            $reltionName = $relation->getRelationName();
            if (array_has($custom_value, $reltionName)) {
                $relationValues = $custom_value[$reltionName];
                $makeHiddenArray = $relation->child_custom_table_cache->getMakeHiddenArray();
                $relationValues = $relationValues->map(function ($relationValue) use ($makeHiddenArray, $request) {
                    // Call makehidden
                    $relationValue = $relationValue->makeHidden($makeHiddenArray);
                    // Call modify custom value
                    $relationValue = $this->modifyCustomValue($request, $relationValue, true);
                    return $relationValue;
                });
                // Set key name
                /** @phpstan-ignore-next-line */
                $results[$relation->child_custom_table_cache->table_name] = $relationValues;
                unset($custom_value[$reltionName]);
            }
        }

        $custom_value['children'] = $results;
        return $custom_value;
    }

    /**
     * Modify parents values (exclude virtual columns from parents values)
     *
     * @param Request $request
     * @return CustomValue $custom_value
     */
    // @phpstan-ignore-next-line
    protected function modifyParentsValue(Request $request, $custom_value)
    {
        $relations = CustomRelation::getRelationsByChild($this->custom_table);

        $results = [];
        foreach ($relations as $relation) {
            // If getted relation name, change key name
            $reltionName = $relation->getRelationName();
            if (array_has($custom_value, $reltionName)) {
                $relationValues = $custom_value[$reltionName];
                $makeHiddenArray = $relation->parent_custom_table_cache->getMakeHiddenArray();

                if ($relation->relation_type == RelationType::ONE_TO_MANY) {
                    // Call makehidden
                    $relationValues = $relationValues->makeHidden($makeHiddenArray);
                    // Call modify custom value
                    $relationValues = $this->modifyCustomValue($request, $relationValues, true);
                } else {
                    $relationValues = $relationValues->map(function ($relationValue) use ($makeHiddenArray, $request) {
                        // Call makehidden
                        $relationValue = $relationValue->makeHidden($makeHiddenArray);
                        // Call modify custom value
                        $relationValue = $this->modifyCustomValue($request, $relationValue, true);
                        return $relationValue;
                    });
                }
                // Set key name
                $results[$relation->parent_custom_table_cache->table_name] = $relationValues;
                unset($custom_value[$reltionName]);
            }
        }

        $custom_value['parents'] = $results;
        return $custom_value;
    }
}
