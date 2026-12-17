<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\Fixture;
use Koriym\SqlQuality\QueryContext;
use Koriym\SqlQuality\QuoteRules;
use PHPUnit\Framework\TestCase;

final class UnnecessaryDistinctDetectorTest extends TestCase
{
    private const ORDERS = ['orders' => ['columns' => [['COLUMN_NAME' => 'id', 'COLUMN_KEY' => 'PRI', 'EXTRA' => ''], ['COLUMN_NAME' => 'user_id', 'COLUMN_KEY' => 'MUL', 'EXTRA' => '']]]];
    private const ORDERS_WITH_AN_INVISIBLE_KEY = ['orders' => ['columns' => [['COLUMN_NAME' => 'id', 'COLUMN_KEY' => 'PRI', 'EXTRA' => 'auto_increment INVISIBLE'], ['COLUMN_NAME' => 'user_id', 'COLUMN_KEY' => 'MUL', 'EXTRA' => '']]]];

    public function testReportsDistinctOverThePrimaryKey(): void
    {
        $findings = (new UnnecessaryDistinctDetector())->detect(Fixture::load('19_unnecessary_distinct.sql'));

        $this->assertCount(1, $findings);
        $this->assertSame('orders', $findings[0]->evidence['table_name']);
        $this->assertSame(['id'], $findings[0]->evidence['primary_key']);
        $this->assertSame(['id', 'created_at'], $findings[0]->evidence['select_list']);
        $this->assertNull($findings[0]->severity);
    }

    public function testSuggestsTheStatementWithoutDistinct(): void
    {
        $findings = (new UnnecessaryDistinctDetector())->detect(Fixture::load('19_unnecessary_distinct.sql'));

        $this->assertSame('rewrite', $findings[0]->suggestion['kind'] ?? null);
        $this->assertSame("SELECT id, created_at\nFROM orders\nWHERE user_id = 1\nORDER BY created_at;", $findings[0]->suggestion['sql'] ?? null);
    }

