<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Compiler\Dialect\MySqlMessages;
use EugeneErg\Preparer\Query\Unlisten;
use EugeneErg\Preparer\Query\Listen;
use EugeneErg\Preparer\Enum\TableLock;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\Preparer\Compiler\Dialect\MySqlReading;
use EugeneErg\Preparer\Compiler\Dialect\MySqlSpelling;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Compiler\Planning\MySqlPlanner;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Query\Explain;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;

/**
 * MySQL 8.0. The version decides what is available: LATERAL from 8.0.14 (E7 below),
 * VALUES ROW(…) from 8.0.19 (UNION ALL below). FULL JOIN is made of LEFT JOIN and UNION ALL.
 */
final class MySqlCompiler implements Compiler
{
    private ?MySqlPlanner $planner = null;

    /**
     * @param array{int, int} $searchWords the shortest and the longest word the server's full-text indexes keep
     *        (innodb_ft_min_token_size, innodb_ft_max_token_size; docs/search.md)
     * @param bool $inTransaction for a query run in an open transaction: a full-text search reads the text
     *        itself, since the FULLTEXT index sees only committed rows (docs/search.md)
     */
    public function __construct(
        private readonly string $version = '8.0.19',
        private readonly array $searchWords = [3, 84],
        private readonly bool $inTransaction = false,
    ) {
    }

    /** The same compiler for queries run in an open transaction (Connection takes it there itself). */
    public function inTransaction(bool $inTransaction = true): self
    {
        return new self($this->version, $this->searchWords, $inTransaction);
    }

    public function compile(Statement $statement): CompiledQuery
    {
        if ($statement instanceof Listen || $statement instanceof Unlisten) {
            throw MySqlMessages::none();
        }

        if ($statement instanceof LockTable) {
            return $this->locked($statement);
        }

        if ($statement instanceof Explain) {
            return $this->explained($statement);
        }

        if ($statement instanceof CallProcedure && $statement->procedure->out !== []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                'What "%s" gives back is read by another query in MySQL: plan() has them all, compile() has one (docs/plan.md).',
                $statement->procedure->name,
            ));
        }

        return Compilation::compile($statement, new MySqlDatabase($this->version, $this->searchWords, $this->inTransaction));
    }

    /**
     * LOCK TABLES there commits the transaction, and is not held by it. A locking read of the whole table is instead: all
     * its rows, and the places between them where new ones would come (REPEATABLE READ and above, MySqlPlanner).
     */
    private function locked(LockTable $statement): CompiledQuery
    {
        $lock = match ($statement->mode) {
            TableLock::Exclusive => 'UPDATE',
            TableLock::Share => 'SHARE',
            default => throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('LOCK TABLE … IN %s MODE: MySQL holds a table in a transaction by its rows only, EXCLUSIVE or SHARE (docs/locks.md).', $statement->mode->value)),
        };

        return CompiledQuery::ofStatements(array_map(
            // SUM, not COUNT(*): that one with NOWAIT says nothing of a table another has, and holds nothing
            // USE INDEX (): the rows themselves; FOR SHARE by an index with all it needs would leave them free
            static fn (string $table): string => "SELECT SUM(1) FROM $table USE INDEX () FOR $lock" . ($statement->noWait ? ' NOWAIT' : ''),
            array_map(fn (Table $t): string => $this->schema()->name($t->getName(), $t->getSchema()), $statement->tables),
        ));
    }

    private function explained(Explain $explain): CompiledQuery
    {
        $query = $explain->query;

        if ($query instanceof SelectQuery) {
            return $this->compile($query)->after($explain->analyze ? 'EXPLAIN ANALYZE ' : 'EXPLAIN FORMAT=TREE ');
        }

        if ($explain->analyze) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'EXPLAIN ANALYZE in MySQL is of a SELECT only: of a change ask for the plan without analyze (docs/explain.md).');
        }

        if ($query instanceof MergeQuery || $query->getReturning() !== []) {
            throw new PlacementException(PlacementError::FeatureNotSupported, 'In MySQL a MERGE and a change with RETURNING are several queries, each of a plan of its own: explain the change without RETURNING, or its SELECT (docs/explain.md).');
        }

        // the plan of a change has no other form there with as much in it
        return $this->compile($query)->after('EXPLAIN FORMAT=JSON ');
    }

    /** Tables that are not described are read from the database once, and remembered: one compiler is of one database. */
    public function plan(Statement|CompiledQuery $statement): Plan
    {
        $this->planner ??= new MySqlPlanner($this, new MySqlDatabase($this->version, $this->searchWords, true));

        return $this->planner->plan($statement);
    }

    public function __clone()
    {
        $this->planner = null;
    }

    public function schema(): SchemaReading
    {
        return new MySqlReading(new MySqlSpelling($this->version));
    }
}
