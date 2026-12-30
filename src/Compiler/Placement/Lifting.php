<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Enum\SetOperator;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\WindowFunction;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Values;

/**
 * Values a query gives to the ones around it, as columns of its own (docs/placement.md, П2, П5).
 *
 * @internal
 */
final class Lifting
{
    public function __construct(private readonly Unwinding $unwinding)
    {
    }

    /** The column under which $child gives a value to its parent, lifting it if needed (П2). */
    public function lift(Node $child, Field|Aggregate|WindowFunction $value): Plain\Column
    {
        $query = $child->query();
        $what = match (true) {
            $value instanceof Field => sprintf('Field "%s"', $value->name),
            $value instanceof Aggregate => 'An aggregate',
            default => 'A window function',
        };

        if ($query->distinct && $this->userAlias($query, $value) === null) {
            throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, $what . ' is lifted through DISTINCT.');
        }

        if (Walk::aggregates($query) && !$this->isGrouped($child, $value)) {
            throw new PlacementException(PlacementError::LiftThroughDistinctOrGroup, $what . ' is lifted through GROUP BY.');
        }

        return $this->ask($child, $value);
    }

    public function ask(Node $child, Expression $expression, ?Plain\Value $value = null): Plain\Column
    {
        // the WITH body gives it to every reader
        return new Plain\Column($expression, $child->place, $this->give($child->sharedWith ?? $child, $expression, $value));
    }

    /** The name under which $child gives the value: the one in its list, or a new one. */
    private function give(Node $child, Expression $expression, ?Plain\Value $value): string
    {
        // A grouped copy for an aggregate has no select list of its own to reuse.
        $alias = $this->onlyAsked($child) ? null : $this->userAlias($child->query(), $expression, $child);

        if ($alias !== null) {
            $child->read = true;

            return $alias;
        }

        // A column reached two ways (a source and its handle from of()) is one column.
        $node = $expression instanceof Field ? $this->unwinding->tree->find($child, $expression->source) : null;
        $identity = $node === null
            ? (string) $expression->identity()
            : 'column#' . spl_object_id($node) . '.' . $expression->name . '@' . ($expression->part ?? '');

        if (!isset($child->columns[$identity])) {
            $value ??= $this->unwinding->values->at($child, $expression);
            $child->columns[$identity] = ['c' . ++$child->columnCounter, $value];
        }

        return $child->columns[$identity][0];
    }

    public function ofUnion(Node $union, Field $field): Plain\Value
    {
        /** @var Union $source */
        $source = $union->source;
        $column = new Plain\Column($field, $union->place, $field->name);

        if ($source->getOperator() !== SetOperator::Union) {
            return $column; // every column is there; Union::field() checked the name
        }

        $selectedBy = array_keys(array_filter(
            $source->parts,
            static fn (Rows $part): bool => isset($part->getSelect()[$field->name]),
        ));

        if ($field->part === null ? $selectedBy === [] : !in_array($field->part - 1, $selectedBy, true)) {
            throw new PlacementException(PlacementError::NoSuchUnionColumn, sprintf('Column "%s".', $field->name));
        }

        if ($source->distinct && ($field->part !== null || count($selectedBy) !== count($source->parts))) {
            throw new PlacementException(PlacementError::AutoColumnInDistinctUnion, sprintf('Column "%s".', $field->name));
        }

        $union->unionColumns[$field->name] ??= $field->type;

        if ($field->part === null) {
            return $column;
        }

        $union->unionKey = true;

        return new Plain\OfPart($field, $column, new Plain\Column($field, $union->place, 'k'), $field->part);
    }

    /** A query grouped for its parent, whose own select list and order are of single rows: it gives only what is asked of it. */
    public function onlyAsked(Node $q): bool
    {
        return $q->groupedForParent && ($q->originalOf !== null || !Walk::aggregates($q->query()));
    }

    /**
     * The same value as seen from $scope: by structure, or a column of one node reached two ways — the
     * source itself and its handle from of().
     */
    private function sameValue(Node $scope, Expression $a, Expression $b): bool
    {
        if ($a->identity() === $b->identity()) {
            return true;
        }

        if ($a instanceof Field && $b instanceof Field) {
            return $a->name === $b->name && $a->part === $b->part && $this->unwinding->tree->find($scope, $a->source) === $this->unwinding->tree->find($scope, $b->source);
        }

        if ($a instanceof Aggregate && $b instanceof Aggregate) {
            [$ours, $theirs] = [$a->parts(), $b->parts()];
            $order = static fn (Order $o): array => [$o->descending, $o->nulls()];

            return $a::class === $b::class && $a->distinct === $b->distinct && $a->manner() === $b->manner()
                && ($a->value === null) === ($b->value === null) && ($a->filter === null) === ($b->filter === null) && count($ours) === count($theirs)
                && array_map($order, $a->sorted()) === array_map($order, $b->sorted())
                && array_filter($ours, fn (Expression $e, int $i): bool => !$this->sameValue($scope, $e, $theirs[$i]), ARRAY_FILTER_USE_BOTH) === []
                && $this->unwinding->tree->find($scope, $a->context) === $this->unwinding->tree->find($scope, $b->context);
        }

        return false;
    }

    /** @param Node|null $node where fields are resolved: a handle from of() and its original are one column */
    private function userAlias(Rows $query, Expression $expression, ?Node $node = null): ?string
    {
        foreach ($query->getSelect() as $alias => $value) {
            if ($node === null ? $value->expression->identity() === $expression->identity() : $this->sameValue($node, $value->expression, $expression)) {
                return (string) $alias;
            }
        }

        return null;
    }

    /** Values of $q's own scope must be grouped when $q collapses its rows (П5, Р4). */
    public function isGrouped(Node $q, Expression $expression): bool
    {
        foreach ($q->query()->getGroupBy() as $group) {
            if ($this->sameValue($q, $group->expression, $expression)) {
                return true;
            }
        }

        if ($expression instanceof WindowFunction) {
            // Computed after grouping in its own query; from deeper down, it would pass through it ungrouped.
            $home = $this->unwinding->tree->find($q, $expression->window->context);

            return $home === null || $home === $q || $home === $q->originalOf || !$q->isAncestorOrSelfOf($home);
        }

        if ($expression instanceof Field) {
            $owner = $this->unwinding->tree->find($q, $expression->source)?->parent;

            // A value from outside $q is a constant for its rows; an unknown source fails later with E2.
            return $owner === null || !$q->isAncestorOrSelfOf($owner);
        }

        return match (true) {
            $expression instanceof FunctionCall => $expression->arguments->all(
                fn (Expression $a): bool => $this->isGrouped($q, $a),
            ),
            default => true,
        };
    }
}
