<?php

declare(strict_types=1);

namespace Tests\Random;

use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Queries with joins and queries inside, made at random and the same for the same seed. Each is written twice: what is
 * `(SELECT o.g AS g FROM orders o) q` and `q.g` in plain SQL is `(FROM orders o) q` and `o.g` here.
 *
 * The tables {a} and {b} have the columns id (the key), g and k (may be NULL; k is a text) and n.
 */
final class JoinedQueries
{
    /** Where CORRELATE goes, known when the conditions after it are written. */
    private const CORRELATE = '{correlate}';

    private readonly Randomizer $random;

    private int $aliases = 0;

    /** @var list<string> CORRELATE of the query being written */
    private array $correlations = [];

    public function __construct(int $seed)
    {
        $this->random = new Randomizer(new Mt19937($seed));
    }

    public function next(): Pair
    {
        $this->aliases = 0;
        $kind = $this->random->getInt(0, 3);
        $query = $this->level(function () use ($kind): Pair {
            [$from, $of] = $this->from(2, $this->random->getInt(1, 3));
            $where = $this->random->getInt(0, 3) > 0 ? Pair::of(' WHERE %s', $this->condition($of)) : Pair::same('');

            [$list, $group] = $this->selected($kind, $of);

            return Pair::of('SELECT %s FROM %s%s%s%s', $list, $from, new Pair('', self::CORRELATE), $where, $group);
        });

        return $kind === 3 || $this->random->getInt(0, 3) > 0 ? $query : Pair::of(
            '%s ORDER BY a DESC NULLS LAST, b NULLS FIRST, c LIMIT ' . $this->random->getInt(1, 4) . $this->one(['', ' OFFSET 1']),
            $query,
        );
    }

    /**
     * @param non-empty-list<Source> $of
     *
     * @return array{Pair, Pair} the list and GROUP BY
     */
    private function selected(int $kind, array $of): array
    {
        if ($kind === 3) {
            return [Pair::of('COUNT(*) AS a, SUM(%s) AS b, COUNT(DISTINCT %s) AS c', $this->number($of, 2), $this->column($of)), Pair::same('')];
        }

        if ($kind === 2) {
            $key = $this->column($of);
            $having = match ($this->random->getInt(0, 3)) {
                0 => Pair::same(' HAVING COUNT(*) > 1'),
                1 => Pair::of(' HAVING MAX(%s) > 2', $this->column($of)),
                default => Pair::same(''),
            };

            return [Pair::of("%s AS a, {$this->one(['SUM', 'MIN', 'COUNT'])}(%s) AS b, COUNT(*) AS c", $key, $this->number($of)), Pair::of(' GROUP BY %s%s', $key, $having)];
        }

        return [Pair::of('%s AS a, %s AS b, %s AS c', $this->number($of, 2), $this->column($of), $this->one($of)->k), Pair::same('')];
    }

    /**
     * @param int $depth how many queries there may be one inside another
     *
     * @return array{Pair, non-empty-list<Source>}
     */
    private function from(int $depth, int $count): array
    {
        $first = $this->source($depth);
        $sql = $first->sql;
        $of = [$first];

        for ($i = 1; $i < $count; $i++) {
            $next = $this->source($depth);
            $join = $this->one(['INNER JOIN', 'LEFT JOIN', 'LEFT JOIN', 'RIGHT JOIN', 'CROSS JOIN', 'FULL JOIN']);

            if ($join === 'CROSS JOIN') {
                $sql = Pair::of('%s CROSS JOIN %s', $sql, $next->sql);
            } else {
                $on = Pair::of('%s = %s', $this->column([$next]), $this->column($of));

                // PostgreSQL has FULL JOIN by equality only
                if ($join !== 'FULL JOIN' && $this->random->getInt(0, 2) === 0) {
                    $on = Pair::of('%s AND %s', $on, $this->random->getInt(0, 1) === 0 ? $this->condition([$next, ...$of], 0) : $this->exists([$next, ...$of]));
                }

                $sql = Pair::of("%s $join %s ON %s", $sql, $next->sql, $on);
            }

            $of[] = $next;
        }

        return [$sql, $of];
    }

    private function source(int $depth): Source
    {
        if ($depth === 0 || $this->random->getInt(0, 2) === 0) {
            return $this->table();
        }

        $alias = 'q' . ++$this->aliases;
        $of = [];
        // the rows of the query: FROM with its CORRELATE and WHERE
        $rows = $this->level(function () use ($depth, &$of): Pair {
            [$from, $of] = $this->from($depth - 1, $this->random->getInt(1, 2));

            $where = $this->random->getInt(0, 1) === 0 ? Pair::same('') : Pair::of(' WHERE %s', $this->condition($of, 1));

            return Pair::of('FROM %s%s%s', $from, new Pair('', self::CORRELATE), $where);
        });
        assert($of !== []);

        return match ($this->random->getInt(0, 4)) {
            0 => $this->plain($alias, $rows, $of, Pair::same('')),
            1 => $this->plain($alias, $rows, $of, $this->first($of)),
            2 => $this->grouped($alias, $rows, $of),
            3 => $this->united($alias, $rows, $of),
            default => $this->windowed($alias, $rows, $of),
        };
    }

