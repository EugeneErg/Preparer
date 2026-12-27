<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Schema\DbProcedure;
use Closure;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Routine\Body;
use EugeneErg\Preparer\Routine\Steps;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;

/**
 * BEGIN … END of CREATE FUNCTION, PROCEDURE and TRIGGER (docs/routines.md): SQL/PSM of the standard into the statements of Body.
 *
 * @internal
 */
final class RoutineBuilder
{
    /** @var list<string|null> the names of the loops around, the innermost last */
    private array $loops = [];

    /** @param Closure(Node): \EugeneErg\Preparer\Schema\ColumnType $type */
    public function __construct(private readonly Builder $builder, private readonly Tree $tree, private readonly Closure $type)
    {
    }

    /** @param list<Node> $steps */
    public function steps(Steps $body, array $steps): void
    {
        foreach ($steps as $step) {
            try {
                $this->step($body, $step);
            } catch (InvalidArgumentException $e) {
                throw $this->tree->error($step, $e->getMessage());
            }
        }
    }

    private function step(Steps $body, Node $step): void
    {
        match ($step->name) {
            'declare' => $this->declare($body, $step),
            'assignVariable' => $body->set($this->variable($step), $this->value($this->tree->first($step, 'value'))),
            'change' => $body->execute($this->builder->change($step)),
            'callStep' => $this->call($body, $step),
            'if' => $this->if($body, $step),
            'while' => $body->while($this->condition($this->tree->nodes($step)[0]), $this->loop($body, $step)),
            'forRows' => $this->rows($body, $step),
            'leave' => $this->leave($body, $step),
            'signal' => $this->signal($body, $step),
            'notify' => $body->notify(
                $this->tree->unquote($this->tree->token($step, 'name')->value),
                ($message = $this->tree->nodes($step)[0] ?? null) === null ? '' : new StringType($this->expression($message)),
            ),
            'returnValue' => ($body instanceof Body ? $body : throw $this->tree->error($step, 'RETURN is of a function: a trigger returns nothing, nor does a procedure.'))->return($this->value($this->tree->first($step, 'value'))),
            default => throw $this->tree->error($step, 'Unexpected ' . $step->name . '.'),
        };
    }

    /** CALL {$pay}(id, 100, r): a variable where a value is given back */
    private function call(Steps $body, Node $step): void
    {
        $procedure = $this->tree->object($this->tree->token($step, 'object'));

        if (!$procedure instanceof DbProcedure) {
            throw $this->tree->error($step, 'CALL is of a procedure: new DbProcedure(\'pay\', …) (docs/routines.md).');
        }

        $nodes = $this->tree->all($step, 'value');

        if (count($nodes) !== count($procedure->order)) {
            throw $this->tree->error($step, sprintf(
                'CALL inside a body gives a value for each parameter, a variable for OUT: %s(%s), %d given.',
                $procedure->name,
                implode(', ', array_map(static fn (string $name): string => ($procedure->mode($name) === 'IN' ? '' : $procedure->mode($name) . ' ') . $name, $procedure->order)),
                count($nodes),
            ));
        }

        $given = $taken = [];

        foreach ($procedure->order as $i => $name) {
            $value = $this->value($nodes[$i]);

            if (isset($procedure->in[$name])) {
                $given[] = $value;
            }

            if (isset($procedure->out[$name])) {
                $taken[$name] = $value instanceof AbstractType && $value->expression instanceof Argument
                    ? $value
                    : throw $this->tree->error($nodes[$i], sprintf('"%s" is given back: a variable stands there, DECLARE r type.', $name));
            }
        }

        $returned = $body->call($procedure(...$given));

        foreach ($taken as $name => $variable) {
            $body->set($variable, $returned->__get($name));
        }
    }

    private function declare(Steps $body, Node $step): void
    {
        $name = $this->tree->unquote($this->tree->token($step, 'name')->value);
        $value = $this->tree->first($step, 'value', false);
        $written = $value === null ? null : $this->value($value);
        $this->builder->names->arguments[strtolower($name)] = $body->variable(Column::of(($this->type)($this->tree->first($step, 'type'))), $written, $name)->expression;
    }

