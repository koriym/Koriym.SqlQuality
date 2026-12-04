<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\QueryContext;
use PHPUnit\Framework\TestCase;

final class IndexSuggestionTest extends TestCase
{
    public function testCreatesACompositeIndexDdlWhenNoIndexCoversTheColumns(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'created_at']);

        $this->assertNotNull($suggestion);
        $this->assertSame('index', $suggestion['kind']);
        $this->assertSame('CREATE INDEX idx_posts_status_created_at ON posts (status, created_at)', $suggestion['ddl']);
    }

    public function testNamesAPlainIndexForOneColumn(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['view_count']);

        $this->assertNotNull($suggestion);
        $this->assertSame('Add an index on view_count', $suggestion['description']);
        $this->assertSame('CREATE INDEX idx_posts_view_count ON posts (view_count)', $suggestion['ddl']);
    }

    public function testNamesACompositeIndexForSeveralColumns(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'created_at']);

        $this->assertNotNull($suggestion);
        $this->assertSame('Add a composite index covering status, created_at', $suggestion['description']);
    }

    public function testOmitsTheDdlForATextColumn(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['content']);

        $this->assertNotNull($suggestion);
        $this->assertSame('index', $suggestion['kind']);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('posts(content(N))', $suggestion['description']);
    }

    public function testOmitsTheDdlWhenATextColumnIsAmongOthers(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'content']);

        $this->assertNotNull($suggestion);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('posts(status, content(N))', $suggestion['description']);
    }

    public function testReturnsNullWhenAnIndexAlreadyStartsWithTheseColumns(): void
    {
        $this->assertNull(IndexSuggestion::create(self::context(), 'p', ['user_id']));
    }

    public function testReturnsNullForEmptyColumns(): void
    {
        $this->assertNull(IndexSuggestion::create(self::context(), 'p', []));
    }

    private static function context(): QueryContext
    {
        return new QueryContext(
            sql: 'SELECT * FROM posts p',
            explain: ['query_block' => [], 'analyze_result' => []],
            explainAnalyze: null,
            warnings: [],
            schema: [
                'posts' => [
                    'columns' => [
                        ['COLUMN_NAME' => 'status', 'DATA_TYPE' => 'varchar', 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'view_count', 'DATA_TYPE' => 'int', 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'content', 'DATA_TYPE' => 'TEXT', 'COLUMN_KEY' => ''],
                    ],
                    'indexes' => [
                        ['INDEX_NAME' => 'PRIMARY', 'SEQ_IN_INDEX' => 1, 'COLUMN_NAME' => 'id'],
                        ['INDEX_NAME' => 'idx_posts_user_id', 'SEQ_IN_INDEX' => 1, 'COLUMN_NAME' => 'user_id'],
                    ],
                ],
            ],
        );
    }
}
