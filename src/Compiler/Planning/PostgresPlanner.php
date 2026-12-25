<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Compiler\Dialect\PostgresColumns;
use EugeneErg\Preparer\Value\Types;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Expression\Returned;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Compiler;
use EugeneErg\Preparer\Compiler\Dialect\PostgresReading;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\Statement;
use Generator;

/**
 * PostgreSQL does by one query what others need several for, and rolls DDL back: a transaction is all it takes. Besides
 * what it does not do in one.
 *
 * @internal
 */
final class PostgresPlanner extends StandardPlanner
{
    public function __construct(Compiler $compiler, private readonly PostgresReading $reading)
    {
        parent::__construct($compiler);
    }

    public function plan(Statement|CompiledQuery $statement): Plan
    {
        if (self::isOutside($statement)) {
            return new Plan(Transaction::Outside, $statement, $this);
        }

        // its text is known when the table is read
        if (self::isUnknown($statement)) {
            return new Plan(Transaction::Atomic, $statement, $this);
        }

        $compiled = $statement instanceof CompiledQuery ? $statement : $this->compiler->compile($statement);

        return new Plan(count($compiled->statements()) === 1 ? Transaction::Any : Transaction::Atomic, $statement, $this, $compiled);
    }

    public function steps(Statement|CompiledQuery $statement, ?CompiledQuery $compiled, array $bind, bool $inTransaction): Generator
    {
        if ($statement instanceof CallProcedure && $compiled !== null) {
            return yield from $this->called($statement, $compiled->ready($bind, $inTransaction));
        }

        $steps = parent::steps($statement, $compiled, $bind, $inTransaction);

        // in a transaction the database refuses it, and nothing is left
        return $statement instanceof CreateIndex && $statement->concurrently && !$inTransaction
            ? yield from (new BrokenIndex($this->reading, $statement))->around($steps)
            : yield from $steps;
    }

    public function text(Statement|CompiledQuery $statement, ?CompiledQuery $compiled, bool $inTransaction): Generator
    {
        if ($statement instanceof AlterTable && self::isUnknown($statement)) {
            $table = yield from (new SchemaSteps($this->reading))->table($statement->table->getName(), $statement->table->getSchema());
            $statement = $table === null ? $statement : $statement->known($table);
        }

        return yield from parent::text($statement, $compiled, $inTransaction);
    }

    /**
     * The row of CALL is as the database writes values, nothing in it is asked for otherwise: what queries read in another
     * form — an interval, a set — is given back to be read so.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function called(CallProcedure $statement, CompiledQuery $query): Generator
    {
        $answer = yield $query;
        $row = $answer->rows()[0] ?? [];
        $read = [];

        foreach ($statement->returned() as $name => $value) {
            $of = $value->expression;

            if ($of instanceof Returned && is_string($row[$name] ?? null) && !in_array(PostgresColumns::readColumn($of->type, 'x'), ['x', 'CAST(x AS text)'], true)) {
                $read[$name] = AbstractType::of(new Returned($name, $of->type, $row[$name]));
            }
        }

        if ($read !== []) {
            $row = [...$row, ...(yield $this->compiler->compile(new SelectQuery($read)))->rows()[0]];
        }

        return new Result($row === [] ? [] : [Types::row($row, $query->columns)], 0);
    }

    private static function isOutside(Statement|CompiledQuery $statement): bool
    {
        return $statement instanceof CreateIndex && $statement->concurrently || $statement instanceof CreateDatabase || $statement instanceof DropDatabase;
    }

    /**
     * A column's type changed: what kept the old one — a CHECK, an enum — goes with it, so a table not described is
     * read from the database (docs/ddl.md).
     */
    /** The type of the column they are by is to be known: how a date is written. */
    private static function laysPartitions(AlterTable $statement): bool
    {
        return array_filter($statement->partitions, static fn (mixed $p): bool => !$p instanceof Partition) !== [];
    }

    private static function isUnknown(Statement|CompiledQuery $statement): bool
    {
        return $statement instanceof AlterTable && $statement->table->getColumns() === []
            && ($statement->getConverted() !== [] || self::laysPartitions($statement) || array_filter($statement->getColumnChanges(), static fn (ColumnChange $c): bool => $c->type !== null) !== []);
    }
}
