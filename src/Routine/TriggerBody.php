<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Compiler\Placement\Into;
use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\StringType;
use InvalidArgumentException;

/**
 * What a trigger does, the same for every database (docs/triggers.md):
 *
 *     body: function (Row $new, Row $old, TriggerBody $body) use ($log) {
 *         $body->execute((new InsertQuery($log))->set(['order_id' => $new->id, 'what' => $body->event()]));
 *     }
 *
 * PHP runs once, when the trigger is made.
 */
final class TriggerBody extends Steps
{
    /**
     * @internal
     * @param bool $before the new row may still be changed
     */
    public function __construct(private readonly Table $table, private readonly bool $before, private readonly Expression $event)
    {
        parent::__construct([]);
    }

    /** 'INSERT', 'UPDATE' or 'DELETE': what has happened to the row. */
    public function event(): StringType
    {
        return new StringType($this->event);
    }

    /** $variable = $value, as in a function; of a trigger that runs before the change a column of the new row, too. */
    public function set(AbstractType $variable, mixed $value): void
    {
        $of = $variable->expression;

        if (!$of instanceof Argument || count($of->path) === 1) {
            parent::set($variable, $value);

            return;
        }

        if (strtolower($of->path[0]) !== 'new' || !$this->before) {
            throw new InvalidArgumentException('Only the new row is changed, and before it is written: before: [Change::Update].');
        }

        $this->steps[] = new Assign($of, $this->read(Into::into($this->table, $of->path[1], $this->value($value))));
    }
}
