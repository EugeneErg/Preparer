<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Placement;

use EugeneErg\Preparer\Query\Change;
use EugeneErg\Preparer\Expression\Into;
use EugeneErg\Preparer\Query\Notify;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Query\SetVariable;
use EugeneErg\Preparer\Query\SeveralChanges;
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
    public function __construct(
        private readonly ?\WeakMap $made = null,
        /** @var array{Table, OldRow}|null of a query that reads the rows of a change made already; of a change — another than it says */
        private readonly ?array $old = null,
    ) {
    }

    public function statement(Statement $statement): Plain\Statement
    {
        $statement = $statement instanceof SelectQuery ? $statement->statement() : $statement;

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

        if ($statement instanceof Notify) {
            $message = $this->expression($statement->message);

            return new Plain\Statement(
                new Plain\Notify($statement->channel, $message->body instanceof Plain\Value ? $message->body : throw new LogicException('Not a value.')),
                $message->with,
                $message->recursive,
                $message->aliases,
                [],
            );
        }

        if ($statement instanceof CallProcedure) {
            return $this->call($statement);
        }

        $unwinding = $this->begin();
        $body = match (true) {
            $statement instanceof SelectQuery => $unwinding->queries->build($unwinding->tree->tree($statement->query)),
            $statement instanceof InsertQuery => $unwinding->changes->insert($statement),
            $statement instanceof MergeQuery => $unwinding->changes->merge($statement),
            $statement instanceof ModifyingQuery => $unwinding->changes->modify($statement),
            $statement instanceof SeveralChanges => new Plain\Several(array_map(static fn (ModifyingQuery $c): Plain\Modify => $unwinding->apart()->changes->modify($c), $statement->changes())),
            default => throw new LogicException('Unknown statement ' . $statement::class),
        };

        return new Plain\Statement($body, $unwinding->entries->entries(), $unwinding->entries->isRecursive(), $unwinding->aliases->taken(), ResultColumns::of($statement), $statement instanceof SelectQuery || $statement instanceof Change ? $statement->shape : null);
    }

    /** An expression over one table, its columns bare: for CHECK, DEFAULT and indexes; over none: the body of a function. */
    public function expression(Expression $expression, ?Table $table = null, ?Rows $rows = null): Plain\Statement
    {
        $unwinding = $this->begin();

        if ($table !== null && $rows !== null) {
            $unwinding->aliases->pass($table->getName());
        }

        $scope = $unwinding->tree->tree($table === null ? (new Rows())->listed(['value' => \EugeneErg\Preparer\Type\AbstractType::of($expression)]) : $rows?->listed(['value' => \EugeneErg\Preparer\Type\AbstractType::of($expression)]) ?? (new Rows())->from($table));

        foreach ($scope->children as $child) {
            $child->place = $rows === null ? new Plain\Place() : ($child->source === $table ? new Plain\Place($table->getName()) : $child->place);
        }

        return new Plain\Statement($unwinding->values->at($scope, $expression), $unwinding->entries->entries(), $unwinding->entries->isRecursive(), $unwinding->aliases->taken(), []);
    }

    private function call(CallProcedure $call): Plain\Statement
    {
        $unwinding = $this->begin();
        $values = Into::parameters($call->procedure->name, $call->procedure->in, $call->values);
        $scope = $unwinding->tree->tree((new Rows())->listed(array_map(AbstractType::of(...), $values)));

        foreach ($scope->children as $child) {
            $child->place = new Plain\Place();
        }

        return new Plain\Statement(
            new Plain\Call($call->procedure, array_map(static fn (Expression $value): Plain\Value => $unwinding->values->at($scope, $value), $values)),
            $unwinding->entries->entries(),
            $unwinding->entries->isRecursive(),
            $unwinding->aliases->taken(),
            ResultColumns::of($call),
        );
    }

    private function begin(): Unwinding
    {
        $aliases = new Aliases();
        $unwinding = new Unwinding($aliases, new Entries($aliases, $this->made));
        $unwinding->old = $this->old;

        return $unwinding;
    }
}
