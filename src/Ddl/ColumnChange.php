<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * One thing changed in a column, the rest kept: ALTER COLUMN x SET DEFAULT 5 (AlterTable::setDefault() and others).
 *
 * @internal
 */
final readonly class ColumnChange
{
    public function __construct(
        public ?ColumnType $type = null,
        public ?bool $nullable = null,
        public ?Expression $default = null,
        public bool $dropsDefault = false,
    ) {
    }

    /** Both, in one. */
    public function then(self $next): self
    {
        $default = $next->default !== null || $next->dropsDefault ? $next : $this;

        return new self($next->type ?? $this->type, $next->nullable ?? $this->nullable, $default->default, $default->dropsDefault);
    }

    public function onlyDefault(): bool
    {
        return $this->type === null && $this->nullable === null && !$this->default instanceof Now;
    }

    /**
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    public function applied(Column $column): Column
    {
        $column = $this->type === null ? $column : $column->withType($this->type);
        $column = match ($this->nullable) {
            null => $column,
            true => $column->nullable(),
            false => $column->notNull(),
        };

        return match (true) {
            $this->default !== null => $column->default(AbstractType::of($this->default)),
            $this->dropsDefault => $column->withoutDefault(),
            default => $column,
        };
    }
}
