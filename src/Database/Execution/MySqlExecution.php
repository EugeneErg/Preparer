<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database\Execution;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Compiler\MySqlCompiler;
use EugeneErg\Preparer\Database\Session;
use LogicException;
use PDO;
use PDOException;

/** @internal */
final class MySqlExecution extends StandardExecution
{
    /** Of the version and the settings the server names. */
    public static function compiler(PDO $pdo): MySqlCompiler
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $version = is_string($version) ? $version : '';

        return str_contains(strtolower($version), 'mariadb')
            ? throw new LogicException('MariaDB is not supported yet: give a Compiler explicitly if you know it fits.')
            : new MySqlCompiler((string) preg_replace('/^(\d+\.\d+\.\d+).*/', '$1', $version), self::searchWords($pdo));
    }

    /** Unbuffered: on the connection, not the statement — the statement option does not stream with emulated prepares. */
    public function stream(Session $session, CompiledQuery $query, SchemaReading $reading, int $batch): \Generator
    {
        $buffered = $session->pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $session->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

        try {
            $answer = $session->send($query);
        } finally {
            $session->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
        }

        yield from $this->streamed($session, $answer, $query, $reading);
    }

    /** As one text: the server does them all though the connection is lost meanwhile. One by one where that is turned off (MYSQL_ATTR_MULTI_STATEMENTS). */
    public function together(PDO $pdo, array $statements): void
    {
        try {
            $pdo->exec(implode(";\n", $statements));
        } catch (PDOException $e) {
            ($e->errorInfo[1] ?? null) === 1064 ? parent::together($pdo, $statements) : throw $e;
        }
    }

    /** A deadlock. PDO still takes the transaction for open then: the server says so only with its next answer. */
    public function endsTransaction(PDOException $failure): bool
    {
        return ($failure->errorInfo[1] ?? null) === 1213;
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
        } catch (PDOException) {
            $row = false;
        }

        return is_array($row) && is_numeric($row[0] ?? null) && is_numeric($row[1] ?? null) ? [(int) $row[0], (int) $row[1]] : [3, 84];
    }
}
