<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use Closure;
use EugeneErg\Preparer\Access\AccessStatement;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Compiler\MySqlReturning;
use EugeneErg\Preparer\Database\SchemaReader;
use EugeneErg\Preparer\Database\Session;
use EugeneErg\Preparer\Database\Types;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\MergeQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Source\Table;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * MySQL has no RETURNING, no MERGE and no changes in WITH: they are a few queries of one transaction here.
 *
 * @internal
 */
final class MySqlExecution extends StandardExecution
{
    /** @var array<string, Table> tables that are not described, as the database has them */
    private array $known = [];

    public function __construct(private readonly MySqlCompiler $mysql)
    {
        parent::__construct($mysql);
    }

    public static function of(PDO $pdo): self
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $version = is_string($version) ? $version : '';

        return str_contains(strtolower($version), 'mariadb')
            ? throw new LogicException('MariaDB is not supported yet: give a Compiler explicitly if you know it fits.')
            : new self(new MySqlCompiler((string) preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version), self::searchWords($pdo)));
    }

    /** In an open transaction a full-text search reads the text itself: its index sees only committed rows (docs/search.md). */
    public function compile(Session $session, Statement $statement): CompiledQuery
    {
        return ($session->inTransaction() ? $this->mysql->inTransaction() : $this->mysql)->compile($this->known($session, $statement));
    }

    /** A column of MySQL is changed by writing it anew: as SHOW CREATE TABLE has it, that nothing is lost. */
    protected function known(Session $session, Statement $statement): Statement
    {
        if (!$statement instanceof AlterTable || $statement->getColumnChanges() === []) {
            return $statement;
        }

        $created = $session->pdo->query('SHOW CREATE TABLE ' . $this->reading()->name($statement->table->getName(), $statement->table->getSchema()));
        $row = $created === false ? false : $created->fetch(PDO::FETCH_NUM);

        return is_array($row) && is_string($row[1] ?? null) ? $statement->written($row[1]) : $statement;
    }

    public function fetch(Session $session, Statement|CompiledQuery $statement, array $bind): array
    {
        if (self::returns($statement)) {
            return $this->returned($session, $statement, $bind);
        }

        try {
            return parent::fetch($session, $statement, $bind);
        } catch (PlacementException $e) {
            return $this->changing($session, self::byParts($e, $statement), $bind, fn (PDOStatement $r, CompiledQuery $c): array => $this->results->all($r, $c));
        }
    }

    public function change(Session $session, Statement|CompiledQuery $statement, array $bind): int
    {
        if (self::returns($statement)) {
            return count($this->returned($session, $statement, $bind));
        }

        if ($statement instanceof MergeQuery) {
            $merge = $this->mysql->merging(fn (CompiledQuery $q): PDOStatement => $session->run($q->bind($bind)));

            return $session->transaction(fn (): int => $merge->merge($statement, $this->knownTable($session, $statement)));
        }

        if ($statement instanceof Statement && !$this->isTransactional($statement) && $session->inTransaction()) {
            throw new LogicException(sprintf(
                'MySQL commits the open transaction at %s: what was done in it could not be undone any more. Run it outside (Connection::isTransactional(), docs/ddl.md).',
                $statement instanceof DdlStatement ? 'DDL' : 'a statement of rights',
            ));
        }

        if ($statement instanceof DdlStatement) {
            $this->known = [];
        }

        try {
            return parent::change($session, $statement, $bind);
        } catch (PlacementException $e) {
            return $this->changing($session, self::byParts($e, $statement), $bind, static fn (PDOStatement $r): int => $r->rowCount());
        }
    }

    /** Unbuffered: on the connection, not the statement — the statement option does not stream with emulated prepares. */
    public function stream(Session $session, CompiledQuery $query, int $batch): \Generator
    {
        $buffered = $session->pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $session->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        try {
            $result = $session->run($query);
        } finally {
            $session->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
        }

        yield from $this->streamed($session, $result, $query);
    }

    public function isTransactional(Statement $statement): bool
    {
        return !$statement instanceof DdlStatement && !$statement instanceof AccessStatement;
    }

    /** One statement of DDL or rights is atomic in MySQL 8.0; several are each by itself, settings of the session around it aside. */
    public function isAtomic(Session $session, Statement $statement): bool
    {
        return $this->isTransactional($statement) || count(array_filter($this->compile($session, $statement)->statements(), static fn (string $sql): bool => !str_starts_with($sql, 'SET '))) === 1;
    }

    /** A deadlock. PDO still takes the transaction for open then: the server says so only with its next answer. */
    public function endsTransaction(PDOException $failure): bool
    {
        return ($failure->errorInfo[1] ?? null) === 1213;
    }

    /** A change in WITH: refused by the compiler before anything is sent, as no one statement does it. */
    private static function byParts(PlacementException $e, Statement|CompiledQuery $statement): Statement
    {
        return $statement instanceof Statement && $e->error === PlacementError::ReturningNotSupported ? $statement : throw $e;
    }

    /** @phpstan-assert-if-true InsertQuery|ModifyingQuery $statement */
    private static function returns(Statement|CompiledQuery $statement): bool
    {
        return ($statement instanceof InsertQuery || $statement instanceof ModifyingQuery) && $statement->getReturning() !== [];
    }

    /**
     * RETURNING where the database has none: the change and what reads its rows, in one transaction (docs/returning.md).
     *
     * @param array<string, int|float|string|bool|null> $bind
     *
     * @return list<array<string, mixed>>
     */
    private function returned(Session $session, InsertQuery|ModifyingQuery $statement, array $bind): array
    {
        if ($statement instanceof InsertQuery && MySqlReturning::onlyNumber($statement, $this->knownTable($session, $statement))) {
            $session->run($this->prepare($session, $statement->withoutReturning(), $bind));
            $number = $session->pdo->lastInsertId();

            if ($number === false || $number === '0') {
                throw new LogicException(sprintf('The database has given no number to the row of "%s": its column is not AUTO_INCREMENT, though it is described so.', $statement->into->getName()));
            }

            return [Types::row(array_fill_keys(array_keys($statement->getReturning()), $number), array_fill_keys(array_keys($statement->getReturning()), SqlType::Integer))];
        }

        return $session->transaction(function () use ($session, $statement, $bind): array {
            $plan = $this->plan($session, $statement, $bind);
            $result = [];

            foreach ($plan->rows($statement, $this->knownTable($session, $statement)) as [$read, $rows, $compiled]) {
                $columns = $this->results->types($read, $compiled->columns);

                foreach ($rows as $row) {
                    $result[] = Types::row(array_intersect_key($row, $statement->getReturning()), $columns);
                }
            }

            $plan->finish();

            return $result;
        });
    }

    /**
     * WITH d AS (DELETE … RETURNING …) where the database has none: the changes, then the statement (docs/returning.md).
     *
     * @template T
     * @param array<string, int|float|string|bool|null> $bind
     * @param Closure(PDOStatement, CompiledQuery): T $read before the rows deleted are gone
     * @return T
     */
    private function changing(Session $session, Statement $statement, array $bind, Closure $read): mixed
    {
        return $session->transaction(function () use ($session, $statement, $bind, $read): mixed {
            $plan = $this->plan($session, $statement, $bind);
            $compiled = $plan->compile($statement)->bind($bind);
            $result = $read($session->run($compiled), $compiled);
            $plan->finish();

            return $result;
        });
    }

    /** @param array<string, int|float|string|bool|null> $bind */
    private function plan(Session $session, Statement $statement, array $bind): MySqlReturning
    {
        $plan = $this->mysql->returning(fn (CompiledQuery $q): PDOStatement => $session->run($q->bind($bind)), fn (): int => (int) $session->pdo->lastInsertId());
        $plan->begin($statement, fn (InsertQuery|ModifyingQuery $s): Table => $this->knownTable($session, $s));

        return $plan;
    }

    /** The table changed; not described — its keys as the database has them. */
    private function knownTable(Session $session, InsertQuery|ModifyingQuery|MergeQuery $statement): Table
    {
        $table = $statement instanceof InsertQuery || $statement instanceof MergeQuery ? $statement->into : $statement->target;

        return $table->getColumns() !== [] ? $table : $this->known[$table->getSchema() . '.' . $table->getName()] ??= (new SchemaReader($session->pdo, $this->reading()))->table($table->getName(), $table->getSchema()) ?? $table;
    }

    /**
     * The words the server's full-text indexes keep, from its settings (docs/search.md): a word outside them
     * is never found, so a search with one is refused rather than finding nothing.
     *
     * @return array{int, int}
     */
    private static function searchWords(PDO $pdo): array
    {
        try {
            $statement = $pdo->query('SELECT @@innodb_ft_min_token_size, @@innodb_ft_max_token_size');
            $row = $statement === false ? false : $statement->fetch(PDO::FETCH_NUM);
        } catch (\PDOException) {
            $row = false;
        }

        return is_array($row) && is_numeric($row[0] ?? null) && is_numeric($row[1] ?? null) ? [(int) $row[0], (int) $row[1]] : [3, 84];
    }
}
