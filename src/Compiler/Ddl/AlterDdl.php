<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Schema\ConstraintKind;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Schema\IndexChange;
use EugeneErg\Preparer\Schema\IndexDrop;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;

/**
 * ALTER TABLE: its columns, constraints and indexes changed.
 *
 * @internal
 */
class AlterDdl
{
    public function __construct(
        protected readonly DdlText $text,
        protected readonly ColumnsDdl $columns,
        protected readonly ConstraintsDdl $constraints,
        protected readonly IndexesDdl $indexes,
        protected readonly PartitionsDdl $partitions,
    ) {
    }

    /**
     * One ALTER TABLE; in PostgreSQL a RENAME COLUMN cannot share it with other changes,
     * so there the changes are split around renames into several statements, in order.
     *
     * @return non-empty-list<string>
     */
    public function write(AlterTable $statement): array
    {
        $table = $statement->table;
        $groups = [[]];
        $clauses = &$groups[0];
        // the types of columns (docs/ddl.md, Т1): made before the ALTER TABLE, dropped after it
        $before = [];
        $after = [];
        // what keeps constraints, made last
        $kept = [];
        // rules of columns dropped first of all
        $first = [];

        $changes = $this->columnChanges($statement);
        // the columns changed besides their names
        $changed = [];
        // what is said about the columns, by the names they get
        $comments = [];
        $names = [];

        foreach ($changes as $change) {
            $names += $change[0] === 'renameColumn' ? [(string) $change[1] => (string) $change[2]] : [];
        }

        foreach ($changes as $change) {
            $changed += in_array($change[0], ['addColumn', 'alterColumn', 'changeColumn', 'written'], true) ? [(string) $change[1] => true] : [];
        }

        foreach ($changes as $change) {
            $kind = $change[0];

            if ($kind === 'addColumn' || $kind === 'alterColumn') {
                [, $name, $column, $said] = $change;
                assert(is_string($name) && $column instanceof Column && $said instanceof ColumnChange);
                $place = $this->place($said);
                // a column given here is named as one of the table
                $column = (new Table($table->getName(), $table->getSchema(), [$name => $column]))->getColumns()[$name];
                $old = $statement->getKnown()->getColumns()[$name] ?? null;
                array_push($before, ...$this->withoutDefault($table, $name, $said));

                if ($kind === 'addColumn') {
                    array_push($before, ...$this->columns->own($column->type)['create']);
                } elseif ($this->columns->own($column->type)['create'] !== []) {
                    array_push($before, ...$this->withoutOldDefault($table, $name, $old));
                    array_push($before, ...$this->columns->retypeEnum($this->text->name($table), $this->text->quote($name), $column->type, $said->using === null ? null : $this->columns->converted($statement, $name, $said->using, null)));
                } elseif ($old !== null) {
                    array_push($after, ...$this->columns->own($old->type)['drop']);
                }

                // renamed by the same clause (MySQL's CHANGE), or as it is
                $to = (string) ($change[4] ?? $name);
                $definition = $this->columns->definition($table, $to, $column);
                // the column becomes exactly this: with no comment, unless it is known to have none
                $none = $kind === 'addColumn' || ($old !== null && $old->comment === null) ? null : '';
                $comments = [...$comments, ...$this->columns->commented($table, $names[$to] ?? $to, $column->comment ?? $none)];

                if ($kind === 'addColumn') {
                    $clauses[] = 'ADD COLUMN ' . $definition . $place;

                    foreach ($this->constraints->all(new Table($table->getName(), $table->getSchema(), [$name => $column])) as $constraint) {
                        // a rule may read the other columns too
                        if ($constraint->kind !== ConstraintKind::Check) {
                            $clauses[] = 'ADD ' . $this->constraints->write($table, $constraint);
                        }
                    }

                    if ($column->check !== null) {
                        $clauses[] = $this->constraints->addCheck($table, $name, $column, $column->check);
                    }
                } else {
                    // the CHECK that keeps the column inside its type follows the type: the old one dropped first
                    // (before the statement that moves the column to an enum), the new one added where the database does not
                    $check = $table->getName() . '_' . $name . '_type';

                    if ($old !== null && !$this->dropsByUsing($said) && $this->columns->check($old->type, $this->text->quote($name)) !== null) {
                        $drop = $this->constraints->drop($check, $table->getName());
                        $this->columns->own($column->type)['create'] === [] ? $clauses[] = $drop : array_unshift($before, 'ALTER TABLE ' . $this->text->name($table) . ' ' . $drop);
                    }

                    $newName = $table->getName() . '_' . $to . '_type';
                    $newCheck = $this->columns->check($column->type, $this->text->quote($to));
                    $altered = $this->columns->altered(
                        $this->text->quote($name),
                        $definition,
                        $this->columns->type($column->type),
                        $column->nullable,
                        $column->default === null ? null : $this->columns->default(
                            $this->text->expression($column->default, $table),
                            $column->default instanceof Literal,
                            $column->default instanceof Now,
                            $column->type,
                        ),
                        $this->columns->generated($table, $column),
                        $this->columns->generated($table, $old),
                    );

                    // a database that alters by the whole definition (MySQL's MODIFY) has the CHECK in it
                    if ($newCheck !== null && !str_contains(implode(' ', $altered), 'CONSTRAINT ' . $this->text->quote($newName))) {
                        $altered[] = 'ADD CONSTRAINT ' . $this->text->quote($newName) . ' CHECK (' . $newCheck . ')';
                    }

                    $altered[0] = $this->using($statement, $name, $to, $column->type, $said, $altered[0] . $place);
                    array_push($clauses, ...$altered);
                }
            } elseif ($kind === 'changeColumn') {
                assert($change[2] instanceof ColumnChange);
                $comments = [...$comments, ...$this->columns->commented($table, $names[(string) $change[1]] ?? (string) $change[1], $change[2]->comment)];
                array_push($before, ...$this->withoutDefault($table, (string) $change[1], $change[2]));
                $clauses = [...$clauses, ...$this->changeColumn($statement, (string) $change[1], $change[2], $before, $after)];
            } elseif ($kind === 'written') {
                // a column written anew by the database's dialect
                $clauses[] = (string) $change[2];
            } elseif ($kind === 'dropColumn') {
                $clauses[] = 'DROP COLUMN ' . $this->text->quote((string) $change[1]);
                $old = $statement->getKnown()->getColumns()[(string) $change[1]] ?? null;
                array_push($after, ...($old === null ? [] : $this->columns->own($old->type)['drop']));
            } elseif ($kind === 'renameColumn') {
                array_push($after, ...$this->columns->renameTypes($table, $table->getName(), [(string) $change[1], (string) $change[2]]));
                $rename = 'RENAME COLUMN ' . $this->text->quote((string) $change[1]) . ' TO ' . $this->text->quote((string) $change[2]);

                // a column of two names in one statement: MySQL finds it by neither
                if ($this->text->supports(DdlFeature::RenameWithOtherChanges) && !isset($changed[(string) $change[1]]) && !isset($changed[(string) $change[2]])) {
                    $clauses[] = $rename;
                } else {
                    unset($clauses);
                    $groups[] = [$rename];
                    $groups[] = [];
                    $clauses = &$groups[count($groups) - 1];
                }
            } elseif ($kind === 'columnCheck') {
                [, $name, $to, $rule, $column] = $change;
                assert(is_string($name) && is_string($to) && ($rule === null || $rule instanceof \Closure) && ($column === null || $column instanceof Column));
                $old = ConstraintsDdl::checkName($table, $name);

                // before all the rest: the old rule may not be of the new type or name
                if ($this->hasCheck($statement, $name, $old, $rule === null)) {
                    $first[] = $this->constraints->dropCheck($old);
                }

                if ($rule !== null) {
                    $clauses[] = $this->constraints->addCheck($table, $to, $column ?? $statement->getKnown()->getColumns()[$name] ?? null, $rule);
                }
            } elseif ($kind === 'addConstraint') {
                assert($change[1] instanceof Constraint);
                $written = $this->constraints->write($table, $change[1]);
                $clauses = $written === '' ? $clauses : [...$clauses, 'ADD ' . $written];
                [$around, $made] = $this->constraints->around($table, [$change[1]], $statement->getKnown(), filled: true);
                array_push($before, ...$around);
                array_push($kept, ...$made);
            } else {
                assert($change[1] instanceof Constraint || is_string($change[1]));
                $dropped = $this->constraints->drop($change[1], $table->getName());
                $clauses = $dropped === '' ? $clauses : [...$clauses, $dropped];
                array_push($before, ...($change[1] instanceof Constraint ? $this->constraints->beforeDrop($change[1], $table) : []));
            }
        }

        if ($statement->comment !== null) {
            if ($this->text->supports(DdlFeature::CommentsInside)) {
                $clauses[] = 'COMMENT = ' . $this->text->spelling->literal($statement->comment);
            } else {
                array_unshift($comments, 'COMMENT ON TABLE ' . $this->text->name($table) . ' IS ' . ($statement->comment === '' ? 'NULL' : $this->text->spelling->literal($statement->comment)));
            }
        }

        [$dropped, $renamed, $made] = $this->indexChanges($statement);
        $added = [];

        if ($this->text->supports(DdlFeature::IndexesOfTable)) {
            $groups[0] = [...array_map($this->indexes->dropClause(...), $dropped), ...$groups[0]];
            array_push($clauses, ...$renamed, ...array_map(fn (IndexText $i): string => 'ADD ' . $i->clause($this->text->spelling), $made->made));
            [$dropped, $renamed] = [[], []];
        } else {
            $dropped = array_map(fn (string $name): string => $this->indexes->drop($name, $this->text->name($table), $table->getSchema(), false), $dropped);
            $added = array_map(fn (IndexText $i): string => $this->indexes->statement($i, $this->text->name($table), false, false), $made->made);
        }

        unset($clauses);
        $groups[0] = [...$this->together() ? $first : [], ...$groups[0]];
        $before = [...$first === [] || $this->together() ? [] : ['ALTER TABLE ' . $this->text->name($table) . ' ' . implode(', ', $first)], ...$before];
        $statements = [];

        foreach ($groups as $group) {
            if ($group !== []) {
                $statements[] = 'ALTER TABLE ' . $this->text->name($table) . ' ' . implode(', ', $group);
            }
        }

        // an index goes before its column would take it along, and is made of the columns as they have become
        $statements = [...$dropped, ...$made->before, ...$before, ...$statements, ...$after, ...$renamed, ...$added, ...$made->after, ...$comments, ...$kept, ...$this->partitions->alter($statement),
            ...$statement->rowSecurity === null ? [] : (new PoliciesDdl($this->text))->alter($table, $statement->rowSecurity)];

        return $statements === [] ? throw new LogicException('ALTER TABLE without changes.') : $statements;
    }

