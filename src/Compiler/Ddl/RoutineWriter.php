<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Routine\Notifies;
use EugeneErg\Preparer\Routine\Call;
use Closure;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Routine\Assign;
use EugeneErg\Preparer\Routine\Branch;
use EugeneErg\Preparer\Routine\Execute;
use EugeneErg\Preparer\Routine\Fail;
use EugeneErg\Preparer\Routine\GiveBack;
use EugeneErg\Preparer\Routine\Leave;
use EugeneErg\Preparer\Routine\RowsLoop;
use EugeneErg\Preparer\Routine\Step;
use EugeneErg\Preparer\Routine\WhileLoop;
use EugeneErg\Preparer\Schema\ColumnType;
use LogicException;

/**
 * The statements of a function (docs/routines.md): what both languages say alike is here, the words of each in its own class.
 *
 * @internal
 */
abstract class RoutineWriter
{
    /**
     * @param Closure(Expression): string $expression
     * @param Closure(SelectQuery|InsertQuery|ModifyingQuery): string $query
     * @param Closure(ColumnType): string $type
     */
    public function __construct(
        protected readonly Spelling $spelling,
        protected readonly Closure $expression,
        protected readonly Closure $query,
        protected readonly Closure $type,
    ) {
    }

    /**
     * All that stands after RETURNS type and what the function promises.
     *
     * @param list<Argument> $variables
     * @param list<Step> $steps
     */
    abstract public function body(array $variables, array $steps): string;

    /** @param list<Step> $steps */
    protected function steps(array $steps): string
    {
        return implode(' ', array_map(fn (Step $step): string => match (true) {
            $step instanceof Assign => $this->assign(implode('.', array_map($this->spelling->quote(...), $step->variable->path)), ($this->expression)($step->value)),
            $step instanceof Branch => 'IF ' . ($this->expression)($step->condition) . ' THEN ' . $this->some($step->then)
                . ($step->else === [] ? '' : ' ELSE ' . $this->steps($step->else)) . ' END IF;',
            $step instanceof WhileLoop => $this->while($this->spelling->quote($step->label), ($this->expression)($step->condition), $this->some($step->steps)),
            $step instanceof RowsLoop => $this->rows($step, $this->steps($step->steps)),
            $step instanceof Leave => $this->leave($this->spelling->quote($step->label), $step->next),
            $step instanceof Notifies => $this->notify($step->channel, ($this->expression)($step->message)),
            $step instanceof Fail => $this->fail(($this->expression)($step->message)),
            $step instanceof Execute => ($this->query)($step->statement) . ';',
            $step instanceof Call => $this->call($step),
            $step instanceof GiveBack => 'RETURN ' . ($this->expression)($step->value) . ';',
            default => throw new LogicException('Unknown step ' . $step::class),
        }, $steps));
    }

    private function call(Call $call): string
    {
        $procedure = $call->procedure;

        return 'CALL ' . ($procedure->schema === null ? '' : $this->spelling->quote($procedure->schema) . '.') . $this->spelling->quote($procedure->name) . '(' . implode(', ', array_map(
            fn (string $name): string => isset($call->variables[$name]) ? $this->name($call->variables[$name]) : ($this->expression)($call->values[$name]),
            $procedure->order,
        )) . ');';
    }

    protected function name(Argument $variable): string
    {
        return $this->spelling->quote($variable->path[0]);
    }

    protected function declared(Argument $variable): string
    {
        return $this->name($variable) . ' ' . ($this->type)($variable->type) . ';';
    }

    /**
     * Statements where one at least has to stand.
     *
     * @param list<Step> $steps
     */
    protected function some(array $steps): string
    {
        return $steps === [] ? $this->nothing() : $this->steps($steps);
    }

    abstract protected function nothing(): string;

    abstract protected function assign(string $variable, string $value): string;

    abstract protected function while(string $label, string $condition, string $steps): string;

    abstract protected function rows(RowsLoop $loop, string $steps): string;

    abstract protected function leave(string $label, bool $next): string;

    abstract protected function notify(string $channel, string $message): string;

    abstract protected function fail(string $message): string;
}
