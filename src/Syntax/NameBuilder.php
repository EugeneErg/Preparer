<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\UnionPart;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * A name: a column, a source, a property of it, a value taken from a subquery.
 *
 * @internal
 */
final class NameBuilder
{
    public function __construct(private readonly Builder $builder, private readonly Tree $tree)
    {
    }

    public function sourceNamed(Node $node, string $name, Scope $scope): Source
    {
        $sources = $scope->find($name);

        return count($sources) === 1 ? $sources[0] : throw $this->tree->error($node, $sources === []
            ? sprintf('No source named "%s".', $name)
            : sprintf('"%s" names a source in several subqueries: use the objects or other aliases.', $name));
    }

    /** {$object} followed by .column or .method(…) */
    public function reference(Node $node, Scope $scope): Expression
    {
        $object = $this->tree->object($this->tree->token($node, 'object'));
        $members = $this->tree->nodes($node);

        if ($object instanceof AbstractType) {
            return $members === [] ? $object->expression : throw $this->tree->error($node, 'A value has no members.');
        }

        $member = $members[0] ?? throw $this->tree->error($node, 'Write which column: {$table}.name, or a method: {$query}.count().');

        if (count($members) > 1) {
            throw $this->tree->error($node, 'One member after an object: {$table}.name or {$query}.count().');
        }

        $name = $this->tree->unquote($this->tree->token($member, 'name')->value);

        if ($member->name === 'property') {
            return $this->property($object, $name, $node);
        }

        $object = $object instanceof Source ? $scope->rowsOf($object) : null;

        if ($object === null) {
            throw $this->tree->error($node, 'Methods are called on queries and on sources attached by CORRELATE: {$query}.count().');
        }

        return $this->builder->calls->method($object, $name, $member, $scope);
    }

    /** (SELECT …).every(…): the query is built in this scope, so the condition sees its names. */
    public function subqueryValue(Node $node, Scope $scope): Expression
    {
        $written = $this->tree->nodes($node)[0];
        $this->builder->queries->namelessSelect = $this->tree->nodes($written)[0];
        $query = $this->builder->queries->asQuery($this->builder->queries->query($written, $scope));

        try {
            return $query->value()->expression;
        } catch (\LogicException $e) {
            throw $this->tree->error($node, $e->getMessage());
        }
    }

    public function subqueryCall(Node $node, Scope $scope): Expression
    {
        $parts = $this->tree->nodes($node);
        $query = $this->builder->queries->query($parts[0], $scope);

        if (!$query instanceof SelectQuery || count($parts) !== 2 || $parts[1]->name !== 'method') {
            throw $this->tree->error($node, 'Write one method of a query: (SELECT …).every(condition).');
        }

        return $this->builder->calls->method($query, $this->tree->unquote($this->tree->token($parts[1], 'name')->value), $parts[1], $scope);
    }

    public function property(object $object, string $name, Node $node): Expression
    {
        return match (true) {
            $object instanceof Table, $object instanceof View, $object instanceof Recursive => $object->__get($name)->expression,
            $object instanceof Unnest => ($object->column($name) ?? throw $this->tree->error($node, sprintf('UNNEST has no column "%s".', $name)))->expression,
            $object instanceof Union => ($object->all()[$name] ?? throw $this->tree->error($node, sprintf('The union selects no "%s".', $name)))->expression,
            $object instanceof Values => new Field($object, $name, SqlType::Unknown),
            $object instanceof UnionPart => new Field($object->union, $name, SqlType::Unknown, $object->number),
            // A second reading of a query (WITH read twice): its own column, not the first reading's sources.
            $object instanceof SelectQuery && $object->getOrigin() !== null && !$object->isHandle() => new Field(
                $object,
                $name,
                ($object->getSelect()[$name] ?? throw $this->tree->error($node, sprintf('The query selects no "%s".', $name)))->expression->sqlType(),
            ),
            // (FROM orders o …) x: without a list x.total is o.total
            $object instanceof SelectQuery && $object->getSelect() === [] && count($object->getJoins()) === 1 => $this->property($object->getJoins()[0]->source, $name, $node),
            $object instanceof SelectQuery => isset($object->getSelect()[$name]) ? $object->column($name)->expression : throw $this->tree->error($node, sprintf('The query selects no "%s".', $name)),
            default => throw $this->tree->error($node, 'This object has no columns.'),
        };
    }

    /** alias.column, or column alone when the query has one table */
    public function column(Node $node, Scope $scope): Expression
    {
        $names = array_map(fn (Token $t): string => $this->tree->unquote($t->value), $this->tree->tokens($node, 'name'));

        if (count($names) === 2 && $this->builder->changes->conflicting !== null && strtolower($names[0]) === 'excluded') {
            return $this->builder->changes->conflicting->excluded(AbstractType::of($this->property($this->builder->changes->conflicting->into, $names[1], $node)))->expression;
        }

        if (count($names) === 2) {
            return $this->property($this->sourceNamed($node, $names[0], $scope), $names[1], $node);
        }

        $selected = $scope->reading ? $scope->selected[strtolower($names[0])] ?? null : null;

        if ($selected !== null) {
            $own = $selected instanceof Field && strtolower($selected->name) === strtolower($names[0]);

            foreach ($own ? [] : $scope->sources as $source) {
                if (($source instanceof Table && $source->getColumns() !== [] || $source instanceof View) && isset($source->{$names[0]})
                    || array_filter($scope->selected, static fn (Expression $e): bool => in_array($names[0], Walk::columnsOf($e, $source), true)) !== []) {
                    throw $this->tree->error($node, sprintf('"%s" is a column and a name of the select list: write source.%1$s, or name the list\'s otherwise.', $names[0]));
                }
            }

            return $selected;
        }

        if (count($scope->sources) !== 1) {
            throw $this->tree->error($node, sprintf('Column "%s" is ambiguous here: write source.%1$s.', $names[0]));
        }

        return $this->property($scope->sources[0], $names[0], $node);
    }
}
