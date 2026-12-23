<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use Closure;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * CREATE [OR REPLACE] FUNCTION … RETURN value (docs/routines.md).
 *
 *     new CreateFunction($discount, fn ($price, $percent) => $price->minus($price->times($percent)->divide(100)))
 *     new CreateFunction($spent, fn ($user) => (new SelectQuery())->from($o)->where($o->user_id->equals($user))->select(['s' => $o->total->sum()]))
 *
 * A body the databases write each in its own language (IF, loops, variables) is their text, all that stands after
 * RETURNS type: ['postgres' => 'LANGUAGE plpgsql AS $$ BEGIN … END $$', 'mysql' => 'DETERMINISTIC BEGIN … END'].
 */
final readonly class CreateFunction implements DdlStatement
{
    /**
     * @param DbFunction<AbstractType> $function
     * @param Closure|array<string, string> $body given the parameters, typed; returns a value or a query of one column
     */
    public function __construct(
        public DbFunction $function,
        public Closure|array $body,
        public bool $orReplace = false,
    ) {
    }
}
