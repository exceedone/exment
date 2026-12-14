<?php

namespace Exceedone\Exment\Services\Meili;

use Meilisearch\Client;

/**
 * Global search via Meilisearch: ONE query to the combined index "exment_global".
 *
 * @phpstan-type MeiliFilters array{
 *     tables?: array<int,string>,
 *     permitted_tables?: array<int,string>,
 *     date_from?: int|null,
 *     date_to?: int|null,
 *     users?: array<int,int>,
 *     facets?: array<int,string>,
 *     ranges?: array<string,array{from?: int|float|null, to?: int|float|null}>
 * }
 */
class MeiliSearchService
{
    /**
     * Stands in for "no table is permitted". table_name always holds a real
     * Exment table_name, so this value can never match a document.
     */
    public const NO_TABLE_SENTINEL = '__exm_no_table__';

    /** Cached index pagination ceiling; see maxTotalHits(). */
    private ?int $maxTotalHits = null;
    private bool $maxTotalHitsRead = false;

    /**
     * Cached index filterableAttributes; see filterableAttributes().
     *
     * @var array<int,string>|null
     */
    private ?array $filterableAttributes = null;
    private bool $filterableAttributesRead = false;

    public function __construct(
        private Client $client,
        private string $indexName
    ) {
    }

    /**
     * Whether Meilisearch is available (used for health-check / fallback decision).
     * Catches every error -> returns false instead of throwing.
     */
    public function isAvailable(): bool
    {
        try {
            return $this->client->isHealthy();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Apply the matching strategy from config into the search options ('all' to match
     * the AND semantics of the original MySQL path; a query-time option only).
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    private function applyMatchingStrategy(array $options): array
    {
        $strategy = config('meilisearch.matching_strategy');
        if (!empty($strategy)) {
            $options['matchingStrategy'] = $strategy;
        }

        return $options;
    }

    public static function normalizeQuery(string $q): string
    {
        if (function_exists('mb_convert_kana')) {
            $q = mb_convert_kana($q, 'as', 'UTF-8');
        }

        return preg_replace('/(^|\s)-+(?=\S)/u', '$1', $q) ?? $q;
    }

    /**
     * System-wide search.
     *
     * @return array<int,array{table_name:?string,value_id:mixed,label:?string}>
     */
    public function search(string $q, int $limit = 10, ?string $tableName = null): array
    {
        $result = $this->client->index($this->indexName)
            ->search(self::normalizeQuery($q), $this->applyMatchingStrategy(self::buildSearchOptions($limit, $tableName)));

        return self::mapHits($result->getHits());
    }

    /**
     * Run a search, surviving an attributesToSearchOn the index does not know.
     *
     * A freeword column no document holds a value for is not a searchable
     * attribute of the index - buildDocument() drops null and empty values on
     * purpose - and Meilisearch answers 400 for it. Unguarded that turns a
     * permission-narrowed search into a broken results page and a 500 on
     * export, over a path that could never have matched anything anyway.
     *
     * The paths are a permission decision, so the retry never widens the
     * search: only the paths the index accepts are kept. Nothing left is sent
     * as an empty list, which Meilisearch answers with zero hits - the same
     * fail-closed result as a table with nothing readable in it.
     *
     * @param array<string,mixed> $options
     * @return \Meilisearch\Search\SearchResult
     */
    private function runSearch(string $q, array $options)
    {
        $index = $this->client->index($this->indexName);

        try {
            return $index->search($q, $options);
        } catch (\Throwable $e) {
            $narrowed = self::withoutUnknownSearchAttributes($options, $e);
            if ($narrowed === null) {
                throw $e;
            }

            \Illuminate\Support\Facades\Log::warning(
                '[Meili] attributesToSearchOn narrowed to '
                . json_encode($narrowed['attributesToSearchOn']) . ': ' . $e->getMessage()
            );

            return $index->search($q, $narrowed);
        }
    }

    /**
     * The same options with attributesToSearchOn reduced to what the index
     * reports as searchable. Null when the error is about something else, so
     * the caller rethrows it untouched.
     *
     * @param array<string,mixed> $options
     * @return array<string,mixed>|null
     */
    public static function withoutUnknownSearchAttributes(array $options, \Throwable $e): ?array
    {
        if (!isset($options['attributesToSearchOn'])) {
            return null;
        }

        $available = self::parseSearchableAttributes($e->getMessage());
        if ($available === null) {
            return null;
        }

        $options['attributesToSearchOn'] = array_values(
            array_intersect((array) $options['attributesToSearchOn'], $available)
        );

        return $options;
    }

    /**
     * The attribute list Meilisearch names in its "is not searchable" error.
     * Null for any other error, or a message we do not recognise.
     *
     * @return array<int,string>|null
     */
    public static function parseSearchableAttributes(string $message): ?array
    {
        if (strpos($message, 'is not searchable') === false) {
            return null;
        }
        if (!preg_match('/searchable attributes are: `([^`]*)`/', $message, $m)) {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode(',', $m[1])), fn ($v) => $v !== ''));
    }

