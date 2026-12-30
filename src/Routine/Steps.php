<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Query\Notify;
use EugeneErg\Preparer\Query\CallProcedure;
use Closure;
use EugeneErg\Preparer\Expression\Into;
use EugeneErg\Preparer\Expression\Walk;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\OfColumn;
use EugeneErg\Preparer\Expression\ValueQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;
use LogicException;

/**
 * What is written into the database by PHP: variables, conditions, loops, changes of data (docs/routines.md). PHP runs
 * once, when it is made: what stands in while() and if() is written into the database, not computed.
 */
abstract class Steps
{
    /** @var array<string, Argument> by their names in lower case, the parameters too */
    private array $names = [];

    /** @var list<Argument> */
    private array $variables = [];

    /** @var list<Step> */
    protected array $steps = [];

    /** @var list<string> the loops being written, the innermost last */
    private array $loops = [];

    private int $count = 0;

    private int $depth = 0;

    /** @var list<Expression> */
    private array $expressions = [];

    /** @var list<SelectQuery> */
    private array $queries = [];

    /** @var list<InsertQuery|ModifyingQuery> */
    private array $changes = [];

    private bool $calls = false;

    /**
     * @internal
     * @param array<string, Argument> $arguments
     */
    public function __construct(array $arguments)
    {
        foreach ($arguments as $name => $argument) {
            $this->names[strtolower((string) $name)] = $argument;
        }
    }

    /**
     * A variable; NULL until it is given a value.
     *
     * @template T of AbstractType
     * @param Column<T> $type
     * @return T
     */
    public function variable(Column $type, mixed $value = null, ?string $name = null): AbstractType
    {
        $variable = $this->declare($type->type, $name);

        // in a loop it is new each turn
        if ($value !== null || $this->depth > 0) {
            $this->set($variable, $value);
        }

        /** @var T */
        return $variable;
    }

    /** $variable = $value: a value, or a query of one column and one row. A parameter is a variable, too. */
    public function set(AbstractType $variable, mixed $value): void
    {
        $of = $variable->expression;

        if (!$of instanceof Argument) {
            throw new InvalidArgumentException('Only a variable of this body or a parameter is given a value.');
        }

        $this->steps[] = new Assign($of, $this->read(Into::typed($of->type, $this->value($value))));
    }

    /**
     * @param Closure(): mixed $then
     * @param (Closure(): mixed)|null $else
     */
    public function if(BooleanType $condition, Closure $then, ?Closure $else = null): void
    {
        $this->steps[] = new Branch($this->read($condition->expression), $this->inside($then), $else === null ? [] : $this->inside($else));
    }

    /** @param Closure(): mixed $steps */
    public function while(BooleanType $condition, Closure $steps): void
    {
        $condition = $this->read($condition->expression);
        $label = $this->loop();
        $this->steps[] = new WhileLoop($label, $condition, $this->inside($steps, $label));
    }

    /**
     * Once for each row of the query, given its columns: forEach($query, function ($id, $total) { … }).
     *
     * @param Closure $steps given the columns of the row, typed
     */
    public function forEach(SelectQuery $query, Closure $steps): void
    {
        $row = array_values(array_map(fn (AbstractType $column): AbstractType => $this->declare(self::typeOf($column->expression), null), $query->flat('a loop')->getSelect()));

        if ($row === []) {
            throw new InvalidArgumentException('The query of a loop names its columns: new SelectQuery([…], $rows).');
        }

        $this->queries[] = $query;
        array_push($this->expressions, ...Walk::subtreeExpressions($query->query));
        $label = $this->loop();
        $this->steps[] = new RowsLoop(
            $label,
            $query,
            array_map(static fn (AbstractType $v): Argument => $v->expression instanceof Argument ? $v->expression : throw new LogicException('Not a variable.'), $row),
            $this->inside(static fn (): mixed => $steps(...$row), $label),
        );
    }

    /** INSERT, UPDATE, DELETE. A function that changes data is described with volatile: true. */
    public function execute(InsertQuery|ModifyingQuery $change): void
    {
        if ($change->getReturning() !== []) {
            throw new InvalidArgumentException('RETURNING inside a function: nobody takes the rows here.');
        }

        $this->changes[] = $change;
        $this->steps[] = new Execute($change);
    }

    /**
     * CALL of a procedure: $left = $body->call($pay($args->id, 100)), then $left->rest is what it gives back.
     *
     * @template TOut of array<string, Column<AbstractType>>
     * @param CallProcedure<TOut> $call
     * @return Arguments<TOut>
     */
    public function call(CallProcedure $call): Arguments
    {
        $procedure = $call->procedure;
        $values = $variables = $returned = [];

        foreach ($procedure->parameters() as $name => $column) {
            $value = $call->values[$name] ?? null;

            // PostgreSQL takes no query there, ours or one an operation is written by: its value goes through a variable
            if (!isset($procedure->out[$name]) && ($value instanceof Literal || $value instanceof Argument) && !in_array($column->type->kind, [TypeKind::Set, TypeKind::Array], true)) {
                $values[$name] = $this->read(Into::typed($column->type, $value));

                continue;
            }

            $variable = $this->declare($column->type, null);
            $variables[$name] = $variable->expression instanceof Argument ? $variable->expression : throw new LogicException('Not a variable.');

            if ($value !== null) {
                self::set($variable, AbstractType::of($value));
            }

            if (isset($procedure->out[$name])) {
                $returned[$name] = $variables[$name];
            }
        }

        $this->calls = true;
        $this->steps[] = new Call($procedure, $values, $variables);

        /** @var Arguments<TOut> */
        return new Arguments($returned);
    }