    private function table(): Source
    {
        $alias = 's' . ++$this->aliases;
        $column = static fn (string $name): Pair => Pair::same("$alias.$name");

        return new Source(Pair::same("{$this->one(['{a}', '{b}'])} $alias"), $alias, $column('id'), $column('g'), $column('n'), $column('k'), true);
    }

    /** @param non-empty-list<Source> $of */
    private function plain(string $alias, Pair $rows, array $of, Pair $limit): Source
    {
        [$id, $g, $n, $k] = [$this->column($of), $this->column($of), $this->column($of), $this->one($of)->k];

        return new Source(
            new Pair("(SELECT $id->plain AS id, $g->plain AS g, $n->plain AS n, $k->plain AS k $rows->plain$limit->plain) $alias", "($rows->ours$limit->ours) $alias"),
            $alias,
            new Pair("$alias.id", $id->ours),
            new Pair("$alias.g", $g->ours),
            new Pair("$alias.n", $n->ours),
            new Pair("$alias.k", $k->ours),
        );
    }

    /**
     * The first rows, where which they are is known: ordered by the keys of all the tables.
     *
     * @param non-empty-list<Source> $of
     */
    private function first(array $of): Pair
    {
        if (array_filter($of, static fn (Source $s): bool => !$s->isTable) !== []) {
            return Pair::same('');
        }

        return Pair::of(
            ' ORDER BY ' . implode(', ', array_fill(0, count($of), '%s NULLS FIRST')) . " FETCH FIRST {$this->random->getInt(1, 3)} ROWS ONLY",
            ...array_map(static fn (Source $s): Pair => $s->id, $of),
        );
    }

    /** @param non-empty-list<Source> $of */
    private function grouped(string $alias, Pair $rows, array $of): Source
    {
        [$key, $g, $n, $k] = [$this->column($of), $this->column($of), $this->number($of), $this->one($of)->k];
        [$most, $total] = [$this->one(['MAX', 'MIN']), $this->one(['SUM', 'COUNT', 'MAX'])];
        $having = $this->one(['', ' HAVING COUNT(*) > 1']);

        return new Source(
            new Pair(
                "(SELECT $key->plain AS id, $most($g->plain) AS g, $total($n->plain) AS n, MIN($k->plain) AS k $rows->plain GROUP BY $key->plain$having) $alias",
                "($rows->ours GROUP BY $key->ours$having) $alias",
            ),
            $alias,
            new Pair("$alias.id", $key->ours),
            new Pair("$alias.g", "$alias." . strtolower($most) . "($g->ours)"),
            new Pair("$alias.n", "$alias." . strtolower($total) . "($n->ours)"),
            new Pair("$alias.k", "$alias.min($k->ours)"),
        );
    }

    /** @param non-empty-list<Source> $of */
    private function united(string $alias, Pair $rows, array $of): Source
    {
        [$from, $other] = $this->from(0, 1);
        $column = static fn (string $name): Pair => Pair::same("$alias.$name");

        return new Source(
            Pair::of("(%s %s {$this->one(['UNION', 'UNION ALL', 'EXCEPT', 'INTERSECT'])} %s FROM %s) $alias", $this->columns($of), $rows, $this->columns($other), $from),
            $alias,
            $column('id'),
            $column('g'),
            $column('n'),
            $column('k'),
        );
    }

    /** @param non-empty-list<Source> $of */
    private function columns(array $of): Pair
    {
        return Pair::of('SELECT %s AS id, %s AS g, %s AS n, %s AS k', $this->column($of), $this->column($of), $this->column($of), $this->one($of)->k);
    }

    /** @param non-empty-list<Source> $of */
    private function windowed(string $alias, Pair $rows, array $of): Source
    {
        [$id, $g, $k] = [$this->column($of), $this->column($of), $this->one($of)->k];
        $function = $this->one(['SUM', 'COUNT', 'MAX']);
        $window = Pair::of('(%s) OVER (PARTITION BY %s)', $this->number($of), $this->column($of));

        return new Source(
            new Pair("(SELECT $id->plain AS id, $g->plain AS g, $function$window->plain AS n, $k->plain AS k $rows->plain) $alias", "($rows->ours) $alias"),
            $alias,
            new Pair("$alias.id", $id->ours),
            new Pair("$alias.g", $g->ours),
            new Pair("$alias.n", "$alias." . strtolower($function) . $window->ours),
            new Pair("$alias.k", $k->ours),
        );
    }

    /** @param non-empty-list<Source> $of */
    private function column(array $of): Pair
    {
        $source = $this->one($of);

        return $this->one([$source->id, $source->g, $source->n, $source->n]);
    }