    private function variable(Node $step): AbstractType
    {
        $token = $this->tree->token($step, 'name');
        $name = $this->tree->unquote($token->value);
        $column = $this->tree->first($step, 'ofRow', false);

        if ($column !== null) {
            return AbstractType::of($this->builder->names->ofRow($step, $name, $this->tree->unquote($this->tree->token($column, 'name')->value)));
        }

        return AbstractType::of($this->builder->names->arguments[strtolower($name)]
            ?? throw $this->tree->error($token, sprintf('There is no variable "%s": DECLARE %1$s type.', $name)));
    }

    /** RETURN (SELECT …), or an expression */
    public function value(Node $value): AbstractType|SelectQuery
    {
        $of = $this->tree->nodes($value)[0];

        return $of->name === 'query' ? SelectQuery::of($this->builder->with->columnsNamed($of, ['value'], null)) : AbstractType::of($this->expression($of));
    }

    private function expression(Node $node): Expression
    {
        return $this->builder->expressions->expr($node, new Scope());
    }

    private function condition(Node $node): BooleanType
    {
        return new BooleanType($this->expression($node));
    }

    /** IF … THEN … ELSEIF … THEN … ELSE … END IF: each next one inside the ELSE of the one before */
    private function if(Steps $body, Node $step): void
    {
        $branches = $this->tree->all($step, 'branch');
        $else = $this->tree->first($step, 'else', false);
        $write = function (int $i) use (&$write, $body, $branches, $else): void {
            $parts = $this->tree->nodes($branches[$i]);
            $last = !isset($branches[$i + 1]);
            $body->if(
                $this->condition($parts[0]),
                fn () => $this->steps($body, array_slice($parts, 1)),
                match (true) {
                    !$last => static fn () => $write($i + 1),
                    $else !== null => fn () => $this->steps($body, $this->tree->nodes($else)),
                    default => null,
                },
            );
        };
        $write(0);
    }

    /** @return Closure(): void */
    private function loop(Steps $body, Node $step): Closure
    {
        $label = $this->tree->first($step, 'label', false);
        $name = $label === null ? null : strtolower($this->tree->unquote($this->tree->token($label, 'name')->value));

        return function () use ($body, $step, $name): void {
            $this->loops[] = $name;
            $this->steps($body, $this->tree->nodes($this->tree->first($step, 'steps')));
            array_pop($this->loops);
        };
    }

    /** FOR o AS (SELECT id, total FROM …) DO … o.total … END FOR */
    private function rows(Steps $body, Node $step): void
    {
        $of = strtolower($this->tree->unquote($this->tree->token($step, 'name')->value));
        $query = $this->builder->queries->topQuery($this->tree->first($step, 'query'));
        $columns = array_map(static fn (int|string $name): string => $of . '.' . strtolower((string) $name), array_keys($query->getSelect()));
        $around = $this->builder->names->arguments;
        $write = $this->loop($body, $step);
        $body->forEach($query, function (AbstractType ...$row) use ($columns, $write): void {
            foreach (array_values($row) as $i => $value) {
                $this->builder->names->arguments[$columns[$i]] = $value->expression;
            }

            $write();
        });
        $this->builder->names->arguments = $around;
    }

    private function leave(Steps $body, Node $step): void
    {
        $name = strtolower($this->tree->unquote($this->tree->token($step, 'name')->value));
        $at = array_search($name, array_reverse($this->loops), true);

        if ($at === false) {
            throw $this->tree->error($step, sprintf('There is no loop "%s" around: %1$s: WHILE … DO … END WHILE.', $name));
        }

        $step->get('next') === null ? $body->break($at + 1) : $body->continue($at + 1);
    }

    private function signal(Steps $body, Node $step): void
    {
        $state = $this->tree->token($step, 'state');

        if (trim($state->value) !== "'45000'") {
            throw $this->tree->error($step, "Write SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = …: the state the standard leaves to users.");
        }

        $body->fail(new StringType($this->expression($this->tree->nodes($step)[0])));
    }
}
