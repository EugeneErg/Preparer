<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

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

        $parts = match (true) {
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

        return array_values(array_unique(array_merge([], ...array_map(static fn (Value|Order|Select|Join|Union|null $p): array => self::columns($p, $place), $parts))));
    }
}
