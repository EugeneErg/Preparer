<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Database;

use EugeneErg\Preparer\Compiler\Dialect\Dialect;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Type\AbstractType;
use LogicException;
use PDO;

/**
 * The schema as the database has it, as Table objects: $db->schema()->table('users').
 * What to ask and how to understand the answer is the dialect's; putting it together is here, the same
 * for every database. A table created from a Table reads back as one that creates the same table.
 */
final class SchemaReader
{
    public function __construct(private readonly PDO $pdo, private readonly Dialect $dialect)
    {
    }

    /** @return list<string> the schemas (MySQL: databases) besides the system ones */
    public function schemas(): array
    {
        return $this->names($this->dialect->schemasSql(), []);
    }

    /** @return list<string> the base tables of the schema, the current one by default */
    public function tables(?string $schema = null): array
    {
        return $this->names($this->dialect->tablesSql(), [$schema]);
    }

    /** The table as it is, or null when there is none. */
    public function table(string $name, ?string $schema = null): ?Table
    {
        $columns = $this->rows($this->dialect->columnsSql(), [$schema, $name]);

        if ($columns === []) {
            return null;
        }

        $shell = new Table($name, $schema); // what checks and defaults are read over
        $constraints = $this->rows($this->dialect->constraintsSql(), [$schema, $name]);
        $types = [];

        foreach ($columns as $column) {
            $types[(string) $column['name']] = $this->dialect->readType($column);
        }

        // a range CHECK of ours is part of its column's type
        foreach ($constraints as $i => $constraint) {
            foreach ($types as $column => $type) {
                if ($constraint['kind'] === 'c' && $constraint['name'] === $name . '_' . $column . '_range') {
                    $folded = $this->dialect->readRange($type, (string) $constraint['check']);

                    if ($folded !== null) {
                        $types[$column] = $folded;
                        unset($constraints[$i]);
                    }
                }
            }
        }

        $definitions = [];

        foreach ($columns as $column) {
            $definitions[(string) $column['name']] = $this->column($column, $types[(string) $column['name']], $shell);
        }

        $tableConstraints = [];

        foreach ($constraints as $constraint) {
            if ($constraint['kind'] !== 'c') {
                $this->constraint($constraint, $name, $definitions, $tableConstraints);
            }
        }

        $table = new Table($name, $schema, $definitions);

        foreach ($tableConstraints as $constraint) {
            $table->addConstraint($constraint);
        }

        // checks last: they are read over the table itself
        foreach ($constraints as $constraint) {
            if ($constraint['kind'] === 'c') {
                $condition = $this->dialect->readCondition((string) $constraint['check'], $table);
                $conventional = Constraint::check($condition);
                $table->addConstraint($constraint['name'] === $conventional->nameIn($name) ? $conventional : Constraint::check($condition, (string) $constraint['name']));
            }
        }

        return $table;
    }

    /**
     * @param array<string, mixed> $row
     * @return Column<AbstractType>
     */
    private function column(array $row, ColumnType $type, Table $shell): Column
    {
        $column = Column::of($type);

        if ((bool) $row['nullable']) {
            $column = $column->nullable();
        }

        if ((bool) $row['identity']) {
            return $column->identity();
        }

        $default = $this->dialect->readDefault($row, $type, $shell);

        return $default === null ? $column : $column->default(self::value($default));
    }

    /**
     * On its column where SQL allows it so and the name is the one it would get there; on the table otherwise.
     *
     * @param array<string, mixed> $row
     * @param array<string, Column<AbstractType>> $columns
     * @param list<Constraint> $table
     */
    private function constraint(array $row, string $tableName, array &$columns, array &$table): void
    {
        $names = self::list($row['columns']);
        $name = is_string($row['name']) ? $row['name'] : null;
        $single = count($names) === 1 ? $names[0] : null;

        switch ($row['kind']) {
            case 'p':
                if ($name === null || $name === Constraint::primaryKey($names)->nameIn($tableName)) {
                    foreach ($names as $column) {
                        $columns[$column] = $columns[$column]->primaryKey();
                    }
                } else {
                    $table[] = Constraint::primaryKey($names, $name);
                }

                return;
            case 'u':
                if ($single !== null && $name === Constraint::unique($names)->nameIn($tableName)) {
                    $columns[$single] = $columns[$single]->unique();
                } else {
                    $table[] = Constraint::unique($names, $name === Constraint::unique($names)->nameIn($tableName) ? null : $name);
                }

                return;
            default: // 'f'
                $referenced = new Table((string) $row['ref_table'], is_string($row['ref_schema']) ? $row['ref_schema'] : null);
                $references = array_map(static fn (string $c): AbstractType => $referenced->__get($c), self::list($row['ref_columns']));

                if ($references === []) {
                    throw new LogicException(sprintf('Foreign key "%s" of "%s" references no columns.', (string) $name, $tableName));
                }
                $onDelete = ReferenceAction::from((string) $row['on_delete']);
                $onUpdate = ReferenceAction::from((string) $row['on_update']);
                $conventional = Constraint::foreignKey($names, $references, $onDelete, $onUpdate);

                if ($single !== null && $name === $conventional->nameIn($tableName)) {
                    $columns[$single] = $columns[$single]->references($references[0], $onDelete, $onUpdate);
                } else {
                    $table[] = Constraint::foreignKey($names, $references, $onDelete, $onUpdate, $name === $conventional->nameIn($tableName) ? null : $name);
                }

                return;
        }
    }

    private static function value(Expression $expression): AbstractType
    {
        return AbstractType::of($expression);
    }

    /** @return list<string> */
    private static function list(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : $json;

        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }

    /**
     * @param list<string|null> $params
     * @return list<string>
     */
    private function names(string $sql, array $params): array
    {
        return array_map(static fn (array $row): string => (string) $row['name'], $this->rows($sql, $params));
    }

    /**
     * @param list<string|null> $params
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $params): array
    {
        $statement = $this->pdo->prepare($sql);

        if ($statement === false || !$statement->execute($params)) {
            throw new LogicException('The schema could not be read: ' . implode(' ', $this->pdo->errorInfo()));
        }

        /** @var list<array<string, mixed>> */
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