    /** The clause of another type, with how the old values become new ones. */
    protected function using(AlterTable $statement, string $name, string $to, ColumnType $type, ColumnChange $change, string $clause): string
    {
        return $change->using === null || $this->columns->own($type)['create'] !== [] ? $clause : $clause . ' USING ' . $this->columns->converted($statement, $name, $change->using, $type);
    }

    /** Whether the CHECK of the old type goes with using(). */
    protected function dropsByUsing(ColumnChange $change): bool
    {
        return false;
    }

    /**
     * A default that is said anew: PostgreSQL would turn the old one into the new type first, and it may not go.
     *
     * @return list<string>
     */
    protected function withoutDefault(Table $table, string $name, ColumnChange $change): array
    {
        return $change->using !== null && ($change->column !== null || $change->default !== null || $change->dropsDefault)
            ? ['ALTER TABLE ' . $this->text->name($table) . ' ALTER COLUMN ' . $this->text->quote($name) . ' DROP DEFAULT']
            : [];
    }

    /** Whether the old rule of a column goes in one statement with the rest: where a statement is all that is done as a whole. */
    protected function together(): bool
    {
        return false;
    }

    /** Whether there is, or may be, a rule of the column to drop. */
    protected function hasCheck(AlterTable $statement, string $column, string $name, bool $asked): bool
    {
        return true;
    }

