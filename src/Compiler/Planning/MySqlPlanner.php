<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use DateTimeInterface;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\PartitionKind;
use EugeneErg\Preparer\Schema\Partition;
use EugeneErg\Preparer\Compiler\Ddl\MySqlAlterDdl;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\SetConstraints;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\CreateTableLike;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Compiler\Plain;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\Preparer\Query\Change;
use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\Access\MySqlAccess;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Database;
use EugeneErg\Preparer\Compiler\Ddl\MySqlIndexesDdl;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\MySqlMerge;
use EugeneErg\Preparer\Compiler\MySqlReturning;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Exception\QueryException;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Plan\Result;
use EugeneErg\Preparer\Plan\Transaction;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\LockTable;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Value\Types;
use Generator;
use LogicException;
use Throwable;

/**
 * MySQL: RETURNING, MERGE and changes in WITH are several queries (docs/returning.md, docs/merge.md), a function is
 * replaced by dropping it, and DDL is in no transaction.
 *
 * @internal
 */
final class MySqlPlanner extends StandardPlanner
{
    /** @var array<string, Table> tables that are not described, as the database has them */
    private array $known = [];

    /** @param Database $database for queries of an open transaction */
    public function __construct(private readonly MySqlCompiler $mysql, private readonly Database $database)
    {
        parent::__construct($mysql);
    }

    public function plan(Statement|CompiledQuery $statement): Plan
    {
        $statement = $statement instanceof SelectQuery ? $statement->statement() : $statement;

        if ($statement instanceof Statement && self::temporary($statement)) {
            return new Plan(Transaction::Any, $statement, $this, $this->mysql->compile($statement));
        }

        if ($statement instanceof DdlStatement || $statement instanceof AccessStatement) {
            return new Plan(Transaction::Outside, $statement, $this);
        }

        if (self::returns($statement)) {
            $table = self::changed($statement);

            return new Plan($statement instanceof InsertQuery && $table->getColumns() !== [] && MySqlReturning::onlyNumber($statement, $table) ? Transaction::Any : Transaction::Atomic, $statement, $this);
        }

        // a statement in PostgreSQL, done or not; here each one in it is by itself
        if ($statement instanceof CallProcedure || $statement instanceof MergeQuery) {
            return new Plan(Transaction::Atomic, $statement, $this);
        }

        try {
            return new Plan(Transaction::Any, $statement, $this, $statement instanceof CompiledQuery ? $statement : $this->mysql->compile($statement));
        } catch (PlacementException $e) {
            // a change in WITH: no one statement does it
            return $e->error === PlacementError::ReturningNotSupported ? new Plan(Transaction::Atomic, $statement, $this) : throw $e;
        }
    }

    /** Refused by itself, or made and dropped without a commit of the transaction open; ROLLBACK does not undo it (docs/ddl.md). */
    private static function temporary(Statement|CompiledQuery $statement): bool
    {
        return $statement instanceof SetConstraints || ($statement instanceof CreateTable || $statement instanceof CreateTableAs || $statement instanceof CreateTableLike || $statement instanceof DropTable) && $statement->temporary;
    }

    public function steps(Statement|CompiledQuery $statement, ?CompiledQuery $compiled, array $bind, bool $inTransaction): Generator
    {
        if ($statement instanceof DdlStatement || $statement instanceof AccessStatement) {
            if ($inTransaction && !self::temporary($statement)) {
                throw new LogicException(sprintf(
                    'MySQL commits the open transaction at %s: what was done in it could not be undone any more. Run it outside (docs/ddl.md).',
                    $statement instanceof DdlStatement ? 'DDL' : 'a statement of rights',
                ));
            }

            $this->known = [];

            return match (true) {
                $statement instanceof CreateFunction && $statement->orReplace => yield from $this->replaced($statement),
                $statement instanceof CreateProcedure && $statement->orReplace => yield from $this->replacedProcedure($statement),
                $statement instanceof CreateTrigger => yield from ($statement->orReplace ? (new MySqlTriggers($this->mysql))->replaced($statement) : (new MySqlTriggers($this->mysql))->created($statement)),
                $statement instanceof DropTrigger => yield from (new MySqlTriggers($this->mysql))->dropped($statement),
                $statement instanceof AlterTable && $statement->getConverted() !== [] => yield from $this->converting($statement, $compiled),
                $statement instanceof AlterTable && self::excludes($statement) => yield from $this->excluding($statement, $compiled),
                $statement instanceof AnalyzeTable => yield from $this->analyzing($statement),
                default => yield from parent::steps($statement, $compiled, $bind, $inTransaction),
            };
        }

        return match (true) {
            self::returns($statement) => yield from $this->returned($statement, $bind),
            $statement instanceof CallProcedure => yield from $this->called($statement, $bind),
            $statement instanceof MergeQuery && $statement->getReturning() !== [] => $this->result($statement, yield from (new MySqlMerge($this->database, $bind))->returned($statement, yield from $this->known($statement))),
            $statement instanceof MergeQuery => new Result([], yield from (new MySqlMerge($this->database, $bind))->merge($statement, yield from $this->known($statement))),
            $statement instanceof LockTable => yield from $this->locking($statement, $compiled, $bind, $inTransaction),
            $statement instanceof Statement && $compiled === null => yield from $this->changing($statement, $bind),
            default => yield from parent::steps($statement, $compiled, $bind, $inTransaction),
        };
    }

