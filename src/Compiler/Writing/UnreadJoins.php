<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\JoinType;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Function\AllOf;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Source\Table;

/**
 * LEFT JOIN of a table nothing is read from, by a whole key of it: every row has one of its rows or none, so without it
 * the rows are the same. PostgreSQL leaves it out by itself, MySQL looks into the table for every row.
 *
 * @internal
 */
final readonly class UnreadJoins
{
    public static function without(Plain\Select $select): Plain\Select
    {
        if ($select->lock !== null) {
            return $select; // the rows of the table are locked too
        }

        // the last first: what only it has read is read by none then
        for ($i = count($select->from) - 1; $i > 0; $i--) {
            $join = $select->from[$i];

            if (!self::addsNothing($join)) {
                continue;
            }

            $rest = clone $select;
            $rest->from = array_values(array_filter($select->from, static fn (Plain\Join $j): bool => $j !== $join));

            if (Plain\Reading::columns($rest, $join->place) === []) {
                $select = $rest;
            }
        }

        return $select;
    }

    /** One row of it at most for every row before it. */
    private static function addsNothing(Plain\Join $join): bool
    {
        if ($join->type !== JoinType::Left || !$join->source instanceof Table || $join->source->getSample() !== null) {
            return false;
        }

        $equal = [];

        foreach (self::apart($join->on) as $condition) {
            [$left, $right] = $condition instanceof Plain\Applied && $condition->call instanceof Equals ? $condition->arguments : [null, null];

            foreach ([[$left, $right], [$right, $left]] as [$column, $other]) {
                // a text equal to a number may be two: '1' and '01'
                if ($column instanceof Plain\Column && $column->place === $join->place && $other !== null && self::kind($column) === self::kind($other)
                    && Plain\Reading::columns($other, $join->place) === []) {
                    $equal[] = $column->name;
                }
            }
        }

        foreach ($join->source->getKeys() as $key) {
            if (array_diff($key, $equal) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Plain\Value> $conditions
     *
     * @return list<Plain\Value>
     */
    private static function apart(array $conditions): array
    {
        return array_merge([], ...array_map(static fn (Plain\Value $c): array => $c instanceof Plain\Applied && $c->call instanceof AllOf ? self::apart($c->arguments) : [$c], $conditions));
    }

    private static function kind(Plain\Value $value): SqlType
    {
        $type = $value->of->sqlType();

        return in_array($type, [SqlType::Integer, SqlType::Numeric, SqlType::Float], true) ? SqlType::Numeric : $type;
    }
}
