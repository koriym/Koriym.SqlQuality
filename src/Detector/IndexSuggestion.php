<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\IndexDefinition;
use Koriym\SqlQuality\QueryContext;
use Koriym\SqlQuality\TableReferences;
use Koriym\SqlQuality\Types;

use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function sprintf;
use function substr;

/**
 * Builds an index suggestion, or null when a matching index already covers the columns.
 * It has no ddl for a TEXT or BLOB column, which needs a prefix length, nor for a column the schema read for the table does not list.
 * It is a review for a JSON or spatial column.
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

    private const JSON_TYPE = 'json';

    public const SPATIAL_TYPES = [
        'geometry',
        'point',
        'linestring',
        'polygon',
        'multipoint',
        'multilinestring',
        'multipolygon',
        'geomcollection',
    ];

    /**
     * @param list<string> $columns equality columns first, at most one range column last
     *
     * @return Suggestion|null null when an index already starts with these columns, in this order
     */
    public static function create(QueryContext $context, string $aliasOrTable, array $columns): array|null
    {
        $columns = array_values(array_unique($columns));
        if ($columns === [] || self::hasMatchingIndex($context, $aliasOrTable, $columns)) {
            return null;
        }

        // the table key is "reporting.posts" for a schema-qualified table: the DDL names it so, the index name does not
        $table = $context->aliases()[$aliasOrTable] ?? $aliasOrTable;
        $bareTable = TableReferences::split($table)[1];
        $columnList = implode(', ', $columns);

        // no schema is read for a table the statement does not name, such as the table behind a view
        $schemaRead = $context->schemaFor($aliasOrTable) !== null;
        $json = $spatial = $prefixed = $missing = [];
        foreach ($columns as $column) {
            $type = $context->columnType($aliasOrTable, $column);
            if ($type === null && $schemaRead) {
                $missing[] = $column;
            }

            if ($type === self::JSON_TYPE) {
                $json[] = $column;
            }

            if (in_array($type, self::SPATIAL_TYPES, true)) {
                $spatial[] = $column;
            }

            $prefixed[] = in_array($type, self::PREFIX_LENGTH_TYPES, true) ? $column . '(N)' : $column;
        }

        $noPlainIndex = [];
        if ($json !== []) {
            $noPlainIndex[] = sprintf('MySQL indexes a JSON column (%s) only through a generated column or a functional key part on a JSON path, and uses such an index for a condition on that expression', implode(', ', $json));
        }

        if ($spatial !== []) {
            $noPlainIndex[] = sprintf('MySQL indexes a spatial column (%s) only with a SPATIAL index, which it uses for spatial functions such as MBRContains() and ST_Equals(), not for = or IN', implode(', ', $spatial));
        }

        if ($noPlainIndex !== []) {
            return ['kind' => 'review', 'description' => implode('; ', $noPlainIndex)];
        }

        $description = count($columns) === 1 ? 'Add an index on ' . $columnList : 'Add a composite index covering ' . $columnList;
        if ($missing !== []) {
            return [
                'kind' => 'index',
                'description' => sprintf('%s; no ddl is given because %s not found in the schema read for %s, so the table this plan row reads is not confirmed', $description, implode(', ', $missing) . (count($missing) === 1 ? ' was' : ' were'), $table),
            ];
        }

        if ($prefixed !== $columns) {
            return [
                'kind' => 'index',
                'description' => sprintf('%s; a TEXT or BLOB column needs a prefix length N chosen from the data, as in try-index --index="%s(%s)"', $description, $table, implode(', ', $prefixed)),
            ];
        }

        return [
            'kind' => 'index',
            'description' => $description,
            'ddl' => 'CREATE INDEX ' . substr('idx_' . $bareTable . '_' . implode('_', $columns), 0, IndexDefinition::MAX_NAME_LENGTH) . ' ON ' . $table . ' (' . $columnList . ')',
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
