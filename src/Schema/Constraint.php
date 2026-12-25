<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Enum\Deferrable;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Field;

/**
 * A table constraint. Named when created: by you, or by the PostgreSQL convention
 * (users_pkey, users_email_key, orders_user_id_fkey, users_balance_check), so it can be dropped by name.
 */
final readonly class Constraint
{
    /**
     * @param list<string> $columns
     * @param list<Field> $references
     */
    private function __construct(
        public ConstraintKind $kind,
        public ?string $name,
        public array $columns = [],
        public ?string $referencedTable = null,
        public ?string $referencedSchema = null,
        public array $references = [],
        public ReferenceAction $onDelete = ReferenceAction::NoAction,
        public ReferenceAction $onUpdate = ReferenceAction::NoAction,
        public ?Expression $check = null,
        public bool $nullsEqual = false,
        public ?Deferrable $deferrable = null,
        /** The range that may not overlap among rows of the same columns; $check — the rows it is for. */
        public ?string $withoutOverlaps = null,
    ) {
    }

    /** @param list<string> $columns */
    public static function primaryKey(array $columns, ?string $name = null): self
    {
        return new self(ConstraintKind::PrimaryKey, $name, $columns);
    }

    /**
     * @param list<string> $columns
     * @param bool $nullsEqual a row with NULL there is one, as with any other value (NULLS NOT DISTINCT, PostgreSQL 15); NULLs differ otherwise
     */
    public static function unique(array $columns, ?string $name = null, bool $nullsEqual = false): self
    {
        return new self(ConstraintKind::Unique, $name, $columns, nullsEqual: $nullsEqual);
    }

    /**
     * @param list<string> $columns
     * @param non-empty-list<Field|\EugeneErg\Preparer\Type\AbstractType> $references columns of one other table, in the same order
     */
    public static function foreignKey(
        array $columns,
        array $references,
        ReferenceAction $onDelete = ReferenceAction::NoAction,
        ReferenceAction $onUpdate = ReferenceAction::NoAction,
        ?string $name = null,
    ): self {
        $references = array_map(static fn ($r): Field => $r instanceof Field ? $r : ($r->expression instanceof Field
            ? $r->expression
            : throw new \InvalidArgumentException('A foreign key references columns: $table->column.')), $references);
        $table = $references[0]->source;

        if (!$table instanceof \EugeneErg\Preparer\Source\Table) {
            throw new \InvalidArgumentException('A foreign key references columns of a table.');
        }

        return new self(
            ConstraintKind::ForeignKey,
            $name,
            $columns,
            $table->getName(),
            $table->getSchema(),
            $references,
            $onDelete,
            $onUpdate,
        );
    }

    /**
     * UNIQUE (room, during WITHOUT OVERLAPS): no two rows of one room have ranges that overlap (docs/ddl.md).
     *
     * @param list<string> $columns none — no two rows at all
     * @param string $range a column of a range, or of several
     * @param BooleanType|Expression|null $where only of the rows it holds for
     */
    public static function withoutOverlaps(array $columns, string $range, BooleanType|Expression|null $where = null, ?string $name = null): self
    {
        return new self(ConstraintKind::Exclusion, $name, $columns, check: $where instanceof BooleanType ? $where->expression : $where, withoutOverlaps: $range);
    }

    public static function check(Expression|\EugeneErg\Preparer\Type\BooleanType $condition, ?string $name = null): self
    {
        return new self(ConstraintKind::Check, $name, check: $condition instanceof Expression ? $condition : $condition->expression);
    }

    /**
     * The key is checked at COMMIT, not at each statement: rows may refer to those not there yet, and unique values change
     * places. PostgreSQL's (docs/ddl.md).
     *
     * @param bool $immediate after each statement, until SET CONSTRAINTS says otherwise for the transaction
     */
    public function deferrable(bool $immediate = false): self
    {
        if ($this->kind === ConstraintKind::Check) {
            throw new \InvalidArgumentException('A CHECK is always checked at once: deferrable() is of a key.');
        }

        return new self(
            $this->kind,
            $this->name,
            $this->columns,
            $this->referencedTable,
            $this->referencedSchema,
            $this->references,
            $this->onDelete,
            $this->onUpdate,
            check: $this->check,
            nullsEqual: $this->nullsEqual,
            withoutOverlaps: $this->withoutOverlaps,
            deferrable: $immediate ? Deferrable::Immediate : Deferrable::Deferred,
        );
    }

    /** The name it gets in the table $table. */
    public function nameIn(string $table): string
    {
        return $this->name ?? match ($this->kind) {
            ConstraintKind::PrimaryKey => $table . '_pkey',
            ConstraintKind::Unique => $table . '_' . implode('_', $this->columns) . '_key',
            ConstraintKind::Exclusion => $table . '_' . implode('_', [...$this->columns, (string) $this->withoutOverlaps]) . '_excl',
            ConstraintKind::ForeignKey => $table . '_' . implode('_', $this->columns) . '_fkey',
            // by the condition's structure without object ids: the same name in every run and dialect
            ConstraintKind::Check => $table . '_' . substr(md5((string) preg_replace('/#\d+/', '', (string) $this->check?->identity())), 0, 8) . '_check',
        };
    }
}
