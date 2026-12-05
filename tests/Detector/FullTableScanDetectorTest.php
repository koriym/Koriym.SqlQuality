<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\Fixture;
use Koriym\SqlQuality\QueryContext;
use PHPUnit\Framework\TestCase;

final class FullTableScanDetectorTest extends TestCase
{
    public function testReportsEachTableScannedInFull(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('1_full_table_scan.sql'));

        $this->assertCount(1, $findings);
        $this->assertSame('posts', $findings[0]->evidence['table_name']);
        $this->assertSame(4956, $findings[0]->evidence['rows_examined_per_scan']);
        $this->assertArrayNotHasKey('possible_keys', $findings[0]->evidence);
    }

    public function testReportsNothingWithoutTableAccess(): void
    {
        $this->assertSame([], (new FullTableScanDetector())->detect(Fixture::load('12_select1.sql')));
    }

    public function testExcludesInternalTemporaryTablesFromUnionResults(): void
    {
        // The only ALL-access table in this fixture is the internal <union1,2> temp table.
        $findings = (new FullTableScanDetector())->detect(Fixture::load('23_ineffective_union.sql'));

        $this->assertSame([], $findings);
    }

    public function testExcludesAnAliasedMaterializedDerivedTable(): void
    {
        $this->assertSame([], (new FullTableScanDetector())->detect(Fixture::load('32_materialized_derived.sql')));
    }

    public function testSuggestsAnIndexWhenTheAttachedConditionNamesAnUnindexedColumn(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('1_full_table_scan.sql'));

        $suggestion = $findings[0]->suggestion;
        $this->assertNotNull($suggestion);
        $this->assertSame('index', $suggestion['kind']);
        $this->assertSame('CREATE INDEX idx_posts_view_count ON posts (view_count)', $suggestion['ddl']);
    }

    public function testSeverityIsInfoBelowTheLowVolumeThreshold(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(rowsExaminedPerScan: 50));

        $this->assertSame('Info', $findings[0]->severity);
    }

    public function testSeverityIsDefaultAtOrAboveTheLowVolumeThreshold(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(rowsExaminedPerScan: 100));

        $this->assertNull($findings[0]->severity);
    }

    public function testSuggestsReviewWhenAnIndexExistsButIsUnusedAndNoTraceExplainsWhy(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(
            rowsExaminedPerScan: 500,
            possibleKeys: ['idx_orders_status'],
        ));

        $this->assertArrayNotHasKey('optimizer_trace', $findings[0]->evidence);
        $this->assertSame(['kind' => 'review', 'description' => 'An index exists but is not used; check selectivity or statistics.'], $findings[0]->suggestion);
    }

    public function testTraceShowsTheRangeScanWasRejectedOnCost(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('9_inefficient_in_query.sql'));

        $this->assertSame([
            'cause' => 'cost',
            'index' => 'idx_posts_status_created',
            'rows' => 2978,
            'cost' => 1043.56,
            'table_scan_rows' => 4952,
            'table_scan_cost' => 505.55,
        ], $findings[0]->evidence['optimizer_trace']);
        $this->assertSame('review', $findings[0]->suggestion['kind'] ?? null);
        $this->assertStringContainsString('rejected on cost (2978 of 4952 rows, cost 1043.56 against 505.55', $findings[0]->suggestion['description'] ?? '');
    }

    public function testTraceShowsTheIndexMergeUnionLostToTheScan(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('8_suboptimal_or_condition.sql'));

        $this->assertSame([
            'cause' => 'index_merge_union',
            'indexes' => ['idx_posts_user_id', 'idx_posts_status_created'],
            'cost' => 2726.53,
            'table_scan_rows' => 4952,
            'table_scan_cost' => 505.55,
        ], $findings[0]->evidence['optimizer_trace']);
        $this->assertSame('rewrite', $findings[0]->suggestion['kind'] ?? null);
        $this->assertStringContainsString('rewrite as UNION', $findings[0]->suggestion['description'] ?? '');
    }

    public function testTraceShowsOnlyJoinKeysWereUsableOnTheLeadingTable(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('11_nested_loop.sql'));

        $this->assertSame('users', $findings[0]->evidence['table_name']);
        $this->assertSame(['cause' => 'join_key_only', 'indexes' => ['PRIMARY', 'idx_users_id']], $findings[0]->evidence['optimizer_trace']);
    }

    public function testJoinKeyOnlyScanGetsNoSuggestionWithoutAnIndexableCondition(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(
            rowsExaminedPerScan: 500,
            possibleKeys: ['PRIMARY'],
            trace: [
                'table' => 'orders',
                'considered_access_paths' => [
                    ['access_type' => 'ref', 'index' => 'PRIMARY', 'usable' => false, 'chosen' => false],
                    ['access_type' => 'scan', 'rows_to_scan' => 500, 'cost' => 51.75, 'chosen' => true],
                ],
            ],
        ));

        $this->assertSame(['cause' => 'join_key_only', 'indexes' => ['PRIMARY']], $findings[0]->evidence['optimizer_trace']);
        $this->assertNull($findings[0]->suggestion);
    }

    public function testFallsBackToGenericReviewWhenTheTraceHasNoRecognisedCause(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(
            rowsExaminedPerScan: 500,
            possibleKeys: ['idx_orders_status'],
            trace: [
                'table' => 'orders',
                'considered_access_paths' => [
                    ['access_type' => 'ref', 'index' => 'idx_orders_status', 'rows' => 250, 'cost' => 90.0, 'chosen' => false],
                    ['access_type' => 'scan', 'rows_to_scan' => 500, 'cost' => 51.75, 'chosen' => true],
                ],
            ],
        ));

        $this->assertArrayNotHasKey('optimizer_trace', $findings[0]->evidence);
        $this->assertSame('review', $findings[0]->suggestion['kind'] ?? null);
    }

    public function testSuggestsNothingWithoutAConditionOrAnUnusedIndex(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(rowsExaminedPerScan: 500));

        $this->assertNull($findings[0]->suggestion);
    }

    /**
     * @param list<string>              $possibleKeys
     * @param array<string, mixed>|null $trace        the optimizer trace entry for orders
     */
    private static function context(int $rowsExaminedPerScan, array $possibleKeys = [], array|null $trace = null): QueryContext
    {
        $table = [
            'table_name' => 'orders',
            'access_type' => 'ALL',
            'rows_examined_per_scan' => $rowsExaminedPerScan,
        ];
        if ($possibleKeys !== []) {
            $table['possible_keys'] = $possibleKeys;
        }

        return new QueryContext(
            sql: 'SELECT * FROM orders',
            explain: ['query_block' => ['select_id' => 1, 'table' => $table]],
            explainAnalyze: null,
            warnings: [],
            schema: ['orders' => ['indexes' => []]],
            optimizerTrace: $trace === null ? null : ['tables' => [['select' => 1, ...$trace]], 'transformations' => [], 'condition_processing' => []],
        );
    }

    public function testReportsAnUpdateThatWalksTheClusteredIndexWithACondition(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('33_update_full_scan.sql'));

        $this->assertCount(1, $findings);
        $this->assertNull($findings[0]->severity);
        $this->assertSame('posts', $findings[0]->evidence['table_name']);
        $this->assertSame('index', $findings[0]->evidence['access_type']);
        $this->assertSame('PRIMARY', $findings[0]->evidence['key']);
        $this->assertSame('CREATE INDEX idx_posts_title ON posts (title)', $findings[0]->suggestion['ddl'] ?? null);
    }

    public function testClusteredWalkOfAWriteBelowTheLowVolumeThresholdIsInfo(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::writeContext('update', rows: 50, condition: '(`test`.`posts`.`title` = \'abc\')'));

        $this->assertSame('Info', $findings[0]->severity);
    }

    public function testReportsADeleteThatWalksTheClusteredIndexWithACondition(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::writeContext('delete', rows: 5000, condition: '(`test`.`posts`.`title` = \'abc\')'));

        $this->assertCount(1, $findings);
        $this->assertSame('index', $findings[0]->evidence['access_type']);
    }

    public function testReviewsAnIndexTheClusteredIndexWalkLeftUnused(): void
    {
        $condition = '(year(`test`.`posts`.`created_at`) = 2024)';
        $unused = (new FullTableScanDetector())->detect(self::writeContext('update', rows: 5000, condition: $condition, possibleKeys: ['idx_posts_status_created']));
        $onlyPrimary = (new FullTableScanDetector())->detect(self::writeContext('update', rows: 5000, condition: $condition, possibleKeys: ['PRIMARY']));

        $this->assertSame('review', $unused[0]->suggestion['kind'] ?? null);
        $this->assertNull($onlyPrimary[0]->suggestion);
    }

    public function testAllAccessEvidenceOmitsAccessType(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('1_full_table_scan.sql'));

        $this->assertArrayNotHasKey('access_type', $findings[0]->evidence);
    }

    public function testDoesNotReportAnUpdateBoundedByThePrimaryKey(): void
    {
        $this->assertSame([], (new FullTableScanDetector())->detect(Fixture::load('34_update_primary_key_range.sql')));
    }

    public function testDoesNotReportAClusteredIndexWalkWithoutCondition(): void
    {
        $this->assertSame([], (new FullTableScanDetector())->detect(self::writeContext('update', rows: 5000, condition: null)));
    }

    public function testDoesNotReportAnOrderedClusteredIndexWalkWithLimitAndNoCondition(): void
    {
        $this->assertSame([], (new FullTableScanDetector())->detect(self::writeContext('update', rows: 5, condition: null)));
    }

    public function testDoesNotReportAWriteThatWalksAnotherIndex(): void
    {
        $this->assertSame([], (new FullTableScanDetector())->detect(self::writeContext('update', rows: 5000, condition: '(`test`.`posts`.`title` = \'abc\')', key: 'idx_posts_title')));
    }

    public function testDoesNotReportAnIndexScanOfASelect(): void
    {
        $context = new QueryContext(
            sql: 'SELECT id FROM posts ORDER BY id',
            explain: ['query_block' => ['select_id' => 1, 'table' => ['table_name' => 'posts', 'access_type' => 'index', 'key' => 'PRIMARY', 'rows_examined_per_scan' => 5000, 'attached_condition' => '(`test`.`posts`.`title` = \'abc\')']]],
            explainAnalyze: null,
            warnings: [],
            schema: [],
        );

        $this->assertSame([], (new FullTableScanDetector())->detect($context));
    }

    public function testMultiTableUpdateKeepsTheAllAccessFinding(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('20_multi_table_update.sql'));

        $this->assertCount(1, $findings);
        $this->assertSame('c', $findings[0]->evidence['table_name']);
        $this->assertArrayNotHasKey('access_type', $findings[0]->evidence);
    }

    public function testScanStoppedByLimitIsInfoWithTheMeasuredRows(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('35_limit_stops_scan.sql'));

        $this->assertCount(1, $findings);
        $this->assertSame('Info', $findings[0]->severity);
        $this->assertSame(10.0, $findings[0]->evidence['actual_rows']);
        $this->assertSame(1000, $findings[0]->evidence['rows_examined_per_scan']);
    }

    public function testScanUnderLimitReadingFewerRowsThanTheThresholdIsInfo(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext(self::limitOver('rows=99 loops=1')));

        $this->assertSame('Info', $findings[0]->severity);
        $this->assertSame(99.0, $findings[0]->evidence['actual_rows']);
    }

    public function testScanUnderLimitReadingTheThresholdRowsKeepsTheDefaultSeverity(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext(self::limitOver('rows=100 loops=1')));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testScanUnderLimitWithOffsetCountsTheSkippedRows(): void
    {
        $analyze = "-> Limit/Offset: 10/20 row(s)  (cost=102 rows=10) (actual time=0.0165..0.0177 rows=10 loops=1)\n    -> Table scan on orders  (cost=102 rows=1000) (actual time=0.0133..0.016 rows=30 loops=1)\n";
        $findings = (new FullTableScanDetector())->detect(self::scanContext($analyze));

        $this->assertSame('Info', $findings[0]->severity);
        $this->assertSame(30.0, $findings[0]->evidence['actual_rows']);
    }

    public function testScanNodeListingItsPartitionsIsTheScanOfTheTable(): void
    {
        $analyze = "-> Limit: 10 row(s)  (cost=91 rows=10) (actual time=0.0259..0.0271 rows=10 loops=1)\n    -> Table scan on orders over partitions (p0,p1,p2,p3)  (cost=91 rows=900) (actual time=0.0255..0.0263 rows=10 loops=1)\n";
        $findings = (new FullTableScanDetector())->detect(self::scanContext($analyze));

        $this->assertSame('Info', $findings[0]->severity);
        $this->assertSame(10.0, $findings[0]->evidence['actual_rows']);
    }

    public function testDeepOffsetKeepsTheDefaultSeverity(): void
    {
        $analyze = "-> Limit/Offset: 10/500 row(s)  (cost=102 rows=10) (actual time=0.169..0.17 rows=10 loops=1)\n    -> Table scan on orders  (cost=102 rows=1000) (actual time=0.0242..0.158 rows=510 loops=1)\n";
        $findings = (new FullTableScanDetector())->detect(self::scanContext($analyze));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testSortBeforeLimitKeepsTheDefaultSeverity(): void
    {
        $findings = (new FullTableScanDetector())->detect(Fixture::load('36_sort_before_limit.sql'));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testScanUnderAJoinKeepsTheDefaultSeverity(): void
    {
        $analyze = <<<'ANALYZE'
        -> Limit: 10 row(s)  (cost=1845 rows=10) (actual time=0.0542..0.0726 rows=10 loops=1)
            -> Nested loop inner join  (cost=1845 rows=4981) (actual time=0.0538..0.0717 rows=10 loops=1)
                -> Table scan on orders  (cost=102 rows=1000) (actual time=0.0391..0.0396 rows=3 loops=1)
                -> Index lookup on p using idx_posts_user_id (user_id=orders.id)  (cost=1.25 rows=4.98) (actual time=0.00867..0.0102 rows=3.33 loops=3)

        ANALYZE;
        $findings = (new FullTableScanDetector())->detect(self::scanContext($analyze));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testScanWithoutLimitKeepsTheDefaultSeverity(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext("-> Table scan on orders  (cost=102 rows=1000) (actual time=0.03..0.03 rows=50 loops=1)\n"));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testConditionOnTheTableKeepsTheDefaultSeverity(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext(self::limitOver('rows=10 loops=1'), condition: '(`orders`.`status` = \'x\')'));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testWithoutExplainAnalyzeTheSeverityIsUnchanged(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::context(rowsExaminedPerScan: 500));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testASecondScanOfTheSameNameKeepsTheDefaultSeverity(): void
    {
        $analyze = <<<'ANALYZE'
        -> Limit: 10 row(s)  (cost=102 rows=10) (actual time=0.054..0.0553 rows=10 loops=1)
            -> Table scan on orders  (cost=102 rows=1000) (actual time=0.0537..0.0545 rows=10 loops=1)
        -> Select #2 (subquery in projection; run only once)
            -> Aggregate: max(orders.`name`)  (cost=202 rows=1) (actual time=0.309..0.309 rows=1 loops=1)
                -> Table scan on orders  (cost=102 rows=1000) (actual time=0.0237..0.205 rows=1000 loops=1)

        ANALYZE;
        $findings = (new FullTableScanDetector())->detect(self::scanContext($analyze));

        $this->assertNull($findings[0]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[0]->evidence);
    }

    public function testATableOfASubqueryEvaluatedWhileOptimizingKeepsTheDefaultSeverity(): void
    {
        $table = ['table_name' => 'orders', 'access_type' => 'ALL', 'rows_examined_per_scan' => 1000];
        $context = new QueryContext(
            sql: 'SELECT * FROM orders WHERE (SELECT MAX(name) FROM orders) IS NOT NULL LIMIT 100',
            explain: ['query_block' => ['select_id' => 1, 'table' => $table, 'optimized_away_subqueries' => [['query_block' => ['select_id' => 2, 'table' => $table]]]]],
            explainAnalyze: self::limitOver('rows=10 loops=1'),
            warnings: [],
            schema: ['orders' => ['indexes' => []]],
        );

        $findings = (new FullTableScanDetector())->detect($context);

        $this->assertCount(2, $findings);
        $this->assertSame('Info', $findings[0]->severity);
        $this->assertSame(10.0, $findings[0]->evidence['actual_rows']);
        $this->assertNull($findings[1]->severity);
        $this->assertArrayNotHasKey('actual_rows', $findings[1]->evidence);
    }

    public function testANeverExecutedScanNodeKeepsTheDefaultSeverity(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext("-> Limit: 10 row(s)  (cost=102 rows=10) (never executed)\n    -> Table scan on orders  (cost=102 rows=1000) (never executed)\n"));

        $this->assertNull($findings[0]->severity);
    }

    public function testAScanNodeOfAnotherTableDoesNotMatch(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext("-> Limit: 10 row(s)  (cost=102 rows=10) (actual time=0.03..0.03 rows=10 loops=1)\n    -> Table scan on users  (cost=102 rows=1000) (actual time=0.03..0.03 rows=10 loops=1)\n"));

        $this->assertNull($findings[0]->severity);
    }

    public function testAScanNodeOfATableWhoseNameStartsTheSameDoesNotMatch(): void
    {
        $findings = (new FullTableScanDetector())->detect(self::scanContext("-> Limit: 10 row(s)  (cost=91 rows=10) (actual time=0.03..0.03 rows=10 loops=1)\n    -> Table scan on orders_2024 over partitions (p0,p1)  (cost=91 rows=900) (actual time=0.03..0.03 rows=10 loops=1)\n"));

        $this->assertNull($findings[0]->severity);
    }

    private static function limitOver(string $actual): string
    {
        return "-> Limit: 100 row(s)  (cost=102 rows=100) (actual time=0.03..0.03 {$actual})\n    -> Table scan on orders  (cost=102 rows=1000) (actual time=0.03..0.03 {$actual})\n";
    }

    private static function scanContext(string $explainAnalyze, string|null $condition = null): QueryContext
    {
        $table = ['table_name' => 'orders', 'access_type' => 'ALL', 'rows_examined_per_scan' => 1000];
        if ($condition !== null) {
            $table['attached_condition'] = $condition;
        }

        return new QueryContext(
            sql: 'SELECT * FROM orders',
            explain: ['query_block' => ['select_id' => 1, 'table' => $table]],
            explainAnalyze: $explainAnalyze,
            warnings: [],
            schema: ['orders' => ['indexes' => []]],
        );
    }

    /**
     * @param 'update'|'delete' $marker
     * @param list<string>|null $possibleKeys
     */
    private static function writeContext(string $marker, int $rows, string|null $condition, string $key = 'PRIMARY', array|null $possibleKeys = null): QueryContext
    {
        $table = [$marker => true, 'table_name' => 'posts', 'access_type' => 'index', 'key' => $key, 'rows_examined_per_scan' => $rows, 'filtered' => '100.00'];
        if ($possibleKeys !== null) {
            $table['possible_keys'] = $possibleKeys;
        }

        if ($condition !== null) {
            $table['attached_condition'] = $condition;
        }

        return new QueryContext(
            sql: 'UPDATE posts SET view_count = 0',
            explain: ['query_block' => ['select_id' => 1, 'table' => $table]],
            explainAnalyze: null,
            warnings: [],
            schema: [],
        );
    }

    public function testIgnoresATableFunction(): void
    {
        $findings = (new FullTableScanDetector())->detect(new QueryContext(
            sql: '',
            explain: [
                'query_block' => [
                    'select_id' => 1,
                    'nested_loop' => [
                        ['table' => ['table_name' => 'articles', 'access_type' => 'index', 'key' => 'PRIMARY', 'rows_examined_per_scan' => 45345]],
                        ['table' => ['table_name' => 'reducebody', 'access_type' => 'ALL', 'table_function' => 'json_table', 'rows_examined_per_scan' => 2, 'rows_produced_per_join' => 90690]],
                    ],
                ],
            ],
            explainAnalyze: null,
            warnings: [],
            schema: [],
        ));

        $this->assertSame([], $findings);
    }
}
