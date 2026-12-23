<?php

namespace Exceedone\Exment\Tests\Support;

use Exceedone\Exment\Services\Storage\PhysicalOnlyDefault;

/**
 * The ONE place that says which tests do not count as they are on tables without the JSON copy (physical only), and
 * why. Two forms of the tests run so (.github/workflows/unittest.yml, the jobs physonly-*):
 *
 *  - FORCED (EXMENT_TEST_FORCE_PHYSICAL_ONLY=1; unit, feature): every custom table the tests make is physical only;
 *  - NEW_SITE (EXMENT_STORAGE_PHYSICAL_ONLY=1; storage): the tables are made as a new 8.0 site makes them. The tests
 *    that convert a JSON table still begin with a JSON table.
 *
 * Three kinds:
 *
 *  - jsonOnly(): the test is about JSON tables themselves (the SQL text of their keys, their index columns): skipped.
 *  - toAdapt(): the test reads or writes the JSON column by itself, so it proves nothing here: skipped until it is
 *    written for both kinds of tables. Empty, and it should stay so: write such a test with the trait StoredValues.
 *  - knownFaults(): red until the pull request named there is in: it runs, and is shown as incomplete. When it passes
 *    it FAILS with "take it off the list": the pull request that corrects it takes the line off.
 *
 * PhysicalOnlyTestsListTest checks that every test named here exists.
 */
final class PhysicalOnlyTests
{
    public const FORCED = 'forced';
    public const NEW_SITE = 'new_site';
    public const COPY = 'copy';

    private const SQL_OF_JSON = 'the SQL of a JSON table (its index columns, value->column) is what the test is about';

