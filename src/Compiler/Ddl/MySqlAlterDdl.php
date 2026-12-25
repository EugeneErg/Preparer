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
        $before = $type !== null && str_contains((string) $statement->getWritten(), 'CONSTRAINT ' . $this->text->quote($check) . ' ')
            ? $this->constraints->drop($check, $table->getName()) . ', '
            : '';
        $default = $change->default === null ? null : ($change->default instanceof Now
            ? 'DEFAULT CURRENT_TIMESTAMP' . $written->fraction($type === null ? null : $this->columns->type($type))
            : $this->columns->default($this->text->expression($change->default, $table), $change->default instanceof Literal && !$written->takesNoLiteral(), false, $type ?? ColumnType::raw('unknown')));

        return ['written', $name, $before . ($to === null ? 'MODIFY COLUMN ' : 'CHANGE COLUMN ' . $quoted . ' ') . $written->write($newName, $type === null ? null : $this->columns->type($type), $change->nullable, $default, $change->dropsDefault, $change->comment === null ? null : $this->text->spelling->literal($change->comment)) . $this->place($change)
            . ($range === null ? '' : ', ADD CONSTRAINT ' . $this->text->quote($newCheck) . ' CHECK (' . $range . ')')];
    }
}