    public function text(Statement|CompiledQuery $statement, ?CompiledQuery $compiled, bool $inTransaction): Generator
    {
        // a column of MySQL is changed by writing it anew: as SHOW CREATE TABLE has it, that nothing is lost
        if ($statement instanceof AlterTable && ($statement->getColumnChanges() !== [] || $statement->hasColumnChecks() || $statement->getConverted() !== [])) {
            $answer = yield new CompiledQuery('SHOW CREATE TABLE ' . $this->mysql->schema()->name($statement->table->getName(), $statement->table->getSchema()));
            $written = array_values($answer->rows()[0] ?? [])[1] ?? null;
            $statement = is_string($written) ? $statement->written($written) : $statement;
        }

        // ranges that may not overlap are kept by triggers: made of the types of columns, dropped and renamed with the constraint
        if ($statement instanceof AlterTable && ($statement->table->getColumns() === [] && ($statement->getConverted() !== [] || self::excludes($statement)) || self::dropsByName($statement) || self::gone($statement) !== [])) {
            $known = yield from (new SchemaSteps($this->mysql->schema()))->table($statement->table->getName(), $statement->table->getSchema());
            $statement = $known === null ? $statement : $statement->known($known)->resolved(self::exclusions($known));

            foreach ($known === null ? [] : self::kept($statement, $known) as $name => $constraint) {
                assert($known !== null);
                $lost = array_intersect(self::gone($statement), [...$constraint->columns, $constraint->withoutOverlaps, ...($constraint->check === null ? [] : Walk::columnsOf($constraint->check, $known))]);

                if ($lost !== []) {
                    throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                        'The column "%s" is of the constraint "%s", and MySQL would refuse every row after its triggers lose it: drop the constraint, change the column, add it again (docs/ddl.md).',
                        implode('", "', $lost),
                        $name,
                    ));
                }
            }
        }

        $laid = $statement instanceof AlterTable ? array_filter($statement->partitions, static fn (mixed $p): bool => !$p instanceof Partition) : [];

        if ($statement instanceof AlterTable && $laid !== []) {
            $known = yield from (new SchemaSteps($this->mysql->schema()))->table($statement->table->getName(), $statement->table->getSchema());
            $statement = $known === null ? $statement : $statement->known($known);
            $known === null || $known->getPartitioning()?->kind !== PartitionKind::Range ? null : yield from $this->adjoin($known, $laid);
        }

        if ($statement instanceof RenameTable) {
            $known = yield from (new SchemaSteps($this->mysql->schema()))->table($statement->table->getName(), $statement->table->getSchema());
            $statement = $known === null || self::exclusions($known) === [] ? $statement : new RenameTable($statement->table, $statement->newName, $known);
        }

        // in an open transaction a full-text search reads the text itself: its index sees only committed rows (docs/search.md)
        if ($inTransaction && $statement instanceof Statement && ($compiled === null || $compiled->searchSeesUncommitted === false)) {
            return $this->mysql->inTransaction()->compile($statement);
        }

        return yield from parent::text($statement, $compiled, $inTransaction);
    }

    private static function excludes(AlterTable $statement): bool
    {
        return array_filter($statement->getChanges(), static fn (array $c): bool => $c[0] === 'addConstraint' && $c[1] instanceof Constraint && $c[1]->kind === ConstraintKind::Exclusion) !== [];
    }

    private static function dropsByName(AlterTable $statement): bool
    {
        return array_filter($statement->getChanges(), static fn (array $c): bool => $c[0] === 'dropConstraint' && is_string($c[1] ?? null)) !== [];
    }

    /** @return list<string> columns renamed or dropped */
    private static function gone(AlterTable $statement): array
    {
        return array_values(array_map(
            static fn (array $c): string => is_string($c[1] ?? null) ? $c[1] : '',
            array_filter($statement->getChanges(), static fn (array $c): bool => in_array($c[0], ['renameColumn', 'dropColumn'], true)),
        ));
    }

    /** @return array<string, Constraint> those that stay */
    private static function kept(AlterTable $statement, Table $known): array
    {
        $kept = self::exclusions($known);

        foreach ($statement->getChanges() as $change) {
            if ($change[0] === 'dropConstraint' && ($change[1] ?? null) instanceof Constraint) {
                unset($kept[$change[1]->nameIn($known->getName())]);
            }
        }

        return $kept;
    }

    /** @return array<string, Constraint> */
    private static function exclusions(Table $table): array
    {
        $found = [];

        foreach ($table->getConstraints() as $constraint) {
            $found += $constraint->kind === ConstraintKind::Exclusion ? [$constraint->nameIn($table->getName()) => $constraint] : [];
        }

        return $found;
    }

    /**
     * Rows that overlap already are found when the constraint keeps new ones off: found — it is taken away again.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function excluding(AlterTable $statement, ?CompiledQuery $compiled): Generator
    {
        $query = yield from $this->text($statement, $compiled, false);

        foreach ($query->statements() as $sql) {
            if (!str_starts_with($sql, 'SET @preparer_checked')) {
                yield $query->part($sql);
                continue;
            }

            try {
                yield $query->part($sql);
            } catch (Throwable $e) {
                foreach ($statement->getChanges() as $change) {
                    if ($change[0] === 'addConstraint' && $change[1] instanceof Constraint && $change[1]->kind === ConstraintKind::Exclusion) {
                        $drop = $this->mysql->compile((new AlterTable($statement->table))->dropConstraint($change[1]));

                        foreach ($drop->statements() as $undo) {
                            yield from self::quietly($drop->part($undo));
                        }
                    }
                }

                throw $e;
            }
        }

        return new Result([], 0);
    }

    /**
     * The new values are counted in columns beside: made, and not taken by the last statement, they are dropped again.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function converting(AlterTable $statement, ?CompiledQuery $compiled): Generator
    {
        $made = [];
        $columns = $this->beside($statement);
        $query = yield from $this->text($statement, $compiled, false);

        foreach ($query->statements() as $sql) {
            try {
                yield $query->part($sql);
            } catch (Throwable $e) {
                foreach ($made as $column) {
                    yield from self::quietly(new CompiledQuery('ALTER TABLE ' . $this->mysql->schema()->name($statement->table->getName(), $statement->table->getSchema()) . " DROP COLUMN $column"));
                }

                throw $e;
            }

            array_push($made, ...self::made($sql, $columns));
        }

        return new Result([], 0);
    }

    /** @return list<string> the columns new values are counted in */
    private function beside(AlterTable $statement): array
    {
        return array_map(fn (string $c): string => $this->mysql->schema()->name($c . MySqlAlterDdl::USING, null), $statement->getConverted());
    }

    /**
     * @param list<string> $columns
     * @return list<string> those of them the statement makes
     */
    private static function made(string $sql, array $columns): array
    {
        return array_values(array_filter($columns, static fn (string $column): bool => str_contains($sql, " ADD COLUMN $column ")));
    }

    /**
     * MySQL knows the upper ends alone: a range that begins later than the last one ends would take what is between them.
     *
     * @param array<string, Range|Partition|list<mixed>> $laid
     * @return Generator<int, CompiledQuery, Answer, void>
     */
    private function adjoin(Table $known, array $laid): Generator
    {
        $parts = array_values($known->getPartitioning()->parts ?? []);
        $last = $parts[count($parts) - 1] ?? null;
        $end = $last instanceof Range ? $last->upper : null;
        $temporal = in_array(($known->getColumns()[$known->getPartitioning()->column ?? ''] ?? null)?->type->kind, [TypeKind::Date, TypeKind::DateTime], true);

        foreach ($laid as $name => $part) {
            if (!$part instanceof Range) {
                continue;
            }

            $of = static fn (int|string|DateTimeInterface|null $v): int|string|null => $v instanceof DateTimeInterface ? $v->format('Y-m-d H:i:s.u') : $v;
            $answer = yield new CompiledQuery($temporal ? 'SELECT CAST(? AS DATETIME(6)) <=> CAST(? AS DATETIME(6)) AS same' : 'SELECT ? <=> ? AS same', [$of($end), $of($part->lower)]);

            if ((int) ($answer->rows()[0]['same'] ?? 0) !== 1) {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'The partition "%s" begins with %s, and the last one there ends with %s: MySQL adds a range right after the last one only (docs/partitions.md).',
                    $name,
                    $of($part->lower) ?? 'nothing',
                    $of($end) ?? 'nothing',
                ));
            }

            $end = $part->upper;
        }
    }

    /** One statement of DDL or rights is atomic in MySQL 8.0; several are each by itself, settings of the session around them aside. */
    public function isAtomic(Statement|CompiledQuery $statement, ?CompiledQuery $compiled): Generator
    {
        if (!$statement instanceof DdlStatement && !$statement instanceof AccessStatement) {
            return true;
        }

        // a mistake is found before the old one is dropped; of several triggers all are made or none
        if (($statement instanceof CreateFunction || $statement instanceof CreateProcedure) && $statement->orReplace || $statement instanceof CreateTrigger || $statement instanceof DropTrigger) {
            return true;
        }

        $query = yield from $this->text($statement, $compiled, false);

        // a column that values are counted in is dropped again after a failure (converting())
        $beside = $statement instanceof AlterTable ? $this->beside($statement) : [];

        return count(array_filter($query->statements(), static fn (string $sql): bool => !str_starts_with($sql, 'SET ') && self::made($sql, $beside) === [])) === 1;
    }

    protected function putsBack(string $sql): bool
    {
        return in_array($sql, [...MySqlIndexesDdl::PUTS_BACK, ...MySqlAccess::PUTS_BACK], true);
    }

    /**
     * There is no OR REPLACE for functions, and the old one dropped is not brought back. So the new one is made under
     * another name first: with a mistake in it, the old one stays. Then both statements are sent as one.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function replaced(CreateFunction $statement): Generator
    {
        $of = $statement->function;
        $trial = new DbFunction(mb_substr($of->name, 0, 55) . '_preparer', $of->parameters, $of->returns, $of->body, $of->schema, $of->volatile);

        return yield from $this->tried(new DropFunction($trial, ifExists: true), new CreateFunction($trial), $statement);
    }

    /** @return Generator<int, CompiledQuery, Answer, Result> */
    private function replacedProcedure(CreateProcedure $statement): Generator
    {
        $of = $statement->procedure;
        $trial = new DbProcedure(mb_substr($of->name, 0, 55) . '_preparer', $of->in, $of->out, $of->body, $of->schema, $of->order);

        return yield from $this->tried(new DropProcedure($trial, ifExists: true), new CreateProcedure($trial), $statement);
    }

    /** @return Generator<int, CompiledQuery, Answer, Result> */
    private function tried(DropFunction|DropProcedure $drop, CreateFunction|CreateProcedure $trial, CreateFunction|CreateProcedure $statement): Generator
    {
        $drop = $this->mysql->compile($drop);

        yield $drop; // of a try cut short
        yield $this->mysql->compile($trial);
        yield $drop;

        return Result::of(yield $query = $this->mysql->compile($statement), $query, $this->mysql->schema());
    }

    /**
     * What a procedure gives back is left in variables of the connection: SET where it takes a value in one, CALL, SELECT.
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function called(CallProcedure $statement, array $bind): Generator
    {
        $call = (new Unwind())->statement($statement);
        $inputs = $call->body instanceof Plain\Call ? array_intersect_key($call->body->values, $statement->procedure->out) : [];

        if ($inputs !== []) {
            yield $this->database->write(new Plain\Statement(new Plain\Inputs($inputs), $call->with, $call->recursive, $call->aliases, []))->bind($bind);
        }

        yield $this->database->write($call)->bind($bind);
        $returned = $statement->returned();

        if ($returned === []) {
            return new Result([], 0);
        }

        $query = $this->mysql->compile(new SelectQuery($returned));

        return new Result(Result::of(yield $query, $query, $this->mysql->schema())->rows(), 0);
    }

    /**
     * What went wrong comes there as a row of the answer, not as an error.
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function analyzing(AnalyzeTable $statement): Generator
    {
        $query = $this->mysql->compile($statement);

        foreach ((yield $query)->rows() as $row) {
            $row = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', array_change_key_case($row));

            if (strcasecmp($row['msg_type'] ?? '', 'error') === 0) {
                throw new QueryException($query, $row['msg_text'] ?? '', str_contains($row['msg_text'] ?? '', "doesn't exist") ? '42S02' : 'HY000');
            }
        }

        return new Result([], 0);
    }

    /**
     * Rows that are not there yet are kept out by locks of the places between rows, and below REPEATABLE READ there are none.
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function locking(LockTable $statement, ?CompiledQuery $compiled, array $bind, bool $inTransaction): Generator
    {
        $level = $inTransaction ? (yield new CompiledQuery('SELECT @@transaction_isolation AS level'))->rows()[0]['level'] ?? null : null;

        if ($level === 'READ-COMMITTED' || $level === 'READ-UNCOMMITTED') {
            throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('LOCK TABLE at %s: MySQL would let others insert into the table. The connection is set so: SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ before the transaction; of a level said for one transaction the server does not tell (docs/locks.md).', str_replace('-', ' ', $level)));
        }

        return yield from parent::steps($statement, $compiled, $bind, $inTransaction);
    }

    /** @phpstan-assert-if-true InsertQuery|ModifyingQuery $statement */
    private static function returns(Statement|CompiledQuery $statement): bool
    {
        return ($statement instanceof InsertQuery || $statement instanceof ModifyingQuery) && $statement->getReturning() !== [];
    }

    /**
     * RETURNING where the database has none: the change and what reads its rows (docs/returning.md).
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function returned(InsertQuery|ModifyingQuery $statement, array $bind): Generator
    {
        $known = yield from $this->known($statement);

        if ($statement instanceof InsertQuery && MySqlReturning::onlyNumber($statement, $known)) {
            $answer = yield $this->mysql->compile($statement->returning([]))->bind($bind);
            $number = $answer->lastId();

            if ($number === 0) {
                throw new LogicException(sprintf('The database has given no number to the row of "%s": its column is not AUTO_INCREMENT, though it is described so.', $statement->into->getName()));
            }

            $names = array_keys($statement->getReturning());

            $row = Types::row(array_fill_keys($names, $number), array_fill_keys($names, SqlType::Integer));

            return new Result([$statement->shape?->put($row) ?? $row], 1);
        }

        $returning = yield from $this->begun($statement, $bind);
        $result = $this->result($statement, yield from $returning->rows($statement, $known));
        yield from $returning->finish();

        return $result;
    }

    /** @param list<array{Answer, list<array<string, mixed>>, CompiledQuery}> $read what was read of the rows changed */
    private function result(Change $statement, array $read): Result
    {
        $result = [];

        foreach ($read as [$answer, $rows, $query]) {
            $types = Result::types($answer->columns(), $query->columns, $this->mysql->schema());

            foreach ($rows as $row) {
                $row = Types::row(array_intersect_key($row, $statement->getReturning()), $types);
                $result[] = $statement->shape?->put($row) ?? $row;
            }
        }

        return new Result($result, count($result));
    }

    /**
     * WITH d AS (DELETE … RETURNING …) where the database has none: the changes, then the statement (docs/returning.md).
     *
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, Result>
     */
    private function changing(Statement $statement, array $bind): Generator
    {
        $returning = yield from $this->begun($statement, $bind);
        $query = $returning->compile($statement)->bind($bind);
        $result = Result::of(yield $query, $query, $this->mysql->schema());
        $result->rows(); // before the rows deleted are gone
        yield from $returning->finish();

        return $result;
    }

    /**
     * @param array<string, int|float|string|bool|\BackedEnum|\DateTimeInterface|\DateInterval|list<mixed>|null> $bind
     *
     * @return Generator<int, CompiledQuery, Answer, MySqlReturning>
     */
    private function begun(Statement $statement, array $bind): Generator
    {
        $returning = new MySqlReturning($this->database, $bind);
        yield from $returning->begin($statement, $this->known(...));

        return $returning;
    }

    /**
     * The table changed; not described — with its keys as the database has them.
     *
     * @return Generator<int, CompiledQuery, Answer, Table>
     */
    private function known(InsertQuery|ModifyingQuery|MergeQuery $statement): Generator
    {
        $table = self::changed($statement);

        return $table->getColumns() !== []
            ? $table
            : $this->known[$table->getSchema() . '.' . $table->getName()] ??= (yield from (new SchemaSteps($this->mysql->schema()))->table($table->getName(), $table->getSchema())) ?? $table;
    }

    private static function changed(InsertQuery|ModifyingQuery|MergeQuery $statement): Table
    {
        return $statement instanceof ModifyingQuery ? $statement->target : $statement->into;
    }
}
