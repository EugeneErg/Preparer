<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Schema\Sequence;

/**
 * MySQL has no sequences: a table whose AUTO_INCREMENT counts the numbers given, and a function that takes the next one.
 * Nobody waits for another's transaction, and ROLLBACK does not give a number back, as in PostgreSQL (docs/sequences.md).
 * The table keeps no rows: where the sequence starts and by what it steps are the defaults of its columns.
 *
 * @internal
 */
final class MySqlSequences
{
    /** The comment both are known by. */
    public const MARK = 'preparer: a sequence';

    public const TABLE = '_sequence';

    public const NEXT = '_next';

    public static function table(Spelling $spelling, Sequence $sequence): string
    {
        return self::name($spelling, $sequence, self::TABLE);
    }

    public static function function(Spelling $spelling, Sequence $sequence): string
    {
        return self::name($spelling, $sequence, self::NEXT);
    }

    /** The columns of the table. */
    public static function columns(Sequence $sequence): string
    {
        return '`given` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, `start` BIGINT NOT NULL DEFAULT ' . $sequence->start
            . ', `step` BIGINT NOT NULL DEFAULT ' . $sequence->step . ', `restart` BIGINT DEFAULT NULL';
    }

    /** What stands after the function's name. LAST_INSERT_ID() of the session stays as it was: a function puts it back. */
    public static function body(string $table, string $mark): string
    {
        // MODIFIES SQL DATA is not taken without a setting of the server (log_bin_trust_function_creators); it is a hint only
        return "() RETURNS BIGINT NOT DETERMINISTIC READS SQL DATA COMMENT $mark BEGIN DECLARE `next` BIGINT; INSERT INTO $table () VALUES (); "
            . "SELECT COALESCE(`restart`, `start`) + `step` * (`given` - 1) INTO `next` FROM $table WHERE `given` = LAST_INSERT_ID(); "
            . "DELETE FROM $table WHERE `given` = LAST_INSERT_ID(); RETURN `next`; END";
    }

    private static function name(Spelling $spelling, Sequence $sequence, string $of): string
    {
        return ($sequence->schema === null ? '' : $spelling->quote($sequence->schema) . '.') . $spelling->quote($sequence->name . $of);
    }
}