    /** Out of the innermost loop; $loops: of that many. */
    public function break(int $loops = 1): void
    {
        $this->steps[] = new Leave($this->around($loops), false);
    }

    /** To the next turn of the innermost loop; $loops: of the one that many out. */
    public function continue(int $loops = 1): void
    {
        $this->steps[] = new Leave($this->around($loops), true);
    }

    /** A message to those who listen, sent at COMMIT (docs/notify.md): $body->notify('orders.paid', $new->note). PostgreSQL's. */
    public function notify(string $channel, StringType|string $message = ''): void
    {
        $this->steps[] = new Notifies($channel, $this->read((new Notify($channel, $message))->message));
    }

    /** The function ends with an error of this text: a QueryException in PHP. */
    public function fail(StringType|string $message): void
    {
        $this->steps[] = new Fail($this->read($message instanceof StringType ? $message->expression : new Literal($message)));
    }

    /**
     * @internal
     * @return list<Argument>
     */
    public function variables(): array
    {
        return $this->variables;
    }

    /**
     * @internal
     * @return list<Expression> all that is computed in it
     */
    public function expressions(): array
    {
        return $this->expressions;
    }

    /**
     * @internal
     * @return list<Step>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * @internal
     * @return list<SelectQuery> those read row by row
     */
    public function queries(): array
    {
        return $this->queries;
    }

    /**
     * @internal
     * @return list<InsertQuery|ModifyingQuery>
     */
    public function changes(): array
    {
        return $this->changes;
    }

    /** @internal whether it calls procedures: what they do is not known */
    public function calls(): bool
    {
        return $this->calls;
    }

    private function declare(ColumnType $type, ?string $name): AbstractType
    {
        if ($name !== null && isset($this->names[strtolower($name)])) {
            throw new InvalidArgumentException(sprintf('There is "%s" already in this function.', $name));
        }

        while ($name === null || $name === '') {
            $next = 'v' . ++$this->count;
            $name = isset($this->names[$next]) ? null : $next;
        }

        $variable = new Argument([$name], $type);
        $this->names[strtolower($name)] = $variable;
        $this->variables[] = $variable;

        return AbstractType::of($variable);
    }

    private function loop(): string
    {
        return 'loop' . ++$this->count;
    }

    private function around(int $loops): string
    {
        return $this->loops[count($this->loops) - $loops] ?? throw new LogicException('There is no such loop around: break() and continue() stand in while() and forEach().');
    }

    /**
     * @param Closure(): mixed $write
     * @return list<Step>
     */
    private function inside(Closure $write, ?string $loop = null): array
    {
        $around = $this->steps;
        $loops = $this->loops;
        $this->steps = [];
        $this->loops = $loop === null ? $loops : [...$loops, $loop];
        ++$this->depth;

        try {
            $write();

            return $this->steps;
        } finally {
            $this->steps = $around;
            $this->loops = $loops;
            --$this->depth;
        }
    }

    protected function value(mixed $value): Expression
    {
        return match (true) {
            $value instanceof SelectQuery => new ValueQuery($value->flat('a value')->query),
            $value instanceof AbstractType => $value->expression,
            default => AbstractType::ofValue($value)->expression,
        };
    }

    protected function read(Expression $value): Expression
    {
        return $this->expressions[] = $value;
    }

    /** What a column of a row is kept in: its own type where it is kept as it is read, the widest of its kind otherwise. */
    private static function typeOf(Expression $column): ColumnType
    {
        $type = match (true) {
            $column instanceof Field => $column->columnType(),
            $column instanceof OfColumn => $column->ofColumn(),
            default => null,
        };

        return match (true) {
            $type !== null && $type->raw === null && in_array($type->kind, [TypeKind::Integer, TypeKind::Decimal, TypeKind::Float, TypeKind::String, TypeKind::Boolean, TypeKind::DateTime, TypeKind::Date, TypeKind::Time, TypeKind::Json], true) => $type,
            default => match ($column->sqlType()) {
                SqlType::Integer => ColumnType::bigInt(),
                SqlType::Numeric => ColumnType::numeric(),
                SqlType::Float => ColumnType::double(),
                SqlType::String => ColumnType::text(),
                SqlType::Boolean => ColumnType::boolean(),
                SqlType::DateTime => ColumnType::dateTime(),
                SqlType::Time => ColumnType::time(6),
                SqlType::Json => ColumnType::json(),
                SqlType::Unknown => throw new InvalidArgumentException('The type of a column of the loop is not known: describe the table, or convert it, ->to(…).'),
                default => throw new InvalidArgumentException(sprintf('A row of a loop holds numbers, texts, dates, times, booleans and JSON, not %s: convert it, ->to(…).', $column->sqlType()->value)),
            },
        };
    }
}
