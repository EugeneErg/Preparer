<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\Selection;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\SetVariable;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use LogicException;

/**
 * Step 1, the same for every database: what the user wrote → an ordinary query (docs/placement.md, §5a). Knows no dialect.
 *
 * @internal
 */
final class Unwind
{
    /** @param \WeakMap<InsertQuery|ModifyingQuery, Plain\Select>|null $made changes made already: what reads their rows */
    public function __construct(private readonly ?\WeakMap $made = null)
    {
    }

    public function statement(Statement $statement): Plain\Statement
    {
        if ($statement instanceof SetVariable) {
            $value = $this->expression($statement->value);

            return new Plain\Statement(
                new Plain\SetVariable($statement->variable->name, $statement->variable->type->type, $value->body instanceof Plain\Value ? $value->body : throw new LogicException('Not a value.')),
                $value->with,
                $value->recursive,
                $value->aliases,
                [],
            );
        }

        $unwinding = $this->begin();
        $body = match (true) {
            $statement instanceof Selection => $unwinding->queries->build($unwinding->tree->tree($statement->query)),
            $statement instanceof InsertQuery => $unwinding->changes->insert($statement),
            $statement instanceof MergeQuery => $unwinding->changes->merge($statement),
            $statement instanceof ModifyingQuery => $unwinding->changes->modify($statement),
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };

        return new Plain\Statement($body, $unwinding->entries->entries(), $unwinding->entries->isRecursive(), $unwinding->aliases->taken(), ResultColumns::of($statement));
    }

    /** An expression over one table, its columns bare: for CHECK, DEFAULT and indexes; over none: the body of a function. */
    public function expression(Expression $expression, ?Table $table = null): Plain\Statement
    {
        $unwinding = $this->begin();
        $scope = $unwinding->tree->tree($table === null ? (new SelectQuery())->listed(['value' => \EugeneErg\Preparer\Type\AbstractType::of($expression)]) : (new SelectQuery())->from($table));

        foreach ($scope->children as $child) {
            $child->place = new Plain\Place();
        }

        return new Plain\Statement($unwinding->values->at($scope, $expression), $unwinding->entries->entries(), $unwinding->entries->isRecursive(), $unwinding->aliases->taken(), []);
    }

    private function begin(): Unwinding
    {
        $aliases = new Aliases();

        return new Unwinding($aliases, new Entries($aliases, $this->made));
    }
}
