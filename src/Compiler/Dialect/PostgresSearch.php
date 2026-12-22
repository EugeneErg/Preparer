<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

/**
 * Full-text search (docs/search.md).
 *
 * @internal
 */
final class PostgresSearch
{
    /**
     * The document: to_tsvector of one text; of several, each with NULL as '' and a lexeme | between them,
     * then taken out (ts_delete): its position stays empty, so no phrase runs from one text into the next,
     * as in MySQL (docs/search.md).
     *
     * @param non-empty-list<string> $texts
     */
    public static function tsVector(array $texts, string $language): string
    {
        if (count($texts) === 1) {
            return "to_tsvector('$language', $texts[0])";
        }

        return 'ts_delete(' . implode(" || '''|'':1'::tsvector || ", array_map(static fn (string $t): string => "to_tsvector('$language', COALESCE($t, ''))", $texts)) . ", '|')";
    }

    /**
     * The search as a tsquery of phraseto_tsquery terms joined by && !! ||.
     *
     * @param \Closure(string): string $param
     */
    public static function tsQuery(\EugeneErg\Preparer\Expression\TextSearch $search, \Closure $param): string
    {
        $config = "'" . $search->language . "'";
        $branches = array_map(
            static fn (array $branch): string => implode(' && ', array_map(
                static fn (array $term): string => ($term['negated'] ? '(!! ' : '') . "phraseto_tsquery($config, CAST(" . $param($term['text']) . ' AS text))' . ($term['negated'] ? ')' : ''),
                $branch,
            )),
            $search->branches,
        );

        return count($branches) === 1 ? $branches[0] : '(' . implode(') || (', $branches) . ')';
    }
}
