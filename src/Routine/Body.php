<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Compiler\Placement\Into;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * The body of a function with variables, conditions and loops, the same for every database (docs/routines.md):
 *
 *     body: function (Arguments $args, Body $body) {
 *         $r = $body->variable(Column::bigInt(), 1);
 *         $body->while($args->n->greater(1), function () use ($args, $body, $r) {
 *             $body->set($r, $r->times($args->n));
 *             $body->set($args->n, $args->n->minus(1));
 *         });
 *         $body->return($r);
 *     }
 *
 * PHP runs once, when the function is made: what stands in while() and if() is written into the database, not computed.
 */
final class Body extends Steps
{
    private bool $returns = false;

    /**
     * @internal
     * @param DbFunction<AbstractType> $function
     */
    public function __construct(private readonly DbFunction $function, Arguments $arguments)
    {
        parent::__construct($arguments->all());
    }

    /** The value of the function: it ends here. */
    public function return(mixed $value): void
    {
        $this->returns = true;
        $this->steps[] = new GiveBack($this->read(Into::returned($this->function, $this->value($value))));
    }

    /**
     * @internal
     * @return list<Step>
     */
    public function steps(): array
    {
        return $this->returns ? $this->steps : throw new LogicException(sprintf('"%s" returns nothing: RETURN …, $b->return(…).', $this->function->name));
    }
}
