<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\Fixture;
use Koriym\SqlQuality\QueryContext;
use PHPUnit\Framework\TestCase;

final class FunctionInvalidatesIndexDetectorTest extends TestCase
{
    public function testReportsAFunctionOnAnIndexedColumnWithADateRangeRewrite(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(Fixture::load('3_function_on_indexed_column.sql'));

        $this->assertCount(1, $findings);
        $this->assertSame('posts', $findings[0]->evidence['table_name']);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
        $this->assertSame('cast', $findings[0]->evidence['function']);
        $this->assertSame(['idx_posts_status_created'], $findings[0]->evidence['indexes']);
        $this->assertNull($findings[0]->severity);
        $this->assertSame('rewrite', $findings[0]->suggestion['kind'] ?? null);
        $this->assertSame("created_at >= '2024-01-01' AND created_at < '2024-01-01' + INTERVAL 1 DAY", $findings[0]->suggestion['sql'] ?? null);
    }

    public function testIgnoresAFunctionOnAColumnOutsideEveryIndex(): void
    {
        $this->assertSame([], (new FunctionInvalidatesIndexDetector())->detect(self::condition("(cast(`test`.`posts`.`title` as char charset utf8mb4) = 'x')")));
    }

    public function testSuggestsNoSqlForAFunctionOtherThanDate(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::condition('(year(`test`.`posts`.`created_at`) = 2024)'));

