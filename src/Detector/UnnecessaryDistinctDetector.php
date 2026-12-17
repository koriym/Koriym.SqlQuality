<?php

declare(strict_types=1);

namespace Koriym\SqlQuality\Detector;

use Koriym\SqlQuality\QueryContext;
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
use function trim;

/** @psalm-import-type ExplainNode from Types */
final class UnnecessaryDistinctDetector implements DetectorInterface
{
    private const SELECT_DISTINCT = '/^SELECT\s+DISTINCT\s+(?<list>.+?)\s+FROM\b/is';
    private const NAME_CHARACTER = '\w$\x80-\xff';

    /** After a period or an @ the word is a column or a user variable (o.select, @select) */
    private const KEYWORD_START = '(?<![' . self::NAME_CHARACTER . '.@])';
    private const KEYWORD_END = '(?![' . self::NAME_CHARACTER . '])';
    private const SELECT_KEYWORD = '/' . self::KEYWORD_START . 'SELECT' . self::KEYWORD_END . '/i';
    private const ROLLUP_KEYWORD = '/' . self::KEYWORD_START . 'ROLLUP' . self::KEYWORD_END . '/i';

    /** MySQL reads 1.id as the number 1 with the alias id */
    private const NUMBER_WITH_ALIAS = '(?!\d+\.)';
    private const SELECT_ITEM = '/^' . self::NUMBER_WITH_ALIAS . '(?:`?[\w$]+`?\.)?(?:`?(?<column>[\w$]+)`?|(?<star>\*))(?:\s+(?:AS\s+)?`?[\w$]+`?)?$/i';

    #[Override]
    public function detect(QueryContext $context): array
    {
        $aliases = $context->aliases();
        $alias = array_key_first($aliases);
        if ($alias === null || count($aliases) !== 1 || ! $this->selectsRowsOf($alias, $context)) {
            return [];
        }

        $sql = trim($context->sqlWithoutComments());
        if (preg_match(self::SELECT_DISTINCT, $sql, $match) !== 1 || ! $this->hasDuplicatesRemoval($context->explain['query_block'])) {
            return [];
        }

        $primaryKey = $context->primaryKeyColumns($alias);
        $selectList = preg_split('/\s*,\s*/', trim($match['list'])) ?: [];
        if ($primaryKey === [] || ! $this->selectsAll($selectList, $primaryKey)) {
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

    /** A join partner and ROLLUP repeat rows and a second SELECT can rename a column, so the primary key then says nothing about the selected rows */
    private function selectsRowsOf(string $alias, QueryContext $context): bool
    {
        $tables = $context->tables();
        $structure = $context->sqlStructure();

        return count($tables) === 1
            && $tables[0]['table_name'] === $alias
            && preg_match_all(self::SELECT_KEYWORD, $structure) === 1
            && preg_match(self::ROLLUP_KEYWORD, $structure) !== 1;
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

    /**
     * @param list<string> $selectList
     * @param list<string> $primaryKey
     *
     * @return bool false also when an item is not a plain column or star, such as a function call
     */
    private function selectsAll(array $selectList, array $primaryKey): bool
    {
        $columns = [];
        foreach ($selectList as $item) {
            if (preg_match(self::SELECT_ITEM, $item, $match) !== 1) {
                return false;
            }

            if (($match['star'] ?? '') === '*') {
                return true;
            }

            $columns[] = $match['column'];
        }

        return array_diff($primaryKey, $columns) === [];
    }
}
