<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\ArrayOf;
use EugeneErg\Preparer\Expression\ArrayQuery;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\ArrayValue;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;

/**
 * ARRAY[…], ARRAY(SELECT …).
 *
 * @internal
 */
final class ArrayBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    /** An array, or a refusal that names where one was wanted. */
    public function array(Node $node, Expression $value): ArrayType
    {
        $type = AbstractType::of($value);

        return $type instanceof ArrayType ? $type : throw $this->tree->error($node, 'An array is wanted here (docs/arrays.md).');
    }

    /** ARRAY[a, b, …]: of the type of its first typed element, else of its values; ARRAY[] — of text, until cast. */
    public function arrayValue(Node $node, Scope $scope): Expression
    {
        $elements = $this->builder->comparisons->each($this->tree->nodes($node), $scope);
        $typed = array_values(array_filter($elements, static fn (Expression $e): bool => !in_array($e->sqlType(), [SqlType::Unknown, SqlType::String], true) || !$e instanceof Literal));

        try {
            $of = $typed === [] || $typed[0]->sqlType() === SqlType::Unknown
                ? ArrayOf::ofValues(array_map(static fn (Expression $e): mixed => $e instanceof Literal ? $e->value : null, $elements))
                : ArrayOf::ofElement($typed[0]);
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }

        return new ArrayValue($of->unlimited(), ...array_map(
            static fn (Expression $e): Expression => $e instanceof Literal && !$e->secret ? new Literal($e->value, $of->elementType()) : $e,
            $elements,
        ));
    }

    /** ARRAY(SELECT x … ORDER BY …): its rows' values in its order; an empty array when there are none. */
    public function arrayQuery(Node $node, Scope $scope): Expression
    {
        $this->tree->onlyInFrom($node, 'CORRELATE orders o ON …, then o.array_agg(o.total ORDER BY o.id): NULL, not an empty array, when there are no rows.');
        $query = $this->builder->queries->query($this->tree->nodes($node)[0], $scope);

        if (!$query instanceof Rows || count($query->getSelect()) !== 1) {
            throw $this->tree->error($node, 'ARRAY(SELECT …) selects one value.');
        }

        try {
            $rows = (new Rows())->from($query);
            $order = array_map(
                static fn (Order $o): array => $o->nulls === null ? [AbstractType::of($o->value), $o->descending] : [AbstractType::of($o->value), $o->descending, $o->nulls],
                $query->getOrderBy(),
            );
            $array = $rows->arrayAgg(array_values($query->getSelect())[0], $order);

            return new ArrayQuery($rows->listed(['a' => $array]), $array->elements());
        } catch (\InvalidArgumentException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    /** @return list<Node>|null the items of ANY (ARRAY[…]) on the right of a comparison */
    public function arrayOf(Node $node): ?array
    {
        $quantified = $this->tree->unwrap($node);

        if ($quantified->name !== 'quantified') {
            return null;
        }

        $inner = $this->tree->nodes($quantified)[0] ?? null;
        $inner = $inner === null ? null : $this->tree->unwrap($inner);

        // (ARRAY[…])::text[], as PostgreSQL writes the list of IN back: the type is that of the items
        while ($inner?->name === 'unary' && array_filter(array_slice($this->tree->nodes($inner), 1), static fn (Node $n): bool => $n->name !== 'pgCast') === []
            && $inner->get('minus') === null) {
            $inner = $this->tree->unwrap($this->tree->nodes($inner)[0]);
        }

        return $inner !== null && $inner->name === 'array' ? $this->tree->nodes($inner) : null;
    }
}
