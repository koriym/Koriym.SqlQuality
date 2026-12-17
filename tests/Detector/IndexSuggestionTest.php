<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\IndexDefinition;
use Koriym\SqlQuality\QueryContext;
use PHPUnit\Framework\TestCase;

use function preg_match;
use function str_repeat;
use function strlen;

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

    /** @dataProvider prefixLengthTypes */
    public function testOmitsTheDdlForATextOrBlobColumn(string $type): void
    {
        $suggestion = IndexSuggestion::create(self::context(contentType: $type), 'p', ['content']);

        $this->assertNotNull($suggestion);
        $this->assertSame('index', $suggestion['kind']);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('posts(content(N))', $suggestion['description']);
    }

    /** @return iterable<string, array{string}> */
    public static function prefixLengthTypes(): iterable
    {
        foreach (['tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob'] as $type) {
            yield $type => [$type];
        }
    }

    public function testNamesTheQualifiedTableInTheShortFormForATextColumn(): void
    {
        $suggestion = IndexSuggestion::create(self::context(table: 'reporting.posts'), 'p', ['content']);

        $this->assertNotNull($suggestion);
        $this->assertStringContainsString('try-index --index="reporting.posts(content(N))"', $suggestion['description']);
    }

    public function testOmitsTheDdlWhenATextColumnIsAmongOthers(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'content']);

        $this->assertNotNull($suggestion);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('posts(status, content(N))', $suggestion['description']);
    }

    public function testIsAReviewWithoutDdlForAJsonColumn(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['meta']);

        $this->assertNotNull($suggestion);
        $this->assertSame('review', $suggestion['kind']);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('a JSON column (meta)', $suggestion['description']);
    }

    public function testIsAReviewWithoutDdlWhenAJsonColumnIsAmongOthers(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'meta']);

        $this->assertNotNull($suggestion);
        $this->assertSame('review', $suggestion['kind']);
        $this->assertArrayNotHasKey('ddl', $suggestion);
    }

    /** @dataProvider spatialTypes */
    public function testIsAReviewWithoutDdlForASpatialColumn(string $spatialType): void
    {
        $suggestion = IndexSuggestion::create(self::context($spatialType), 'p', ['shape']);

        $this->assertNotNull($suggestion);
        $this->assertSame('review', $suggestion['kind']);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('a spatial column (shape)', $suggestion['description']);
    }

    /** @return iterable<string, array{string}> */
    public static function spatialTypes(): iterable
    {
        $types = ['geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geomcollection'];
        foreach ($types as $type) {
            yield $type => [$type];
        }
    }

    public function testNamesTheJsonAndTheSpatialColumnWhenBothAreAmongTheColumns(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['content', 'meta', 'shape']);

        $this->assertNotNull($suggestion);
        $this->assertSame('review', $suggestion['kind']);
        $this->assertStringContainsString('a JSON column (meta)', $suggestion['description']);
        $this->assertStringContainsString('a spatial column (shape)', $suggestion['description']);
    }

    public function testOmitsTheDdlWhenAColumnIsNotInTheSchemaOfTheTable(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'missing_column']);

        $this->assertNotNull($suggestion);
        $this->assertSame('index', $suggestion['kind']);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertSame('Add a composite index covering status, missing_column; no ddl is given because missing_column was not found in the schema read for posts, so the table this plan row reads is not confirmed', $suggestion['description']);
    }

    public function testOmitsTheDdlWhenTheStatementNamesATableThatDoesNotExist(): void
    {
        $context = new QueryContext('SELECT * FROM recent r', ['query_block' => [], 'analyze_result' => []], null, [], ['recent' => ['columns' => [], 'indexes' => []]]);
        $suggestion = IndexSuggestion::create($context, 'r', ['status']);

        $this->assertNotNull($suggestion);
        $this->assertArrayNotHasKey('ddl', $suggestion);
        $this->assertStringContainsString('status was not found in the schema read for recent', $suggestion['description']);
    }

    public function testKeepsTheDdlForATableTheStatementDoesNotName(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'behind_a_view', ['status']);

        $this->assertNotNull($suggestion);
        $this->assertSame('CREATE INDEX idx_behind_a_view_status ON behind_a_view (status)', $suggestion['ddl'] ?? null);
    }

    public function testAJsonColumnIsAReviewEvenWhenAnotherColumnIsMissing(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['meta', 'missing_column']);

        $this->assertNotNull($suggestion);
        $this->assertSame('review', $suggestion['kind']);
    }

    public function testKeepsTheIndexNameWithinTheMysqlLimit(): void
    {
        $table = str_repeat('t', 40);
        $suggestion = IndexSuggestion::create(self::context(table: $table), 'p', ['status', 'created_at', 'view_count']);

        $this->assertNotNull($suggestion);
        $this->assertArrayHasKey('ddl', $suggestion);
        $this->assertSame(1, preg_match('/^CREATE INDEX (\S+) ON /', $suggestion['ddl'], $matches));
        $this->assertSame(IndexDefinition::MAX_NAME_LENGTH, strlen($matches[1]));
        $this->assertStringEndsWith(' ON ' . $table . ' (status, created_at, view_count)', $suggestion['ddl']);
        $this->assertSame($matches[1], IndexDefinition::parse($suggestion['ddl'])->name);
    }

    public function testACutIndexNameDiffersByColumnList(): void
    {
        $table = str_repeat('t', 60);
        $byStatus = IndexSuggestion::create(self::context(table: $table), 'p', ['status']);
        $byViewCount = IndexSuggestion::create(self::context(table: $table), 'p', ['view_count']);

        $this->assertNotNull($byStatus);
        $this->assertNotNull($byViewCount);
        $names = [IndexDefinition::parse($byStatus['ddl'] ?? '')->name, IndexDefinition::parse($byViewCount['ddl'] ?? '')->name];
        $this->assertNotSame($names[0], $names[1]);
        $this->assertSame([IndexDefinition::MAX_NAME_LENGTH, IndexDefinition::MAX_NAME_LENGTH], [strlen($names[0]), strlen($names[1])]);
    }

    public function testReturnsNullWhenAnIndexAlreadyStartsWithTheseColumns(): void
    {
        $this->assertNull(IndexSuggestion::create(self::context(), 'p', ['user_id']));
    }

    public function testNamesAColumnOnceWhenItIsRepeated(): void
    {
        $suggestion = IndexSuggestion::create(self::context(), 'p', ['status', 'created_at', 'status']);

        $this->assertNotNull($suggestion);
        $this->assertSame('Add a composite index covering status, created_at', $suggestion['description']);
        $this->assertSame('CREATE INDEX idx_posts_status_created_at ON posts (status, created_at)', $suggestion['ddl']);
    }

    public function testReturnsNullWhenAnIndexCoversTheColumnsOnceRepeatsAreDropped(): void
    {
        $this->assertNull(IndexSuggestion::create(self::context(), 'p', ['user_id', 'user_id']));
    }

    public function testReturnsNullForEmptyColumns(): void
    {
        $this->assertNull(IndexSuggestion::create(self::context(), 'p', []));
    }

    private static function context(string $shapeType = 'point', string $table = 'posts', string $contentType = 'TEXT'): QueryContext
    {
        return new QueryContext(
            sql: 'SELECT * FROM ' . $table . ' p',
            explain: ['query_block' => [], 'analyze_result' => []],
            explainAnalyze: null,
            warnings: [],
            schema: [
                $table => [
                    'columns' => [
                        ['COLUMN_NAME' => 'status', 'DATA_TYPE' => 'varchar', 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'created_at', 'DATA_TYPE' => 'datetime', 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'view_count', 'DATA_TYPE' => 'int', 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'content', 'DATA_TYPE' => $contentType, 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'meta', 'DATA_TYPE' => 'json', 'COLUMN_KEY' => ''],
                        ['COLUMN_NAME' => 'shape', 'DATA_TYPE' => $shapeType, 'COLUMN_KEY' => ''],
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
