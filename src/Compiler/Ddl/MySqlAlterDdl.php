<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\ColumnChange;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Function\Now;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Source\Table;
use LogicException;

/** @internal */
final class MySqlAlterDdl extends AlterDdl
{
    protected function together(): bool
    {
        return true;
    }

    /** There is no IF EXISTS: what the database wrote of the table says it, or its description. */
    protected function hasCheck(AlterTable $statement, string $column, string $name, bool $asked): bool
    {
        return $statement->getWritten() === null
            ? $asked || ($statement->table->getColumns()[$column] ?? null)?->check !== null
            : str_contains($statement->getWritten(), 'CONSTRAINT ' . $this->text->quote($name) . ' ');
    }

    /** The end of the name of the column the new values are counted in. */
    public const USING = '_using';

    /**
     * MySQL has no USING: a column beside is generated of the old one, and takes its place. A value that does not go fails the
     * first statement, with nothing changed; what is written meanwhile is counted too; the last one does all the rest at
     * once (docs/ddl.md).
     */
    public function write(AlterTable $statement): array
    {
        $before = [];

        foreach ($statement->getChanges() as $change) {
            $said = $change[0] === 'alterColumn' ? $change[3] ?? null : $change[2] ?? null;

            if (!$said instanceof ColumnChange || $said->using === null) {
                continue;
            }

            $name = (string) $change[1];
            $type = $said->column->type ?? $said->type ?? throw new LogicException('using: of no type.');
            $type = (new Table($statement->table->getName(), $statement->table->getSchema(), [$name => Column::of($type)]))->getColumns()[$name]->type;
            $alter = 'ALTER TABLE ' . $this->text->name($statement->table) . ' ';
            $new = $this->text->quote($name . self::USING) . ' ' . $this->columns->type($type);
            $before[] = $alter . 'ADD COLUMN ' . $new . ' GENERATED ALWAYS AS (' . $this->columns->converted($statement, $name, $said->using, $type) . ') STORED AFTER ' . $this->text->quote($name);
        }

        return [...$before, ...parent::write($statement)];
    }

