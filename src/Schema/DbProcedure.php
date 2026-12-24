<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use Closure;
use EugeneErg\Preparer\Query\CallProcedure;
use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Routine\ProcedureBody;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A procedure of the database, described as a function is: what it takes and what it gives back (docs/routines.md).
 *
 *     $pay = new DbProcedure('pay', in: [
 *         'id' => Column::integer(),
 *         'amount' => Column::decimal(10, 2),
 *     ], out: ['rest' => Column::decimal(10, 2)], body: function ($args, $body) use ($accounts): void {
 *         $body->execute((new Rows())->from($accounts)->where($accounts->id->equals($args->id))->update($accounts, […]));
 *         $body->set($args->rest, $query);
 *     });
 *
 *     $db->fetchOne($pay(5, 100));        // ['rest' => '20.00']
 *     Sql::statement("CALL {$pay}(5, 100)");
 *
 * A name in both is INOUT: given, then given back. The body is for CreateProcedure; what only one database has is its
 * text, all that stands after the parameters: ['postgres' => 'LANGUAGE plpgsql AS $$ … $$', 'mysql' => 'BEGIN … END'].
 *
 * $order: how the parameters stand in the database, where it is not those of $in and then the others of $out.
 *
 * @template-covariant TIn of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 * @template-covariant TOut of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 */
final readonly class DbProcedure
{
    use Embeddable;

    /** @var Closure|array<string, string>|null */
    public Closure|array|null $body;

    /** @var list<string> */
    public array $order;

    /**
     * @param TIn $in
     * @param TOut $out
     * @param (Closure(Arguments<TIn, TOut>, ProcedureBody): mixed)|array<string, string>|null $body
     * @param list<string> $order
     */
    public function __construct(
        public string $name,
        public array $in = [],
        public array $out = [],
        Closure|array|null $body = null,
        public ?string $schema = null,
        array $order = [],
    ) {
        $this->body = $body;
        $names = array_map('strval', array_keys($in + $out));

        if ($order !== [] && (count($order) !== count($names) || array_diff($names, $order) !== [])) {
            throw new InvalidArgumentException(sprintf('The order of "%s" names each of its parameters once: %s.', $name, implode(', ', $names)));
        }

        $this->order = $order === [] ? $names : $order;

        foreach ([$in, $out] as $columns) {
            foreach ($columns as $parameter => $column) {
                Given::checkType((string) $parameter, 'the procedure "' . $name . '"', $column);
            }
        }

        foreach (array_intersect_key($in, $out) as $parameter => $column) {
            if ($column->type != $out[$parameter]->type) {
                throw new InvalidArgumentException(sprintf('"%s" of the procedure "%s" is given and given back: of one type.', $parameter, $name));
            }
        }
    }

    /**
     * CALL with these values, in the order of the parameters it takes. Its row is the values given back.
     *
     * @return CallProcedure<TOut>
     */
    public function __invoke(mixed ...$values): CallProcedure
    {
        return new CallProcedure($this, $values);
    }

    /**
     * @internal
     * @return array<string, Column<AbstractType>> all of them, as they stand in the database
     */
    public function parameters(): array
    {
        $all = $this->in + $this->out;

        return array_combine($this->order, array_map(static fn (string $name): Column => $all[$name], $this->order));
    }

    /** @internal IN, OUT, INOUT */
    public function mode(string $name): string
    {
        return !isset($this->in[$name]) ? 'OUT' : (isset($this->out[$name]) ? 'INOUT' : 'IN');
    }
}
