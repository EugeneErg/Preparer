<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\TimeUnit;
use EugeneErg\Preparer\Type\TimeType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Minus;
use EugeneErg\Preparer\Expression\Function\Not;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\DurationType;
use EugeneErg\Preparer\Type\IntervalType;
use EugeneErg\Preparer\Type\MixedType;
use EugeneErg\Preparer\Type\MonthsType;
use EugeneErg\Preparer\Type\NumericType;

/**
 * INTERVAL and counting with dates.
 *
 * @internal
 */
final class IntervalBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /** The INTERVAL under a term of + or -, when the term is just one. */
    public function intervalOf(Node $node): ?Node
    {
        while (in_array($node->name, ['product', 'unary'], true) && count($this->tree->nodes($node)) === 1 && $node->get('minus') === null) {
            $node = $this->tree->nodes($node)[0];
        }

        return $node->name === 'interval' ? $node : null;
    }

    /** @return array{Expression, TimeUnit} */
    public function interval(Node $node, Scope $scope, bool $negative): array
    {
        $text = $node->get('text');

        if ($text instanceof Token) {
            $this->tree->canonical($text, "INTERVAL '1' DAY");
            $amount = new Literal(($negative ? -1 : 1) * (int) $text->groups['amount']);
            $unit = $text->groups['unit'];
        } else {
            $amount = $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope);
            $unitToken = $this->tree->token($node, 'unit');
            $unit = $unitToken->value;

            // INTERVAL '1' DAY of the standard (WEEK and QUARTER are ours); an expression in parentheses is ours too
            if ($amount instanceof Literal && is_string($amount->value) && preg_match('/^\s*-?\d+\s*$/', $amount->value)) {
                $amount = new Literal((int) $amount->value);
            } elseif ($amount instanceof Literal) {
                $this->tree->canonical($node, "INTERVAL '1' DAY");
            }

            if (str_ends_with(strtolower($unit), 's')) {
                $this->tree->canonical($unitToken, "INTERVAL '2' " . strtoupper(rtrim($unit, 'sS')));
            }

            $amount = $negative ? ($amount instanceof Literal && is_int($amount->value) ? new Literal(-$amount->value) : new Minus(new Literal(0), $amount)) : $amount;
        }

        return [$amount, TimeUnit::from(rtrim(strtolower($unit), 's'))];
    }

    /**
     * Arithmetic of intervals: date ± interval, date − date (a duration), interval ± interval, interval × or ÷ a
     * number — by the types' own methods, so months stay whole and durations exact. Null for other values.
     */
    public function intervalArithmetic(Node $at, Expression $left, string $op, Expression $right): ?Expression
    {
        $a = AbstractType::of($left);
        $b = AbstractType::of($right);

        try {
            if ($a instanceof DateTimeType && ($b instanceof MonthsType || $b instanceof DurationType || $b instanceof IntervalType) && in_array($op, ['+', '-'], true)) {
                return ($op === '+' ? $a->plus($b) : $a->minus($b))->expression;
            }

            if (($a instanceof MonthsType || $a instanceof DurationType || $a instanceof IntervalType) && $b instanceof DateTimeType && $op === '+') {
                return $b->plus($a)->expression;
            }

            // months and time meet, or a mixed interval: a mixed interval
            if (self::isInterval($a) && self::isInterval($b) && ($a instanceof IntervalType || $b instanceof IntervalType || $a::class !== $b::class) && in_array($op, ['+', '-'], true)) {
                $mixed = $a instanceof IntervalType ? $a : new IntervalType(IntervalType::code($a));

                return ($op === '+' ? $mixed->plus($b) : $mixed->minus($b))->expression;
            }

            if ($a instanceof IntervalType) {
                return match (true) {
                    $b instanceof NumericType && $op === '*' => $a->times($b)->expression,
                    $op === '/' => throw $this->tree->error($at, 'A mixed interval is not divided: half of 1 month 1 day has no answer.'),
                    default => throw $this->intervalMistake($at, $a, $op, $b),
                };
            }

            if ($a instanceof NumericType && $b instanceof IntervalType && $op === '*') {
                return $b->times($a)->expression;
            }

            if ($a instanceof TimeType && ($b instanceof MonthsType || $b instanceof IntervalType) || $b instanceof TimeType && $a instanceof MonthsType) {
                throw $this->tree->error($at, 'A time of day has no months: it is moved by hours, minutes and seconds.');
            }

            if ($a instanceof TimeType && $b instanceof DurationType && in_array($op, ['+', '-'], true)) {
                return ($op === '+' ? $a->plus($b) : $a->minus($b))->expression;
            }

            if ($a instanceof DurationType && $b instanceof TimeType && $op === '+') {
                return $b->plus($a)->expression;
            }

            if ($a instanceof TimeType && $b instanceof TimeType && $op === '-') {
                return $a->since($b)->expression;
            }

            if ($op !== '||' && ($a instanceof TimeType && !$b instanceof MixedType || $b instanceof TimeType && !$a instanceof MixedType)) {
                throw $this->tree->error($at, "A time of day is moved by hours, minutes and seconds, + INTERVAL '1' HOUR, and another is taken from it: closes - opens.");
            }

            if ($a instanceof DateTimeType && $b instanceof DateTimeType && $op === '-') {
                return $a->since($b)->expression;
            }

            if ($a instanceof MonthsType) {
                return match (true) {
                    $b instanceof MonthsType && $op === '+' => $a->plus($b)->expression,
                    $b instanceof MonthsType && $op === '-' => $a->minus($b)->expression,
                    $b instanceof MonthsType && $op === '/' => $a->divide($b)->expression,
                    $b instanceof NumericType && $op === '*' => $a->times($b)->expression,
                    $b instanceof NumericType && $op === '/' => $a->divide($b)->expression,
                    default => throw $this->intervalMistake($at, $a, $op, $b),
                };
            }

            if ($a instanceof DurationType) {
                return match (true) {
                    $b instanceof DurationType && $op === '+' => $a->plus($b)->expression,
                    $b instanceof DurationType && $op === '-' => $a->minus($b)->expression,
                    $b instanceof DurationType && $op === '/' => $a->divide($b)->expression,
                    $b instanceof NumericType && $op === '*' => $a->times($b)->expression,
                    $b instanceof NumericType && $op === '/' => $a->divide($b)->expression,
                    default => throw $this->intervalMistake($at, $a, $op, $b),
                };
            }

            if ($a instanceof NumericType && ($b instanceof MonthsType || $b instanceof DurationType) && $op === '*') {
                return $b->times($a)->expression;
            }

            if ($b instanceof MonthsType || $b instanceof DurationType || $b instanceof IntervalType) {
                throw $this->intervalMistake($at, $a, $op, $b);
            }

            return null;
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($at, $e->getMessage());
        }
    }

    /** @phpstan-assert-if-true MonthsType|DurationType|IntervalType $type */
    public static function isInterval(AbstractType $type): bool
    {
        return $type instanceof MonthsType || $type instanceof DurationType || $type instanceof IntervalType;
    }

    private function intervalMistake(Node $at, AbstractType $a, string $op, AbstractType $b): SyntaxException
    {
        return $this->tree->error($at, sprintf('%s %s %s: intervals are added to dates and intervals of their family, multiplied and divided by numbers.', self::typeName($a), $op, self::typeName($b)));
    }

    private static function typeName(AbstractType $type): string
    {
        return strtolower(str_replace('Type', '', (new \ReflectionClass($type))->getShortName()));
    }

    public function intervalAmountIsFraction(Node $interval): bool
    {
        $amount = $this->tree->nodes($interval)[0] ?? null;

        return $amount !== null && preg_match("/^\\s*'\\s*-?\\d+\\s*'\\s*$/", $amount->text) !== 1 && str_contains($amount->text, "'");
    }

    /**
     * An INTERVAL of the standard as a value: '2' MONTH, '1-2' YEAR TO MONTH — months; '3' DAY, '1.5' SECOND,
     * '3 04:05:06' DAY TO SECOND — a duration (WEEK and QUARTER are ours); (n) DAY — of an expression.
     */
    public function intervalValue(Node $node, Scope $scope): MonthsType|DurationType
    {
        if (($text = $node->get('text')) instanceof Token) {
            $this->tree->canonical($text, "INTERVAL '1' DAY");
        }

        $unit = strtolower(rtrim($this->tree->token($node, 'unit')->value, 'sS'));
        $to = $node->get('toUnit');
        $to = $to instanceof Token ? strtolower($to->value) : null;
        $amount = $this->builder->expressions->expr($this->tree->nodes($node)[0], $scope);
        $months = ['year' => 12, 'quarter' => 3, 'month' => 1];
        $seconds = ['week' => 604800, 'day' => 86400, 'hour' => 3600, 'minute' => 60, 'second' => 1];

        if (!$amount instanceof Literal || !is_string($amount->value)) {
            if ($to !== null) {
                throw $this->tree->error($node, "An interval of several fields is written as text: INTERVAL '1-2' YEAR TO MONTH.");
            }

            $number = AbstractType::of($amount);

            if (!$number instanceof NumericType) {
                throw $this->tree->error($node, 'INTERVAL (n) DAY takes a number.');
            }

            return isset($months[$unit]) ? MonthsType::fromNumber($number->times($months[$unit])) : DurationType::fromNumber($number->times($seconds[$unit]));
        }

        $text = trim($amount->value);
        $negative = str_starts_with($text, '-');
        $text = ltrim($text, '+-');
        $field = static fn (string $pattern) => preg_match('/^' . $pattern . '$/', $text, $m) === 1 ? $m : null;

        $value = match (true) {
            $to === null && isset($months[$unit]) && ($m = $field('(\\d+)')) !== null => Sql::months((int) $m[1] * $months[$unit]),
            $to === null && isset($seconds[$unit]) && ($m = $field('(\\d+(?:\\.\\d{1,6})?)')) !== null => Sql::seconds($unit === 'second' ? (float) $m[1] : (int) $m[1] * $seconds[$unit]),
            $unit === 'year' && $to === 'month' && ($m = $field('(\\d+)-(\\d+)')) !== null => Sql::months((int) $m[1] * 12 + (int) $m[2]),
            $unit === 'day' && $to !== null && $to !== 'month' && ($m = $field('(\\d+) (\\d+)(?::(\\d+))?(?::(\\d+(?:\\.\\d{1,6})?))?')) !== null
                => Sql::seconds(((int) $m[1] * 86400 + (int) $m[2] * 3600 + (int) ($m[3] ?? 0) * 60) + (float) ($m[4] ?? 0)),
            $unit === 'hour' && $to !== null && $to !== 'month' && ($m = $field('(\\d+):(\\d+)(?::(\\d+(?:\\.\\d{1,6})?))?')) !== null
                => Sql::seconds((int) $m[1] * 3600 + (int) $m[2] * 60 + (float) ($m[3] ?? 0)),
            $unit === 'minute' && $to === 'second' && ($m = $field('(\\d+):(\\d+(?:\\.\\d{1,6})?)')) !== null
                => Sql::seconds((int) $m[1] * 60 + (float) $m[2]),
            default => throw $this->tree->error($node, "Not an interval of the standard: INTERVAL '2' MONTH, '1-2' YEAR TO MONTH, '3' DAY, '3 04:05:06.5' DAY TO SECOND."),
        };

        return $negative ? $value->negate() : $value;
    }
}
