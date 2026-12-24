<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Placement\Into;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\ValueQuery;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Routine\Body;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * Functions of the database (docs/routines.md).
 *
 * @internal
 */
abstract class FunctionsDdl
{
    public function __construct(protected readonly DdlText $text, protected readonly ColumnsDdl $columns)
    {
    }

    /** @return non-empty-list<string> */
    public function create(CreateFunction $statement): array
    {
        $function = $statement->function;
        $name = $this->text->qualified($function->schema, $function->name);
        $among = false;

        if ($function->body === null) {
            throw new LogicException(sprintf('"%s" is described without its body: new DbFunction(…, body: fn (Arguments $a) => …).', $function->name));
        }

        if (is_array($function->body)) {
            $body = $function->body[$this->text->spelling->family()] ?? throw new PlacementException(
                PlacementError::FeatureNotSupported,
                sprintf('The body of "%s" is not written for %s: [\'%2$s\' => \'…\'].', $function->name, $this->text->spelling->family()),
            );
        } elseif (self::isWritten($function->body)) {
            $arguments = $this->arguments($function, false);
            $written = new Body($function, $arguments);
            ($function->body)($arguments, $written);
            $steps = $written->steps();
            $body = $this->traits($this->factsOf($function, $written->expressions(), $written->queries() !== [], $written->changes() !== [], $written->calls())) . ' '
                . $this->routineWriter($this->text->expression(...), $this->text->select(...), $this->columns->parameter(...))->body($written->variables(), $steps);
        } else {
            $value = $this->bodyOf($function, $function->body, false);

            // beside columns a parameter is not to be taken for one of them
            if ($among = FunctionBody::readsTables($value)) {
                $value = $this->bodyOf($function, $function->body, true);
            }

            $body = $this->traits($this->factsOf($function, [$value], false)) . ' RETURN ' . $this->text->expression($value);
        }

        $parameters = array_map(
            fn (string $parameter, Column $column): string => $this->text->quote(array_slice($this->argumentPath($function->name, $parameter, $among), -1)[0]) . ' ' . $this->columns->parameter($column->type),
            array_map('strval', array_keys($function->parameters)),
            $function->parameters,
        );

        return $this->written(
            $name,
            '(' . implode(', ', $parameters) . ') RETURNS ' . $this->columns->parameter($function->returns->type) . ' ' . $body,
            $statement->orReplace,
        );
    }

    public function drop(DropFunction $statement): string
    {
        $function = $statement->function;

        return 'DROP FUNCTION ' . ($statement->ifExists ? 'IF EXISTS ' : '') . ($function instanceof DbFunction
            ? $this->text->qualified($function->schema, $function->name) . $this->overload($function)
            : $this->text->qualified($statement->schema, $function));
    }

    /** function (Arguments $a, Body $b): it writes the statements; without the second, it returns the value. */
    private static function isWritten(\Closure $body): bool
    {
        return (new \ReflectionFunction($body))->getNumberOfParameters() > 1;
    }

    /**
     * @param DbFunction<AbstractType> $function
     * @param bool $among columns of tables are read beside them
     */
    private function arguments(DbFunction $function, bool $among): Arguments
    {
        $arguments = [];

        foreach ($function->parameters as $name => $column) {
            $arguments[(string) $name] = new Argument($this->argumentPath($function->name, (string) $name, $among), $column->type);
        }

        return new Arguments($arguments);
    }

    /**
     * @param DbFunction<AbstractType> $function
     * @param list<Expression> $values
     */
    private function factsOf(DbFunction $function, array $values, bool $reads, bool $changes = false, bool $calls = false): FunctionBody
    {
        $facts = FunctionBody::of($values, $reads, $changes || $calls); // what a procedure does is not known

        return ($facts->random || $facts->changes) && !$function->volatile
            ? throw new LogicException(sprintf('"%s" %s: describe it so, new DbFunction(…, volatile: true).', $function->name, match (true) {
                $changes => 'changes data',
                $calls => 'calls a procedure',
                default => 'returns another value each time',
            }))
            : $facts;
    }

    /**
     * @param DbFunction<AbstractType> $function
     * @param bool $among columns of tables are read beside the parameters
     */
    private function bodyOf(DbFunction $function, \Closure $body, bool $among): Expression
    {
        $value = $body($this->arguments($function, $among));

        if ($value instanceof SelectQuery) {
            $select = array_values($value->getSelect());

            $value = count($select) === 1
                ? AbstractType::of(new ValueQuery($value->query))
                : throw new LogicException(sprintf('"%s" returns one value, its query selects %d.', $function->name, count($select)));
        }

        return Into::returned($function, ($value instanceof AbstractType ? $value : AbstractType::ofValue($value))->expression);
    }

    /**
     * (integer, text): which of the functions of one name.
     *
     * @param DbFunction<AbstractType> $function
     */
    protected function overload(DbFunction $function): string
    {
        return '';
    }

    /**
     * Who writes the statements of a function in the language of the database.
     *
     * @param \Closure(Expression): string $expression
     * @param \Closure(SelectQuery|InsertQuery|ModifyingQuery): string $query
     * @param \Closure(ColumnType): string $type
     */
    abstract protected function routineWriter(\Closure $expression, \Closure $query, \Closure $type): RoutineWriter;

    /** What the function promises of its value: MySQL makes none without, PostgreSQL computes it more often than needed. */
    abstract protected function traits(FunctionBody $body): string;

    /**
     * @param string $rest (parameters) RETURNS type …
     * @return non-empty-list<string>
     */
    abstract protected function written(string $name, string $rest, bool $orReplace): array;

    /**
     * How the body calls a parameter; $among: columns of tables are read there, too.
     *
     * @return non-empty-list<string>
     */
    abstract protected function argumentPath(string $function, string $parameter, bool $among): array;
}