        $this->assertCount(1, $findings);
        $this->assertSame('year', $findings[0]->evidence['function']);
        $this->assertArrayNotHasKey('sql', $findings[0]->suggestion ?? []);
    }

    public function testReportsATableAliasedWithADollarSign(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(new QueryContext(
            sql: 'SELECT * FROM posts p$1 WHERE YEAR(p$1.created_at) = 2024',
            explain: ['query_block' => ['select_id' => 1, 'table' => ['table_name' => 'p$1', 'access_type' => 'ALL', 'attached_condition' => '(year(`test`.`p$1`.`created_at`) = 2024)']]],
            explainAnalyze: null,
            warnings: [],
            schema: ['posts' => ['columns' => [], 'indexes' => [['INDEX_NAME' => 'idx_posts_created', 'COLUMN_NAME' => 'created_at', 'SEQ_IN_INDEX' => 1]]]],
        ));

        $this->assertCount(1, $findings);
        $this->assertSame('p$1', $findings[0]->evidence['table_name']);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
    }

    public function testNamesAnIndexWithANumericName(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(new QueryContext(
            sql: 'SELECT * FROM posts WHERE YEAR(created_at) = 2024',
            explain: ['query_block' => ['select_id' => 1, 'table' => ['table_name' => 'posts', 'access_type' => 'ALL', 'attached_condition' => '(year(`test`.`posts`.`created_at`) = 2024)']]],
            explainAnalyze: null,
            warnings: [],
            schema: ['posts' => ['columns' => [], 'indexes' => [['INDEX_NAME' => '2024', 'COLUMN_NAME' => 'created_at', 'SEQ_IN_INDEX' => 1]]]],
        ));

        $this->assertCount(1, $findings);
        $this->assertSame(['2024'], $findings[0]->evidence['indexes']);
    }

    public function testReportsAColumnUnderAnOr(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::condition("((cast(`test`.`posts`.`created_at` as date) = '2024-01-01') or (`test`.`posts`.`status` = 'draft'))"));

        $this->assertCount(1, $findings);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
    }

    public function testIgnoresAnInList(): void
    {
        $this->assertSame([], (new FunctionInvalidatesIndexDetector())->detect(Fixture::load('9_inefficient_in_query.sql')));
    }

    public function testDedupesRepeatedFunctionCallsOnTheSameColumn(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::condition("((cast(`test`.`posts`.`created_at` as date) = '2024-01-01') or (cast(`test`.`posts`.`created_at` as date) = '2024-01-02'))"));

        $this->assertCount(1, $findings);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
    }

    public function testIgnoresAColumnTheTableIsReadByEqualityThroughAnIndex(): void
    {
        $this->assertSame([], (new FunctionInvalidatesIndexDetector())->detect(Fixture::load('37_function_on_key_joined_by_equality.sql')));
        foreach (['ref', 'ref_or_null', 'eq_ref', 'const'] as $accessType) {
            $this->assertSame([], (new FunctionInvalidatesIndexDetector())->detect(self::plan($accessType, 'idx_posts_status_created', ['status'], '(year(`test`.`posts`.`status`) = 2024)')), $accessType);
        }
    }

    public function testReportsAFunctionOnAColumnTheRangeScanUses(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::plan('range', 'idx_posts_status_created', ['status', 'created_at'], "((`test`.`posts`.`created_at` > TIMESTAMP'2024-01-01 00:00:00') and (cast(`test`.`posts`.`created_at` as date) = '2024-02-01'))"));

        $this->assertCount(1, $findings);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
    }

    public function testReportsAFunctionOnTheColumnAfterTheOneUsedByEquality(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::plan('ref', 'idx_posts_status_created', ['status'], '(year(`test`.`posts`.`created_at`) = 2024)'));

        $this->assertCount(1, $findings);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
    }

    public function testReportsAFunctionOnAColumnWhenTheTableIsReadWithAnotherIndex(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::plan('ref', 'idx_posts_user_id', ['user_id'], '(year(`test`.`posts`.`created_at`) = 2024)'));

        $this->assertCount(1, $findings);
    }

    public function testIgnoresASpatialFunctionOnAColumnTheSpatialIndexSearches(): void
    {
        $this->assertSame([], (new FunctionInvalidatesIndexDetector())->detect(self::spatialPlan(['table_name' => 't', 'access_type' => 'range', 'key' => 'ordinary_g', 'used_key_parts' => ['g'], 'attached_condition' => 'st_equals(`sqlq_spatial`.`t`.`g`,<cache>(st_srid(point(1,1),0)))'])));
    }

    public function testReportsASpatialFunctionOnAColumnTheTableIsScannedFor(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::spatialPlan(['table_name' => 't', 'access_type' => 'ALL', 'attached_condition' => '(st_distance(`sqlq_spatial`.`t`.`g`,<cache>(st_srid(point(1,1),0))) < 5)']));

        $this->assertCount(1, $findings);
        $this->assertSame('g', $findings[0]->evidence['column']);
        $this->assertSame('st_distance', $findings[0]->evidence['function']);
    }

    public function testReportsAFunctionOnANonSpatialColumnTheRangeScanUses(): void
    {
        $findings = (new FunctionInvalidatesIndexDetector())->detect(self::spatialPlan(['table_name' => 't', 'access_type' => 'range', 'key' => 'idx_created', 'used_key_parts' => ['created_at'], 'attached_condition' => "((year(`sqlq_spatial`.`t`.`created_at`) = 2019) and (`sqlq_spatial`.`t`.`created_at` > TIMESTAMP'2019-07-01 00:00:00'))"]));

        $this->assertCount(1, $findings);
        $this->assertSame('created_at', $findings[0]->evidence['column']);
        $this->assertSame(['idx_created'], $findings[0]->evidence['indexes']);
    }

    /** @param list<string> $usedKeyParts */
    private static function plan(string $accessType, string $key, array $usedKeyParts, string $attachedCondition): QueryContext
    {
        return new QueryContext(
            sql: '',
            explain: ['query_block' => ['select_id' => 1, 'table' => ['table_name' => 'posts', 'access_type' => $accessType, 'key' => $key, 'used_key_parts' => $usedKeyParts, 'attached_condition' => $attachedCondition, 'rows_examined_per_scan' => 10, 'filtered' => 100.0]]],
            explainAnalyze: null,
            warnings: [],
            schema: ['posts' => ['columns' => [], 'indexes' => [['INDEX_NAME' => 'idx_posts_status_created', 'COLUMN_NAME' => 'status', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1, 'CARDINALITY' => 3], ['INDEX_NAME' => 'idx_posts_status_created', 'COLUMN_NAME' => 'created_at', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 2, 'CARDINALITY' => 4956]], 'status' => ['table_rows' => 4956]]],
        );
    }

    private static function condition(string $attachedCondition): QueryContext
    {
        return new QueryContext(
            sql: '',
            explain: ['query_block' => ['select_id' => 1, 'table' => ['table_name' => 'posts', 'access_type' => 'ALL', 'attached_condition' => $attachedCondition, 'rows_examined_per_scan' => 4956, 'filtered' => 100.0]]],
            explainAnalyze: null,
            warnings: [],
            schema: ['posts' => ['columns' => [], 'indexes' => [['INDEX_NAME' => 'idx_posts_status_created', 'COLUMN_NAME' => 'status', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1, 'CARDINALITY' => 3], ['INDEX_NAME' => 'idx_posts_status_created', 'COLUMN_NAME' => 'created_at', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 2, 'CARDINALITY' => 4956]], 'status' => ['table_rows' => 4956]]],
        );
    }

    /**
     * Trimmed from MySQL 8.0.46 to 26.10.0: t(id INT PRIMARY KEY, g POINT NOT NULL SRID 0, created_at DATETIME) with 5000 rows,
     * where CREATE INDEX ordinary_g ON t(g) makes a SPATIAL index.
     *
     * @param array<string, mixed> $table
     */
    private static function spatialPlan(array $table): QueryContext
    {
        return new QueryContext(
            sql: '',
            explain: ['query_block' => ['select_id' => 1, 'table' => $table + ['rows_examined_per_scan' => 1, 'filtered' => 100.0]]],
            explainAnalyze: null,
            warnings: [],
            schema: ['t' => ['columns' => [['COLUMN_NAME' => 'id', 'DATA_TYPE' => 'int', 'COLUMN_KEY' => 'PRI'], ['COLUMN_NAME' => 'g', 'DATA_TYPE' => 'point', 'COLUMN_KEY' => 'MUL'], ['COLUMN_NAME' => 'created_at', 'DATA_TYPE' => 'datetime', 'COLUMN_KEY' => 'MUL']], 'indexes' => [['INDEX_NAME' => 'PRIMARY', 'COLUMN_NAME' => 'id', 'NON_UNIQUE' => 0, 'SEQ_IN_INDEX' => 1], ['INDEX_NAME' => 'ordinary_g', 'COLUMN_NAME' => 'g', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1], ['INDEX_NAME' => 'idx_created', 'COLUMN_NAME' => 'created_at', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1]], 'status' => ['table_rows' => 5000]]],
        );
    }
}
