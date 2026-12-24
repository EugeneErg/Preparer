<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use Closure;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Bits;
use EugeneErg\Preparer\Expression\Cast;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;
use InvalidArgumentException;

/**
 * a & b, a | b, a # b, ~a, a << n, a >> n and BIT_AND, BIT_OR, BIT_XOR (docs/functions.md, Bits).
 *
 * @internal
 */
final class BitsBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function bits(Node $node, Scope $scope): Expression
    {
        $values = $this->tree->nodes($node);
        $result = $this->builder->expressions->expr($values[0], $scope);
        $operators = array_values(array_filter($node->children, static fn (Node|Token $child): bool => $child instanceof Token));

        foreach ($operators as $i => $operator) {
            if ($operator->value === '^') {
                throw $this->tree->error($operator, '^ is XOR in MySQL and a power in PostgreSQL: write a # b or POWER(a, b).');
            }

            if ($operator->value !== $operators[0]->value) {
                throw $this->tree->error($operator, sprintf('%s and %s go in another order in MySQL than in PostgreSQL: say it by brackets.', $operators[0]->value, $operator->value));
            }

            $value = $this->builder->expressions->expr($values[$i + 1], $scope);
            $result = $this->isShift($operator->value, $result, $value)
                ? $this->said($node, fn (): Expression => Bits::of(Bits::OPERATORS[$operator->value], $this->moved($operator->value, $result), $value))
                : $this->builder->comparisons->comparison($node, $operator->value, $result, $value);
        }

        return $result;
    }

    public function not(Node $node, Scope $scope): Expression
    {
        $of = $this->tree->nodes($node)[0];

        // PostgreSQL reads ~(a + b), MySQL (~a) + b
        if (!$this->tree->native && $of->name === 'sum' && ($of->get('op') !== null || $this->tree->nodes($of)[0]->get('op') !== null)) {
            throw $this->tree->error($node, '~ goes in another order in MySQL than in PostgreSQL: say it by brackets, (~a) + b or ~(a + b).');
        }

        return $this->said($node, fn (): Expression => Bits::of(Func::BitNot, $this->builder->expressions->expr($of, $scope)));
    }

    public function aggregate(Node $node, string $function, SelectQuery $query, Expression $value, ?Expression $filter): Expression
    {
        if ($node->get('distinct') !== null) {
            throw $this->tree->error($node, strtoupper($function) . ' takes no DISTINCT.');
        }

        $value = new NumericType($value);
        $filter = $filter === null ? null : new BooleanType($filter);

        return $this->said($node, static fn (): Expression => (match ($function) {
            'bit_and' => $query->bitAnd($value, $filter),
            'bit_or' => $query->bitOr($value, $filter),
            default => $query->bitXor($value, $filter),
        })->expression);
    }

    /** << and >> of ranges and addresses are comparisons. */
    private function isShift(string $operator, Expression $left, Expression $right): bool
    {
        $compared = [SqlType::Range, SqlType::MultiRange, SqlType::Inet];

        return !in_array($operator, ['<<', '>>'], true) || !in_array($left->sqlType(), $compared, true) && !in_array($right->sqlType(), $compared, true);
    }

    /** A shift is written of a bigint: read back, it is the value itself. */
    private function moved(string $operator, Expression $value): Expression
    {
        $of = $value instanceof Call && $value->fn === Func::Cast ? $value->arguments->toArray()[0] : null;

        return $this->tree->native && $of !== null && in_array($operator, ['<<', '>>'], true) && $of->sqlType() === SqlType::Integer
            && $value->identity() === Cast::of($of, ColumnType::bigInt())->identity() ? $of : $value;
    }

    /** @param Closure(): Expression $make */
    private function said(Node $node, Closure $make): Expression
    {
        try {
            return $make();
        } catch (InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }
}
