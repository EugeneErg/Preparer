<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Dialect\MySqlRefusal;
use EugeneErg\Preparer\Compiler\Placement\Walk;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\MultiRangeType;
use EugeneErg\Preparer\Type\RangeType;
use InvalidArgumentException;

/**
 * UNIQUE (a, b WITHOUT OVERLAPS) in MySQL, which has none (docs/ddl.md): each row written is compared by a trigger with those
 * there. Two transactions would not see each other's rows, so whoever writes a row of a = 5 first takes the lock of a = 5
 * and keeps it to the end of its transaction: a row of a table of our own. The lock is taken before the row is written, or
 * two that wrote would wait for each other's rows; the rows are compared after, when no other trigger can change them.
 *
 * What the constraint is stands in the triggers as a comment, and is read back from it.
 *
 * @internal
 */
final readonly class MySqlExclusion
{
    public const LOCKS = 'preparer_locks';

    /** Table comments of our own begin so: none of them is among the user's tables. */
    public const MARK = 'preparer: locks';

    private const SLOTS = 4096;

    /** The ends of their names: when, and whether the rows are compared. */
    private const TRIGGERS = ['_lock_insert' => ['BEFORE', 'INSERT'], '_lock_update' => ['BEFORE', 'UPDATE'], '_insert' => ['AFTER', 'INSERT'], '_update' => ['AFTER', 'UPDATE']];

    private string $name;

    /**
     * @param Table $table the condition is over its columns
     * @param Table $known the same one, that says their types
     */
    public function __construct(private DdlText $text, private Table $table, private Table $known, private Constraint $constraint)
    {
        $this->name = $constraint->nameIn($table->getName());

        if (strlen($this->name) > 51) {
            throw new InvalidArgumentException(sprintf('The name of the constraint "%s" is longer than 51 bytes, and MySQL has triggers named after it: give it a shorter one.', $this->name));
        }
    }

    /** @return non-empty-list<string> before the table or its change */
    public function before(): array
    {
        return ['CREATE TABLE IF NOT EXISTS ' . $this->locks() . ' (`slot` SMALLINT UNSIGNED NOT NULL PRIMARY KEY) COMMENT = ' . $this->text->spelling->literal(self::MARK)];
    }

    /** @return non-empty-list<string> after the table is there */
    public function after(bool $ifNotExists): array
    {
        return [...($ifNotExists ? $this->drop(true) : []), ...$this->triggers($this->text->name($this->table))];
    }

    /** @return non-empty-list<string> its triggers on the table under another name */
    public function on(Table $renamed): array
    {
        return $this->triggers($this->text->name($renamed));
    }

    /** @return non-empty-list<string> */
    public function drop(bool $ifExists = false): array
    {
        return array_map(fn (string $event): string => 'DROP TRIGGER ' . ($ifExists ? 'IF EXISTS ' : '') . $this->text->qualified($this->table->getSchema(), $this->name . $event), array_keys(self::TRIGGERS));
    }

    /** Fails when rows that are there already overlap. */
    public function check(): string
    {
        $condition = $this->constraint->check === null ? '' : ' WHERE ' . $this->text->expression($this->constraint->check, $this->table);
        $conflict = "EXISTS (SELECT 1 FROM (SELECT * FROM {$this->text->name($this->table)}$condition) AS a WHERE " . $this->conflicts('a', '') . ')';

        return "SET @preparer_checked = (SELECT CASE WHEN $conflict THEN " . MySqlRefusal::fail($this->text->spelling->literal($this->message()), 'CHAR') . ' END)';
    }

    /** @return non-empty-list<string> */
    private function triggers(string $table): array
    {
        return array_map(
            fn (string $end, array $when): string => 'CREATE TRIGGER ' . $this->text->qualified($this->table->getSchema(), $this->name . $end) . " $when[0] $when[1] ON $table FOR EACH ROW "
                . $this->body($when[0], $when[1], $table),
            array_keys(self::TRIGGERS),
            array_values(self::TRIGGERS),
        );
    }

    private function body(string $when, string $event, string $table): string
    {
        $there = array_map(fn (string $c): string => 'NEW.' . $this->text->quote($c) . ' IS NOT NULL', [...$this->constraint->columns, (string) $this->constraint->withoutOverlaps]);
        $condition = $this->chosen('NEW');

        if ($event === 'UPDATE') {
            $there[] = 'NOT (' . implode(' AND ', array_filter([
                ...array_map(fn (string $c): string => 'NEW.' . $this->text->quote($c) . ' <=> OLD.' . $this->text->quote($c), [...$this->constraint->columns, (string) $this->constraint->withoutOverlaps]),
                $this->chosen('OLD'), // a row not chosen before is a new one here
            ])) . ')';
        }

        return 'BEGIN ' . ($when === 'AFTER' ? '/* preparer ' . $this->described() . ' */ ' : '')
            . 'IF ' . implode(' AND ', array_filter([...$there, $condition])) . ' THEN '
            . "INSERT INTO {$this->locks()} (`slot`) VALUES ({$this->slot()}) ON DUPLICATE KEY UPDATE `slot` = `slot`; "
            . ($when === 'BEFORE' ? '' : 'IF ' . $this->conflicts('NEW', ' FOR SHARE', $table) . " THEN SIGNAL SQLSTATE '23P01' SET MESSAGE_TEXT = " . $this->text->spelling->literal($this->message()) . '; END IF; ')
            . 'END IF; END';
    }

    private function message(): string
    {
        return sprintf('conflicting key value violates exclusion constraint "%s"', $this->name);
    }

    /** More rows than one overlap $row: itself, and another. */
    private function conflicts(string $row, string $lock, ?string $table = null): string
    {
        $table ??= $this->text->name($this->table);
        $given = Row::ofTrigger($this->known, $row, true);
        $where = array_map(fn (string $c): string => $this->expression($this->known->__get($c)->equals($given->__get($c))), $this->constraint->columns);
        $where[] = '(' . $this->expression($this->overlap($given)) . ')';

        if ($this->constraint->check !== null) {
            $where[] = '(' . $this->text->expression($this->constraint->check, $this->table) . ')';
        }

        return "(SELECT COUNT(*) FROM $table WHERE " . implode(' AND ', $where) . $lock . ') > 1';
    }

    private function overlap(Row $given): AbstractType
    {
        $column = $this->known->__get((string) $this->constraint->withoutOverlaps);
        $other = $given->__get((string) $this->constraint->withoutOverlaps);

        return match (true) {
            $column instanceof RangeType && $other instanceof RangeType => $column->overlaps($other),
            $column instanceof MultiRangeType && $other instanceof MultiRangeType => $column->overlaps($other),
            default => throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('"%s" is not known here to be a range: describe the table, or run the statement by Connection, which reads it (docs/ddl.md).', (string) $this->constraint->withoutOverlaps)),
        };
    }

    private function expression(AbstractType $of): string
    {
        return $this->text->expression($of->expression, $this->known);
    }

    /** Whether the condition holds for the row, NEW or OLD; '' without a condition. */
    private function chosen(string $row): string
    {
        if ($this->constraint->check === null) {
            return '';
        }

        $columns = array_map(fn (string $c): string => $row . '.' . $this->text->quote($c) . ' AS ' . $this->text->quote($c), Walk::columnsOf($this->constraint->check, $this->table));

        return 'EXISTS (SELECT 1 FROM (SELECT ' . implode(', ', $columns) . ') AS r WHERE ' . $this->text->expression($this->constraint->check, $this->table) . ')';
    }

    /** One of a number of locks: rows of the same values always take the same one. */
    private function slot(): string
    {
        $columns = array_map(function (string $name): string {
            $type = ($this->known->getColumns()[$name] ?? null)?->type;

            // texts equal by the rules of their column are one
            return $type !== null && in_array($type->kind, [TypeKind::String, TypeKind::Uuid, TypeKind::Enum], true)
                ? 'HEX(WEIGHT_STRING(CONCAT(NEW.' . $this->text->quote($name) . ", '')))"
                : 'CAST(NEW.' . $this->text->quote($name) . ' AS CHAR)';
        }, $this->constraint->columns);

        return "CRC32(CONCAT_WS('|', " . implode(', ', [$this->text->spelling->literal($this->name), ...$columns]) . ')) MOD ' . self::SLOTS;
    }

    private function locks(): string
    {
        return $this->text->qualified($this->table->getSchema(), self::LOCKS);
    }

    private function described(): string
    {
        return json_encode([
            'columns' => $this->constraint->columns,
            'withoutOverlaps' => $this->constraint->withoutOverlaps,
            'where' => $this->constraint->check === null ? null : $this->expressionOf($this->constraint->check),
        ], JSON_THROW_ON_ERROR);
    }

    private function expressionOf(Expression $condition): string
    {
        return $this->text->expression($condition, $this->table);
    }
}
