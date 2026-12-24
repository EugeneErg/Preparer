<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use Closure;
use EugeneErg\Preparer\Compiler\Plain;

/**
 * GROUP BY of an expression with something made of it beside: GROUP BY n + 1, SELECT (n + 1) * 2. A database knows such an
 * expression by its text: MySQL only when it stands alone, PostgreSQL not when it has constants, each a parameter of its own.
 * SELECT k * 2 FROM (SELECT n + 1 AS k …) GROUP BY k is the same and is known by both.
 *
 * @internal
 */
final class InnerKeys
{
    private Plain\Place $place;

    /** @var array<string, Plain\Value> by the name in the inner query */
    private array $given = [];

    /** @param Closure(): string $alias */
    public function __construct(private readonly Closure $alias)
    {
    }

    /**
     * @param Closure(Plain\Value): bool $inside whether the database does not see this key inside of another expression
     * @param Closure(Plain\Value): bool $alone … and when it stands alone, but by its number in the list
     * @param bool $merges whether it puts the inner query back into the outer one, losing its columns for HAVING: MySQL does,
     *     unless there is a LIMIT inside
     */
    public function split(Plain\Select $select, Closure $inside, Closure $alone, bool $merges = false): Plain\Select
    {
        $keys = array_values(array_filter([...$select->groupBy, ...$select->keys], static fn (Plain\Value $v): bool => !$v instanceof Plain\Column && !$v instanceof Plain\Constant));

        if (!self::needed($select, array_values(array_filter($keys, $inside)), array_values(array_filter($keys, $alone)))) {
            return $select;
        }

        $this->place = new Plain\Place(($this->alias)());
        $own = array_map(static fn (Plain\Join $j): Plain\Place => $j->place, $select->from);
        $rewriting = new Rewriting(fn (Plain\Value $v): ?Plain\Value => self::isOneOf($v, $keys) || $v instanceof Plain\Column && in_array($v->place, $own, true) ? $this->inner($v) : null);

        $rest = clone $select;
        [$rest->from, $rest->where] = [[], []];
        $outer = $rewriting->select($rest);

        $inner = new Plain\Select();
        [$inner->list, $inner->from, $inner->where, $inner->differs] = [$this->given, $select->from, $select->where, $select->differs];

        if ($merges && array_filter($outer->having, static fn (Plain\Value $v): bool => self::reads($v, [...$outer->groupBy, ...$outer->keys])) !== []) {
            $inner->limit = PHP_INT_MAX;
        }

        $outer->from = [new Plain\Join($this->place, $inner)];

        return $outer;
    }

    /**
     * @param list<Plain\Value> $keys unseen inside of others
     * @param list<Plain\Value> $even alone
     */
    private static function needed(Plain\Select $select, array $keys, array $even): bool
    {
        $numbered = [];

        foreach ($select->list as $value) {
            if (self::isOneOf($value, $keys) ? self::isOneOf($value, $even) && in_array($value, $numbered) : self::reads($value, $keys)) {
                return true;
            }

            $numbered[] = $value;
        }

        // a condition knows no numbers, and MySQL takes no key there but a column
        if (array_filter($select->having, static fn (Plain\Value $v): bool => self::reads($v, $keys)) !== []) {
            return true;
        }

        $order = [...$select->distinctOn, ...array_map(static fn (Plain\Order $o): Plain\Value => $o->value, [...$select->orderBy, ...$select->first])];

        return array_filter($order, static fn (Plain\Value $v): bool => self::isOneOf($v, $keys)
            ? self::isOneOf($v, $even) && !(Writer::isPlain($v->of) && in_array($v, $numbered))
            : self::reads($v, $keys)) !== [];
    }

    /**
     * Whether a key is inside the value, aggregates apart: they read the rows, not the groups.
     *
     * @param list<Plain\Value> $keys
     */
    private static function reads(Plain\Value $value, array $keys): bool
    {
        $found = false;
        (new Rewriting(static function (Plain\Value $v) use (&$found, $keys): ?Plain\Value {
            $found = $found || self::isOneOf($v, $keys);

            return $found || $v instanceof Plain\Aggregated ? $v : null;
        }))->value($value);

        return $found;
    }

    /** @param list<Plain\Value> $keys */
    private static function isOneOf(Plain\Value $value, array $keys): bool
    {
        return array_filter($keys, static fn (Plain\Value $k): bool => $k::class === $value::class && $k->of->identity() === $value->of->identity() && $k == $value) !== [];
    }

    private function inner(Plain\Value $value): Plain\Column
    {
        $name = array_search($value, $this->given);

        if ($name === false) {
            $name = 'g' . (count($this->given) + 1);
            $this->given[$name] = $value;
        }

        return new Plain\Column($value->of, $this->place, $name, text: $value instanceof Plain\Column && $value->text);
    }
}
