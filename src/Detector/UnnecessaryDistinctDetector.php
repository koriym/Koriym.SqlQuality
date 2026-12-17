<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\QueryContext;
use Koriym\SqlQuality\SqlSafetyClassifier;
use Koriym\SqlQuality\Types;
use Override;

use function array_diff;
use function array_key_first;
use function count;
use function is_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_split;
use function str_contains;
use function trim;

/** @psalm-import-type ExplainNode from Types */
final class UnnecessaryDistinctDetector implements DetectorInterface
{
    private const SELECT_DISTINCT = '/^SELECT\s+DISTINCT\s+(?<list>.+?)\s+FROM\b/is';
    private const KEYWORD_END = '(?![\w$])';

    /** After a period or an @ the word is a column or a user variable (o.select, @select) */
    private const SELECT_KEYWORD = '/(?<![\w$.@])SELECT' . self::KEYWORD_END . '/i';

    /** No boundary before GROUP: it follows a number directly in 1.GROUP BY and .5GROUP BY */
    private const GROUP_BY_KEYWORD = '/GROUP\s+BY' . self::KEYWORD_END . '/i';

    /**
     * Outside the string literals: no multibyte character, and each quoted name is one word without a quote in it
     *
     * Any other name is split or cut short where the statement is read here (`from orders`, `a``b`, orders顧).
     */
    private const EVERY_NAME_IS_ONE_ASCII_WORD = '/^' . self::NOT_QUOTED . '(?:' . self::QUOTED_WORD . self::NOT_QUOTED . ')*+$/';
    private const NOT_QUOTED = '[^`"\x80-\xff]*+';
    private const QUOTED_WORD = '([`"])[\w$]++\1(?![`"])';

    /** The server skips the body of a comment written for a later version; the statement read here always has it */
    private const VERSIONED_COMMENT = '/*!';

    /** An unquoted word that starts with a digit can be a number: 1.id is the number 1 with the alias id, _utf8mb4 0x41 a string */
    private const NOT_A_NUMBER = '(?!\d)';

    /** Unquoted and first in a select item, these are a value or a modifier of what follows (SELECT DISTINCT null, binary id) */
    private const NOT_A_COLUMN = '(?!(?:NULL|TRUE|FALSE|CURRENT_DATE|CURRENT_TIME|CURRENT_TIMESTAMP|CURRENT_USER|LOCALTIME|LOCALTIMESTAMP|UTC_DATE|UTC_TIME|UTC_TIMESTAMP'
        . '|BINARY|NOT|DISTINCT|DISTINCTROW|HIGH_PRIORITY|STRAIGHT_JOIN|SQL_BIG_RESULT|SQL_BUFFER_RESULT|SQL_CALC_FOUND_ROWS|SQL_NO_CACHE|SQL_SMALL_RESULT)' . self::KEYWORD_END . ')';
    private const SELECT_ITEM = '/^' . self::NOT_A_NUMBER . self::NOT_A_COLUMN . '(?:`?[\w$]+`?\.)?(?:`?(?<column>[\w$]+)`?|(?<star>\*))(?:\s+(?:AS\s+)?' . self::NOT_A_NUMBER . '`?[\w$]+`?)?$/i';

    #[Override]
    public function detect(QueryContext $context): array
    {
        $sql = trim($context->sqlWithoutComments());
        if (preg_match(self::SELECT_DISTINCT, $sql, $match) !== 1 || ! $this->hasDuplicatesRemoval($context->explain['query_block'])) {
            return [];
        }

        $aliases = $context->aliases();
        $alias = (string) array_key_first($aliases);
        if (count($aliases) !== 1 || ! $this->isReadAsWritten($sql, $context) || ! $this->selectsRowsOf($alias, $context)) {
            return [];
        }

        $primaryKey = $context->primaryKeyColumns($alias);
        $selectList = preg_split('/\s*,\s*/', trim($match['list'])) ?: [];
        if ($primaryKey === [] || ! $this->selectsAll($selectList, $primaryKey, $this->visibleColumns($alias, $context))) {
            return [];
        }

        return [
            new Finding(
                evidence: ['table_name' => $alias, 'primary_key' => $primaryKey, 'select_list' => $selectList],
                suggestion: [
                    'kind' => 'rewrite',
                    'description' => 'Every row is already unique by its primary key; DISTINCT only adds a duplicate-removal pass.',
                    'sql' => (string) preg_replace('/^SELECT\s+DISTINCT\b/i', 'SELECT', $sql, 1),
                ],
            ),
        ];
    }

    /** Whether the words of $sql are the names and keywords the server read */
    private function isReadAsWritten(string $sql, QueryContext $context): bool
    {
        $withoutStrings = SqlSafetyClassifier::blankStringLiterals($sql, $context->quoteRules);

        return preg_match(self::EVERY_NAME_IS_ONE_ASCII_WORD, $withoutStrings) === 1
            && ! str_contains($context->sql, self::VERSIONED_COMMENT);
    }

    /** A join partner and a GROUP BY modifier (WITH ROLLUP) repeat rows and a second SELECT can rename a column, so the primary key then says nothing about the selected rows */
    private function selectsRowsOf(string $alias, QueryContext $context): bool
    {
        $tables = $context->tables();
        $structure = $context->sqlStructure();

        return count($tables) === 1
            && $tables[0]['table_name'] === $alias
            && preg_match_all(self::SELECT_KEYWORD, $structure) === 1
            && preg_match(self::GROUP_BY_KEYWORD, $structure) !== 1;
    }

    /** @param ExplainNode $node */
    private function hasDuplicatesRemoval(array $node): bool
    {
        foreach ($node as $key => $child) {
            if ($key === 'duplicates_removal' || (is_array($child) && $this->hasDuplicatesRemoval($child))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the columns a star stands for: an INVISIBLE column is not one of them */
    private function visibleColumns(string $alias, QueryContext $context): array
    {
        $columns = [];
        foreach ($context->schemaFor($alias)['columns'] ?? [] as $column) {
            if (! str_contains($column['EXTRA'], 'INVISIBLE')) {
                $columns[] = $column['COLUMN_NAME'];
            }
        }

        return $columns;
    }

    /**
     * @param list<string> $selectList
     * @param list<string> $primaryKey
     * @param list<string> $starColumns
     *
     * @return bool true as soon as a star holds the primary key, whatever follows it; before that, false
     *              also when an item is not a plain column or star, such as a function call
     */
    private function selectsAll(array $selectList, array $primaryKey, array $starColumns): bool
    {
        $columns = [];
        foreach ($selectList as $item) {
            if (preg_match(self::SELECT_ITEM, $item, $match) !== 1) {
                return false;
            }

            if (($match['star'] ?? '') !== '*') {
                $columns[] = $match['column'];
                continue;
            }

            if (array_diff($primaryKey, $starColumns) === []) {
                return true;
            }

            $columns = [...$columns, ...$starColumns];
        }

        return array_diff($primaryKey, $columns) === [];
    }
}
