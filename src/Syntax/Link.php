<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\ReadsBeside;

/**
 * Whether a source joined without ON says itself which rows it is joined to: a subquery whose conditions read the
 * tables beside it, UNNEST of their column.
 *
 * @internal
 */
final class Link
{
    /** @param list<Source> $before the sources of the same FROM */
    public static function between(Source $joined, array $before, ?Scope $around): bool
    {
        $own = self::within($joined);
        $far = [];

        for ($scope = $around; $scope !== null; $scope = $scope->parent) {
            array_push($far, ...array_merge([], ...array_map(self::within(...), $scope->sources)));
        }

        foreach (self::read($joined) as $source) {
            if (!in_array($source, $own, true) && !in_array($source, $far, true)) {
                return true;
            }
        }

        // the condition may be written in a subquery before it: FROM (SELECT … WHERE o.user_id = {$users}.id) JOIN {$users}
        foreach ($before as $source) {
            foreach (self::read($source) as $read) {
                if (in_array($read, $own, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<Source> the source and all below it */
    private static function within(Source $source): array
    {
        $result = Walk::subtreeSources($source);

        foreach (Walk::subtreeExpressions($source) as $expression) {
            foreach (Walk::subqueries($expression) as $query) {
                array_push($result, ...self::within($query));
            }
        }

        return $result;
    }

    /** @return list<Source> what its expressions read */
    private static function read(Source $source): array
    {
        $expressions = $source instanceof ReadsBeside ? $source->reads() : Walk::subtreeExpressions($source);

        foreach ($expressions as $expression) {
            foreach ($source instanceof ReadsBeside ? Walk::subqueries($expression) : [] as $query) {
                array_push($expressions, ...Walk::subtreeExpressions($query));
            }
        }

        return array_merge([], ...array_map(static fn (Expression $e): array => Walk::sources($e), $expressions));
    }
}