    /** @return array{list<string>, list<string>, IndexSet} the names of those dropped, those renamed as statements, those made */
    private function indexChanges(AlterTable $statement): array
    {
        $table = $statement->table;
        [$dropped, $renamed, $made] = [[], [], []];

        foreach ($statement->getIndexes() as $name => $index) {
            $key = (string) $name;
            $name = Index::nameOf($table->getName(), $key, $index->exact);

            if ($index instanceof IndexDrop || $index instanceof IndexChange && $index->index !== null) {
                $dropped[] = $name;
            }

            if ($index instanceof IndexChange && $index->newName !== null) {
                $renamed[] = $this->indexes->rename($this->text->quote($name), $this->text->quote(Index::nameOf($table->getName(), $index->newName, $index->exactNew)), $table->getSchema());
            }

            $new = $index instanceof IndexChange ? $index->index : $index;
            $made += $new instanceof Index ? [$key => $new] : [];
        }

        return [$dropped, $renamed, $this->indexes->of($made, $made === [] ? $table : $statement->changed())];
    }

    /**
     * ALTER COLUMN x SET DEFAULT 5 and others: one thing by itself, as the standard has it. The type moves what keeps it:
     * its CHECK and, in a database that has them, the type of its values.
     *
     * @param list<string> $before
     * @param list<string> $after
     * @return list<string>
     */
    private function changeColumn(AlterTable $statement, string $name, ColumnChange $change, array &$before, array &$after): array
    {
        $table = $statement->table;
        $quoted = $this->text->quote($name);
        $old = $statement->getKnown()->getColumns()[$name] ?? null;
        $of = 'ALTER COLUMN ' . $quoted . ' ';
        $clauses = [];
        $this->place($change);

        if ($change->type !== null) {
            $column = (new Table($table->getName(), $table->getSchema(), [$name => Column::of($change->type)]))->getColumns()[$name];
            $check = $table->getName() . '_' . $name . '_type';

            if ($old !== null && $this->columns->check($old->type, $quoted) !== null) {
                $drop = $this->constraints->drop($check, $table->getName());
                $this->columns->own($column->type)['create'] === [] ? $clauses[] = $drop : $before[] = 'ALTER TABLE ' . $this->text->name($table) . ' ' . $drop;
            }

            // a default is of the old type: set anew after it
            if ($old?->default !== null && [...$this->columns->own($column->type)['create'], ...$this->columns->own($old->type)['create']] !== []) {
                array_push($before, ...$this->withoutOldDefault($table, $name, $old));
                $change = (new ColumnChange(default: $old->default))->with($change);
            }

            if ($this->columns->own($column->type)['create'] !== []) {
                array_push($before, ...$this->columns->retypeEnum($this->text->name($table), $quoted, $column->type, $change->using === null ? null : $this->columns->converted($statement, $name, $change->using, null)));
            } else {
                $clauses[] = $this->using($statement, $name, $name, $column->type, $change, $of . 'TYPE ' . $this->columns->type($column->type));
                array_push($after, ...($old === null ? [] : $this->columns->own($old->type)['drop']));
            }

            if (($range = $this->columns->check($column->type, $quoted)) !== null) {
                $clauses[] = 'ADD CONSTRAINT ' . $this->text->quote($check) . ' CHECK (' . $range . ')';
            }
        }

        if ($change->nullable !== null) {
            $clauses[] = $of . ($change->nullable ? 'DROP NOT NULL' : 'SET NOT NULL');
        }

        if ($change->default !== null) {
            $clauses[] = $of . 'SET ' . $this->columns->default(
                $this->text->expression($change->default, $table),
                $change->default instanceof Literal,
                $change->default instanceof Now,
                $change->type ?? $old->type ?? ColumnType::raw('unknown'),
            );
        } elseif ($change->dropsDefault) {
            $clauses[] = $of . 'DROP DEFAULT';
        }

        return $clauses;
    }

    /**
     * @param Column<AbstractType>|null $old
     * @return list<string>
     */
    private function withoutOldDefault(Table $table, string $name, ?Column $old): array
    {
        return $old?->default === null ? [] : ['ALTER TABLE ' . $this->text->name($table) . ' ALTER COLUMN ' . $this->text->quote($name) . ' DROP DEFAULT'];
    }

    /** AFTER c, FIRST: where the column stands; '' when it is not said. */
    protected function place(ColumnChange $change): string
    {
        return $change->hasPlace()
            ? throw new PlacementException(PlacementError::FeatureNotSupported, 'after() and first(): PostgreSQL puts a new column last and moves none. Columns are read by their names, so leave the place out (docs/ddl.md).')
            : '';
    }

    /**
     * The changes of an ALTER TABLE as this database makes them.
     *
     * @return list<non-empty-list<mixed>>
     */
    protected function columnChanges(AlterTable $statement): array
    {
        return $statement->getChanges();
    }
}
