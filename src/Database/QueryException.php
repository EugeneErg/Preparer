<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Compiler\CompiledQuery;
use PDOException;
use RuntimeException;

/** The database refused a statement. Carries the SQL and its parameters; the message shows it printable, secrets as '***'. */
final class QueryException extends RuntimeException
{
    public function __construct(public readonly CompiledQuery $query, PDOException $previous)
    {
        $state = $previous->errorInfo[0] ?? null;
        $named = in_array($state, ['42703', '42S22'], true)
            && preg_match('/column (?:"?\w+"?\.)?"?(\w+)"? does not exist|Unknown column \'(?:\w+\.)?(\w+)\'/', $previous->getMessage(), $m) === 1
            && preg_match('/ AS ["`]' . ($m[2] ?? $m[1]) . '["`]/', $query->sql) === 1;
        $hint = $named
            ? sprintf("\n\"%s\" is a name of the select list: WHERE and the columns beside it read it when the tables are described, new Table('orders', columns: […]); of others it is taken for a column.", $m[2] ?? $m[1])
            : ($state === '21000' && str_contains($previous->getMessage(), 'MERGE') ? "\nA row is paired with several of USING: make them one, USING (FROM … GROUP BY …) x, or say which in WHEN MATCHED AND …."
            : ($state === '21000' ? "\nSeveral rows are read as one value. Which rows of a source attached by CORRELATE are of each row is written in its ON;"
                . ' one value of them is o.max(o.x), o.count()…, one row — ORDER BY … LIMIT 1 in CORRELATE (FROM …), whether x is among them — x IN o.x.'
            : ''));

        parent::__construct($previous->getMessage() . $hint . "\nSQL: " . $query->printable(), 0, $previous);
    }

    /** SQLSTATE, e.g. 21000 for "more than one row returned by a subquery". */
    public function sqlState(): string
    {
        $info = $this->getPrevious() instanceof PDOException ? $this->getPrevious()->errorInfo : null;

        return is_array($info) && is_string($info[0] ?? null) ? $info[0] : (string) $this->getPrevious()?->getCode();
    }
}
