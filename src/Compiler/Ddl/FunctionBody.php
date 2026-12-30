<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Placement\Repeat;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Aggregate\Aggregate;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\SessionValue;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\FunctionCall;
use EugeneErg\Preparer\Expression\Function\MomentCall;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Function\UserCall;

/**
 * What the body of a function does: the databases ask how far its value may be kept (docs/routines.md).
 *
 * @internal
 */
final readonly class FunctionBody
{
    private function __construct(
        public bool $reads,
        public bool $random,
        public bool $now,
        /** dates: their text depends on the settings of the connection */
        public bool $moments,
        /** other functions of the database, what they do is not known */
        public bool $calls,
        /** variables of the connection, and whose it is */
        public bool $session,
        public bool $changes,
    ) {
    }

    /**
     * @param list<Expression> $values all that is computed there
     * @param bool $reads tables are read by it besides
     * @param bool $changes tables are changed by it
     */
    public static function of(array $values, bool $reads = false, bool $changes = false): self
    {
        $all = self::all($values);
        $some = static fn (callable $is): bool => array_filter($all, $is) !== [];

        return new self(
            $reads || array_filter($values, self::readsTables(...)) !== [],
            $some(Repeat::random(...)),
            $some(static fn (Expression $e): bool => $e instanceof Now || $e instanceof MomentCall && $e->fn === Func::LocalTimestamp),
            $some(static fn (Expression $e): bool => $e->sqlType() === SqlType::DateTime),
            $some(static fn (Expression $e): bool => $e instanceof UserCall),
            $some(static fn (Expression $e): bool => $e instanceof SessionValue || $e instanceof Call && $e->fn === Func::CurrentUser),
            $changes,
        );
    }

    public static function readsTables(Expression $value): bool
    {
        return Walk::subqueries($value) !== [];
    }

    /**
     * @param list<Expression> $expressions
     * @return list<Expression> they and all inside them
     */
    private static function all(array $expressions): array
    {
        $all = [];

        foreach ($expressions as $e) {
            $inside = match (true) {
                $e instanceof FunctionCall => $e->arguments->toArray(),
                $e instanceof Aggregate => $e->value === null ? [] : [$e->value],
                default => array_merge(...array_map(Walk::subtreeExpressions(...), Walk::subqueries($e))),
            };
            array_push($all, $e, ...self::all($inside));
        }

        return $all;
    }
}