    public function testIgnoresDistinctWithoutThePrimaryKey(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(Fixture::load('18_select_distinct.sql')));
    }

    public function testIgnoresAJoin(): void
    {
        $explain = ['query_block' => ['select_id' => 1, 'duplicates_removal' => ['nested_loop' => [['table' => ['table_name' => 'o', 'access_type' => 'ALL']], ['table' => ['table_name' => 'u', 'access_type' => 'eq_ref']]]]]];

        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT o.id, u.name FROM orders o JOIN users u ON u.id = o.user_id', $explain)));
    }

    public function testIgnoresAStatementNamingTwoTables(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT o.id FROM orders o JOIN users u ON u.id = o.user_id', self::distinctScan('o'))));
    }

    public function testIgnoresAJoinWithARelationThatIsNotATable(): void
    {
        $explain = ['query_block' => ['select_id' => 1, 'duplicates_removal' => ['nested_loop' => [['table' => ['table_name' => 'o', 'access_type' => 'index']], ['table' => ['table_name' => 'd', 'access_type' => 'ALL']]]]]];

        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT o.id FROM orders o STRAIGHT_JOIN (VALUES ROW(1), ROW(1)) d', $explain)));
    }

    public function testIgnoresADerivedTableMergedIntoThePlan(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT id FROM (SELECT user_id AS id FROM orders) x', self::distinctScan())));
    }

    public function testIgnoresAPlanTableThatIsNotTheNamedTable(): void
    {
        $schema = ['JSON_TABLE' => ['columns' => [['COLUMN_NAME' => 'id', 'COLUMN_KEY' => 'PRI', 'EXTRA' => '']]]];
        $sql = "SELECT DISTINCT id FROM JSON_TABLE('[1, 1]', '$[*]' COLUMNS (id INT PATH '$')) j";

        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan('j'), $schema)));
    }

    /** @dataProvider quotedNameProvider */
    public function testIgnoresAQuotedNameThatIsNotOneWord(string $sql): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan())));
    }

    /** @return array<string, array{string}> */
    public static function quotedNameProvider(): array
    {
        return [
            'alias holding a comma' => ['SELECT DISTINCT user_id AS `x, id` FROM orders'],
            'column holding a space' => ['SELECT DISTINCT `id x` FROM orders'],
            'column holding a period' => ['SELECT DISTINCT `x.id` FROM orders'],
            'column holding FROM' => ['SELECT DISTINCT `id FROM` FROM orders'],
            'column read as a table reference' => ['SELECT DISTINCT id FROM duplicates orders WHERE `from orders` = 1'],
            'table holding a backtick' => ['SELECT DISTINCT id FROM `orders``x` orders'],
            'column holding double quotes' => ['SELECT DISTINCT id FROM duplicates orders WHERE `a" from orders "b` = 1'],
        ];
    }

    public function testIgnoresADoubleQuotedNameThatIsNotOneWordUnderAnsiQuotes(): void
    {
        $context = self::context('SELECT DISTINCT id FROM duplicates orders WHERE "from orders" = 1', self::distinctScan(), self::ORDERS, new QuoteRules(ansiQuotes: true));

        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect($context));
    }

    public function testReadsADoubleQuotedWordUnderAnsiQuotes(): void
    {
        $context = self::context('SELECT DISTINCT o.id FROM orders o WHERE "select" = 1', self::distinctScan('o'), self::ORDERS, new QuoteRules(ansiQuotes: true));

        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect($context));
    }

    /** @dataProvider multibyteNameProvider */
    public function testDoesNotJudgeAMultibyteName(string $sql): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan())));
    }

    /** @return array<string, array{string}> */
    public static function multibyteNameProvider(): array
    {
        return [
            'table' => ['SELECT DISTINCT id FROM orders顧 orders'],
            'quoted table' => ['SELECT DISTINCT id FROM `orders顧` AS `orders`'],
            'column' => ['SELECT DISTINCT id FROM orders WHERE selecté = 1'],
            'quoted column' => ['SELECT DISTINCT id FROM orders WHERE `名前` = 1'],
        ];
    }

    /** @dataProvider stringLiteralProvider */
    public function testAStringLiteralIsNotAName(string $sql): void
    {
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan())));
    }

    /** @return array<string, array{string}> */
    public static function stringLiteralProvider(): array
    {
        return [
            'backtick' => ["SELECT DISTINCT id FROM orders WHERE note <> 'a`b'"],
            'backtick in a double-quoted string' => ['SELECT DISTINCT id FROM orders WHERE note <> "a`b"'],
            'multibyte' => ["SELECT DISTINCT id FROM orders WHERE note = '顧客'"],
            'words in a double-quoted string' => ['SELECT DISTINCT id FROM orders WHERE note = "x y"'],
        ];
    }

    public function testIgnoresAVersionedComment(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT id FROM orders /*!999999 WHERE id < 3 */', self::distinctScan())));
    }

    public function testReadsANumericTableName(): void
    {
        $schema = ['2024' => ['columns' => [['COLUMN_NAME' => 'id', 'COLUMN_KEY' => 'PRI', 'EXTRA' => '']]]];
        $findings = (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT id FROM `2024`', self::distinctScan('2024'), $schema));

        $this->assertCount(1, $findings);
        $this->assertSame('2024', $findings[0]->evidence['table_name']);
    }

    /** @dataProvider groupByProvider */
    public function testIgnoresGroupBy(string $sql): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan())));
    }

    /** @return array<string, array{string}> */
    public static function groupByProvider(): array
    {
        return [
            'WITH ROLLUP' => ['SELECT DISTINCT id FROM orders GROUP BY id, user_id WITH ROLLUP'],
            'ROLLUP ()' => ['SELECT DISTINCT id FROM orders GROUP BY ROLLUP (id, user_id)'],
            'CUBE ()' => ["SELECT DISTINCT id FROM orders GROUP\nBY CUBE (id, user_id)"],
            'lowercase' => ['select distinct id from orders group by id, user_id with rollup'],
            'after a number ending in a period' => ['SELECT DISTINCT id FROM orders WHERE id > 1.GROUP BY id, user_id WITH ROLLUP'],
            'after a number starting with a period' => ['SELECT DISTINCT id FROM orders WHERE id > .5GROUP BY id, user_id WITH ROLLUP'],
        ];
    }

    public function testIgnoresANumberWithAColumnAlias(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT 1.id FROM orders', self::distinctScan())));
    }

    /** @dataProvider valueProvider */
    public function testDoesNotJudgeAValueNamedLikeThePrimaryKey(string $sql, string $primaryKey): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan(), self::keyedBy($primaryKey))));
    }

    /** @return array<string, array{string, string}> */
    public static function valueProvider(): array
    {
        return [
            'number' => ['SELECT DISTINCT 1 FROM orders', '1'],
            'number with an alias' => ['SELECT DISTINCT 1 AS x FROM orders', '1'],
            'hexadecimal number' => ['SELECT DISTINCT 0x10 FROM orders', '0x10'],
            'NULL' => ['SELECT DISTINCT null FROM orders', 'null'],
            'CURRENT_DATE' => ['SELECT DISTINCT current_date FROM orders', 'current_date'],
            'BINARY operator' => ['SELECT DISTINCT binary user_id FROM orders', 'binary'],
            'SELECT modifier' => ['SELECT DISTINCT sql_no_cache user_id FROM orders', 'sql_no_cache'],
            'character set introducer' => ['SELECT DISTINCT _utf8mb4 0x41 FROM orders', '_utf8mb4'],
        ];
    }

    /** @dataProvider columnProvider */
    public function testReadsAQuotedOrQualifiedNameAsAColumn(string $sql, string $primaryKey): void
    {
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan(), self::keyedBy($primaryKey))));
    }

    /** @return array<string, array{string, string}> */
    public static function columnProvider(): array
    {
        return [
            'quoted number' => ['SELECT DISTINCT `1` FROM orders', '1'],
            'number after a period' => ['SELECT DISTINCT orders.1 FROM orders', '1'],
            'quoted keyword' => ['SELECT DISTINCT `null` FROM orders', 'null'],
            'keyword after a period' => ['SELECT DISTINCT orders.null FROM orders', 'null'],
            'name starting with a keyword' => ['SELECT DISTINCT null_count FROM orders', 'null_count'],
        ];
    }

    /** @dataProvider keywordAsNameProvider */
    public function testAKeywordUsedAsANameIsNotAKeyword(string $sql): void
    {
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context($sql, self::distinctScan('o'))));
    }

    /** @return array<string, array{string}> */
    public static function keywordAsNameProvider(): array
    {
        return [
            'column after a period' => ['SELECT DISTINCT o.id, o.select FROM orders o'],
            'user variable' => ['SELECT DISTINCT o.id FROM orders o WHERE o.user_id = @select'],
            'part of a name' => ['SELECT DISTINCT o.id FROM orders o WHERE select_count = 1'],
            'string literal' => ["SELECT DISTINCT o.id FROM orders o WHERE o.note = 'select'"],
            'quoted column' => ['SELECT DISTINCT o.id FROM orders o WHERE `select` = 1'],
            'column named rollup' => ['SELECT DISTINCT o.id FROM orders o WHERE rollup = 1'],
            'group by in a string literal' => ["SELECT DISTINCT o.id FROM orders o WHERE o.note = 'group by'"],
        ];
    }

    public function testDoesNotJudgeAFunctionInTheSelectList(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT id, DATE(created_at) FROM orders', self::distinctScan())));
    }

    public function testIgnoresAPlanWithoutDuplicateRemoval(): void
    {
        $explain = ['query_block' => ['select_id' => 1, 'table' => ['table_name' => 'orders', 'access_type' => 'index']]];

        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT id FROM orders', $explain)));
    }

    public function testTreatsStarAsSelectingThePrimaryKey(): void
    {
        $findings = (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT * FROM orders WHERE user_id = 1', self::distinctScan()));

        $this->assertCount(1, $findings);
        $this->assertSame('SELECT * FROM orders WHERE user_id = 1', $findings[0]->suggestion['sql'] ?? null);
    }

    public function testReadsAStarThroughTheAlias(): void
    {
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT o.* FROM orders o', self::distinctScan('o'))));
    }

    public function testAStarWithThePrimaryKeyDecidesWhateverFollows(): void
    {
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT *, DATE(created_at) FROM orders', self::distinctScan())));
    }

    public function testAStarLeavesOutAnInvisiblePrimaryKey(): void
    {
        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT * FROM orders WHERE id > 0', self::distinctScan(), self::ORDERS_WITH_AN_INVISIBLE_KEY)));
    }

    public function testReadsAnInvisiblePrimaryKeySelectedByName(): void
    {
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT *, id FROM orders', self::distinctScan(), self::ORDERS_WITH_AN_INVISIBLE_KEY)));
    }

    public function testAddsANamedColumnToTheColumnsOfAStar(): void
    {
        $schema = ['orders' => ['columns' => [['COLUMN_NAME' => 'a', 'COLUMN_KEY' => 'PRI', 'EXTRA' => ''], ['COLUMN_NAME' => 'b', 'COLUMN_KEY' => 'PRI', 'EXTRA' => 'INVISIBLE']]]];

        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT *, b FROM orders', self::distinctScan(), $schema)));
        $this->assertCount(1, (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT o.b, o.* FROM orders o', self::distinctScan('o'), $schema)));
    }

    public function testReadsSelectItemsContainingADollarSign(): void
    {
        $findings = (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT o$1.id AS id$1 FROM orders o$1', self::distinctScan('o$1')));

        $this->assertCount(1, $findings);
        $this->assertSame('o$1', $findings[0]->evidence['table_name']);
    }

    public function testRequiresEveryColumnOfACompositeKey(): void
    {
        $schema = ['post_tags' => ['columns' => [['COLUMN_NAME' => 'post_id', 'COLUMN_KEY' => 'PRI', 'EXTRA' => ''], ['COLUMN_NAME' => 'tag_id', 'COLUMN_KEY' => 'PRI', 'EXTRA' => '']]]];

        $this->assertSame([], (new UnnecessaryDistinctDetector())->detect(self::context('SELECT DISTINCT post_id FROM post_tags', self::distinctScan('post_tags'), $schema)));
    }

    public function testSeesThroughALeadingBlockComment(): void
    {
        $findings = (new UnnecessaryDistinctDetector())->detect(self::context('/* report */ SELECT DISTINCT id FROM orders', self::distinctScan()));

        $this->assertCount(1, $findings);
    }

    public function testKeepsADashMarkerInsideAStringLiteral(): void
    {
        $findings = (new UnnecessaryDistinctDetector())->detect(self::context("SELECT DISTINCT id FROM orders WHERE note = '--admin'", self::distinctScan()));

        $this->assertCount(1, $findings);
        $this->assertSame("SELECT id FROM orders WHERE note = '--admin'", $findings[0]->suggestion['sql'] ?? null);
    }

    /** @return array<string, mixed> */
    private static function distinctScan(string $table = 'orders'): array
    {
        return ['query_block' => ['select_id' => 1, 'duplicates_removal' => ['using_filesort' => false, 'table' => ['table_name' => $table, 'access_type' => 'ALL']]]];
    }

    /** @return array<string, mixed> */
    private static function keyedBy(string $primaryKey): array
    {
        return ['orders' => ['columns' => [['COLUMN_NAME' => $primaryKey, 'COLUMN_KEY' => 'PRI', 'EXTRA' => ''], ['COLUMN_NAME' => 'user_id', 'COLUMN_KEY' => '', 'EXTRA' => '']]]];
    }

    /**
     * @param array<string, mixed> $explain
     * @param array<string, mixed> $schema
     */
    private static function context(string $sql, array $explain, array $schema = self::ORDERS, QuoteRules $quoteRules = new QuoteRules()): QueryContext
    {
        return new QueryContext(sql: $sql, explain: $explain, explainAnalyze: null, warnings: [], schema: $schema, quoteRules: $quoteRules);
    }
}
