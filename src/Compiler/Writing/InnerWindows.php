<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use Closure;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/**
 * A window over what another window gives, which no database takes in one query: SELECT … FROM (the same rows with the
 * inner window and every value the outer query reads). DISTINCT, ORDER BY and LIMIT stay outside.
 *
 * @internal
 */
final class InnerWindows
{
    private Plain\Place $place;

    /** @var array<string, array{string, Plain\Value}> by what the value is: its name in the inner query, the value */
    private array $given = [];

    /** @param Closure(): string $alias */
    public function __construct(private readonly Closure $alias)
    {
    }

    /**
     * @param Closure(Plain\Windowed, Closure(Plain\Value): Plain\Value): Plain\Windowed $over the same window over what
     *     its second argument gives: a value of the inner query as its column
     */
    public function split(Plain\Select $select, Closure $over): Plain\Select
    {
        if ($select->lock !== null) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'FOR UPDATE with a window over a window: they are counted here, not only read.');
        }

        $this->place = new Plain\Place(($this->alias)());
        $rewriting = new Rewriting(function (Plain\Value $v) use ($select, $over, &$rewriting): ?Plain\Value {
            /** @var Rewriting $rewriting */
            return match (true) {
                $v instanceof Plain\Constant => $v,
                $v instanceof Plain\Typed && $v->value instanceof Plain\Constant => $v,
                $v instanceof Plain\Windowed => $over($v, $this->inner(...)),
                !self::holds($v, static fn (): bool => true) => $this->inner($v),
                $v instanceof Plain\Nested && $v->value !== null && !self::correlated($v, $select) => new Plain\Nested($v->of, $v->select, $rewriting->value($v->value)),
                $v instanceof Plain\Nested => throw new PlacementException(PlacementError::FeatureNotSupported, 'Such a window compared with the rows of a subquery: take it from a query around this one.'),
                default => null,
            };
        });
        $outer = clone $select;
        $outer->list = $rewriting->named($select->list);
        [$outer->orderBy, $outer->distinctOn, $outer->first] = [$rewriting->orders($select->orderBy), $rewriting->all($select->distinctOn), $rewriting->orders($select->first)];
        [$outer->where, $outer->groupBy, $outer->grouping, $outer->keys, $outer->having, $outer->grouped] = [[], [], null, [], [], false];

        $inner = clone $select;
        $inner->list = array_column($this->given, 1, 0);
        [$inner->orderBy, $inner->distinctOn, $inner->first, $inner->bare, $inner->distinct] = [[], [], [], false, false];
        [$inner->limit, $inner->offset, $inner->ties] = [null, 0, false];
        $outer->from = [new Plain\Join($this->place, $inner, JoinType::Inner, false, [])];

        return $outer;
    }

    private function inner(Plain\Value $value): Plain\Value
    {
        if ($value instanceof Plain\Constant) {
            return $value;
        }

        $key = $value::class . ' ' . $value->of->identity() . ($value instanceof Plain\Column ? ' ' . spl_object_id($value->place) . '.' . $value->name : '');
        $this->given[$key] ??= ['w' . (count($this->given) + 1), $value];

        return new Plain\Column($value->of, $this->place, $this->given[$key][0], text: $value instanceof Plain\Column && $value->text);
    }

    /** @param Closure(Plain\Windowed): bool $which */
    public static function holds(Plain\Value $value, Closure $which): bool
    {
        $found = false;
        (new Rewriting(static function (Plain\Value $v) use (&$found, $which): ?Plain\Value {
            // the windows of a subquery are its own
            $found = $found || $v instanceof Plain\Windowed && $which($v) || $v instanceof Plain\Nested && $v->value !== null && self::holds($v->value, $which);

            return $found || $v instanceof Plain\Nested ? $v : null;
        }))->value($value);

        return $found;
    }

    /** The subquery reads the rows it is beside, and they are inside now. */
    private static function correlated(Plain\Nested $v, Plain\Select $select): bool
    {
        return array_filter($select->from, static fn (Plain\Join $j): bool => Plain\Reading::columns($v->select, $j->place) !== []) !== [];
    }
}