    /**
     * Search within ONE table, with pagination (for the full results page).
     *
     * @param MeiliFilters $filters
     * @param array<int,string>|null $searchOn
     * @return array{ids:array<int,mixed>, total:int}
     */
    public function searchTablePaginated(string $q, string $tableName, int $perPage, int $page, array $filters = [], ?string $sort = null, ?array $searchOn = null): array
    {
        $result = $this->runSearch(
            self::normalizeQuery($q),
            $this->applyMatchingStrategy(self::buildTableSearchOptions($tableName, $perPage, $page, $filters, $sort, $searchOn))
        );

        $ids = array_map(fn ($hit) => $hit['value_id'] ?? null, $result->getHits());

        return ['ids' => array_values(array_filter($ids, fn ($id) => $id !== null)), 'total' => (int) $result->getTotalHits()];
    }

    /**
     * Build the paginated per-table search parameters (pure logic).
     *
     * @param MeiliFilters $filters
     * @param array<int,string>|null $searchOn
     * @return array<string,mixed>
     */
    public static function buildTableSearchOptions(string $tableName, int $perPage, int $page, array $filters = [], ?string $sort = null, ?array $searchOn = null): array
    {
        $options = [
            'filter' => self::buildFilterExpression($tableName, $filters),
            // Clamped: hitsPerPage 0 makes Meilisearch answer every query with
            // zero hits, which the callers then read as "no results" instead of
            // as a misconfigured cap.
            'hitsPerPage' => max(1, $perPage),
            'page' => max(1, $page),
            // Callers only need the ids (rows are loaded from MySQL): do not carry
            // up to permission_scan_cap whole documents per table box.
            'attributesToRetrieve' => ['value_id'],
        ];

        $sortExpr = self::buildSortExpression($sort);
        if (!empty($sortExpr)) {
            $options['sort'] = $sortExpr;
        }

        // Null = search every attribute, as before. An empty list is a real
        // answer (nothing readable in this table) and must reach Meilisearch,
        // which then matches nothing - never silently fall back to everything.
        if ($searchOn !== null) {
            $options['attributesToSearchOn'] = array_values($searchOn);
        }

        return $options;
    }

    /**
     * The UI sort key -> Meili's sort expression.
     * Default (null/'relevance'/invalid) = by relevance: do NOT send
     * 'sort' so Meili uses its ranking rules.
     *
     * @return array<int,string>
     */
    public static function buildSortExpression(?string $sort): array
    {
        switch ($sort) {
            case 'newest':
                return ['f_date:desc'];
            case 'oldest':
                return ['f_date:asc'];
            default:
                return [];
        }
    }

