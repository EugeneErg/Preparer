<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Routine\Body;
use EugeneErg\Preparer\Routine\Arguments;
use Closure;
use DateTimeInterface;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\UserCall;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A function of the database, described as a table is: what it takes and what it returns (docs/routines.md).
 *
 *     $discount = new DbFunction('discount', [
 *         'price' => Column::decimal(12, 2),
 *         'percent' => Column::integer(),
 *     ], returns: Column::decimal(12, 2), body: fn (Arguments $args) => $args->price->minus($args->price->times($args->percent)->divide(100)));
 *
 *     $discount($orders->total, 10)->greater(100);          // NumericType
 *     "SELECT {$discount}(o.total, 10) AS t FROM orders o"
 *
 * The body is for CreateFunction; one that is there already needs none to be called. With variables, conditions and loops it is
 * function (Arguments $args, Body $body) { … }. What only one database has is its text, all that stands after RETURNS type:
 * ['postgres' => 'LANGUAGE plpgsql AS $$ BEGIN … END $$', 'mysql' => 'DETERMINISTIC BEGIN … END'].
 *
 * fn ($args) => … without a type lets PHPStan know the arguments; with Arguments $args it takes any of them.
 *
 * $volatile: it returns another value each time it is called, for the same arguments and the same rows too.
 *
 * @template-covariant T of AbstractType = AbstractType
 * @template-covariant TParameters of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final readonly class DbFunction
{
    use Embeddable;

    /** @var Closure|array<string, string>|null */
    public Closure|array|null $body;

    /**
     * @param TParameters $parameters
     * @param Column<T> $returns
     * @param (Closure(Arguments<TParameters>, Body): mixed)|array<string, string>|null $body
     */
    public function __construct(
        public string $name,
        public array $parameters,
        public Column $returns,
        Closure|array|null $body = null,
        public ?string $schema = null,
        public bool $volatile = false,
    ) {
        $this->body = $body;

        foreach ([...$parameters, 'the result' => $returns] as $parameter => $column) {
            Given::checkType((string) $parameter, 'the function "' . $name . '"', $column);
        }
    }

    /**
     * The function of these values, in the order of its parameters.
     *
     * @return T
     */
    public function __invoke(mixed ...$values): AbstractType
    {
        $names = array_map('strval', array_keys($this->parameters));

        if (count($values) !== count($names) || !array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('%s(%s) takes %d values, %d given.', $this->name, implode(', ', $names), count($names), count($values)));
        }

        $arguments = [];

        foreach ($values as $i => $value) {
            $arguments[] = Given::to(sprintf('"%s" of %s()', $names[$i], $this->name), $this->parameters[$names[$i]]->type, $value);
        }

        /** @var T */
        return AbstractType::of(new UserCall($this, ...$arguments));
    }
}