    /** @param non-empty-list<Source> $of */
    private function number(array $of, int $depth = 1): Pair
    {
        if ($depth === 0 || $this->random->getInt(0, 2) === 0) {
            return $this->random->getInt(0, 4) === 0 ? Pair::same((string) $this->random->getInt(0, 5)) : $this->column($of);
        }

        return match ($this->random->getInt(0, 3)) {
            0 => Pair::of("COALESCE(%s, {$this->random->getInt(0, 3)})", $this->column($of)),
            1 => Pair::of("(%s {$this->one(['+', '-'])} %s)", $this->number($of, $depth - 1), $this->number($of, $depth - 1)),
            2 => Pair::of("CASE WHEN %s > {$this->random->getInt(0, 4)} THEN %s ELSE %s END", $this->column($of), $this->number($of, $depth - 1), $this->number($of, $depth - 1)),
            default => Pair::of('(%s * 2)', $this->number($of, $depth - 1)),
        };
    }

    /**
     * @param non-empty-list<Source> $of
     */
    private function condition(array $of, int $depth = 2): Pair
    {
        $inner = fn (): Pair => $this->condition($of, $depth - 1);

        return match ($this->random->getInt(0, $depth === 0 ? 3 : 12)) {
            0, 1 => Pair::of("%s {$this->one(['=', '>', '<=', '<>'])} %s", $this->column($of), $this->number($of)),
            2 => Pair::of("%s {$this->one(['IS NULL', 'IS NOT NULL'])}", $this->one([$this->column($of), $this->one($of)->k])),
            3 => Pair::of("%s = '{$this->one(['x', 'y'])}'", $this->one($of)->k),
            4, 5 => Pair::of('(%s OR %s)', $inner(), $inner()),
            6 => Pair::of('(%s AND %s)', $inner(), $inner()),
            7 => Pair::of('NOT (%s)', $inner()),
            8, 9 => $this->exists($of),
            default => $this->correlated($of),
        };
    }

    /** @param non-empty-list<Source> $of */
    private function exists(array $of): Pair
    {
        $other = $this->table();
        [$from, $on, $not] = [$other->sql->plain, $this->tied($other, $of), $this->one(['', 'NOT '])];

        return new Pair("{$not}EXISTS (SELECT 1 FROM $from WHERE $on->plain)", "{$not}EXISTS (FROM $from WHERE $on->ours)");
    }

    /**
     * A condition on the rows of a query that is named in CORRELATE.
     *
     * @param non-empty-list<Source> $of
     */
    private function correlated(array $of): Pair
    {
        $other = $this->table();
        [$from, $alias, $not] = [$other->sql->plain, $other->alias, $this->one(['', 'NOT '])];

        if ($this->random->getInt(0, 2) === 0) {
            [$value, $column, $where] = [$this->column($of), $this->column([$other]), $this->condition([$other], 0)];
            $this->correlate("$from ON $where->ours");

            // false where IN of plain SQL is unknown
            return new Pair("{$not}EXISTS (SELECT 1 FROM $from WHERE $where->plain AND $column->plain = $value->plain)", "$value->ours {$not}IN $column->ours");
        }

        $on = $this->tied($other, $of);
        $this->correlate("$from ON $on->ours");

        if ($this->random->getInt(0, 1) === 0) {
            return new Pair("{$not}EXISTS (SELECT 1 FROM $from WHERE $on->plain)", "{$not}EXISTS $alias");
        }

        [$value, $operator, $function] = [$this->column($of), $this->one(['>', '=', '<=']), $this->one(['MAX', 'MIN', 'COUNT', 'SUM'])];

        return new Pair("$value->plain $operator (SELECT $function($alias.n) FROM $from WHERE $on->plain)", "$value->ours $operator $alias." . strtolower($function) . "($alias.n)");
    }

    /**
     * Which rows of $other are of a row of the others.
     *
     * @param non-empty-list<Source> $of
     */
    private function tied(Source $other, array $of): Pair
    {
        $on = Pair::of('%s = %s', $this->column([$other]), $this->column($of));

        return $this->random->getInt(0, 1) === 0 ? $on : Pair::of('%s AND %s', $on, $this->condition([$other, ...$of], 0));
    }

    /** Goes to FROM of the query being written. */
    private function correlate(string $sql): void
    {
        $this->correlations[] = " CORRELATE $sql";
    }

    /**
     * Writes a query of its own: what its conditions correlate is put into its FROM, and not into that of the query around.
     *
     * @param Closure(): Pair $query
     */
    private function level(Closure $query): Pair
    {
        $around = $this->correlations;
        $this->correlations = [];
        $written = $query();
        $correlated = implode('', $this->correlations);
        $this->correlations = $around;

        return new Pair($written->plain, str_replace(self::CORRELATE, $correlated, $written->ours));
    }

    /**
     * @template T
     *
     * @param non-empty-list<T> $of
     *
     * @return T
     */
    private function one(array $of): mixed
    {
        return $of[$this->random->getInt(0, count($of) - 1)];
    }
}
