<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Writing;

use Closure;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\IsNull;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Frame;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\Window;

/**
 * LAG, LEAD, FIRST_VALUE, LAST_VALUE, NTH_VALUE … IGNORE NULLS where the database has it not (docs/queries.md, §3).
 *
 * The values that are not NULL are numbered: c = COUNT(x) up to the row, in a query inside. The key 2c − 1 of a row
 * with a value and 2c of one without is then the value's own, so the n-th value before or after a row is at a distance
 * known beforehand: a RANGE of one row. A frame takes from its first row the value at it or after it, from its last —
 * at it or before it, if it has any.
 *
 * @internal
 */
final class IgnoredNulls
{
    /** The value so far from the row, by its key: $numbers — for a row with a value and for one without. */
    private const NEAREST = 'NEAREST VALUE';

    /** How many values there are up to the row, given by the query inside. */
    private const NUMBER = 'NUMBER OF VALUES';

    /** Of a frame that has $numbers[0] values of the first argument — the second one, of its first or last row. */
    public const FIRST = 'FIRST OF VALUES';
    public const LAST = 'LAST OF VALUES';

    /** @param Closure(): string $alias */
    public static function split(Plain\Select $select, Closure $alias): Plain\Select
    {
        $here = static fn (Plain\Windowed $w): bool => self::unsplit($w);
        $values = [
            ...array_values($select->list),
            ...$select->distinctOn,
            ...array_map(static fn (Plain\Order $o): Plain\Value => $o->value, [...$select->orderBy, ...$select->first]),
        ];

        return array_filter($values, static fn (Plain\Value $v): bool => InnerWindows::holds($v, $here)) === []
            ? $select
            : (new InnerWindows($alias))->split($select, self::over(...));
    }

    /**
     * The text of what split() made; null — an ordinary window.
     *
     * @param Closure(Plain\Windowed): string $window
     * @param Closure(Plain\Value): string $value
     */
    public static function text(Plain\Windowed $v, string $family, Closure $window, Closure $value): ?string
    {
        $f = $v->function;

        if ($f->name === self::FIRST || $f->name === self::LAST) {
            [$of, $near] = $v->arguments;
            $count = $window(self::windowed('COUNT', SqlType::Integer, $f->window->context, [$of], $v->partition, $v->order, $f->window->frame));
            $taken = $window(self::windowed($f->name === self::FIRST ? 'FIRST_VALUE' : 'LAST_VALUE', $f->type, $f->window->context, [$near], $v->partition, $v->order, $f->window->frame));

            return "CASE WHEN $count >= {$f->numbers[0]} THEN $taken END";
        }

        if ($f->name !== self::NEAREST) {
            return null;
        }

        $of = $value($v->arguments[0]);
        $key = new Plain\Constant(new RawSql('2 * ' . $value($v->order[0]->value) . " - CASE WHEN $of IS NOT NULL THEN 1 ELSE 0 END", $family));
        $at = static fn (int $far): string => $far === 0 ? $of : $window(self::windowed(
            'FIRST_VALUE',
            $f->type,
            $f->window->context,
            $v->arguments,
            $v->partition,
            [new Plain\Order($key)],
            new Frame(Frame::RANGE, $far, $far),
        ));
        $sql = "CASE WHEN $of IS NOT NULL THEN " . $at($f->numbers[0]) . ' ELSE ' . $at($f->numbers[1]) . ' END';

        return $v->default === null ? $sql : "COALESCE($sql, " . $value($v->default) . ')';
    }

    private static function unsplit(Plain\Windowed $v): bool
    {
        $any = static fn (): bool => true;

        return $v->function->ignoreNulls || $v->function->name === self::NUMBER
            || $v->function->name === self::NEAREST && !self::counted($v)
            || array_filter([...$v->arguments, ...array_map(static fn (Plain\Order $o): Plain\Value => $o->value, $v->order)], static fn (Plain\Value $a): bool => InnerWindows::holds($a, $any)) !== [];
    }

