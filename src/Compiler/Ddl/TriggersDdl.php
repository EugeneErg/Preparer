<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Routine\TriggerBody;
use EugeneErg\Preparer\Source\Table;
use InvalidArgumentException;
use LogicException;

/**
 * Triggers (docs/triggers.md).
 *
 * @internal
 */
abstract class TriggersDdl
{
    public function __construct(protected readonly DdlText $text, protected readonly ColumnsDdl $columns)
    {
    }

    /** @return non-empty-list<string> */
    abstract public function create(CreateTrigger $trigger): array;

    /** @return non-empty-list<string> */
    abstract public function drop(DropTrigger $trigger): array;

    /** <table>_<name>: MySQL has one trigger of a name in a schema, PostgreSQL one function. */
    protected static function nameOf(Table $table, string $name, string $suffix): string
    {
        $full = $table->getName() . '_' . $name . $suffix;

        return strlen($full) <= 63 ? $full : throw new InvalidArgumentException(sprintf('The trigger "%s" is "%s" in the database, longer than 63 bytes: give it a shorter name.', $name, $full));
    }

    /** Runs the PHP that writes it. */
    protected function written(CreateTrigger $trigger, Row|Table $new, Row|Table $old, Expression $event): TriggerBody
    {
        $body = new TriggerBody($trigger->table, $trigger->before !== [], $event);
        ($trigger->body)($new, $old, $body);

        return $body->steps() === [] ? throw new LogicException(sprintf('The trigger "%s" does nothing.', $trigger->name)) : $body;
    }

    /**
     * The new row or the old one: there, not there at this change (its values are NULL), or never.
     *
     * @param non-empty-list<Change> $at what has happened
     */
    protected static function row(CreateTrigger $trigger, string $word, Change $without, array $at): Row
    {
        return Row::ofTrigger($trigger->table, $word, $trigger->changes() === [$without] ? null : $at !== [$without]);
    }
}
