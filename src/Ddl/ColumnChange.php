<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Type\MixedType;
use EugeneErg\Preparer\Type\BooleanType;
use DateTimeInterface;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * What ALTER TABLE does with a column (docs/ddl.md), made by Column:
 *
 *     Column::varchar(100)->change()             the column becomes exactly this
 *     Column::keep()->notNull()->default(5)      only what is said changes, the rest stays
 *     Column::rename('full_name')                a new name; ->notNull() and others go on
 *
 * ->after('email') and ->first() put it elsewhere: MySQL's, PostgreSQL moves no column (E15).
 */
final readonly class ColumnChange
{
    /**
     * @internal
     * @param Column<AbstractType>|null $column the whole of it; null — only what is said changes
     */
    public function __construct(
        public ?Column $column = null,
        public ?ColumnType $type = null,
        public ?bool $nullable = null,
        public ?Expression $default = null,
        public bool $dropsDefault = false,
        public ?string $newName = null,
        public ?string $after = null,
        public bool $first = false,
        /** '' — taken away */
        public ?string $comment = null,
        /** @var (\Closure(AbstractType): BooleanType)|null */
        public ?\Closure $check = null,
        public bool $dropsCheck = false,
        /** @var (\Closure(AbstractType): AbstractType)|null how the old value becomes one of the new type */
        public ?\Closure $using = null,
    ) {
    }

    /**
     * Another type, NOT NULL and DEFAULT kept.
     *
     * @template V of AbstractType = MixedType
     * @param (\Closure(V): AbstractType)|null $using see Column::change()
     */
    public function type(ColumnType $type, ?\Closure $using = null): self
    {
        /** @var (\Closure(AbstractType): AbstractType)|null $using */
        return $this->with(new self(type: $type, using: $using));
    }

    public function notNull(): self
    {
        return $this->with(new self(nullable: false));
    }

    public function nullable(): self
    {
        return $this->with(new self(nullable: true));
    }

    /** A literal, or an expression such as Sql::now(). */
    public function default(AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum|null $value): self
    {
        return $this->with(new self(default: $value instanceof AbstractType ? $value->expression : new Literal($value)));
    }

    public function withoutDefault(): self
    {
        return $this->with(new self(dropsDefault: true));
    }

    public function rename(string $name): self
    {
        return $this->with(new self(newName: $name));
    }

    /**
     * Another rule of its values instead of the one it has, if any. What it is given is a value of the column.
     *
     * @template V of AbstractType = MixedType
     * @param \Closure(V): BooleanType $rule
     */
    public function check(\Closure $rule): self
    {
        /** @var \Closure(AbstractType): BooleanType $rule */
        return $this->with(new self(check: $rule));
    }

    public function withoutCheck(): self
    {
        return $this->with(new self(dropsCheck: true));
    }

    /** Another comment; an empty one takes it away. */
    public function comment(string $text): self
    {
        return $this->with(new self(comment: $text));
    }

    /** Right after that column (MySQL). */
    public function after(string $column): self
    {
        return $this->with(new self(after: $column));
    }

    /** Before all the others (MySQL). */
    public function first(): self
    {
        return $this->with(new self(first: true));
    }

    /** @internal both, in one: what $next says goes over */
    public function with(self $next): self
    {
        $default = $next->default !== null || $next->dropsDefault ? $next : $this;
        $place = $next->hasPlace() ? $next : $this;
        $check = $next->check !== null || $next->dropsCheck ? $next : $this;
        $said = $this->column === null ? new self(
            type: $next->type ?? $this->type,
            nullable: $next->nullable ?? $this->nullable,
            default: $default->default,
            dropsDefault: $default->dropsDefault,
            comment: $next->comment ?? $this->comment,
        ) : new self($next->applied($this->column));

        return new self($said->column, $said->type, $said->nullable, $said->default, $said->dropsDefault, $next->newName ?? $this->newName, $place->after, $place->first, $said->comment, $check->check, $check->dropsCheck, $next->using ?? $this->using);
    }

    /** @internal */
    public function hasPlace(): bool
    {
        return $this->first || $this->after !== null;
    }

    /** @internal a database's own ALTER COLUMN … SET / DROP DEFAULT does it */
    public function onlyDefault(): bool
    {
        return $this->type === null && $this->nullable === null && $this->comment === null && !$this->hasPlace() && !$this->default instanceof Now;
    }

    /** @internal anything besides the name */
    public function changes(): bool
    {
        return $this->type !== null || $this->nullable !== null || $this->default !== null || $this->dropsDefault || $this->comment !== null || $this->hasPlace();
    }

    /**
     * @internal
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

        $column = $this->comment === null ? $column : $column->comment($this->comment);

        return match (true) {
            $this->default !== null => $column->default(AbstractType::of($this->default)),
            $this->dropsDefault => $column->withoutDefault(),
            default => $column,
        };
    }
}
