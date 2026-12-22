<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Expression\Expression;
use InvalidArgumentException;

/**
 * (a, b) > (x, y): the first pair that differs decides. The arguments are the pairs, each compared by the same
 * operator: a > x, b > y.
 */
final readonly class RowOrder extends Predicate implements Operator
{
    private const STRICT = [Less::class => Less::class, LessOrEquals::class => Less::class, Greater::class => Greater::class, GreaterOrEquals::class => Greater::class];

    private const LOOSE = [Less::class => LessOrEquals::class, Greater::class => GreaterOrEquals::class];

    public static function of(Expression ...$pairs): self
    {
        foreach ($pairs as $pair) {
            if (!$pair instanceof FunctionCall || !isset(self::STRICT[$pair::class])) {
                throw new InvalidArgumentException('(a, b) is ordered by numbers, texts and dates: compare the rest one by one.');
            }
        }

        return new self(...$pairs);
    }

    /** @return list<FunctionCall> */
    public function pairs(): array
    {
        return array_values(array_filter($this->arguments->toArray(), static fn (Expression $e): bool => $e instanceof FunctionCall));
    }

    public function operator(): string
    {
        return match ($this->pairs()[0]::class) {
            Less::class => '<',
            LessOrEquals::class => '<=',
            Greater::class => '>',
            default => '>=',
        };
    }

    /** The same without a row: a >= x AND (a > x OR b > y) — its first part is what an index on (a, b) is read by. */
    public function apart(): Expression
    {
        $pairs = $this->pairs();
        $result = $pairs[count($pairs) - 1];

        foreach (array_reverse(array_slice($pairs, 0, -1)) as $pair) {
            $strict = self::STRICT[$pair::class];
            $loose = self::LOOSE[$strict];
            $result = new AllOf(new $loose(...$pair->arguments->toArray()), new AnyOf(new $strict(...$pair->arguments->toArray()), $result));
        }

        return $result;
    }
}
