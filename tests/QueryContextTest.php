<?php

declare(strict_types=1);

namespace Koriym\SqlQuality;

use PHPUnit\Framework\TestCase;

use function array_column;
use function array_keys;
use function array_map;

final class QueryContextTest extends TestCase
{
    public function testTablesListsEveryTableAccessInPlanOrder(): void
    {
        $context = Fixture::load('4_no_index_on_join.sql');

        $this->assertSame(['p', 'c'], array_column($context->tables(), 'table_name'));
        $this->assertSame(['grouping_operation', 'nested_loop', 0, 'table'], $context->tableAccesses()[0]['path']);
    }

    public function testNestedLoopsListTablesOfEachLoopInMemberOrder(): void
    {
        $context = Fixture::load('4_no_index_on_join.sql');

        $this->assertSame([['p', 'c']], array_map(
            static fn (array $loop): array => array_column($loop, 'table_name'),
            $context->nestedLoops(),
        ));
    }

    public function testWarningsWithCodeFiltersByCode(): void
    {
        $this->assertCount(1, Fixture::load('20_multi_table_update.sql')->warningsWithCode(1003));
        $this->assertSame([], Fixture::load('20_multi_table_update.sql')->warningsWithCode(1265));
        $this->assertCount(2, Fixture::load('10_redundant_join.sql')->warningsWithCode(1276));
    }

    public function testSqlWithoutCommentsFollowsTheQuoteRules(): void
    {
        $sql = "SELECT '\\' AS s -- tail\n, 2";
        $explain = ['query_block' => ['select_id' => 1]];

        $default = new QueryContext($sql, $explain, null, [], []);
        $noBackslashEscapes = new QueryContext($sql, $explain, null, [], [], null, QuoteRules::fromSqlMode('NO_BACKSLASH_ESCAPES'));

        // under the default rules \' escapes, so the literal never closes and the -- is string content
        $this->assertSame($sql, $default->sqlWithoutComments());
        $this->assertSame("SELECT '\\' AS s  , 2", $noBackslashEscapes->sqlWithoutComments());
    }

    public function testIndexColumnsOrdersColumnsBySeqInIndex(): void
    {
        $context = Fixture::load('4_no_index_on_join.sql');

        $this->assertSame([
            'idx_posts_status_created' => ['status', 'created_at'],
            'idx_posts_user_id' => ['user_id'],
            'idx_posts_user_status' => ['user_id', 'status'],
            'PRIMARY' => ['id'],
        ], $context->indexColumns('posts'));
        $this->assertSame(['id'], $context->indexColumns('c')['PRIMARY']);
        $this->assertSame([], $context->indexColumns('unknown'));
    }

    public function testAliasesMapAliasAndBareTableName(): void
    {
        $this->assertSame(['p' => 'posts', 'c' => 'comments'], Fixture::load('4_no_index_on_join.sql')->aliases());
        $this->assertSame(['posts' => 'posts'], Fixture::load('1_full_table_scan.sql')->aliases());
        $this->assertSame(['p' => 'posts', 'c' => 'comments'], Fixture::load('20_multi_table_update.sql')->aliases());
    }

