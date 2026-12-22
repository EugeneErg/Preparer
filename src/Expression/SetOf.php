<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\ColumnValue;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;

/**
 * What a set expression holds (docs/set.md): its list of values. In queries a set is the number of its bits —
 * the first value 1, the second 2, the third 4 — as MySQL's SET + 0.
 */
final readonly class SetOf
{
    /** @param list<string> $values */
    public function __construct(public array $values)
    {
    }

    public static function of(Expression $expression): ?self
    {
        $of = $expression instanceof Field ? $expression->madeOf() : null;

        if ($of !== null) {
            return self::of($of);
        }

        if ($expression instanceof ValueQuery) {
            return self::of($expression->value);
        }

        $type = match (true) {
            $expression instanceof Field => $expression->columnType(),
            $expression instanceof ColumnValue => $expression->column,
            default => null,
        };

        if ($type !== null && $type->kind === TypeKind::Set && $type->values !== []) {
            return new self($type->values);
        }

        return $expression instanceof Call && str_starts_with($expression->fn->value, 'set_') && $expression->option !== null
            ? self::parse($expression->option) : null;
    }

    public function option(): string
    {
        return json_encode($this->values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function parse(string $option): self
    {
        $values = json_decode($option, true);

        return is_array($values) && $values !== [] && array_is_list($values) ? new self(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : throw new InvalidArgumentException('Not a set: ' . $option), $values)) : throw new InvalidArgumentException('Not a set: ' . $option);
    }

    /**
     * The bits of these values, as a signed decimal of 64 bits: ['a', 'c'] of a, b, c is 5; the 64th value's bit
     * is the sign's. A value not in the list fails.
     *
     * @param list<string>|string $values a list, or MySQL's text: 'a,c'
     */
    public function bits(array|string $values): string
    {
        $values = is_string($values) ? ($values === '' ? [] : explode(',', $values)) : $values;
        $bits = 0;

        foreach ($values as $value) {
            $i = array_search($value, $this->values, true);
            $bits |= $i === false ? throw new InvalidArgumentException(sprintf('"%s" is not a value of the set (%s).', $value, implode(', ', $this->values))) : 1 << $i;
        }

        return (string) $bits;
    }

    /**
     * The values of bits as a database gives them: an unsigned or a signed decimal of 64 bits.
     *
     * @return list<string>
     */
    public function names(string $bits): array
    {
        // the decimal halved down to its bits; a negative one is two's complement: -x is the bits of x - 1 turned over
        $negative = str_starts_with($bits, '-');
        $digits = $negative ? self::minusOne(substr($bits, 1)) : $bits;
        $set = [];

        for ($i = 0; $i < 64; $i++) {
            [$digits, $odd] = $digits === '0' || $digits === '' ? ['0', false] : self::half($digits);
            $set[$i] = $odd !== $negative;
        }

        return array_values(array_filter($this->values, static fn (string $v, int $i): bool => $set[$i] ?? false, ARRAY_FILTER_USE_BOTH));
    }

    /** @return array{string, bool} */
    private static function half(string $digits): array
    {
        $result = '';
        $carry = 0;

        foreach (str_split($digits) as $d) {
            $n = $carry * 10 + (int) $d;
            $result .= intdiv($n, 2);
            $carry = $n % 2;
        }

        return [ltrim($result, '0') === '' ? '0' : ltrim($result, '0'), $carry === 1];
    }

    private static function minusOne(string $digits): string
    {
        $chars = str_split($digits);

        for ($i = count($chars) - 1; $i >= 0; $i--) {
            if ($chars[$i] !== '0') {
                $chars[$i] = (string) ((int) $chars[$i] - 1);

                break;
            }

            $chars[$i] = '9';
        }

        $result = ltrim(implode('', $chars), '0');

        return $result === '' ? '0' : $result;
    }
}
