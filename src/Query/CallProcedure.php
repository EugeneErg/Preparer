<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Returned;
use EugeneErg\Preparer\Expression\ValueQuery;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Schema\Given;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * CALL of a procedure: $pay(5, 100), CALL {$pay}(5, 100). Its row is the values given back; inside a routine they are
 * $body->call($pay(…))->rest (docs/routines.md).
 *
 * @template-covariant TOut of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final readonly class CallProcedure implements Statement
{
    /**
     * @internal
     * @var array<string, Expression> by the names of the parameters
     */
    public array $values;

    /**
     * @internal DbProcedure::__invoke()
     * @param DbProcedure<array<string, Column<AbstractType>>, TOut> $procedure
     * @param array<mixed> $values
     */
    public function __construct(public DbProcedure $procedure, array $values)
    {
        $names = array_values(array_filter($procedure->order, static fn (string $name): bool => isset($procedure->in[$name])));

        if (count($values) !== count($names) || !array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('%s(%s) takes %d values, %d given.', $procedure->name, implode(', ', $names), count($names), count($values)));
        }

        $given = [];

        foreach ($names as $i => $name) {
            $given[$name] = Given::to(sprintf('"%s" of %s()', $name, $procedure->name), $procedure->in[$name]->type, $values[$i] instanceof SelectQuery ? AbstractType::of(new ValueQuery($values[$i]->query)) : $values[$i]);
        }

        $this->values = $given;
    }

    /**
     * What it gives back, to be read.
     *
     * @internal
     * @return array<string, AbstractType>
     */
    public function returned(): array
    {
        $returned = [];

        foreach ($this->procedure->order as $name) {
            if (isset($this->procedure->out[$name])) {
                $returned[$name] = AbstractType::of(new Returned($name, $this->procedure->out[$name]->type));
            }
        }

        return $returned;
    }
}