    /** @param Closure(Plain\Value): Plain\Value $inner */
    private static function over(Plain\Windowed $v, Closure $inner): Plain\Value
    {
        $f = $v->function;
        $context = $f->window->context;
        $all = static fn (array $values): array => array_values(array_map($inner, $values));
        // x IS NULL of a value of groups: over its column, not beside it
        $orders = static fn (array $orders): array => array_values(array_map(static fn (Plain\Order $o): Plain\Order => new Plain\Order(
            $o->value instanceof Plain\Applied && $o->value->call instanceof IsNull ? new Plain\Applied($o->value->call, $all($o->value->arguments)) : $inner($o->value),
            $o->descending,
            $o->nulls,
            $o->lacking,
        ), $orders));
        $number = static fn (Plain\Windowed $w): Plain\Value => $inner(self::windowed('COUNT', SqlType::Integer, $context, [$w->arguments[0]], $w->partition, $w->order, new Frame(Frame::ROWS, null, 0)));

        if ($f->name === self::NUMBER) {
            return $number($v);
        }

        $far = $f->numbers[0] ?? 1;
        $numbers = match (true) {
            $f->name === self::NEAREST => $f->numbers,
            !$f->ignoreNulls => null,
            $f->name === 'LAG' => $far === 0 ? [0, 0] : [-2 * $far, 1 - 2 * $far],
            $f->name === 'LEAD' => $far === 0 ? [0, 0] : [2 * $far, 2 * $far - 1],
            default => null,
        };

        if ($numbers !== null) {
            return self::windowed(self::NEAREST, $f->type, $context, $all($v->arguments), $all($v->partition), [new Plain\Order($number($v))], null, $numbers, $v->default === null ? null : $inner($v->default));
        }

        if (!$f->ignoreNulls) {
            return new Plain\Windowed(
                $f,
                $all($v->arguments),
                $v->default === null ? null : $inner($v->default),
                $all($v->partition),
                $orders($v->order),
                $v->filter === null ? null : $inner($v->filter),
            );
        }

        $frame = $f->window->frame;

        if ($frame?->exclude !== null) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('%s IGNORE NULLS of a frame with EXCLUDE.', $f->name));
        }

        $of = $v->arguments[0];
        $last = $f->name === 'LAST_VALUE';
        $near = self::windowed(self::NEAREST, $f->type, $context, [$of], $v->partition, $v->order, null, $last ? [0, -1] : [2 * $far - 2, 2 * $far - 1]);
        // equal rows stand as they were numbered: the values one after another, each before the rows that lack one
        $numbered = [new Plain\Order(self::windowed(self::NUMBER, SqlType::Integer, $context, [$of], $v->partition, $v->order)), new Plain\Order(new Plain\Applied(new IsNull($of->of), [$of]))];
        $rows = $frame?->kind === Frame::ROWS;
        // from the edge to the row itself: what is nearest to it, with nothing to look at beside
        $whole = $last ? $frame === null || $frame->start === null && $frame->end === 0 : $frame !== null && $frame->start === 0 && $frame->end === null;

        if ($rows && $whole) {
            return self::over($near, $inner);
        }

        if (!$rows) {
            // a frame begins and ends with all the rows equal by the order: each of them gives what the first (the last) one does
            $near = self::windowed($last ? 'LAST_VALUE' : 'FIRST_VALUE', $f->type, $context, [$near], [...$v->partition, ...array_map(static fn (Plain\Order $o): Plain\Value => $o->value, $v->order)], $numbered, new Frame(Frame::ROWS, null, null));

            if ($whole) {
                return self::over($near, $inner);
            }
        }

        return self::windowed($last ? self::LAST : self::FIRST, $f->type, $context, [$inner($of), $inner($near)], $all($v->partition), $orders($rows ? [...$v->order, ...$numbered] : $v->order), $frame, [$last ? 1 : $far]);
    }

    /** Its order is already the number of values. */
    private static function counted(Plain\Windowed $v): bool
    {
        $key = $v->order[0]->value ?? null;

        return $key instanceof Plain\Column && $key->of instanceof WindowFunction && $key->of->name === 'COUNT';
    }

    /**
     * @param list<Plain\Value> $arguments
     * @param list<Plain\Value> $partition
     * @param list<Plain\Order> $order
     * @param list<int> $numbers
     */
    private static function windowed(string $name, SqlType $type, SelectQuery $context, array $arguments, array $partition, array $order, ?Frame $frame = null, array $numbers = [], ?Plain\Value $default = null): Plain\Windowed
    {
        $of = static fn (Plain\Value $v): Expression => $v->of;
        $window = new Window($context, array_map($of, $partition), array_map(static fn (Plain\Order $o): Order => new Order($o->value->of, $o->descending, $o->nulls), $order), $frame);

        return new Plain\Windowed(new WindowFunction($name, $window, $type, array_map($of, $arguments), $numbers, $default?->of), $arguments, $default, $partition, $order);
    }
}
