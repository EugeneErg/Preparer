<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\Window;
use EugeneErg\Preparer\Source\Source;

/**
 * Names visible while a query is being built: its sources by alias, then the outer queries' (correlation).
 *
 * @internal
 */
final class Scope
{
    /** @var array<string, Source> lower-case alias => source */
    private array $aliases = [];

    /** @var list<Source> */
    public array $sources = [];

    /** @var array<int, Rows> source id => the rows it is attached with by CORRELATE: what o.count() counts */
    private array $rows = [];

    /** @var array<string, Expression> lower-case name => a column of the select list, for GROUP BY, HAVING, ORDER BY */
    public array $selected = [];

    /** @var list<Expression> the select list, for GROUP BY 1 */
    public array $list = [];

    /** @var array<string, CommonColumn> of USING, by its name */
    public array $common = [];

    /** @var array<string, Window> of WINDOW w AS (…), by its name */
    public array $windows = [];

    /** A part that may name columns of the select list is being read. */
    public bool $reading = false;

    /** In WHERE and the list itself a name is a column first, as in SQL: of the list only when no source here may have it. */
    public bool $columnsFirst = false;

    /** What is read by its name there is computed again: not in GROUP BY and ORDER BY, which mean the column itself. */
    public bool $again = false;

    /** @var list<Scope> scopes of subqueries written inside this one */
    private array $children = [];

    public function __construct(
        public readonly ?Rows $query = null,
        public readonly ?Scope $parent = null,
    ) {
        if ($parent !== null) {
            $parent->children[] = $this;
        }
    }

    /** @return bool false when the alias is taken in this query already */
    public function add(Source $source, ?string $alias): bool
    {
        if ($alias !== null && isset($this->aliases[strtolower($alias)]) && $this->aliases[strtolower($alias)] !== $source) {
            return false;
        }

        $this->sources[] = $source;

        if ($alias !== null) {
            $this->aliases[strtolower($alias)] = $source;
        }

        return true;
    }

    public function nameOf(Source $source): ?string
    {
        $name = array_search($source, $this->aliases, true);

        return $name === false ? null : (string) $name;
    }

    public function own(string $alias): ?Source
    {
        return $this->aliases[strtolower($alias)] ?? null;
    }

    public function correlated(Source $source, Rows $rows): void
    {
        $this->rows[spl_object_id($source)] = $rows;
    }

    /** The rows a source stands for in o.count(), EXISTS o: attached by CORRELATE, or a query itself; null for a plain one. */
    public function rowsOf(Source $source): ?Rows
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (isset($scope->rows[spl_object_id($source)])) {
                return $scope->rows[spl_object_id($source)];
            }
        }

        return $source instanceof Rows ? $source : null;
    }

    /**
     * Own and outer names first (correlation); then names declared in subqueries written inside —
     * their values are lifted out by the compiler, that is the point.
     *
     * @return list<Source> one source, none, or several when an inner name is ambiguous
     */
    public function find(string $alias): array
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (isset($scope->aliases[strtolower($alias)])) {
                return [$scope->aliases[strtolower($alias)]];
            }
        }

        // the nearest query that has such a name inside: EXISTS (FROM items i WHERE i.order_id = o.id) beside (FROM orders o) x
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (($found = $scope->inner(strtolower($alias))) !== []) {
                return $found;
            }
        }

        return [];
    }

    /** @return list<Source> */
    private function inner(string $alias): array
    {
        $found = [];

        foreach ($this->children as $child) {
            if (isset($child->aliases[$alias])) {
                $found[] = $child->aliases[$alias];
            }

            array_push($found, ...$child->inner($alias));
        }

        // by what they are, not by how they look: two tables of one name are two sources
        $one = [];

        foreach ($found as $source) {
            $one[spl_object_id($source)] = $source;
        }

        return array_values($one);
    }
}
