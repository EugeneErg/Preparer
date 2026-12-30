<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\AnyValue;
use EugeneErg\Preparer\Expression\Aggregate\ArrayAgg;
use EugeneErg\Preparer\Expression\Aggregate\Avg;
use EugeneErg\Preparer\Expression\Aggregate\BoolAnd;
use EugeneErg\Preparer\Expression\Aggregate\BoolOr;
use EugeneErg\Preparer\Expression\Aggregate\Count;
use EugeneErg\Preparer\Expression\Aggregate\JsonArrayAgg;
use EugeneErg\Preparer\Expression\Aggregate\JsonObjectAgg;
use EugeneErg\Preparer\Expression\Aggregate\Max;
use EugeneErg\Preparer\Expression\Aggregate\Min;
use EugeneErg\Preparer\Expression\Aggregate\Covariance;
use EugeneErg\Preparer\Expression\Aggregate\Mode;
use EugeneErg\Preparer\Expression\Aggregate\Percentile;
use EugeneErg\Preparer\Expression\Aggregate\StdDev;
use EugeneErg\Preparer\Expression\Aggregate\StringAgg;
use EugeneErg\Preparer\Expression\Aggregate\Sum;
use EugeneErg\Preparer\Expression\Aggregate\Variance;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\Exists;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Value\Intervals;
use EugeneErg\Preparer\Enum\Exclude;
use EugeneErg\Preparer\Query\Frame;
use EugeneErg\Preparer\Query\Window;
use EugeneErg\Preparer\Type\MonthsType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * Aggregates, windows, methods: o.count(), SUM(x) OVER (…).
 *
 * @internal
 */
