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
 *    written for both kinds of tables. Take it off when it is. No new entries.
 *  - knownFaults(): the test is right, Exment is not: it runs, and is shown as incomplete with its issue. When it
 *    passes it FAILS with "take it off the list", so nothing stays here after the correction.
 *
 * PhysicalOnlyTestsListTest checks that every test named here exists.
 */
final class PhysicalOnlyTests
{
    public const FORCED = 'forced';
    public const NEW_SITE = 'new_site';

    private const SQL_OF_JSON = 'the SQL of a JSON table (its index columns, value->column) is what the test is about';
    private const READS_JSON = 'the test reads or writes the JSON column itself, which holds no single value here';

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
            self::FORCED => [
                self::READS_JSON => [
                'Unit\\AutomationEngineTest' => ['testTheActionsRunAsTheMakerAndThePersonOfTheRequestIsPutBack'],
                'Unit\\ChildRowOrderTest' => [
                    'testSavingWritesTheOrderOfTheRowsForTheTableStyle',
                    'testSavingWritesTheOrderOfTheRowsForTheBlockStyle',
                ],
                'Unit\\CustomOperationTest' => ['testOperationByUpdate'],
                'Unit\\CustomViewGridFilterTest' => [
                    'testFuncFilterText',
                    'testFuncFilterEmail',
                    'testFuncFilterDate',
                    'testFuncFilterTime',
                    'testFuncFilterDateTime',
                    'testFuncSummaryFilterUpdatedUser',
                    'testFuncSummaryFilterInteger',
                    'testFuncSummaryFilterSelectVal',
                    'testFuncSummaryFilterReferColumn',
                ],
                'Unit\\EncryptedColumnsTest' => [
                    'testARowIsSavedEncryptedAndReadPlain',
                    'testTheValuesThereAreConvertedAndBack',
                    'testARotationAndAMissingKey',
                    'testTheCheckOfTheKeys',
                    'testANewKeyIsNotGivenTheIdOfStoredValues',
                ],
                'Unit\\ImportParentLookupTest' => ['testNumericInputsOnMixedTextColumnThroughTheImportCaller'],
                'Unit\\ImportStep2CompatibilityTest' => ['testPipelineGivesIdenticalResultsWithAndWithoutDescriptors'],
                'Unit\\KanbanFixTest' => [
                    'testCardTextIsNotEscapedTwice',
                    'testBoardWritesCarryTheEditLock',
                ],
                'Unit\\ReadAccessContractTest' => ['testChildrenThroughAnIndexedSelectTableColumn'],
                'Unit\\SyncEngineTest' => ['testARunWritesAndLinksTheItems'],
                'Unit\\UserTimezoneScreensTest' => ['testInlineEditOfADatetimeForAUserInAnotherTimezone'],
                'Unit\\ValueWriteLifecycleTest' => [
                    'testApiUpdateKeepsOmittedKeysClearsExplicitNullAndNormalizes',
                    'testPartialUpdateTakesOmittedKeysFromTheOriginal',
                    'testFullAssignmentIsMergedWithTheOriginalOnSave',
                    'testForgetIfNullAndExplicitNull',
                    'testCreateRunsTheSameMergeAndEvents',
                    'testDisableSavingEventSkipsTheMerge',
                    'testSaveQuietlySkipsEventsAndTheMerge',
                    'testRestoreRevisionReplacesTheWholeValue',
                ],
                'Unit\\WorkflowReadConditionQueryTest' => [
                    'testColumnAuthorityMatchesTheUserColumnThroughItsIndexColumn',
                    'testKeywordSearchIndexedAndJsonForMatchingAndNonMatchingUsers',
                ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, array<string, array<int, string>>>> as jsonOnly(), the reason is the issue or
     *   the pull request that corrects it. A method with data: 'name', or 'name with data set "..."' for one set.
     */
    public static function knownFaults(): array
    {
        return [
            self::FORCED => [
                '#3378: the list of tasks leaves out records whose value is 0 or NO, and fails on a date' => [
                    'Unit\\WorkflowTaskServiceTest' => [
                        'testListAndRecordPageAgreeOnEveryKindOfCondition',
                        'testConditionSqlAgreesWithTheRecordPageOnEveryEmptyValue',
                    ],
                ],
            ],
            self::NEW_SITE => [
                'fix/800-typed-builder: a search value that is not of the type of the column is compared with the typed column' => [
                    'Feature\\StorageTypedSearchValueTest' => [
                        'testAFilterFindsWhatTheJsonTableFinds',
                        'testTheValuesOfAnInConditionAreConvertedTogether',
                    ],
                ],
            ],
        ];
    }

    /** The form the tests run in now, or null (the tables of the tests keep the JSON copy). */
    public static function form(): ?string
    {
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
