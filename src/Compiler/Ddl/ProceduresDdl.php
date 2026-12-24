<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use Closure;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Routine\ProcedureBody;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\DbProcedure;
use LogicException;

/**
 * Procedures of the database (docs/routines.md).
 *
 * @internal
 */
abstract class ProceduresDdl
{
    public function __construct(protected readonly DdlText $text, protected readonly ColumnsDdl $columns)
    {
    }

    /** @return non-empty-list<string> */
    public function create(CreateProcedure $statement): array
    {
        $procedure = $statement->procedure;
        $parameters = [];

        foreach ($procedure->parameters() as $name => $column) {
            $parameters[] = $procedure->mode($name) . ' ' . $this->text->quote($name) . ' ' . $this->columns->parameter($column->type);
        }

        return $this->written(
            $this->text->qualified($procedure->schema, $procedure->name),
            '(' . implode(', ', $parameters) . ') ' . $this->body($procedure),
            $statement->orReplace,
        );
    }

    public function drop(DropProcedure $statement): string
    {
        $procedure = $statement->procedure;

        return 'DROP PROCEDURE ' . ($statement->ifExists ? 'IF EXISTS ' : '') . ($procedure instanceof DbProcedure
            ? $this->text->qualified($procedure->schema, $procedure->name) . $this->overload($procedure)
            : $this->text->qualified($statement->schema, $procedure));
    }

    private function body(DbProcedure $procedure): string
    {
        $body = $procedure->body ?? throw new LogicException(sprintf('"%s" is described without its body: new DbProcedure(…, body: function ($a, $b) { … }).', $procedure->name));

        if (is_array($body)) {
            return $body[$this->text->spelling->family()] ?? throw new PlacementException(
                PlacementError::FeatureNotSupported,
                sprintf('The body of "%s" is not written for %s: [\'%2$s\' => \'…\'].', $procedure->name, $this->text->spelling->family()),
            );
        }

        $written = self::read($procedure, $body);

        return $this->routineWriter($this->text->expression(...), $this->text->select(...), $this->columns->parameter(...))->body($written->variables(), $written->steps());
    }

    public static function read(DbProcedure $procedure, Closure $body): ProcedureBody
    {
        $arguments = [];

        foreach ($procedure->parameters() as $name => $column) {
            $arguments[$name] = new Argument([$name], $column->type);
        }

        $arguments = new Arguments($arguments);
        $written = new ProcedureBody($arguments->all());
        $body($arguments, $written);

        return $written;
    }

    /** (IN integer, OUT text): which of the procedures of one name. */
    protected function overload(DbProcedure $procedure): string
    {
        return '';
    }

    /**
     * Who writes the statements in the language of the database.
     *
     * @param Closure(Expression): string $expression
     * @param Closure(SelectQuery|InsertQuery|ModifyingQuery): string $query
     * @param Closure(ColumnType): string $type
     */
    abstract protected function routineWriter(Closure $expression, Closure $query, Closure $type): RoutineWriter;

    /**
     * @param string $rest (parameters) and the body
     * @return non-empty-list<string>
     */
    abstract protected function written(string $name, string $rest, bool $orReplace): array;
}
