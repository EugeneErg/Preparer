<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use Closure;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Compiler\Writing\IgnoredNulls;
use EugeneErg\Preparer\Compiler\Writing\InnerWindows;
use EugeneErg\Preparer\Enum\Exclude;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Frame;
use EugeneErg\Preparer\Query\Span;
use EugeneErg\Preparer\Query\Window;

/**
 * GROUPS and EXCLUDE of a window's frame, which MySQL has not (docs/queries.md, §3):
 * GROUPS — a RANGE over the numbers of the groups, DENSE_RANK() of a query inside;
 * EXCLUDE — the frame in pieces around what is left out, their results put together.
 *
 * @internal
 */
final class MySqlFrames
{
    private const FRAMED = ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE', IgnoredNulls::FIRST, IgnoredNulls::LAST];

    /** @param Closure(): string $alias */
    public static function ranked(Plain\Select $select, Closure $alias): Plain\Select
    {
        $byGroups = static fn (Plain\Value $v): bool => InnerWindows::holds($v, static fn (Plain\Windowed $w): bool => self::byGroups(self::simple($w)));
        $needed = array_filter([
            ...array_values($select->list),
            ...$select->distinctOn,
            ...array_map(static fn (Plain\Order $o): Plain\Value => $o->value, [...$select->orderBy, ...$select->first]),
        ], $byGroups);

        return $needed === [] ? $select : (new InnerWindows($alias))->split($select, static function (Plain\Windowed $v, Closure $inner): Plain\Windowed {
            $v = self::simple($v);
            /** @param list<Plain\Value> $values @return list<Plain\Value> */
            $all = static fn (array $values): array => array_values(array_map($inner, $values));

            if (self::byGroups($v)) {
                $window = $v->function->window;
                $rank = new WindowFunction('DENSE_RANK', new Window($window->context, $window->partition, $window->order), SqlType::Integer);
                $orders = [new Plain\Order($inner(new Plain\Windowed($rank, [], null, $v->partition, $v->order)))];
                $v = self::framed($v, new Frame(Frame::RANGE, $window->frame?->start, $window->frame?->end, $window->frame?->exclude));
            } else {
                $orders = array_map(static fn (Plain\Order $o): Plain\Order => new Plain\Order($inner($o->value), $o->descending, $o->nulls, $o->lacking), $v->order);
            }

            return new Plain\Windowed(
                $v->function,
                $all($v->arguments),
                $v->default === null ? null : $inner($v->default),
                $all($v->partition),
                $orders,
                $v->filter === null ? null : $inner($v->filter),
            );
        });
    }

    /**
     * The frame without what is excluded, in its order: a piece, and whether it is only of a row with (true) or without
     * (false) the value the frame is measured by; null — nothing is excluded.
     *
     * @return list<array{Plain\Windowed, bool|null}>|null
     */
    public static function pieces(Plain\Windowed $v): ?array
    {
        $frame = $v->function->window->frame;

        if ($frame?->exclude === null) {
            return null;
        }

        if ($frame->kind === Frame::ROWS) {
            return array_map(static fn (Plain\Windowed $p): array => [$p, null], [...self::before($v, $frame, 1), ...self::after($v, $frame, 1)]);
        }

        $key = $v->order[0]->value;
        $always = self::ranks($key);
        $type = $frame->start instanceof Span || $frame->end instanceof Span ? SqlType::DateTime : $key->of->sqlType();
        $step = match ($type) {
            SqlType::Integer => 1,
            SqlType::DateTime => new Span(0, 1),
            default => throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('EXCLUDE from a RANGE by a value of type %s: only by whole numbers and dates; GROUPS and ROWS take any.', $type->value)),
        };
        $far = static fn (Plain\Windowed $p): array => [$p, $always ? null : true];
        // the rows equal to this one, in any order; NULL is measured to its equals only, whatever the distance
        $equal = static fn (?int $start, ?int $end): array => [new Plain\Windowed(
            self::framed($v, new Frame(Frame::ROWS, $start, $end))->function,
            $v->arguments,
            $v->default,
            [...$v->partition, $key],
            [],
            $v->filter,
        ), $frame->holdsRow() ? null : false];

