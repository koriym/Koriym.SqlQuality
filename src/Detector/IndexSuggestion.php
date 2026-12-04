<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\QueryContext;
use Koriym\SqlQuality\TableReferences;
use Koriym\SqlQuality\Types;

use function array_slice;
use function count;
use function implode;
use function in_array;
use function sprintf;

/**
 * Builds an index suggestion, or null when a matching index already covers the columns.
 * A TEXT or BLOB column needs a prefix length that depends on the data, so such a suggestion has no ddl.
 *
 * @psalm-import-type Suggestion from Types
 */
final class IndexSuggestion
{
    private const PREFIX_LENGTH_TYPES = [
        'tinytext',
        'text',
        'mediumtext',
        'longtext',
        'tinyblob',
        'blob',
        'mediumblob',
        'longblob',
    ];

    /**
     * @param list<string> $columns equality columns first, at most one range column last
     *
     * @return Suggestion|null null when an index already starts with these columns, in this order
     */
    public static function create(QueryContext $context, string $aliasOrTable, array $columns): array|null
    {
        if ($columns === [] || self::hasMatchingIndex($context, $aliasOrTable, $columns)) {
            return null;
        }

        // the table key is "reporting.posts" for a schema-qualified table: the DDL names it so, the index name does not
        $table = $context->aliases()[$aliasOrTable] ?? $aliasOrTable;
        $bareTable = TableReferences::split($table)[1];
        $columnList = implode(', ', $columns);

        $prefixed = [];
        foreach ($columns as $column) {
            $needsPrefix = in_array($context->columnType($aliasOrTable, $column), self::PREFIX_LENGTH_TYPES, true);
            $prefixed[] = $needsPrefix ? $column . '(N)' : $column;
        }

        $description = count($columns) === 1 ? 'Add an index on ' . $columnList : 'Add a composite index covering ' . $columnList;
        if ($prefixed !== $columns) {
            return [
                'kind' => 'index',
                'description' => sprintf('%s; a TEXT or BLOB column needs a prefix length N chosen from the data, as in try-index --index="%s(%s)"', $description, $bareTable, implode(', ', $prefixed)),
            ];
        }

        return [
            'kind' => 'index',
            'description' => $description,
            'ddl' => 'CREATE INDEX idx_' . $bareTable . '_' . implode('_', $columns) . ' ON ' . $table . ' (' . $columnList . ')',
        ];
    }

    /** @param list<string> $columns */
    private static function hasMatchingIndex(QueryContext $context, string $aliasOrTable, array $columns): bool
    {
        $count = count($columns);
        foreach ($context->indexColumns($aliasOrTable) as $indexColumns) {
            if (array_slice($indexColumns, 0, $count) === $columns) {
                return true;
            }
        }

        return false;
    }
}