final class CallBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /** WINDOW w AS (…), v AS (w ORDER BY …): each may stand on the ones before it, as the standard says. */
    public function windows(Node $node, Rows $query, Scope $scope): void
    {
        foreach ($this->tree->all($node, 'namedWindow') as $named) {
            $name = $this->tree->unquote($this->tree->token($named, 'name')->value);

            if (isset($scope->windows[strtolower($name)])) {
                throw $this->tree->error($named, sprintf('Two windows are named "%s".', $name));
            }

            $scope->windows[strtolower($name)] = $this->over($this->tree->first($named, 'windowSpec'), $query, $scope);
        }
    }

    private function named(Node|Token $at, string $name, Scope $scope): Window
    {
        return $scope->windows[strtolower($name)] ?? throw $this->tree->error($at, sprintf('No window is named "%s" here: WINDOW %1$s AS (…) stands after HAVING, before ORDER BY.', $name));
    }

    /** (PARTITION BY … ORDER BY … frame), or (w …): of w its partition and order, the rest said here. */
    private function over(Node $node, Rows $query, Scope $scope): Window
    {
        $base = $node->get('base');
        $of = $base instanceof Token ? $this->named($base, $this->tree->unquote($base->value), $scope) : new Window($query);
        $partition = $this->tree->first($node, 'partition', false);
        $order = $this->tree->first($node, 'order', false);
        $frame = $this->tree->first($node, 'frame', false);

        if ($base instanceof Token && ($partition !== null || $order !== null && $of->order !== [] || $of->frame !== null)) {
            throw $this->tree->error($base, match (true) {
                $of->frame !== null => sprintf('%s has a frame, so nothing is added to it: OVER %1$s, without brackets.', $base->value),
                $partition !== null => sprintf('PARTITION BY is of %s itself: here only an ORDER BY it has not, and a frame.', $base->value),
                default => sprintf('%s has an ORDER BY of its own.', $base->value),
            });
        }

        $window = new Window(
            $query,
            $partition === null ? $of->partition : $this->builder->comparisons->each($this->tree->nodes($partition), $scope),
            $order === null ? $of->order : $this->orderItems($order, $scope),
        );

        return $frame === null ? $window : $this->framed($window, $frame, $scope);
    }

    /** @return list<Order> of an ORDER BY */
    public function orderItems(?Node $order, Scope $scope): array
    {
        return array_map(function (Node $item) use ($scope): Order {
            $direction = $item->get('direction');

            return new Order($this->builder->expressions->expr($this->tree->nodes($item)[0], $scope), $direction instanceof Token && strtolower($direction->value) === 'desc', $this->builder->queries->nulls($item));
        }, $this->tree->all($order, 'orderItem'));
    }

    /** name(…) OVER (…): a window of the query being written (docs/queries.md, §3). */
    public function window(Node $node, Scope $scope): Expression
    {
        $name = strtoupper($this->tree->token($node, 'function')->value);
        $query = $scope->query;

        // x.row_number() OVER (…): over the rows of a query x of FROM
        if (($of = $this->tree->first($node, 'rowsOf', false)) !== null) {
            $rows = $this->tree->unquote($this->tree->token($of, 'name')->value);
            $query = $this->builder->names->sourceNamed($node, $rows, $scope);

            if (!$query instanceof Rows) {
                throw $this->tree->error($node, sprintf('"%s" is a table of this query, its windows are over the rows of the query: %s(…) OVER (…). x.row_number() is of a query x of FROM: (FROM orders o WHERE …) x.', $rows, $name));
            }
        }

        if ($query === null) {
            throw $this->tree->error($node, 'Over whose rows? Write x.row_number() OVER (…) of a query x: UPDATE t … FROM (FROM t) x WHERE x.id = t.id.');
        }

        $parts = array_values(array_filter($this->tree->nodes($node), static fn (Node $n): bool => $n->name !== 'rowsOf'));
        $over = $parts[count($parts) - 1];
        $filter = $this->tree->first($node, 'filter', false);
        $arguments = array_slice($parts, 0, $filter === null ? -1 : -2);

        if ($filter !== null && !in_array($name, ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
            throw $this->tree->error($filter, sprintf('FILTER is for COUNT, SUM, AVG, MIN and MAX: %s is of every row.', $name));
        }

        $nulls = $node->get('nulls');
        $ignore = $nulls instanceof Token && strtolower($nulls->value[0]) === 'i';

        if ($nulls instanceof Token && !in_array($name, ['LAG', 'LEAD', 'FIRST_VALUE', 'LAST_VALUE', 'NTH_VALUE'], true)) {
            throw $this->tree->error($nulls, sprintf('IGNORE NULLS is for LAG, LEAD, FIRST_VALUE, LAST_VALUE and NTH_VALUE, not %s.', $name));
        }

        $filter = $filter === null ? null : $this->builder->expressions->expr($this->tree->nodes($filter)[0], $scope);
        $window = $over->name === 'windowSpec'
            ? $this->over($over, $query, $scope)
            : $this->named($over, $this->tree->unquote($this->tree->token($over, 'name')->value), $scope);

        if ($of !== null) {
            $window = new Window($query, $window->partition, $window->order, $window->frame); // of WINDOW w AS (…), too
        }

        $values = $this->builder->comparisons->each($arguments, $scope);
        $integer = function (int $i, int $default) use ($arguments, $values, $name): int {
            if (!isset($values[$i])) {
                return $default;
            }

            return $values[$i] instanceof Literal && is_int($values[$i]->value)
                ? $values[$i]->value
                : throw $this->tree->error($arguments[$i], sprintf('%s takes a whole number here.', $name));
        };
        $arity = ['ROW_NUMBER' => [0, 0], 'RANK' => [0, 0], 'DENSE_RANK' => [0, 0], 'PERCENT_RANK' => [0, 0], 'CUME_DIST' => [0, 0],
            'NTILE' => [1, 1], 'LAG' => [1, 3], 'LEAD' => [1, 3], 'FIRST_VALUE' => [1, 1], 'LAST_VALUE' => [1, 1], 'NTH_VALUE' => [2, 2],
            'COUNT' => [0, 1], 'SUM' => [1, 1], 'AVG' => [1, 1], 'MIN' => [1, 1], 'MAX' => [1, 1]][$name] ?? [0, 0];

        if (count($values) < $arity[0] || count($values) > $arity[1] || ($node->get('star') !== null && $name !== 'COUNT')) {
            throw $this->tree->error($node, sprintf('%s takes %s argument(s).', $name, $arity[0] === $arity[1] ? $arity[0] : $arity[0] . '–' . $arity[1]));
        }

        $type = $values[0] ?? null;

        return match ($name) {
            'ROW_NUMBER', 'RANK', 'DENSE_RANK' => new WindowFunction($name, $window, SqlType::Integer),
            'PERCENT_RANK', 'CUME_DIST' => new WindowFunction($name, $window, SqlType::Float),
            'NTILE' => new WindowFunction($name, $window, SqlType::Integer, [], [max(1, $integer(0, 1))]),
            'LAG', 'LEAD' => new WindowFunction($name, $window, $values[0]->sqlType(), [$values[0]], [$integer(1, 1)], $values[2] ?? null, ignoreNulls: $ignore),
            'NTH_VALUE' => new WindowFunction($name, $window, $values[0]->sqlType(), [$values[0]], [max(1, $integer(1, 1))], ignoreNulls: $ignore),
            'COUNT' => new WindowFunction($name, $window, SqlType::Integer, $type === null ? [] : [$type], filter: $filter),
            'SUM', 'AVG' => new WindowFunction($name, $window, SqlType::Numeric, [$values[0]], filter: $filter),
            default => new WindowFunction($name, $window, $values[0]->sqlType(), [$values[0]], filter: $filter, ignoreNulls: $ignore),
        };
    }

    /** ROWS | RANGE | GROUPS BETWEEN … AND … [EXCLUDE …] */
    private function framed(Window $window, Node $node, Scope $scope): Window
    {
        $unit = strtoupper($this->tree->token($node, 'unit')->value);
        $bounds = array_map(function (Node $bound) use ($unit, $scope): array {
            $text = strtolower((string) preg_replace('/\s+/', ' ', trim($this->tree->token($bound, 'bound')->value)));
            $interval = $this->tree->first($bound, 'interval', false);
            $before = str_ends_with($text, 'preceding');

            if ($interval !== null) {
                return [$this->apart($interval, $before, $scope), null];
            }

            if ($unit !== Frame::RANGE && str_contains($text, '.')) {
                throw $this->tree->error($bound, sprintf('%s are counted in whole numbers.', $unit));
            }

            $number = str_contains($text, '.') ? (float) $text : (int) $text;

            return match (true) {
                $text === 'unbounded preceding' => [null, 'start'],
                $text === 'unbounded following' => [null, 'end'],
                $text === 'current row' => [0, null],
                default => [$before ? -$number : $number, null],
            };
        }, $this->tree->all($node, 'bound'));
        $start = $bounds[0];
        $end = $bounds[1] ?? [0, null]; // ROWS n PRECEDING: up to the current row

        if ($start[1] === 'end' || $end[1] === 'start') {
            throw $this->tree->error($node, 'A frame starts before it ends: UNBOUNDED PRECEDING first, UNBOUNDED FOLLOWING last.');
        }

        $exclude = $node->get('exclude');
        $exclude = $exclude instanceof Token ? Exclude::tryFrom(strtoupper((string) preg_replace('/\s+/', ' ', $exclude->groups['what']))) : null; // NO OTHERS: none

        try {
            if ($unit === Frame::RANGE) {
                return $window->range($start[0], $end[0], $exclude);
            }

            $whole = static fn (int|float|\DateInterval|null $b): ?int => $b === null || is_int($b) ? $b : throw new \InvalidArgumentException(sprintf('%s are counted in whole numbers; by time — RANGE.', $unit));

            return $unit === Frame::ROWS ? $window->rows($whole($start[0]), $whole($end[0]), $exclude) : $window->groups($whole($start[0]), $whole($end[0]), $exclude);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** INTERVAL '7' DAY PRECEDING */
    private function apart(Node $interval, bool $before, Scope $scope): \DateInterval
    {
        $value = $this->builder->intervals->intervalValue($interval, $scope);
        $number = $value->expression instanceof Literal && is_int($value->expression->value) ? $value->expression->value : throw $this->tree->error($interval, 'A bound of a frame is a known interval, not of a column.');

        if ($number < 0) {
            throw $this->tree->error($interval, 'A bound of a frame is not negative: the side is said by PRECEDING and FOLLOWING.');
        }

        $number = $before ? -$number : $number;

        return $value instanceof MonthsType ? Intervals::months($number) : Intervals::duration($number);
    }

    /** o.count(), o.sum(o.total), o.some(…): of the rows attached by CORRELATE, or of a subquery named so. */
    /** {$discount}(o.total, 10) */
    public function userCall(Node $node, Scope $scope): Expression
    {
        $function = $this->tree->object($this->tree->token($node, 'object'));

        if (!$function instanceof DbFunction) {
            throw $this->tree->error($node, $function instanceof DbProcedure ? 'A procedure is a statement of its own: CALL {$p}(…) (docs/routines.md).' : 'Only a DbFunction is called: {$f}(…) (docs/routines.md).');
        }

        try {
            return $function(...array_map(fn (Node $a): AbstractType => AbstractType::of($this->builder->expressions->expr($a, $scope)), $this->tree->nodes($node)))->expression;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    public function rowsCall(Node $node, Scope $scope): Expression
    {
        $name = $this->tree->unquote($this->tree->tokens($node, 'name')[0]->value);
        $member = $this->tree->nodes($node)[0];
        $inner = $this->tree->tokens($node, 'name')[1] ?? null;
        $rows = ($inner === null
            ? $scope->rowsOf($this->builder->names->sourceNamed($node, $name, $scope))
            : $this->builder->names->sourceInside($node, $name, $name = $this->tree->unquote($inner->value), $scope)[1]) ?? throw $this->tree->error($node, sprintf(
            '"%s" is joined, its rows are those of this query: COUNT(*), SUM(…). The rows of each row are attached by CORRELATE %1$s ON ….',
            $name,
        ));

        return $this->method($rows, $this->tree->unquote($this->tree->token($member, 'name')->value), $member, $scope);
    }

    /** COUNT(*), SUM(x)… without an object: an aggregate of the query being written. */
    public function call(Node $node, Scope $scope): Expression
    {
        $query = $scope->query ?? throw $this->tree->error($node, 'Whose rows are counted? Write x.count(), x.sum(x.total) of a source x: CORRELATE orders x ON …, or in UPDATE … FROM orders x.');
        $function = strtolower($this->tree->token($node, 'function')->value);
        $argument = array_values(array_filter($this->tree->nodes($node), static fn (Node $n): bool => !in_array($n->name, ['separator', 'order', 'filter', 'withinGroup'], true)))[0] ?? null;
        $filter = $this->tree->first($node, 'filter', false);
        $filter = $filter === null ? null : $this->builder->expressions->expr($this->tree->nodes($filter)[0], $scope);
        $value = $argument === null ? null : $this->builder->expressions->expr($argument, $scope);
        $distinct = $node->get('distinct') !== null;

        $standard = ['string_agg' => "LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …)", 'group_concat' => "LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …)",
            'bool_and' => 'EVERY(x)', 'bool_or' => 'SOME(x)', 'stddev' => 'STDDEV_SAMP(x)', 'variance' => 'VAR_SAMP(x)'][$function] ?? null;

        if ($standard !== null) {
            $this->tree->canonical($node, $standard);
        }

        $within = $this->tree->first($node, 'withinGroup', false);
        $others = $node->get('separatorWord') === null ? $this->tree->all($node, 'separator') : [];

        if ($function === 'count' && $others !== [] && $value !== null && $this->tree->first($node, 'order', false) === null) {
            return $this->count($node, $query, [$value, ...array_map(fn (Node $n): Expression => $this->builder->expressions->expr($this->tree->nodes($n)[0], $scope), $others)], $distinct, $filter);
        }

        if (count($others) > 1) {
            throw $this->tree->error($node, strtoupper($function) . ' takes fewer values.');
        }

        if ($function === 'median') {
            throw $this->tree->error($node, 'Write PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY x) (one spelling per operation: docs/syntax.md, C5).');
        }

        if ($function === 'percentile_cont' || $function === 'percentile_disc') {
            $items = $within === null ? [] : $this->tree->all($this->tree->first($within, 'order', false), 'orderItem');

            if (count($items) !== 1 || $distinct || $this->tree->first($node, 'separator', false) !== null || $this->tree->first($node, 'order', false) !== null) {
                throw $this->tree->error($node, sprintf('%s(0.5) WITHIN GROUP (ORDER BY x): the fraction, then the one value it is of.', strtoupper($function)));
            }

            $direction = $items[0]->get('direction');

            return $this->percentile(
                $node,
                $query,
                new Order($this->builder->expressions->expr($this->tree->nodes($items[0])[0], $scope), $direction instanceof Token && strtolower($direction->value) === 'desc'),
                $value,
                $function === 'percentile_cont',
                $filter,
            );
        }

        if ($function === 'mode') {
            $items = $within === null ? [] : $this->orderItems($this->tree->first($within, 'order'), $scope);

            return $value === null && count($items) === 1
                ? new Mode($query, $items[0], $filter)
                : throw $this->tree->error($node, 'The most frequent value: MODE() WITHIN GROUP (ORDER BY x).');
        }

        if (in_array(strtoupper($function), Covariance::ALL, true)) {
            $other = $this->tree->first($node, 'separator', false);

            return $value !== null && $other !== null && !$distinct && $node->get('separatorWord') === null && $this->tree->first($node, 'order', false) === null
                ? new Covariance($query, strtoupper($function), $value, $this->builder->expressions->expr($this->tree->nodes($other)[0], $scope), $filter)
                : throw $this->tree->error($node, sprintf(str_starts_with($function, 'regr_') ? '%s takes what depends and what it depends on: %1$s(y, x).' : '%s takes two values: %1$s(a, b).', strtoupper($function)));
        }

        if ($within !== null && $function !== 'listagg') {
            throw $this->tree->error($within, 'WITHIN GROUP is for LISTAGG, MODE, PERCENTILE_CONT and PERCENTILE_DISC.');
        }

        if ($function === 'listagg') {
            if ($this->tree->first($node, 'order', false) !== null || $node->get('separatorWord') !== null) {
                throw $this->tree->error($node, "LISTAGG takes its order after it: LISTAGG(x, ', ') WITHIN GROUP (ORDER BY …).");
            }

            $separator = $this->tree->first($node, 'separator', false);
            $text = $separator === null ? new Literal('') : $this->builder->expressions->expr($this->tree->nodes($separator)[0], $scope);

            if (!$text instanceof Literal || !is_string($text->value)) {
                throw $this->tree->error($node, "LISTAGG takes its separator as text: LISTAGG(x, ', ').");
            }

            $order = $within === null ? [] : $this->orderItems($this->tree->first($within, 'order'), $scope);

            return new StringAgg($query, $value ?? throw $this->tree->error($node, 'LISTAGG needs a value.'), $text->value, $order, $distinct, $filter);
        }

        // RANGE_AGG(r): the multirange of the group's ranges or multiranges (docs/ranges.md)
        if ($function === 'range_agg') {
            if ($distinct || $this->tree->first($node, 'order', false) !== null || $this->tree->first($node, 'separator', false) !== null) {
                throw $this->tree->error($node, 'RANGE_AGG takes one range or multirange: no DISTINCT, ORDER BY or separator.');
            }

            $of = $value === null ? null : \EugeneErg\Preparer\Expression\RangeOf::of($value);

            return new \EugeneErg\Preparer\Expression\Aggregate\RangeAgg($query, $value ?? throw $this->tree->error($node, 'RANGE_AGG needs a value.'),
                $of ?? throw $this->tree->error($node, 'RANGE_AGG takes a range or a multirange.'), $filter);
        }

        if ($function === 'array_agg') {
            $order = $this->orderItems($this->tree->first($node, 'order', false), $scope);
            $value ?? throw $this->tree->error($node, 'ARRAY_AGG needs a value.');

            return $this->arrayAgg($node, $query, $value, $order, $distinct, $filter);
        }

        if (in_array($function, ['string_agg', 'group_concat'], true)) {
            $separator = $this->tree->first($node, 'separator', false);
            $text = $separator === null ? ($function === 'group_concat' ? new Literal(',') : null) : $this->builder->expressions->expr($this->tree->nodes($separator)[0], $scope);

            if (!$text instanceof Literal || !is_string($text->value)) {
                throw $this->tree->error($node, 'STRING_AGG takes its separator as text: string_agg(x, \', \' ORDER BY …).');
            }

            $order = $this->orderItems($this->tree->first($node, 'order', false), $scope);

            return new StringAgg($query, $value ?? throw $this->tree->error($node, 'STRING_AGG needs a value.'), $text->value, $order, $distinct, $filter);
        }

        if ($this->tree->first($node, 'separator', false) !== null || $this->tree->first($node, 'order', false) !== null) {
            throw $this->tree->error($node, strtoupper($function) . ' takes one value: a separator and ORDER BY are for STRING_AGG.');
        }

        return $this->aggregate($function, $query, $value, $distinct, $node, $filter);
    }

    /** @param non-empty-list<Expression> $values */
    private function count(Node $node, Rows $query, array $values, bool $distinct, ?Expression $filter): Count
    {
        try {
            return new Count($query, $values[0], $distinct, $filter, array_slice($values, 1));
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** @param list<Order> $order */
    private function arrayAgg(Node $node, Rows $query, Expression $value, array $order, bool $distinct, ?Expression $filter): ArrayAgg
    {
        try {
            return new ArrayAgg($query, ArrayOf::ofElement($value)->held($value), ArrayOf::ofElement($value), $order, $distinct, $filter);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function percentile(Node $node, Rows $query, Order $order, ?Expression $fraction, bool $continuous, ?Expression $filter = null): Percentile
    {
        if (!$fraction instanceof Literal || !is_int($fraction->value) && !is_float($fraction->value)) {
            throw $this->tree->error($node, 'The fraction of a percentile is a number from 0 to 1: 0.5 is the median.');
        }

        try {
            return new Percentile($query, $order, (float) $fraction->value, $continuous, $filter);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    private function aggregate(string $function, Rows $query, ?Expression $value, bool $distinct, Node $node, ?Expression $filter = null): Expression
    {
        if ($function !== 'count' && $value === null) {
            throw $this->tree->error($node, strtoupper($function) . ' needs a value.');
        }

        if ($function === 'count') {
            return new Count($query, $value, $distinct, $filter);
        }

        $value ??= new Literal(0);

        return match ($function) {
            'sum' => new Sum($query, $value, $distinct, $filter),
            'avg' => new Avg($query, $value, $distinct, $filter),
            'min' => new Min($query, $value, false, $filter),
            'max' => new Max($query, $value, false, $filter),
            'bool_and', 'every' => new BoolAnd($query, $value, false, $filter),
            'bool_or', 'some' => new BoolOr($query, $value, false, $filter),
            'bit_and', 'bit_or', 'bit_xor' => $this->builder->bits->aggregate($node, $function, $query, $value, $filter),
            'any_value' => new AnyValue($query, $value, $filter),
            'stddev', 'stddev_samp', 'stddev_pop' => new StdDev($query, $value, $filter, $function === 'stddev_pop'),
            'variance', 'var_samp', 'var_pop' => new Variance($query, $value, $filter, $function === 'var_pop'),
            default => throw $this->tree->error($node, 'Unknown aggregate ' . $function . '.'),
        };
    }

    public function method(Rows $object, string $name, Node $member, Scope $scope): Expression
    {
        $arguments = $this->builder->comparisons->each(array_values(array_filter(
            $this->tree->nodes($member),
            static fn (Node $n): bool => !in_array($n->name, ['order', 'withinGroup', 'filter'], true),
        )), $scope);
        $distinct = $member->get('distinct') !== null;
        $order = $this->tree->first($member, 'order', false);
        $within = $this->tree->first($member, 'withinGroup', false);
        $filter = $this->tree->first($member, 'filter', false);
        $filter = $filter === null ? null : $this->builder->expressions->expr($this->tree->nodes($filter)[0], $scope);
        $lower = strtolower($name);

        if ($distinct && !in_array($lower, ['count', 'sum', 'avg', 'array_agg', 'listagg'], true)
            || $order !== null && !in_array($lower, ['array_agg', 'json_arrayagg'], true)
            || $within !== null && $lower !== 'listagg'
            || $filter !== null && in_array($lower, ['exists', 'every', 'some'], true)) {
            throw $this->tree->error($member, sprintf('%s takes no %s.', $lower, match (true) {
                $within !== null => 'WITHIN GROUP: that is o.listagg(o.x, \', \') WITHIN GROUP (ORDER BY …)',
                $order !== null => 'ORDER BY: that is for array_agg and json_arrayagg',
                $distinct => 'DISTINCT',
                default => 'FILTER: its condition is in the brackets',
            }));
        }

        if ($lower === 'array_agg' && count($arguments) === 1) {
            return $this->arrayAgg($member, $object, $arguments[0], $this->orderItems($order, $scope), $distinct, $filter);
        }

        if ($lower === 'listagg' && in_array(count($arguments), [1, 2], true)) {
            $text = $arguments[1] ?? new Literal('');

            return $text instanceof Literal && is_string($text->value)
                ? new StringAgg($object, $arguments[0], $text->value, $within === null ? [] : $this->orderItems($this->tree->first($within, 'order'), $scope), $distinct, $filter)
                : throw $this->tree->error($member, "listagg takes its separator as text: o.listagg(o.x, ', ').");
        }

        if (in_array($lower, ['string_agg', 'group_concat'], true)) {
            $this->tree->canonical($member, "o.listagg(o.x, ', ') WITHIN GROUP (ORDER BY …)");
        }

        if (strtolower($name) === 'exists') {
            return new Exists($object);
        }

        if (in_array(strtolower($name), ['every', 'some'], true)) {
            if (count($arguments) !== 1) {
                throw $this->tree->error($member, ucfirst(strtolower($name)) . ' takes one condition.');
            }

            $condition = new BooleanType($arguments[0]);

            return (strtolower($name) === 'every' ? $object->every($condition) : $object->some($condition))->expression;
        }

        // o.json_arrayagg(JSON_OBJECT('id' VALUE o.id)), o.json_objectagg(o.code, o.total)
        if (strtolower($name) === 'json_arrayagg' && count($arguments) === 1) {
            return new JsonArrayAgg($object, $arguments[0], $this->orderItems($order, $scope), filter: $filter);
        }

        if (strtolower($name) === 'json_objectagg' && count($arguments) === 2) {
            return new JsonObjectAgg($object, $arguments[0], $arguments[1], $filter);
        }

        // as in objects: $o->median($x), $o->percentileCont($x, 0.9)
        if (in_array(strtolower($name), ['median', 'percentile_cont', 'percentile_disc'], true)) {
            $median = strtolower($name) === 'median';

            if (count($arguments) !== ($median ? 1 : 2)) {
                throw $this->tree->error($member, $median ? 'median takes one value: o.median(o.total).' : sprintf('%s takes the value and the fraction: o.%1$s(o.total, 0.9).', strtolower($name)));
            }

            return $this->percentile($member, $object, new Order($arguments[0]), $arguments[1] ?? new Literal(0.5), strtolower($name) !== 'percentile_disc', $filter);
        }

        if (strtolower($name) === 'mode' && count($arguments) === 1) {
            return new Mode($object, new Order($arguments[0]), $filter);
        }

        if (in_array(strtoupper($name), Covariance::ALL, true) && count($arguments) === 2) {
            return new Covariance($object, strtoupper($name), $arguments[0], $arguments[1], $filter);
        }

        if ($lower === 'count' && count($arguments) > 1) {
            return $this->count($member, $object, $arguments, $distinct, $filter);
        }

        return $this->aggregate(strtolower($name), $object, $arguments[0] ?? null, $distinct, $member, $filter);
    }
}