        return [
            ...array_map($far, $frame->holdsRow() ? self::before($v, $frame, $step) : [self::framed($v, new Frame($frame->kind, $frame->start, $frame->end))]),
            ...match ($frame->exclude) {
                Exclude::CurrentRow => [$equal(null, -1), $equal(1, null)],
                Exclude::Ties => [$equal(0, 0)],
                Exclude::Group => [],
            },
            ...array_map($far, $frame->holdsRow() ? self::after($v, $frame, $step) : []),
        ];
    }

    /**
     * @param Closure(Plain\Windowed): string $write
     * @param list<array{Plain\Windowed, bool|null}> $pieces
     * @param Closure(Plain\Value): string $value
     */
    public static function joined(Plain\Windowed $v, Closure $write, array $pieces, Closure $value): string
    {
        $name = $v->function->name;
        $of = static function (string $name, bool $rows = false) use ($v, $pieces, $write, $value): array {
            return array_map(static function (array $piece) use ($v, $name, $rows, $write, $value): string {
                [$p, $with] = $piece;
                $f = $p->function;
                $sql = $write(new Plain\Windowed(
                    new WindowFunction($name, $f->window, $f->type, $rows ? [] : $f->arguments, $f->numbers, null, $f->filter),
                    $rows ? [] : $p->arguments,
                    null,
                    $p->partition,
                    $p->order,
                    $p->filter,
                ));

                return $with === null ? $sql : 'CASE WHEN ' . $value($v->order[0]->value) . ' IS ' . ($with ? 'NOT ' : '') . "NULL THEN $sql" . ($name === 'COUNT' ? ' ELSE 0' : '') . ' END';
            }, $pieces);
        };
        $total = static function (array $sums): string {
            return count($sums) < 2 ? $sums[0] ?? 'NULL' : 'CASE WHEN COALESCE(' . implode(', ', $sums) . ') IS NOT NULL THEN '
                . implode(' + ', array_map(static fn (string $s): string => "COALESCE($s, 0)", $sums)) . ' END';
        };
        $most = static function (string $function, array $values): string {
            $turned = array_map(static fn (int $i): string => 'COALESCE(' . implode(', ', [...array_slice($values, $i), ...array_slice($values, 0, $i)]) . ')', array_keys($values));

            return count($values) < 2 ? $values[0] ?? 'NULL' : $function . '(' . implode(', ', $turned) . ')';
        };
        $first = static function (array $values, array $counts): string {
            $when = array_map(static fn (string $v, string $n): string => "WHEN $n > 0 THEN $v", $values, $counts);

            return $when === [] ? 'NULL' : 'CASE ' . implode(' ', $when) . ' END';
        };

        return '(' . match ($name) {
            'COUNT' => $pieces === [] ? '0' : implode(' + ', $of('COUNT')),
            'SUM' => $total($of('SUM')),
            'AVG' => $pieces === [] ? 'NULL' : '(' . $total($of('SUM')) . ') / NULLIF(' . implode(' + ', $of('COUNT')) . ', 0)',
            'MIN' => $most('LEAST', $of('MIN')),
            'MAX' => $most('GREATEST', $of('MAX')),
            'FIRST_VALUE' => $first($of($name), $of('COUNT', true)),
            'LAST_VALUE' => $first(array_reverse($of($name)), array_reverse($of('COUNT', true))),
            default => throw new PlacementException(PlacementError::FeatureNotSupported, "$name with EXCLUDE: the frame is counted here in pieces."),
        } . ')';
    }

    /** The same window as MySQL would say it where it can: no frame where none is read, no EXCLUDE of what is not there. */
    public static function simple(Plain\Windowed $v): Plain\Windowed
    {
        $frame = $v->function->window->frame;

        if ($frame === null || !in_array($v->function->name, self::FRAMED, true)) {
            return $frame === null ? $v : self::framed($v, null);
        }

        $exclude = $frame->exclude;

        // of a RANGE away from the row the rows without the value still are: each is measured to its equals
        if ($exclude !== null && !$frame->holdsRow() && ($exclude === Exclude::CurrentRow ? $frame->kind !== Frame::RANGE : $frame->kind === Frame::GROUPS)) {
            $exclude = null;
        }

        $kind = $frame->kind;

        if ($kind === Frame::ROWS && $exclude !== null && $exclude !== Exclude::CurrentRow) {
            if ($frame->start !== null || $frame->end !== null) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('EXCLUDE %s from a frame of ROWS; from GROUPS and RANGE it works.', $exclude->value));
            }

            $kind = Frame::GROUPS; // all the rows either way
        }

        // up to the row and its equals: the same in both
        $kind = $kind === Frame::GROUPS && $exclude === null && !$frame->measured() ? Frame::RANGE : $kind;

        return $kind === $frame->kind && $exclude === $frame->exclude ? $v : self::framed($v, new Frame($kind, $frame->start, $frame->end, $exclude));
    }

    private static function byGroups(Plain\Windowed $v): bool
    {
        $frame = $v->function->window->frame;

        return $frame !== null && ($frame->kind === Frame::GROUPS || $frame->kind === Frame::RANGE && $frame->exclude !== null && !$frame->measured() && !self::ranks($v->order[0]->value ?? null));
    }

    private static function ranks(?Plain\Value $key): bool
    {
        return $key instanceof Plain\Column && $key->of instanceof WindowFunction && $key->of->name === 'DENSE_RANK';
    }

    public static function framed(Plain\Windowed $v, ?Frame $frame): Plain\Windowed
    {
        $f = $v->function;
        $window = new Window($f->window->context, $f->window->partition, $f->window->order, $frame);

        return new Plain\Windowed(
            new WindowFunction($f->name, $window, $f->type, $f->arguments, $f->numbers, $f->default, $f->filter, $f->ignoreNulls),
            $v->arguments,
            $v->default,
            $v->partition,
            $v->order,
            $v->filter,
        );
    }

    /** @return list<Plain\Windowed> its rows before this one, $step — the least distance */
    private static function before(Plain\Windowed $v, Frame $frame, int|Span $step): array
    {
        return $frame->start !== null && Frame::side($frame->start) === 0
            ? []
            : [self::framed($v, new Frame($frame->kind, $frame->start, $step instanceof Span ? new Span(0, -$step->microseconds) : -$step))];
    }

    /** @return list<Plain\Windowed> */
    private static function after(Plain\Windowed $v, Frame $frame, int|Span $step): array
    {
        return $frame->end !== null && Frame::side($frame->end) === 0
            ? []
            : [self::framed($v, new Frame($frame->kind, $step, $frame->end))];
    }
}