    /**
     * @return array<string, array<string, array<string, array<int, string>>>> form => reason => class (after
     *   Exceedone\Exment\Tests\) => methods
     */
    public static function jsonOnly(): array
    {
        return [
            self::FORCED => [
                self::SQL_OF_JSON => [
                'Unit\\ColumnQueryKeyTest' => [
                    'testExpressionsEqualTheLegacyStrings',
                    'testDdlOnlyWhereTheLegacyCallRanIt',
                    'testIndexWithoutDdl',
                ],
                'Unit\\CustomColumnLookupQueryTest' => [
                    'testImportLookupOfJsonColumn',
                    'testImportLookupOfIndexColumn',
                    'testQuickAddLooksUpTheExistingLabel',
                    'testQuickAddLooksUpTheExistingLabelInJson',
                ],
                'Unit\\DateSortWithoutCastTest' => [
                    'testTheSortHasNoCast',
                    'testTheSettingBringsTheCastBack',
                    'testAnIntegerColumnKeepsItsCast',
                    'testTheSaveWritesTheFixedForm',
                    'testTheOrderIsTheOrderOfTheCast',
                ],
                'Unit\\KanbanMineKeysTest' => [
                    'testSingleValueIndexedAndJson',
                    'testMultiEmptyAndMissingValuesIndexed',
                    'testMultiEmptyAndMissingValuesJson',
                    'testElementWithACommaIsReadAsSeveralIdsIndexedAndJson',
                    'testRestrictedUserOnlyGetsVisibleRows',
                    'testMissingIndexColumnRunsTheDdlOnce',
                ],
                'Unit\\KanbanQueryKeyTest' => [
                    'testStatsSumIndexedNumberColumns',
                    'testStatsSumJsonNumberColumns',
                    'testStatsGroupByJsonColumnAndSwimlane',
                    'testKpiExpressionsIndexedAndJson',
                    'testHiddenKeyPredicateInStats',
                    'testMoreCardsNarrowsToBoardKeyAndLane',
                    'testMoreCardsKeepTheViewSortThenTheId',
                    'testSearchCardsOnIndexedAndJsonColumns',
                    'testMissingIndexColumnRunsTheDdlOnce',
                ],
                'Unit\\R1ReadPathQueryTest' => [
                    'testLabelForwardSearchIndexedAndJson',
                    'testLabelPartialSearchAndMultipleColumn',
                    'testLabelMissingIndexColumnRunsTheDdlOnce',
                    'testSumOfJsonColumnWithNullBlankAndMissingValues',
                    'testSumOfIndexedColumn',
                    'testSumThroughSummaryChildItem',
                    'testSumMissingIndexColumnRunsTheDdlOnce',
                ],
                'Unit\\R4ExplicitJsonLookupTest' => [
                    'testParentImportLookupUsesTheJsonPathOfTheSettingKey',
                    'testParentImportLookupKeepsTheScopeOfARestrictedUser',
                    'testMatchedCustomValuesIndexedJsonAndPlainKeys',
                    'testMatchedCustomValuesWithTrashedAndUnknownColumn',
                    'testDestroyValidationFindsSingleValueReferencesThroughTheJsonPath',
                    'testDestroyValidationFindsMultiValueReferences',
                    'testKeyAndIdListIndexedAndJsonTargetKeys',
                    'testKeyAndIdListKeepsTheScopeOfARestrictedUser',
                    'testMeiliReferencingQueryKeysAndNoScope',
                    'testMeiliReferencingQueryFallsBackToJsonWithoutDdl',
                ],
                'Unit\\R5UniqueQueryTest' => [
                    'testCreateDuplicateAndDistinctIndexed',
                    'testCreateThroughValidateValueReportsTheFirstColumnOnly',
                    'testCreateDuplicateWithJsonKey',
                    'testArrayValueIsComparedAsItsJsonText',
                    'testUpdateExcludesItselfAndIgnoredIds',
                    'testUpdateTakesMissingKeysFromTheRecord',
                    'testRestrictedUserSeesDuplicatesOfHiddenRows',
                    'testNullMissingAndEmptyValues',
                    'testSingleUniqueColumnOption',
                    'testMissingIndexColumnRunsTheDdlOnce',
                ],
                'Unit\\ReadIndexNameQueryTest' => [
                    'testSearchQueriesNameTheIndexColumn',
                    'testSearchQueriesRunIndexDdlOnceWhenTheColumnIsMissing',
                    'testSearchOrWhereNamesTheIndexColumnOncePerCall',
                    'testQueryColumnFilterAndOrderByNameTheIndexColumn',
                    'testCalendarNamesTheIndexColumnForQueryAndRowAttribute',
                    'testColumnDataUsesTheIndexColumnAsSearchColumnAndPluckKey',
                    'testLiveValuesProbeTheIndexColumnWithoutDdl',
                    'testFilterValueInListOnAnIndexedColumnWithoutDdl',
                ],
                'Unit\\RelationTableJoinQueryTest' => [
                    'testParentJoinOfExistingIndexPivot',
                    'testParentJoinOfJsonPivotAndInnerJoin',
                    'testParentJoinOfMissingIndexPivotKeepsAutoDdl',
                    'testSummaryChildJoinOfExistingIndexPivot',
                    'testSummaryChildJoinOfJsonPivot',
                    'testSummaryChildJoinOfMissingIndexPivotKeepsAutoDdl',
                    'testSetQuerySelectTable',
                    'testOrderByIndexColumnOfJoinedParent',
                    'testOrderByJsonColumnOfJoinedParent',
                    'testOrderByJoinedParentForRestrictedUser',
                ],
                'Unit\\SearchServiceOrderByQueryTest' => [
                    'testOrderByJsonColumn',
                    'testOrderByExistingIndexColumn',
                ],
                'Unit\\SummarySelectTableJoinTest' => [
                    'testJsonPivotRunsAndEqualsTheIndexedPivotAndTheRows',
                    'testRestrictedUserSeesTheSameAggregatesOnItsVisibleParents',
                    'testMultiplePivotSummaryJoinMatchesIndividualIds',
                ],
                'Unit\\V5JoinIssuesTest' => [
                    'testSavedSortOnAJsonColumnOfAJoinedParentFailsWhenTheGridQueryRuns',
                    'testSummaryJoinOfAJsonSelectTablePivotRunsAfterTheFix',
                ],
                'Unit\\ValueBulkRefreshTableTest' => ['testRefreshTableRemovesTheSelectTableKeysPointingAtIt'],
                'Unit\\ValueBulkWriteTest' => [
                    'testDeletingAColumnRemovesItsKeyFromEveryRow',
                    'testRmcommaSetsEachCommaValueByIdIncludingSoftDeletedRows',
                    'testRmcommaSkipsRowsTheLoggedInUserCannotSee',
                ],
                'Unit\\ValueKeyTest' => [
                    'testJsonTableReturnsTheOldKeys',
                    'testIndexedColumnKeepsItsIndexColumn',
                    'testValueRunsNoDdl',
                ],
                ],
                'the index of the column is taken off for this mode, or the table is too wide (TestDataSeeder)' => [
                    'Unit\\CustomViewGridFilterTest' => ['testFuncFilterUrl', 'testFuncFilterBoolean', 'testFuncFilterAutoNumber'],
                ],
                'a JSON value written outside Exment (old data, before v3) is what the test is about' => [
                    'Feature\\ValueWriteObservationTest' => ['testDisabledSavingEventIsObservedAsSuchThroughThePatchCommand'],
                ],
                'the mode itself makes the conversion available, which a site has not by default' => [
                    'Unit\\IsolatedConversionExecutionProviderTest' => ['testProductionBindingIsUnavailable'],
                ],
                'the test runs as "production", where the tests cannot force physical only' => [
                    'Unit\\UpdateCommandForceTest' => ['testProductionWithoutATerminalAndWithoutForceCompletes', 'testProductionWithForceCompletesTheSame'],
                ],
            ],
            self::NEW_SITE => [
                'a JSON null, or the switch back to the JSON side, exists only on a table with the JSON copy' => [
                    'Feature\\StorageTextOnTypedColumnTest' => [
                        'testWithTheJsonNullAsTextOnlyTheEmptyCheckOfANonIndexedColumnDiffers',
                        'testWithTheSwitchOffNothingChanges',
                        'testTheCommandWritesTheJsonNullCellsBothWays',
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, array<string, array<int, string>>>> as jsonOnly()
     */
    public static function toAdapt(): array
    {
        return [
            self::FORCED => [],
            self::NEW_SITE => [],
        ];
    }

    /**
     * @return array<string, array<string, array<string, array<int, string>>>> as jsonOnly(), the reason is the issue or
     *   the pull request that corrects it. A method with data: 'name', or 'name with data set "..."' for one set.
     */
    public static function knownFaults(): array
    {
        return [
            self::FORCED => [],
            self::NEW_SITE => [],
        ];
    }

    /** The form the tests run in now, or null (the tables of the tests keep the JSON copy). */
    public static function form(): ?string
    {
        // with the copy (EXMENT_TEST_FORCE_PHYSICAL_ONLY=copy) the JSON column holds every value: nothing is left out of
        // the run for reading it (reason())
        if (PhysicalOnlyDefault::keepsCopyForTests()) {
            return self::COPY;
        }
        if (PhysicalOnlyDefault::forcedForTests()) {
            return self::FORCED;
        }
        $value = getenv('EXMENT_STORAGE_PHYSICAL_ONLY');
        return $value !== false && filter_var($value, FILTER_VALIDATE_BOOLEAN) ? self::NEW_SITE : null;
    }

    /**
     * The reason a test is in one of the lists, or null.
     *
     * @param array<string, array<string, array<string, array<int, string>>>> $list
     * @param string $class the full name of the test class
     * @param string $name TestCase::nameWithDataSet()
     */
    public static function reason(array $list, string $form, string $class, string $name): ?string
    {
        $short = (string)preg_replace('/^Exceedone\\\\Exment\\\\Tests\\\\/', '', $class);
        if ($form === self::COPY) {
            // the tests that read the JSON column run here: it holds the values. These few do not
            $list[$form] = array_diff_key($list[self::FORCED] ?? [], [self::READS_JSON => true]) + (isset($list[self::FORCED][self::READS_JSON]) ? [
                'the test writes the whole value of a row with an SQL expression, which a table with typed columns refuses' => [
                    'Unit\\CustomViewGridFilterTest' => ['testFuncFilterText', 'testFuncFilterEmail', 'testFuncFilterDate', 'testFuncFilterTime', 'testFuncFilterDateTime'],
                ],
                self::SQL_OF_JSON => ['Unit\\WorkflowReadConditionQueryTest' => ['testKeywordSearchIndexedAndJsonForMatchingAndNonMatchingUsers']],
            ] : []);
        }
        $method = (string)preg_replace('/ with data set .*$/s', '', $name);
        foreach ($list[$form] ?? [] as $reason => $classes) {
            $names = $classes[$short] ?? [];
            if (in_array($method, $names, true) || in_array($name, $names, true)) {
                return $reason;
            }
        }
        return null;
    }
}