    public function testAliasesResolveEveryMemberOfACommaSeparatedFromList(): void
    {
        $context = new QueryContext('SELECT * FROM users u, posts p WHERE u.id = p.user_id', ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame(['u' => 'users', 'p' => 'posts'], $context->aliases());
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function dollarSignNameProvider(): iterable
    {
        yield 'a table starting with a modifier word' => ['UPDATE ignore$archive SET view_count = 0', ['ignore$archive' => 'ignore$archive']];
        yield 'a table with an alias' => ["SELECT * FROM posts\$2024 p WHERE p.title = 'abc'", ['p' => 'posts$2024']];
        yield 'a schema and a table' => ['SELECT * FROM app$db.posts$2024', ['posts$2024' => 'app$db.posts$2024']];
        yield 'an alias starting with a keyword' => ['SELECT * FROM posts order$1 JOIN users u$1 ON u$1.id = order$1.user_id', ['order$1' => 'posts', 'u$1' => 'users']];
        yield 'a keyword after a table' => ['SELECT * FROM posts$2024 WHERE id = 1', ['posts$2024' => 'posts$2024']];
        yield 'a column ending with a keyword' => ['SELECT total$from t FROM posts', ['posts' => 'posts']];
    }

    /**
     * @param array<string, string> $aliases
     *
     * @dataProvider dollarSignNameProvider
     */
    public function testANameContainingADollarSignIsReadInFull(string $sql, array $aliases): void
    {
        $context = new QueryContext($sql, ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame($aliases, $context->aliases());
    }

    public function testASchemaNamedAsAnUpdateModifierIsReadAfterFromAndJoin(): void
    {
        $context = new QueryContext('SELECT * FROM ignore.posts p JOIN low_priority.users u ON u.id = p.user_id', ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame(['p' => 'ignore.posts', 'u' => 'low_priority.users'], $context->aliases());
    }

    public function testAnAliasMayStartWithAKeywordFollowedByADollarSign(): void
    {
        $bare = new QueryContext('SELECT * FROM posts on$1 WHERE on$1.id = 1', ['query_block' => []], null, [], []);
        $withAs = new QueryContext('SELECT * FROM posts AS set$1 WHERE set$1.id = 1', ['query_block' => []], null, [], []);

        $this->assertSame(['on$1' => 'posts'], $bare->aliases());
        $this->assertSame(['set$1' => 'posts'], $withAs->aliases());
    }

    public function testAliasesExcludeDerivedTables(): void
    {
        $aliases = Fixture::load('22_excessive_derived_tables.sql')->aliases();

        $this->assertSame(['orders' => 'orders', 'users' => 'users', 'posts' => 'posts'], $aliases);
        $this->assertArrayNotHasKey('o', $aliases);
        $this->assertArrayNotHasKey('u', $aliases);
        $this->assertArrayNotHasKey('p', $aliases);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function updateModifierProvider(): iterable
    {
        yield 'IGNORE' => ["UPDATE IGNORE posts SET view_count = 0 WHERE title = 'abc'", ['posts' => 'posts']];
        yield 'LOW_PRIORITY' => ["UPDATE LOW_PRIORITY posts SET view_count = 0 WHERE title = 'abc'", ['posts' => 'posts']];
        yield 'both' => ["UPDATE LOW_PRIORITY IGNORE posts SET view_count = 0 WHERE title = 'abc'", ['posts' => 'posts']];
        yield 'with an alias and a join' => ['UPDATE IGNORE posts p JOIN users u ON u.id = p.user_id SET p.view_count = 0', ['p' => 'posts', 'u' => 'users']];
        yield 'before a derived table' => ['UPDATE IGNORE (SELECT id FROM users) t JOIN posts p ON p.user_id = t.id SET p.view_count = 0', ['users' => 'users', 'p' => 'posts']];
        yield 'a table whose name starts with a modifier' => ['UPDATE ignored_users SET view_count = 0', ['ignored_users' => 'ignored_users']];
        yield 'a schema named as a modifier' => ['UPDATE ignore.posts SET view_count = 0', ['posts' => 'ignore.posts']];
        yield 'a modifier before a schema named as one' => ['UPDATE IGNORE low_priority.posts p SET p.view_count = 0', ['p' => 'low_priority.posts']];
    }

    /**
     * @param array<string, string> $aliases
     *
     * @dataProvider updateModifierProvider
     */
    public function testAliasesSkipTheModifiersOfUpdate(string $sql, array $aliases): void
    {
        $context = new QueryContext($sql, ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame($aliases, $context->aliases());
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function lockingAndStraightJoinProvider(): iterable
    {
        yield 'FOR UPDATE OF' => ["SELECT * FROM posts p WHERE p.content = 'x' FOR UPDATE OF p", ['p' => 'posts']];
        yield 'FOR UPDATE OF a list SKIP LOCKED' => ['SELECT * FROM posts p JOIN users u ON u.id = p.user_id FOR UPDATE OF p, u SKIP LOCKED', ['p' => 'posts', 'u' => 'users']];
        yield 'FOR UPDATE NOWAIT' => ['SELECT * FROM posts p FOR UPDATE NOWAIT', ['p' => 'posts']];
        yield 'FOR SHARE OF' => ['SELECT * FROM posts p FOR SHARE OF p', ['p' => 'posts']];
        yield 'lower case' => ['select * from posts p for update of p skip locked', ['p' => 'posts']];
        yield 'FOR and UPDATE across lines, tabs and spaces' => ["SELECT * FROM posts p FOR\n\t  UPDATE\n  OF p", ['p' => 'posts']];
        yield 'FOR UPDATE in a subquery before an outer join' => ['SELECT * FROM (SELECT * FROM posts WHERE id = 1 FOR UPDATE) t JOIN users u ON u.id = t.user_id', ['posts' => 'posts', 'u' => 'users']];
        yield 'ON DUPLICATE KEY UPDATE' => ['INSERT INTO t (a) VALUES (1) ON DUPLICATE KEY UPDATE a = a + 1', []];
        yield 'INSERT SELECT ON DUPLICATE KEY UPDATE' => ['INSERT INTO t SELECT * FROM s ON DUPLICATE KEY UPDATE a = s.a', ['s' => 's']];
        yield 'names ending in for or key' => ['SELECT * FROM for_x f JOIN key_x k ON k.id = f.id JOIN waitfor w ON w.id = f.id', ['f' => 'for_x', 'k' => 'key_x', 'w' => 'waitfor']];
        yield 'an alias named key before a join' => ['SELECT * FROM posts key JOIN users u ON u.id = key.user_id', ['key' => 'posts', 'u' => 'users']];
        yield 'plain UPDATE' => ['UPDATE posts p SET p.view_count = 0', ['p' => 'posts']];
        yield 'multi-table UPDATE' => ['UPDATE posts p, users u SET p.view_count = 0 WHERE u.id = p.user_id', ['p' => 'posts', 'u' => 'users']];
        yield 'STRAIGHT_JOIN after a table' => ['SELECT * FROM users u STRAIGHT_JOIN posts p ON p.user_id = u.id', ['u' => 'users', 'p' => 'posts']];
        yield 'STRAIGHT_JOIN on separate lines' => ["SELECT * FROM users u\nSTRAIGHT_JOIN\nposts p ON p.user_id = u.id", ['u' => 'users', 'p' => 'posts']];
        yield 'STRAIGHT_JOIN in lower case' => ['select * from users u straight_join posts p on p.user_id = u.id', ['u' => 'users', 'p' => 'posts']];
        yield 'STRAIGHT_JOIN inside a parenthesised join' => ['SELECT * FROM (users u STRAIGHT_JOIN posts p ON p.user_id = u.id)', ['p' => 'posts']];
        yield 'a table named straight_join_log' => ['SELECT * FROM straight_join_log l JOIN users u ON u.id = l.id', ['l' => 'straight_join_log', 'u' => 'users']];
        yield 'STRAIGHT_JOIN as a SELECT modifier' => ['SELECT STRAIGHT_JOIN p.id FROM posts p WHERE p.id = 1', ['p' => 'posts']];
        yield 'STRAIGHT_JOIN before DISTINCT' => ['SELECT STRAIGHT_JOIN DISTINCT p.id FROM posts p', ['p' => 'posts']];
        yield 'STRAIGHT_JOIN after DISTINCT' => ['SELECT DISTINCT STRAIGHT_JOIN SQL_NO_CACHE p.id FROM posts p', ['p' => 'posts']];
        yield 'STRAIGHT_JOIN after every other modifier' => ['SELECT ALL HIGH_PRIORITY STRAIGHT_JOIN SQL_SMALL_RESULT SQL_BIG_RESULT SQL_BUFFER_RESULT SQL_NO_CACHE SQL_CALC_FOUND_ROWS p.id FROM posts p', ['p' => 'posts']];
        yield 'STRAIGHT_JOIN modifier in a subquery' => ['SELECT * FROM users u WHERE u.id IN (SELECT STRAIGHT_JOIN a.user_id FROM posts a)', ['u' => 'users', 'a' => 'posts']];
        yield 'STRAIGHT_JOIN modifier and a STRAIGHT_JOIN' => ['SELECT STRAIGHT_JOIN u.id FROM users u STRAIGHT_JOIN posts p ON p.user_id = u.id', ['u' => 'users', 'p' => 'posts']];
        yield 'STRAIGHT_JOIN modifier with no table after the select list' => ['SELECT STRAIGHT_JOIN 1', []];
    }

    /**
     * @param array<string, string> $aliases
     *
     * @dataProvider lockingAndStraightJoinProvider
     */
    public function testAliasesReadLockingClausesAndStraightJoin(string $sql, array $aliases): void
    {
        $context = new QueryContext($sql, ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame($aliases, $context->aliases());
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function keywordNamedVariableProvider(): iterable
    {
        yield 'user variable before AND' => ['SELECT o.id FROM orders o WHERE o.created_at >= @from AND o.created_at < @to', ['o' => 'orders']];
        yield 'user variable before ORDER BY' => ['SELECT o.id FROM orders o WHERE o.created_at >= @from ORDER BY o.id', ['o' => 'orders']];
        yield 'user variable in the select list' => ['SELECT @from AS since, o.id FROM orders o', ['o' => 'orders']];
        yield 'user variable named join' => ['SELECT o.id FROM orders o WHERE o.user_id = @join AND o.id > 1', ['o' => 'orders']];
        yield 'user variable named update' => ['SELECT o.id FROM orders o WHERE o.user_id = @update OR o.id = 1', ['o' => 'orders']];
        yield 'user variable named straight_join' => ['SELECT o.id FROM orders o WHERE o.user_id = @straight_join AND o.id > 1', ['o' => 'orders']];
        yield 'placeholder before AND' => ['SELECT o.id FROM orders o WHERE o.created_at >= :from AND o.created_at < :to', ['o' => 'orders']];
        yield 'placeholder in the select list' => ['SELECT :from AS since, o.id FROM orders o', ['o' => 'orders']];
        yield 'placeholder named update' => ['SELECT o.id FROM orders o WHERE o.user_id = :update OR o.id = 1', ['o' => 'orders']];
    }

    /**
     * @param array<string, string> $aliases
     *
     * @dataProvider keywordNamedVariableProvider
     */
    public function testAVariableNamedLikeAKeywordNamesNoTable(string $sql, array $aliases): void
    {
        $context = new QueryContext($sql, ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame($aliases, $context->aliases());
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function keywordNamedColumnProvider(): iterable
    {
        yield 'from before FROM' => ['SELECT m.to, m.from FROM messages m WHERE m.status = 3', ['m' => 'messages']];
        yield 'update before FROM' => ['SELECT m.update FROM messages m', ['m' => 'messages']];
        yield 'join before FROM' => ['SELECT m.join FROM messages m', ['m' => 'messages']];
        yield 'straight_join before FROM' => ['SELECT m.straight_join FROM messages m', ['m' => 'messages']];
        yield 'from before JOIN' => ['SELECT m.id FROM messages m JOIN users u ON u.id = m.from JOIN posts p ON p.user_id = u.id', ['m' => 'messages', 'u' => 'users', 'p' => 'posts']];
        yield 'from before an alias' => ['SELECT m.from AS sender FROM messages m', ['m' => 'messages']];
        yield 'from before IN' => ['SELECT m.id FROM messages m WHERE m.from IN (SELECT u.id FROM users u)', ['m' => 'messages', 'u' => 'users']];
        yield 'update before DESC' => ['SELECT m.id FROM messages m ORDER BY m.update DESC', ['m' => 'messages']];
        yield 'an alias ending in a digit' => ['SELECT m1.from FROM messages m1', ['m1' => 'messages']];
        yield 'a quoted alias' => ['SELECT `m`.from FROM messages `m`', ['m' => 'messages']];
        yield 'a space before the period' => ['SELECT m .from FROM messages m', ['m' => 'messages']];
        yield 'lower case' => ['select m.from from messages m', ['m' => 'messages']];
        yield 'FROM after a number ending in a period' => ['SELECT 1.FROM messages m', ['m' => 'messages']];
    }

    /**
     * @param array<string, string> $aliases
     *
     * @dataProvider keywordNamedColumnProvider
     */
    public function testAColumnNamedAsAKeywordIsNotAKeyword(string $sql, array $aliases): void
    {
        $context = new QueryContext($sql, ['query_block' => [], 'analyze_result' => []], null, [], []);

        $this->assertSame($aliases, $context->aliases());
    }

    public function testSchemaForResolvesAliasOrTableName(): void
    {
        $context = Fixture::load('4_no_index_on_join.sql');

        $this->assertSame($context->schema['posts'], $context->schemaFor('p'));
        $this->assertSame($context->schema['comments'], $context->schemaFor('comments'));
        $this->assertNull($context->schemaFor('unknown'));
    }

    public function testColumnTypeIsLowercaseDataType(): void
    {
        $context = Fixture::load('4_no_index_on_join.sql');

        $this->assertSame('varchar', $context->columnType('p', 'status'));
        $this->assertSame('int', $context->columnType('posts', 'user_id'));
        $this->assertNull($context->columnType('p', 'missing'));
        $this->assertNull($context->columnType('unknown', 'id'));
    }

    public function testPrimaryKeyColumns(): void
    {
        $context = Fixture::load('4_no_index_on_join.sql');

        $this->assertSame(['id'], $context->primaryKeyColumns('c'));
        $this->assertSame([], $context->primaryKeyColumns('unknown'));
    }

    public function testToArrayRoundTripsThroughFromArray(): void
    {
        $context = Fixture::load('20_multi_table_update.sql');
        $data = $context->toArray();

        $this->assertSame(['sql', 'explain', 'explain_analyze', 'warnings', 'schema', 'optimizer_trace'], array_keys($data));
        $this->assertNull($data['explain_analyze']);
        $this->assertEquals($context, QueryContext::fromArray($data));
    }

    public function testFromArrayAcceptsFixturesRecordedWithoutOptimizerTrace(): void
    {
        $data = Fixture::load('1_full_table_scan.sql')->toArray();
        unset($data['optimizer_trace']);

        $context = QueryContext::fromArray($data);
        $this->assertNull($context->optimizerTrace);
        $this->assertNull($context->optimizerTraceFor('posts'));
    }

    public function testOptimizerTraceForFindsTheTableOfTheFinalPlanInItsQueryBlock(): void
    {
        $context = new QueryContext(
            sql: 'SELECT * FROM posts p WHERE p.user_id IN (SELECT user_id FROM posts p WHERE status = "x")',
            explain: ['query_block' => ['select_id' => 1]],
            explainAnalyze: null,
            warnings: [],
            schema: [],
            optimizerTrace: [
                'tables' => [
                    ['table' => 'p', 'select' => 1, 'range_analysis' => ['table_scan' => ['rows' => 10, 'cost' => 1.0]]],
                    ['table' => 'p', 'select' => 2, 'range_analysis' => ['table_scan' => ['rows' => 3, 'cost' => 0.5]]],
                ],
                'transformations' => [],
                'condition_processing' => [],
            ],
        );

        $this->assertSame(['rows' => 10, 'cost' => 1.0], $context->optimizerTraceFor('p')['range_analysis']['table_scan'] ?? null, 'without a block the first entry wins');
        $this->assertSame(['rows' => 3, 'cost' => 0.5], $context->optimizerTraceFor('p', 2)['range_analysis']['table_scan'] ?? null);
        $this->assertNull($context->optimizerTraceFor('p', 3));
        $this->assertNull($context->optimizerTraceFor('comments'));
    }

    public function testAnUnaliasedQualifiedTableMapsFromItsBareName(): void
    {
        $context = new QueryContext('SELECT * FROM reporting.posts, reporting.users AS ru', ['query_block' => []], null, [], []);

        // EXPLAIN reports an unaliased table by its bare name
        $this->assertSame(['posts' => 'reporting.posts', 'ru' => 'reporting.users'], $context->aliases());
    }

    public function testAnUnqualifiedTableKeepsItsNameOverAQualifiedOneOfTheSameName(): void
    {
        $before = new QueryContext('SELECT * FROM posts WHERE id IN (SELECT id FROM other.posts)', ['query_block' => []], null, [], []);
        $after = new QueryContext('SELECT * FROM other.posts WHERE id IN (SELECT id FROM posts)', ['query_block' => []], null, [], []);

        $this->assertSame(['posts' => 'posts'], $before->aliases());
        $this->assertSame(['posts' => 'posts'], $after->aliases());
    }

    public function testAColumnAfterTheFromOfAFunctionIsNotATable(): void
    {
        $context = new QueryContext("SELECT DISTINCT * FROM posts WHERE EXTRACT(YEAR FROM posts.created_at) = 2024 AND TRIM(' ' FROM posts.title) <> '' AND id IN (SELECT id FROM other.posts)", ['query_block' => []], null, [], []);

        $this->assertSame(['posts' => 'posts'], $context->aliases());
        $this->assertSame(['posts', 'other.posts'], SchemaReader::tableNames($context->sql));
    }
}