    /**
     * Quote a string value for use inside a Meili filter expression.
     * Backslash MUST be escaped before the quote: a value ending in `\`
     * would otherwise neutralize the closing quote and let the rest of the
     * (user-influenced) value be parsed as raw filter syntax.
     */
    public static function quoteFilterValue(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    /**
     * A number as the filter parser accepts it: never exponent notation ("1.0E+19"),
     * null for INF/NAN or a non-number.
     *
     * @param mixed $value
     */
    public static function filterNumber($value): ?string
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_finite($value)) {
            return null;
        }
        $s = (string) $value;
        if (stripos($s, 'e') === false) {
            return $s;
        }
        return rtrim(rtrim(sprintf('%.20F', $value), '0'), '.');
    }

    /**
     * Build the Meili filter expression: table + date range + creator.
     * $tableName null -> no table constraint (used for system-wide facets).
     *
     * @param MeiliFilters $filters
     */
    public static function buildFilterExpression(?string $tableName, array $filters): string
    {
        $parts = [];

        if ($tableName !== null && $tableName !== '') {
            $parts[] = 'table_name = ' . self::quoteFilterValue($tableName);
        }

        if (array_key_exists('permitted_tables', $filters)) {
            $permitted = $filters['permitted_tables'];
            $vals = empty($permitted)
                ? self::quoteFilterValue(self::NO_TABLE_SENTINEL)
                : implode(', ', array_map(
                    fn ($t) => self::quoteFilterValue((string) $t),
                    $permitted
                ));
            $parts[] = 'table_name IN [' . $vals . ']';
        }

        // Filter by multiple tables: table_name IN [...].
        $tables = $filters['tables'] ?? [];
        if (!empty($tables)) {
            $vals = implode(', ', array_map(
                fn ($t) => self::quoteFilterValue((string) $t),
                $tables
            ));
            $parts[] = 'table_name IN [' . $vals . ']';
        }

        $from = $filters['date_from'] ?? null;
        if ($from !== null) {
            $parts[] = 'f_date >= ' . (int) $from;
        }
        $to = $filters['date_to'] ?? null;
        if ($to !== null) {
            $parts[] = 'f_date <= ' . (int) $to;
        }

        $users = $filters['users'] ?? [];
        if (!empty($users)) {
            $ids = implode(', ', array_map('intval', $users));
            $parts[] = 'f_user IN [' . $ids . ']';
        }

        // [Filter v2] facets: grouped by column -> OR within a column, AND between columns.
        foreach (self::buildFacetClauses($filters['facets'] ?? []) as $clause) {
            $parts[] = $clause;
        }

        // n_<table::col> >= from AND n_<table::col> <= to.
        foreach (($filters['ranges'] ?? []) as $field => $r) {
            // Injection guard: $field goes straight into the filter expression.
            if (!preg_match(DocumentMapper::RANGE_FIELD_PATTERN, (string) $field)) {
                continue;
            }
            $quoted = '"' . $field . '"';
            $rangeFrom = $r['from'] ?? null;
            $rangeTo = $r['to'] ?? null;
            if (($num = self::filterNumber($rangeFrom)) !== null) {
                $parts[] = $quoted . ' >= ' . $num;
            }
            if (($num = self::filterNumber($rangeTo)) !== null) {
                $parts[] = $quoted . ' <= ' . $num;
            }
        }

        return implode(' AND ', $parts);
    }

    /**
     * value_id => the document's updated_ts, for every document of a table.
     *
     * null means the document predates DocumentMapper::UPDATED_FIELD, so its
     * content cannot be compared - only a reindex fills it in.
     *
     * @return array<string,int|null>
     */
    public function indexedUpdatedStamps(string $tableName, int $pageSize = 1000): array
    {
        $stamps = [];
        $offset = 0;
        $pageSize = max(1, $pageSize);

        while (true) {
            $query = (new \Meilisearch\Contracts\DocumentsQuery())
                ->setFilter(['table_name = ' . self::quoteFilterValue($tableName)])
                ->setFields(['value_id', DocumentMapper::UPDATED_FIELD])
                ->setLimit($pageSize)
                ->setOffset($offset);

            $results = $this->client->index($this->indexName)->getDocuments($query);
            $rows = $results->getResults();
            if (empty($rows)) {
                break;
            }

            foreach ($rows as $row) {
                $id = $row['value_id'] ?? null;
                if ($id === null) {
                    continue;
                }
                $ts = $row[DocumentMapper::UPDATED_FIELD] ?? null;
                $stamps[(string) $id] = $ts === null ? null : (int) $ts;
            }

            $offset += $pageSize;
            if ($offset >= $results->getTotal()) {
                break;
            }
        }

        return $stamps;
    }

    /**
     * One page of the value_ids indexed for a table.
     *
     * @return array{ids: array<int,mixed>, count: int, total: int}  count = documents read
     */
    public function indexedValueIdsPage(string $tableName, int $offset, int $limit): array
    {
        $query = (new \Meilisearch\Contracts\DocumentsQuery())
            ->setFilter(['table_name = ' . self::quoteFilterValue($tableName)])
            ->setFields(['value_id'])
            ->setLimit(max(1, $limit))
            ->setOffset(max(0, $offset));

        $results = $this->client->index($this->indexName)->getDocuments($query);
        $rows = $results->getResults();

        return [
            'ids' => array_values(array_filter(array_map(fn ($row) => $row['value_id'] ?? null, $rows), fn ($id) => $id !== null)),
            'count' => count($rows),
            'total' => $results->getTotal(),
        ];
    }

    /**
     * Delete documents from the index by their value_ids for one table.
     *
     * @param array<int,mixed> $valueIds
     */
    public function deleteByValueIds(string $tableName, array $valueIds, DocumentMapper $mapper, ?int $waitMs = null): void
    {
        if (empty($valueIds)) {
            return;
        }
        $docIds = array_map(fn ($id) => $mapper->makeDocumentId($tableName, $id), $valueIds);
        $task = $this->client->index($this->indexName)->deleteDocuments($docIds);
        $this->client->waitForTask($task['taskUid'], $waitMs ?? 60000);
    }

    /**
     * From candidate ids (Meili order) + the set of accessible ids,
     * return the current page + total (permission-matched, keeping Meili's order).
     *
     * @param array<int,mixed> $candidateIds  ids in Meili's relevance order
     * @param array<int,mixed> $accessibleIds the set of allowed ids (returned by the scoped query)
     * @return array{pageIds:array<int,mixed>, total:int}
     */
    public static function pageAccessibleIds(array $candidateIds, array $accessibleIds, int $page, int $perPage): array
    {
        $set = array_flip($accessibleIds);
        $ordered = array_values(array_filter($candidateIds, fn ($id) => isset($set[$id])));

        $offset = max(0, ($page - 1) * $perPage);

        return [
            'pageIds' => array_slice($ordered, $offset, $perPage),
            'total' => count($ordered),
        ];
    }

    public static function shouldWarnPartial(bool $capped, bool $canViewWholeTable): bool
    {
        return $capped && !$canViewWholeTable;
    }

    /**
     * Whether a fetched candidate id list holds EVERY match of the query, so
     * that paging and counting over it are exact. It does not when the fetch
     * reached the requested cap, when Meilisearch reports more hits than it
     * returned, or when the index's maxTotalHits ceiling stopped it.
     */
    public static function isCompleteCandidateSet(int $returned, int $cap, ?int $maxTotalHits, int $totalHits): bool
    {
        if ($returned >= $cap || $totalHits > $returned) {
            return false;
        }

        return $maxTotalHits === null || $returned < $maxTotalHits;
    }

    /**
     * Remove a group's OWN selection from the filters
     * (disjunctive faceting): the count for group X = the whole filter minus column X's tokens,
     * so that options in the currently-ticked group do not disappear.
     *
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public static function filtersWithoutFacetColumn(array $filters, string $col): array
    {
        $tokens = array_values(array_filter(
            $filters['facets'] ?? [],
            fn ($t) => self::parseFacetToken((string) $t)['col'] !== $col
        ));

        if (empty($tokens)) {
            unset($filters['facets']);
        } else {
            $filters['facets'] = $tokens;
        }

        return $filters;
    }

    /**
     * Remove an entire filter key ('tables'/'users'...) —
     * used for non-facet groups (table, creator).
     *
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public static function filtersWithoutKey(array $filters, string $key): array
    {
        unset($filters[$key]);

        return $filters;
    }

    /**
     * The index's pagination ceiling (maxTotalHits): no search can return more
     * hits than this, whatever the caller asks for. Read once per instance;
     * null when the setting cannot be read.
     */
    public function maxTotalHits(): ?int
    {
        if ($this->maxTotalHitsRead) {
            return $this->maxTotalHits;
        }
        $this->maxTotalHitsRead = true;

        try {
            $pagination = $this->client->index($this->indexName)->getPagination();
            $this->maxTotalHits = $pagination['maxTotalHits'];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Meili] pagination setting unavailable: ' . $e->getMessage());
            $this->maxTotalHits = null;
        }

        return $this->maxTotalHits;
    }

    /**
     * Attributes the index currently accepts in a filter expression. They can
     * lag behind the filter settings in the database until
     * ApplyMeiliSettingsJob has run. Read once per instance; null when the
     * setting cannot be read.
     *
     * @return array<int,string>|null
     */
    public function filterableAttributes(): ?array
    {
        if ($this->filterableAttributesRead) {
            return $this->filterableAttributes;
        }
        $this->filterableAttributesRead = true;

        try {
            $attributes = $this->client->index($this->indexName)->getFilterableAttributes();
            // names, or (Meilisearch 1.14 and later, granular filters) {attributePatterns: [...], features: ...}
            $names = [];
            foreach ((array) $attributes as $attribute) {
                if (is_string($attribute)) {
                    $names[] = $attribute;
                } elseif (is_array($attribute)) {
                    foreach ((array) ($attribute['attributePatterns'] ?? []) as $pattern) {
                        $names[] = strval($pattern);
                    }
                }
            }
            $this->filterableAttributes = $names;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Meili] filterable attributes unavailable: ' . $e->getMessage());
            $this->filterableAttributes = null;
        }

        return $this->filterableAttributes;
    }

    /**
     * [Sidebar count] ONE query fetching the facet distribution for multiple attributes
     * (table_name/facets/f_user) with the current filter. Returns the raw map
     * attribute => [value => count].
     *
     * @param MeiliFilters $filters
     * @param array<int,string> $attributes
     * @param array<int,string>|null $searchOn
     * @return array<string,array<string,int>>
     */
    public function searchDistributions(string $q, array $filters, array $attributes, ?array $searchOn = null): array
    {
        $opts = ['limit' => 0, 'facets' => $attributes];
        if ($searchOn !== null) {
            $opts['attributesToSearchOn'] = array_values($searchOn);
        }
        $expr = self::buildFilterExpression(null, $filters);
        if ($expr !== '') {
            $opts['filter'] = $expr;
        }

        $result = $this->runSearch(self::normalizeQuery($q), $this->applyMatchingStrategy($opts));

        return $result->getFacetDistribution();
    }

    /**
     * Several facet distributions in ONE request (Meilisearch multi-search).
     *
     * The filter sidebar needs a distribution per permission scope and per
     * checkbox group. Those are independent queries, and asked one at a time
     * they cost a network round trip each - which is what makes the sidebar slow
     * against a Meilisearch that is not on localhost.
     *
     * Multi-search is all or nothing: one unusable query fails the request, so
     * callers that must tolerate that keep a one-at-a-time path.
     *
     * @param array<int,array{filters:MeiliFilters,attributes:array<int,string>,searchOn?:array<int,string>|null}> $queries
     * @return array<int,array<string,array<string,int>>> one distribution per query, in the same order
     */
    public function searchDistributionsBatch(string $q, array $queries): array
    {
        if (empty($queries)) {
            return [];
        }

        // One unusable query fails the whole request, so a single unknown
        // attribute path would cost the sidebar every count rather than that
        // group's. Narrow the query Meilisearch names and send the batch
        // again; each round fixes one query, so the rounds are bounded by how
        // many there are.
        $response = null;
        for ($attempt = 0; $attempt <= count($queries); $attempt++) {
            try {
                $response = (array) $this->client->multiSearch($this->buildBatch($q, $queries));
                break;
            } catch (\Throwable $e) {
                $narrowed = self::narrowBatchQuery($queries, $e);
                if ($narrowed === null) {
                    throw $e;
                }

                \Illuminate\Support\Facades\Log::warning(
                    '[Meili] attributesToSearchOn of a sidebar query narrowed: ' . $e->getMessage()
                );
                $queries = $narrowed;
            }
        }

        $out = [];
        foreach ((array) (($response ?? [])['results'] ?? []) as $result) {
            $out[] = (array) (((array) $result)['facetDistribution'] ?? []);
        }

        return $out;
    }

    /**
     * @param array<int,string> $names
     * @return list<non-empty-string>
     */
    private static function nonEmptyNames(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $name = strval($name);
            if ($name !== '') {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * The SearchQuery objects for one multi-search attempt.
     *
     * @param array<int,array{filters:MeiliFilters,attributes:array<int,string>,searchOn?:array<int,string>|null}> $queries
     * @return list<\Meilisearch\Contracts\SearchQuery>
     */
    private function buildBatch(string $q, array $queries): array
    {
        $strategy = config('meilisearch.matching_strategy');
        $built = [];

        foreach ($queries as $spec) {
            $search = (new \Meilisearch\Contracts\SearchQuery())
                ->setIndexUid($this->indexName)
                ->setQuery(self::normalizeQuery($q))
                ->setLimit(0)
                ->setFacets(self::nonEmptyNames($spec['attributes']));

            $expr = self::buildFilterExpression(null, $spec['filters']);
            if ($expr !== '') {
                $search->setFilter([$expr]);
            }

            /** @var array<int,non-empty-string>|null $searchOn attribute names, never empty */
            $searchOn = $spec['searchOn'] ?? null;
            if ($searchOn !== null) {
                // an empty list is sent on purpose: Meilisearch answers it with zero hits (fail closed)
                // @phpstan-ignore argument.type
                $search->setAttributesToSearchOn(array_values($searchOn));
            }

            if (!empty($strategy)) {
                $search->setMatchingStrategy($strategy);
            }

            $built[] = $search;
        }

        return $built;
    }

    /**
     * The same batch with the one query Meilisearch complained about narrowed
     * to the attributes the index accepts. Null when the error is about
     * something else, so the caller rethrows it untouched.
     *
     * @param array<int,array{filters:MeiliFilters,attributes:array<int,string>,searchOn?:array<int,string>|null}> $queries
     * @return array<int,array{filters:MeiliFilters,attributes:array<int,string>,searchOn?:array<int,string>|null}>|null
     */
    public static function narrowBatchQuery(array $queries, \Throwable $e): ?array
    {
        $at = self::failedBatchQueryIndex($e->getMessage());
        if ($at === null || !isset($queries[$at])) {
            return null;
        }

        $searchOn = $queries[$at]['searchOn'] ?? null;
        if ($searchOn === null) {
            return null;
        }

        /** @var array{attributesToSearchOn: list<string>}|null $narrowed the same option, reduced */
        $narrowed = self::withoutUnknownSearchAttributes(['attributesToSearchOn' => $searchOn], $e);
        if ($narrowed === null) {
            return null;
        }

        $queries[$at]['searchOn'] = $narrowed['attributesToSearchOn'];

        return $queries;
    }

    /**
     * Which query of a multi-search the error is about: Meilisearch prefixes
     * it with "Inside `.queries[N]`:". Null when it says nothing of the kind.
     */
    public static function failedBatchQueryIndex(string $message): ?int
    {
        if (!preg_match('/\.queries\[(\d+)\]/', $message, $m)) {
            return null;
        }

        return (int) $m[1];
    }

    /**
     * Split a "column=value" token at the first '='.
     *
     * @return array{col:string,value:string}
     */
    public static function parseFacetToken(string $token): array
    {
        $pos = strpos($token, '=');
        if ($pos === false) {
            return ['col' => $token, 'value' => ''];
        }

        return ['col' => substr($token, 0, $pos), 'value' => substr($token, $pos + 1)];
    }

    /**
     * Group tokens by column -> one `facets IN [...]` clause per column.
     * (OR within the same column, AND between columns when joined by AND in buildFilterExpression.)
     *
     * @param array<int,string> $tokens
     * @return array<int,string>
     */
    public static function buildFacetClauses(array $tokens): array
    {
        $byCol = [];
        foreach ($tokens as $t) {
            $col = self::parseFacetToken($t)['col'];
            $byCol[$col][] = self::quoteFilterValue($t);
        }

        $clauses = [];
        foreach ($byCol as $vals) {
            $clauses[] = 'facets IN [' . implode(', ', $vals) . ']';
        }

        return $clauses;
    }

    /**
     * Build the search parameters for Meilisearch (pure logic).
     *
     * @return array<string,mixed>
     */
    public static function buildSearchOptions(int $limit, ?string $tableName): array
    {
        $options = ['limit' => $limit];

        if ($tableName !== null && $tableName !== '') {
            $options['filter'] = 'table_name = ' . self::quoteFilterValue($tableName);
        }

        return $options;
    }

    /**
     * Reduce Meilisearch hits down to just the needed fields (pure logic).
     *
     * @param  array<int,array<string,mixed>>  $hits
     * @return array<int,array{table_name:?string,value_id:mixed,label:?string}>
     */
    public static function mapHits(array $hits): array
    {
        return array_map(function ($hit) {
            return [
                'table_name' => $hit['table_name'] ?? null,
                'value_id' => $hit['value_id'] ?? null,
                'label' => $hit['label'] ?? null,
            ];
        }, $hits);
    }

    // ---- Highlight (keyword emphasis) ----

    /** Random part of the highlight markers, drawn once per process. */
    private static ?string $highlightNonce = null;

    /**
     * Highlight markers inserted by Meilisearch. Deliberately NOT html tags:
     * the snippet is record content (untrusted), so the consumer must
     * html-escape the whole snippet first and only then convert these markers
     * into real tags. See HeaderSuggester::toHighlightedHtml().
     *
     * The markers carry a random nonce because escaping first does NOT protect
     * them: they are built from characters e() leaves alone, so a fixed string
     * typed into a record would survive the escape and be converted into a real
     * <mark> - the record would decide where the keyword looks highlighted.
     * Only the search in the same process can know the nonce.
     */
    private static function highlightNonce(): string
    {
        if (self::$highlightNonce === null) {
            self::$highlightNonce = bin2hex(random_bytes(8));
        }

        return self::$highlightNonce;
    }

    /** Opening highlight marker for this process. */
    public static function highlightPre(): string
    {
        return '__EXM_HL_' . self::highlightNonce() . '__';
    }

    /** Closing highlight marker for this process. */
    public static function highlightPost(): string
    {
        return '__/EXM_HL_' . self::highlightNonce() . '__';
    }

    /**
     * Search with highlighting: also returns 'snippet' (the excerpt containing the highlighted keyword).
     *
     * 'matches' carries Meilisearch's own _matchesPosition, keyed by attribute
     * path ('label', 'fields.title'). A consumer deciding WHICH field matched
     * must read that rather than look for the markers in the text: the markers
     * are a fixed string, and record content may hold it already.
     *
     * @param MeiliFilters $filters
     * @return array<int,array{table_name:?string,value_id:mixed,label:?string,snippet:string,formatted:array<string,mixed>,matches:array<string,mixed>}>
     */
    public function searchHighlighted(string $q, int $limit = 10, array $filters = []): array
    {
        $options = [
            'limit' => $limit,
            'attributesToHighlight' => ['*'],
            'highlightPreTag' => self::highlightPre(),
            'highlightPostTag' => self::highlightPost(),
            'showMatchesPosition' => true,
        ];
        // the text of the files is long: only the words around the keyword (ISS00051)
        $crop = FileText::cropAttributes();
        if (count($crop) > 0) {
            $options['attributesToCrop'] = $crop;
            $options['cropLength'] = FileText::CROP_WORDS;
        }

        // Filtering here rather than only after the fact.
        $expr = self::buildFilterExpression(null, $filters);
        if ($expr !== '') {
            $options['filter'] = $expr;
        }

        $result = $this->client->index($this->indexName)->search(self::normalizeQuery($q), $this->applyMatchingStrategy($options));

        return array_map(function ($hit) {
            return [
                'table_name' => $hit['table_name'] ?? null,
                'value_id' => $hit['value_id'] ?? null,
                'label' => $hit['label'] ?? null,
                'snippet' => self::pickHighlightedSnippet($hit['_formatted'] ?? []),
                'formatted' => (array) ($hit['_formatted'] ?? []),
                'matches' => (array) ($hit['_matchesPosition'] ?? []),
            ];
        }, $result->getHits());
    }

    /**
     * Pick the highlight excerpt to display (pure logic): prefer label, and if label
     * does not match, take the first field containing the highlighted keyword.
     *
     * @param  array<string,mixed>  $formatted  the hit's _formatted
     */
    public static function pickHighlightedSnippet(array $formatted, ?string $preTag = null): string
    {
        $preTag = $preTag ?? self::highlightPre();
        $label = (string) ($formatted['label'] ?? '');
        if ($label !== '' && strpos($label, $preTag) !== false) {
            return $label;
        }

        foreach (($formatted['fields'] ?? []) as $value) {
            if (is_string($value) && strpos($value, $preTag) !== false) {
                return $value;
            }
        }
        // then the text of the files of the record (ISS00051)
        foreach (($formatted[FileText::ATTRIBUTE] ?? []) as $value) {
            if (is_string($value) && strpos($value, $preTag) !== false) {
                return $value;
            }
        }

        return $label;
    }

    // ---- Facet (count by table) ----

    /**
     * Count the number of results per table (table_name) for the keyword $q.
     *
     * @return array<int,array{table:string,count:int}>
     */
    public function searchFacets(string $q): array
    {
        $result = $this->client->index($this->indexName)->search(self::normalizeQuery($q), $this->applyMatchingStrategy([
            'limit' => 0,
            'facets' => ['table_name'],
        ]));

        $distribution = $result->getFacetDistribution()['table_name'] ?? [];

        return self::sortFacets($distribution);
    }

    /**
     * Sort the facet distribution by count in descending order (pure logic).
     *
     * @param  array<string,int>  $distribution  [table_name => count]
     * @return array<int,array{table:string,count:int}>
     */
    public static function sortFacets(array $distribution): array
    {
        $facets = [];
        foreach ($distribution as $table => $count) {
            $facets[] = ['table' => (string) $table, 'count' => (int) $count];
        }

        usort($facets, function ($a, $b) {
            return $b['count'] <=> $a['count'];
        });

        return $facets;
    }

    /**
     * Keep only hits whose value_id is in that table's set of accessible ids
     * (the set returned by Exment's global-scope query), preserving order,
     * truncated to $limit.
     *
     * @param array<int,array<string,mixed>> $hits
     * @param array<string,array<int|string,bool>> $accessibleSets  table_name => [id => true]
     * @return array<int,array<string,mixed>>
     */
    public static function filterAccessibleHits(array $hits, array $accessibleSets, int $limit): array
    {
        $out = [];
        foreach ($hits as $hit) {
            $table = $hit['table_name'] ?? null;
            $id = $hit['value_id'] ?? null;
            if ($table === null || $id === null) {
                continue;
            }
            if (!isset($accessibleSets[$table][$id])) {
                continue;
            }
            $out[] = $hit;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
