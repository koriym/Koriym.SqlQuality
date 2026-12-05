<?php

declare(strict_types=1);

namespace Koriym\SqlQuality;

use PHPUnit\Framework\TestCase;

final class SqlSafetyClassifierTest extends TestCase
{
    private SqlSafetyClassifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new SqlSafetyClassifier();
    }

    public function testSelectIsExplainableAndExecutable(): void
    {
        $result = $this->classifier->classify('SELECT * FROM users WHERE id = :id');

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertTrue($result['is_read_only_select']);
    }

    public function testSelectWithTrailingSemicolonIsExecutable(): void
    {
        $result = $this->classifier->classify('SELECT * FROM users WHERE id = :id;');

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertTrue($result['is_read_only_select']);
    }

    public function testSelectWithStackedWriteStatementIsUnsafe(): void
    {
        $result = $this->classifier->classify('SELECT 1; UPDATE users SET status = "banned"');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testStackedWriteInsideVersionedCommentIsUnsafe(): void
    {
        $result = $this->classifier->classify('SELECT 1; /*!40101 UPDATE users SET status = "banned" */');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testLeadingVersionedCommentIsClassifiedByItsBody(): void
    {
        $result = $this->classifier->classify('/*!40101 SET @probe = 1 */ SELECT 1');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
    }

    public function testOptimizerHintCommentIsStillInert(): void
    {
        $result = $this->classifier->classify('SELECT /*+ NO_MERGE(d) */ d.id FROM (SELECT id FROM users) AS d');

        $this->assertTrue($result['is_read_only_select']);
    }

    public function testBackslashInsideBacktickIdentifierDoesNotHideStackedWrite(): void
    {
        $result = $this->classifier->classify('SELECT 1 AS `a\`; UPDATE users SET status = "banned" -- `');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testBackslashEscapedQuoteWithoutASemicolonIsStillReadOnly(): void
    {
        $result = $this->classifier->classify("SELECT 'it\\'s' AS s");

        $this->assertTrue($result['is_read_only_select']);
    }

    public function testSemicolonAfterABackslashEscapedQuoteIsRejectedWhenTheModeIsUnknown(): void
    {
        $result = (new SqlSafetyClassifier())->classify("SELECT 'it\\'s; fine' AS s");

        $this->assertSame('unsafe', $result['kind']);
    }

    public function testSemicolonAfterABackslashEscapedQuoteIsOneStatementUnderTheDefaultRules(): void
    {
        $result = (new SqlSafetyClassifier(new QuoteRules()))->classify("SELECT 'it\\'s; fine' AS s");

        $this->assertTrue($result['is_read_only_select']);
    }

    public function testSemicolonAfterABackslashIsAStackedStatementUnderNoBackslashEscapes(): void
    {
        $result = (new SqlSafetyClassifier(QuoteRules::fromSqlMode('STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES')))->classify("SELECT 'x\\'; UPDATE users SET status = 'banned' -- '");

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
    }

    public function testBackslashBeforeQuoteCannotHideAStackedWriteWhenTheModeIsUnknown(): void
    {
        $result = (new SqlSafetyClassifier())->classify("SELECT 'x\\'; UPDATE users SET status = 'banned' -- '");

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
    }

    public function testBackslashInsideADoubleQuotedIdentifierCannotHideAStackedWriteUnderAnsiQuotes(): void
    {
        $result = (new SqlSafetyClassifier(QuoteRules::fromSqlMode('ANSI_QUOTES')))->classify('SELECT 1 AS "x\\"; UPDATE users SET status = \'banned\' -- "');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
    }

    public function testBackslashInsideADoubleQuotedStringStillEscapesUnderTheDefaultRules(): void
    {
        $result = (new SqlSafetyClassifier(new QuoteRules()))->classify('SELECT "it\\"s; fine" AS s');

        $this->assertTrue($result['is_read_only_select']);
    }

    public function testTheAnsiQuotesBypassIsRejectedWhenTheModeIsUnknown(): void
    {
        $result = (new SqlSafetyClassifier())->classify('SELECT 1 AS "x\\"; UPDATE users SET status = \'banned\' -- "');

        $this->assertSame('unsafe', $result['kind']);
    }

    public function testAnUnsafeConstructHiddenByOneReadingIsStillUnsafeWhenTheModeIsUnknown(): void
    {
        // under the default rules the -- starts a comment and FOR UPDATE disappears;
        // under NO_BACKSLASH_ESCAPES the first literal ends at \' and FOR UPDATE is live
        $sql = "SELECT 'x\\'' , 1 -- ' FOR UPDATE";

        $this->assertTrue((new SqlSafetyClassifier(new QuoteRules()))->classify($sql)['is_read_only_select']);
        $this->assertFalse((new SqlSafetyClassifier(QuoteRules::fromSqlMode('NO_BACKSLASH_ESCAPES')))->classify($sql)['is_read_only_select']);
        $this->assertFalse((new SqlSafetyClassifier())->classify($sql)['is_read_only_select']);
    }

    public function testSelectWithQuotedLineCommentMarkerAndStackedWriteIsUnsafe(): void
    {
        $result = $this->classifier->classify("SELECT '--'; UPDATE users SET status = 'banned'");

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testDoubleDashWithoutWhitespaceDoesNotHideStackedWrite(): void
    {
        $result = $this->classifier->classify('SELECT 1--1; UPDATE users SET status = "banned"');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testSemicolonInsideStringLiteralDoesNotMakeSelectUnsafe(): void
    {
        $result = $this->classifier->classify("SELECT ';' AS semicolon;");

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertTrue($result['is_read_only_select']);
    }

    public function testSemicolonInsideTrailingCommentDoesNotMakeSelectUnsafe(): void
    {
        $result = $this->classifier->classify("SELECT 1; -- UPDATE users SET status = 'banned'\n");

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertTrue($result['is_read_only_select']);
    }

    public function testWithSelectIsExplainableAndExecutable(): void
    {
        $result = $this->classifier->classify('WITH active_users AS (SELECT * FROM users) SELECT * FROM active_users');

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertTrue($result['is_read_only_select']);
    }

    public function testDmlIsExplainableButNotExecutable(): void
    {
        $result = $this->classifier->classify('UPDATE posts p JOIN comments c ON p.id = c.post_id SET p.view_count = p.view_count + 1');

        $this->assertSame('write', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testUnsafeSelectIsExplainableButNotExecutable(): void
    {
        $result = $this->classifier->classify('SELECT * FROM users WHERE id = 1 FOR UPDATE');

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);

        $forShareResult = $this->classifier->classify('SELECT * FROM users WHERE id = 1 FOR SHARE');

        $this->assertSame('select', $forShareResult['kind']);
        $this->assertTrue($forShareResult['is_explainable']);
        $this->assertFalse($forShareResult['is_read_only_select']);
    }

    public function testDdlIsNotExplainableOrExecutable(): void
    {
        $result = $this->classifier->classify('CREATE TABLE users (id INT PRIMARY KEY)');

        $this->assertSame('ddl', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testSelectWritingToOutfileIsExplainableButNotExecutable(): void
    {
        $result = $this->classifier->classify("SELECT * FROM users INTO OUTFILE '/tmp/users.txt'");

        $this->assertSame('select', $result['kind']);
        $this->assertTrue($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testSelectWithLockingOrBlockingConstructIsExplainableButNotExecutable(): void
    {
        $unsafeSelects = [
            "SELECT GET_LOCK('report', 10)",
            'SELECT SLEEP(5)',
            'SELECT * FROM users WHERE id = 1 LOCK IN SHARE MODE',
        ];

        foreach ($unsafeSelects as $sql) {
            $result = $this->classifier->classify($sql);

            $this->assertSame('select', $result['kind'], $sql);
            $this->assertTrue($result['is_explainable'], $sql);
            $this->assertFalse($result['is_read_only_select'], $sql);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function notExplainableReasonProvider(): iterable
    {
        yield 'stacked statements' => ['SELECT 1; SELECT 2', 'stacked SQL statements are not allowed'];
        yield 'DDL' => ['CREATE TABLE t (id INT)', 'DDL statement is not explainable'];
        yield 'an unsafe statement' => ['SET @a = 1', 'unsafe statement is not explainable'];
        yield 'any other statement' => ['SHOW TABLES', 'statement is not explainable'];
    }

    /** @dataProvider notExplainableReasonProvider */
    public function testANotExplainableStatementCarriesItsReason(string $sql, string $reason): void
    {
        $result = $this->classifier->classify($sql);

        $this->assertFalse($result['is_explainable']);
        $this->assertSame($reason, $result['reason']);
    }

    public function testCallStatementIsUnsafeAndNotExplainable(): void
    {
        $result = $this->classifier->classify('CALL recalc_totals()');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }

    public function testSetStatementIsUnsafeAndNotExplainable(): void
    {
        $result = $this->classifier->classify('SET @counter = 0');

        $this->assertSame('unsafe', $result['kind']);
        $this->assertFalse($result['is_explainable']);
        $this->assertFalse($result['is_read_only_select']);
    }
}