    protected function using(AlterTable $statement, string $name, string $to, ColumnType $type, ColumnChange $change, string $clause): string
    {
        if ($change->using === null) {
            return $clause;
        }

        $written = $statement->getWritten() ?? throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
            'using: of "%s": MySQL makes the column anew with all that is on it, which is not known here: run the statement by Connection, which reads it from the database (docs/ddl.md).',
            $name,
        ));
        $quoted = $this->text->quote($name);
        // an index may be of several of them: all are said once, with the first
        [$drops, $adds] = $statement->getConverted()[0] === $name ? $this->standing($statement, $written) : [[], []];
        $clause = (string) preg_replace('/^(?:MODIFY COLUMN |CHANGE COLUMN `(?:[^`]|``)+` )/', '', $clause);

        return implode(', ', [...$drops, 'DROP COLUMN ' . $quoted, 'CHANGE COLUMN ' . $this->text->quote($name . self::USING) . ' ' . $clause, ...$adds]);
    }

    /**
     * What stands on the converted columns, from SHOW CREATE TABLE: dropped before they go, and added to the new ones.
     *
     * @return array{list<string>, list<string>}
     */
    private function standing(AlterTable $statement, string $written): array
    {
        [$drops, $adds, $names, $gone] = [[], [], [], []];

        foreach ($statement->getConverted() as $name) {
            $names[$this->text->quote($name)] = $this->text->quote($name);
            $gone[$this->text->quote($statement->table->getName() . '_' . $name . '_type')] = true; // of the old type
        }

        // a rule said anew is dropped with it
        $rules = [];

        foreach ($statement->getChanges() as $change) {
            if ($change[0] === 'renameColumn' && isset($names[$this->text->quote((string) $change[1])])) {
                $names[$this->text->quote((string) $change[1])] = $this->text->quote((string) $change[2]);
            } elseif ($change[0] === 'columnCheck') {
                $rules[] = $this->text->quote(ConstraintsDdl::checkName($statement->table, (string) $change[1]));
            }
        }

        foreach (explode("\n", $written) as $line) {
            $line = rtrim(trim($line), ',');
            $at = strpos($line, '(');

            if ($at === false || preg_match('/^(?:(PRIMARY) KEY|(?:UNIQUE |FULLTEXT |SPATIAL )?KEY (`(?:[^`]|``)+`)|CONSTRAINT (`(?:[^`]|``)+`) (CHECK|FOREIGN))/', $line, $m) !== 1) {
                continue;
            }

            $moved = strtr(substr($line, $at), $names);

            if (array_filter(array_keys($names), static fn (string $n): bool => str_contains(substr($line, $at), $n)) === []) {
                continue;
            }

            if (($m[4] ?? '') === 'FOREIGN') {
                throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('using: a column of the foreign key %s: MySQL makes the column anew. Drop the key, change the column, add the key again.', $m[3]));
            }

            if (($m[4] ?? '') === 'CHECK') {
                if (in_array($m[3], $rules, true)) {
                    continue;
                }

                $drops[] = 'DROP CHECK ' . $m[3];

                if (isset($gone[$m[3]])) {
                    continue;
                }
            } else {
                $drops[] = $m[1] === 'PRIMARY' ? 'DROP PRIMARY KEY' : 'DROP INDEX ' . $m[2];
            }

            $adds[] = 'ADD ' . substr($line, 0, $at) . $moved;
        }

        return [$drops, $adds];
    }

    protected function dropsByUsing(ColumnChange $change): bool
    {
        return $change->using !== null;
    }

    protected function withoutDefault(Table $table, string $name, ColumnChange $change): array
    {
        return [];
    }

    protected function place(ColumnChange $change): string
    {
        return $change->first ? ' FIRST' : ($change->after === null ? '' : ' AFTER ' . $this->text->quote($change->after));
    }

    /**
     * MySQL changes the default by itself, and all else by writing the column anew: from what SHOW CREATE TABLE says of
     * it, or from the table's description. All that is changed in a column is one clause.
     */
    protected function columnChanges(AlterTable $statement): array
    {
        $changes = [];
        $of = [];

        foreach ($statement->getChanges() as $change) {
            if (!($change[2] ?? null) instanceof ColumnChange) {
                $changes[] = $change;
                continue;
            }

            $name = (string) $change[1];
            $of[$name] ??= count($changes);
            $before = $changes[$of[$name]][2] ?? null;
            $changes[$of[$name]] = ['changeColumn', $name, $before instanceof ColumnChange ? $before->with($change[2]) : $change[2]];
        }

        $renamed = [];

        foreach ($changes as $i => $change) {
            if ($change[0] === 'renameColumn') {
                $renamed[(string) $change[1]] = [$i, (string) $change[2]];
            }
        }

        foreach ($changes as $i => $change) {
            $name = (string) ($change[1] instanceof Constraint ? '' : $change[1]);
            [$at, $to] = $renamed[$name] ?? [null, null];

            if (isset($of[$name]) && $of[$name] === $i) {
                assert($change[2] instanceof ColumnChange);
                $changes[$i] = $this->rewritten($statement, $name, $change[2], $to);
            } elseif ($change[0] === 'alterColumn' && $to !== null) {
                $changes[$i][4] = $to;
            } else {
                continue;
            }

            // a new name goes with the new definition, CHANGE COLUMN a b …: one statement, done as a whole or not at all
            if ($at !== null && $changes[$i][0] !== 'changeColumn') {
                unset($changes[$at]);
            }
        }

        return array_values($changes);
    }

    /** @return non-empty-list<mixed> */
    private function rewritten(AlterTable $statement, string $name, ColumnChange $change, ?string $to): array
    {
        $table = $statement->table;
        $quoted = $this->text->quote($name);
        $written = $statement->getWritten() === null ? null : MySqlColumnText::of($statement->getWritten(), $quoted);

        if ($change->onlyDefault() && ($to === null || $written === null) && !($change->default instanceof Literal && $written?->takesNoLiteral() === true)) {
            return ['changeColumn', $name, $change];
        }

        $old = $table->getColumns()[$name] ?? null;

        if ($written === null) {
            return $old !== null
                ? ['alterColumn', $name, $change->applied($old), $change, $to ?? $name]
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf(
                    'MySQL writes a column anew to change its type or NOT NULL, and "%s" is not known here: run the statement by Connection, which reads it from the database, or describe the table (docs/ddl.md).',
                    $name,
                ));
        }

        $check = $table->getName() . '_' . $name . '_type';
        $newCheck = $table->getName() . '_' . ($to ?? $name) . '_type';
        $newName = $this->text->quote($to ?? $name);
        $type = $change->type === null ? null : (new Table($table->getName(), $table->getSchema(), [$name => Column::of($change->type)]))->getColumns()[$name]->type;
        $range = $type === null ? null : $this->columns->check($type, $newName);
        $before = $type !== null && $change->using === null && str_contains((string) $statement->getWritten(), 'CONSTRAINT ' . $this->text->quote($check) . ' ')
            ? $this->constraints->drop($check, $table->getName()) . ', '
            : '';
        $default = $change->default === null ? null : ($change->default instanceof Now
            ? 'DEFAULT CURRENT_TIMESTAMP' . $written->fraction($type === null ? null : $this->columns->type($type))
            : $this->columns->default($this->text->expression($change->default, $table), $change->default instanceof Literal && !$written->takesNoLiteral(), false, $type ?? ColumnType::raw('unknown')));

        $clause = ($to === null ? 'MODIFY COLUMN ' : 'CHANGE COLUMN ' . $quoted . ' ') . $written->write($newName, $type === null ? null : $this->columns->type($type), $change->nullable, $default, $change->dropsDefault, $change->comment === null ? null : $this->text->spelling->literal($change->comment)) . $this->place($change);
        $clause = $type === null ? $clause : $this->using($statement, $name, $to ?? $name, $type, $change, $clause);

        return ['written', $name, $before . $clause . ($range === null ? '' : ', ADD CONSTRAINT ' . $this->text->quote($newCheck) . ' CHECK (' . $range . ')')];
    }
}
