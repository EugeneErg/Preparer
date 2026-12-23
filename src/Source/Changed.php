<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * The rows a change returns, read by another statement: WITH d AS (DELETE … RETURNING …) INSERT … SELECT … FROM d
 * (docs/returning.md). Made by rows() of the change:
 *
 *     $moved = (new DeleteQuery($orders))->where($orders->total->less(10))->returning(['id' => $orders->id])->rows();
 *     $db->execute((new InsertQuery($archive, $moved))->set(['id' => $moved->id]));
 *
 * The change is made once, with the statement that reads it and in one step with it.
 */
final class Changed implements Source
{
    use HasFields;
    use Embeddable;

    /** @internal by rows() */
    public function __construct(public readonly InsertQuery|ModifyingQuery $change)
    {
        if ($change->getReturning() === []) {
            throw new InvalidArgumentException('A change is read by what it returns: say it by returning() first.');
        }
    }

    /** The very rows, read once more; the change is still made once. */
    public function reuse(): self
    {
        return new self($this->change);
    }

    /** @return array<string, AbstractType> every column, for select() */
    public function all(): array
    {
        $all = [];

        foreach ($this->change->getReturning() as $name => $value) {
            $all[$name] = $this->__get((string) $name);
        }

        return $all;
    }

    public function __get(string $column): AbstractType
    {
        return AbstractType::of($this->field($column, $this->typeOf($column)));
    }

    public function __isset(string $column): bool
    {
        return isset($this->change->getReturning()[$column]);
    }

    protected function field(string $name, SqlType $type): Field
    {
        $this->typeOf($name);

        return new Field($this, $name, $type);
    }

    private function typeOf(string $column): SqlType
    {
        $value = $this->change->getReturning()[$column] ?? throw new InvalidArgumentException(sprintf('The change returns no "%s".', $column));

        return $value->expression->sqlType();
    }
}
