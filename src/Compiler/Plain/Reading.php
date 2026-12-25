<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Expression\Old;
use EugeneErg\Preparer\Source\Table;

/**
 * What a value reads.
 *
 * @internal
 */
final class Reading
{
    /** @return list<string> the columns of $place in the value, its subqueries too */
    public static function columns(Value|Order|Select|Join|Union|null $in, Place $place): array
    {
        if ($in instanceof Column) {
            return $in->place === $place ? [$in->name] : [];
        }

        return array_values(array_unique(array_merge([], ...array_map(static fn (Value|Order|Select|Join|Union|null $p): array => self::columns($p, $place), self::parts($in)))));
    }

    /** @return list<Value|Order|Select|Join|Union|null> what it is made of */
    private static function parts(Value|Order|Select|Join|Union|null $in): array
    {
        return match (true) {
            $in instanceof Applied => $in->arguments,
            $in instanceof Aggregated => [$in->value, $in->filter, ...$in->order],
            $in instanceof Windowed => [...$in->arguments, $in->default, $in->filter, ...$in->partition, ...$in->order],
            $in instanceof ZeroIfNull, $in instanceof Typed, $in instanceof InSets, $in instanceof Order => [$in->value],
            $in instanceof Nested => [$in->value, $in->select],
            $in instanceof Join => [...$in->on, ...match (true) {
                $in->source instanceof Select, $in->source instanceof Union => [$in->source],
                $in->source instanceof Unnest => $in->source->arrays,
                $in->source instanceof Series => [$in->source->from, $in->source->to],
                default => [],
            }],
            $in instanceof Union => $in->parts,
            $in instanceof Select => [
                ...array_values($in->list), ...$in->from, ...$in->where, ...$in->groupBy, ...$in->keys, ...$in->having, ...$in->orderBy,
                ...$in->distinctOn, ...$in->first,
            ],
            default => [],
        };
    }

    /** @return list<Old> what of the row before the change is in it, its subqueries too */
    public static function old(Value|Order|Select|Join|Union|null $in): array
    {
        return $in instanceof Constant && $in->of instanceof Old
            ? [$in->of]
            : array_merge([], ...array_map(self::old(...), self::parts($in)));
    }

    /** @return list<Table> the tables read in it, in its subqueries too */
    public static function tables(Value|Order|Select|Join|Union|null $in): array
    {
        $parts = match (true) {
            $in instanceof Join => [...$in->on, ...($in->source instanceof Select || $in->source instanceof Union ? [$in->source] : [])],
            default => self::parts($in),
        };

        return [
            ...($in instanceof Join && $in->source instanceof Table ? [$in->source] : []),
            ...array_merge([], ...array_map(static fn (Value|Order|Select|Join|Union|null $p): array => self::tables($p), $parts)),
        ];
    }

    /** @return list<Table> what it reads, its own rows apart */
    public static function ofBody(Select|Insert|Modify|Merge|Several|Value $in): array
    {
        if ($in instanceof Several) {
            return array_merge([], ...array_map(self::ofBody(...), $in->changes));
        }

        $values = match (true) {
            $in instanceof Insert => [
                ...($in->rows instanceof Select ? [$in->rows] : array_merge([], ...$in->rows)), ...array_values($in->returning),
                ...array_values($in->conflict->set ?? []), ...($in->conflict?->where === null ? [] : [$in->conflict->where]),
            ],
            $in instanceof Modify => [...array_values($in->set ?? []), ...$in->where, ...array_values($in->returning), ...$in->orderBy],
            $in instanceof Merge => [$in->using, ...array_merge([], ...array_map(static fn (MergeWhen $w): array => [$w->when, ...array_values($w->set ?? [])], $in->clauses)), ...array_values($in->returning)],
            default => [$in],
        };

        return array_merge([], ...array_map(self::tables(...), $values));
    }
}
