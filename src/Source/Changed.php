<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\Change;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * The rows of a change among the sources of another query, put there by from($change): what is taken of them are columns of
 * its table, and they are returned for that. In SQL, WITH d AS (DELETE … RETURNING …), they are read by the names said
 * there (docs/returning.md).
 *
 * @internal
 */
final class Changed implements Source
{
    use HasFields;
    use Embeddable;

    /** @param bool $named its columns are those said by RETURNING, not of the table */
    public function __construct(public readonly Change $change, public readonly bool $named = false)
    {
    }

    /** The very rows, read once more; the change is still made once. */
    public function reuse(): self
    {
        return new self($this->change, $this->named);
    }

    /** @return array<string, AbstractType> every column, for a list */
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
