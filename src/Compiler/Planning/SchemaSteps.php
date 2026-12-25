<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Planning;

use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\RawDdl;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Query\Order;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Enum\CheckOption;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use LogicException;
use Generator;

/**
 * The schema as the database has it, as Table objects: the queries to ask it by, one after another (Plan\Plan), and
 * what is made of the answers. Schema\SchemaReader is what the user has of it.
 * What to ask and how to understand the answer is the dialect's; putting it together is here, the same
 * for every database. A table created from a Table reads back as one that creates the same table.
 *
 * @internal
 */
final readonly class SchemaSteps
{
    public function __construct(private SchemaReading $reading)
    {
    }

    /** @return Generator<int, CompiledQuery, Answer, list<string>> the schemas (MySQL: databases) besides the system ones */
    public function schemas(): Generator
    {
        return yield from $this->names($this->reading->schemasSql(), []);
    }

    /** @return Generator<int, CompiledQuery, Answer, list<string>> the base tables of the schema, the current one by default */
    public function tables(?string $schema = null): Generator
    {
        return yield from $this->names($this->reading->tablesSql(), [$schema]);
    }

    /**
     * The table as it is, or null when there is none.
     *
     * @return Generator<int, CompiledQuery, Answer, Table|null>
     */
    public function table(string $name, ?string $schema = null): Generator
    {
        $columns = yield from $this->rows($this->reading->columnsSql(), [$schema, $name]);

        if ($columns === []) {
            return null;
        }

        $shell = new Table($name, $schema); // what checks and defaults are read over
        $constraints = yield from $this->rows($this->reading->constraintsSql(), [$schema, $name]);
        $types = [];

        foreach ($columns as $column) {
            $types[(string) $column['name']] = $this->reading->readType($column);
        }

        // a range CHECK of ours is part of its column's type
        foreach ($constraints as $i => $constraint) {
            foreach ($types as $column => $type) {
                if ($constraint['kind'] === 'c' && $constraint['name'] === $name . '_' . $column . '_type') {
                    $folded = $this->reading->readRange($type, (string) $constraint['check']);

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
            if ($constraint['kind'] !== 'c' && $constraint['kind'] !== 'x') {
                $this->constraint($constraint, $name, $definitions, $tableConstraints);
            }
        }

        $table = new Table($name, $schema, $definitions);
        $table->comment((string) ($columns[0]['table_comment'] ?? ''));

        foreach ($tableConstraints as $constraint) {
            $table->addConstraint($constraint);
        }

        $laid = yield from $this->rows($this->reading->partitionsSql(), [$schema, $name]);
        $laid === [] ?: $table->laid($this->reading->readPartitions($name, $laid));

        // checks last: they are read over the table itself
        foreach ($constraints as $constraint) {
            if ($constraint['kind'] === 'x') {
                $made = Constraint::withoutOverlaps(self::list($constraint['columns']), self::list($constraint['ref_columns'])[0] ?? '', is_string($constraint['check']) ? $this->reading->readCondition($constraint['check'], $table) : null);
                $made = $constraint['name'] === $made->nameIn($name) ? $made : Constraint::withoutOverlaps($made->columns, (string) $made->withoutOverlaps, $made->check, (string) $constraint['name']);
                $table->addConstraint((bool) ($constraint['deferrable'] ?? false) ? $made->deferrable(immediate: !(bool) $constraint['deferred']) : $made);
            } elseif ($constraint['kind'] === 'c') {
                $condition = $this->reading->readCondition((string) $constraint['check'], $table);
                $conventional = Constraint::check($condition);
                $table->addConstraint($constraint['name'] === $conventional->nameIn($name) ? $conventional : Constraint::check($condition, (string) $constraint['name']));
            }
        }

        return $table;
    }

    /**
     * The names of the indexes that are there and serve no query: left by a CREATE INDEX CONCURRENTLY that failed, or still
     * being built by one. PostgreSQL's; each has to be dropped and made again (docs/ddl.md).
     *
     * @return Generator<int, CompiledQuery, Answer, list<string>>
     */
    public function brokenIndexes(string $table, ?string $schema = null): Generator
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['name'],
            array_filter(yield from $this->rows($this->reading->indexesSql(), [$schema, $table]), static fn (array $row): bool => !$row['valid']),
        ));
    }

    /**
     * The table's indexes besides its keys and constraints: CreateIndex where our objects hold them,
     * the database's own DDL (RawDdl) where not (GIN, FULLTEXT, a prefix…). Those that serve no query are not among
     * them: brokenIndexes().
     *
     * @return Generator<int, CompiledQuery, Answer, list<CreateIndex|RawDdl>>
     */
    public function indexes(string $table, ?string $schema = null): Generator
    {
        $source = (yield from $this->table($table, $schema)) ?? throw new LogicException(sprintf('There is no table "%s".', $table));
        $quoted = $this->reading->name($table, $schema);
        $indexes = [];

        foreach (yield from $this->rows($this->reading->indexesSql(), [$schema, $table]) as $row) {
            if (!$row['valid']) {
                continue;
            }

            $fulltext = $this->reading->fulltextColumn($row);

            // GiST / SPATIAL of a figure column (docs/geometry.md)
            $spatial = $this->reading->spatialColumn($row, array_keys(array_filter($source->getColumns(), static fn (Column $c): bool => $c->type->sqlType()->isPlaneFigure())));

            if ($spatial !== null && ($source->getColumns()[$spatial] ?? null)?->type->sqlType()->isFigure() === true) {
                $indexes[] = new CreateIndex((string) $row['name'], $source, [$source->__get($spatial)], spatial: true);
                continue;
            }

            // GIN of a column: ours only of a tsvector one, in the language it is made in
            if ($fulltext !== null && $fulltext[1] === '') {
                $type = ($source->getColumns()[$fulltext[0][0]] ?? null)?->type;
                $fulltext = $type?->kind === \EugeneErg\Preparer\Schema\TypeKind::TextVector ? [$fulltext[0], $type->language ?? 'simple'] : null;
            }

            if ($fulltext !== null && array_diff($fulltext[0], array_keys($source->getColumns())) === []) {
                $indexes[] = new CreateIndex(
                    (string) $row['name'],
                    $source,
                    array_map(static fn (string $c): AbstractType => $source->__get($c), $fulltext[0]),
                    fulltext: $fulltext[1] === 'simple' ?: $fulltext[1],
                );
                continue;
            }

            $inside = $this->reading->insideColumns($row);

            if ($inside !== null && array_filter($inside, static fn (string $c): bool => !in_array(($source->getColumns()[$c] ?? null)?->type->kind, [TypeKind::Array, TypeKind::Json], true)) === []) {
                $indexes[] = new CreateIndex(
                    (string) $row['name'],
                    $source,
                    array_map(static fn (string $c): AbstractType => $source->__get($c), $inside),
                    where: is_string($row['where']) ? new BooleanType($this->reading->readCondition($row['where'], $source)) : null,
                    gin: true,
                );
                continue;
            }

            $raw = $this->reading->rawIndex($row, $quoted);

            if ($raw !== null) {
                $indexes[] = new RawDdl($raw, $this->reading->family());
                continue;
            }

            $parts = [];

            foreach (self::objects($row['parts']) as $part) {
                $value = is_string($part['column'] ?? null)
                    ? $source->__get($part['column'])->expression
                    : $this->reading->readCondition((string) $part['expr'], $source);
                $parts[] = (bool) ($part['desc'] ?? false) ? new Order($value, true) : AbstractType::of($value);
            }

            if ($parts === []) {
                continue;
            }

            $where = is_string($row['where']) ? new BooleanType($this->reading->readCondition($row['where'], $source)) : null;
            $indexes[] = new CreateIndex((string) $row['name'], $source, $parts, (bool) $row['unique'], where: $where, nullsEqual: (bool) ($row['nulls_equal'] ?? false), include: self::strings($row['include'] ?? null));
        }

        return $indexes;
    }

    /** @return Generator<int, CompiledQuery, Answer, list<string>> the functions of the schema that return one value, the current one by default */
    public function functions(?string $schema = null): Generator
    {
        return yield from $this->names($this->reading->functionsSql(), [$schema]);
    }

    /**
     * The function as it is described there, or null; its values are allowed NULL. PostgreSQL keeps no size of numeric(12, 2).
     *
     * @return Generator<int, CompiledQuery, Answer, DbFunction<AbstractType>|null>
     */
    public function function(string $name, ?string $schema = null): Generator
    {
        $rows = yield from $this->rows($this->reading->functionSql(), [$schema, $name]);

        if ($rows === []) {
            return null;
        }

        if (count(array_unique(array_column($rows, 'of'))) > 1) {
            throw new LogicException(sprintf('There are several functions "%s", of different parameters: describe the one you call, new DbFunction(…).', $name));
        }

        $types = array_map(fn (array $row): Column => Column::of($this->reading->readType($row))->nullable(), $rows);
        $names = array_map(static fn (array $row): string => (string) $row['name'], array_slice($rows, 1));

        return new DbFunction($name, array_combine($names, array_slice($types, 1)), $types[0], schema: $schema, volatile: (bool) $rows[0]['volatile']);
    }

    /** @return Generator<int, CompiledQuery, Answer, list<Sequence>> the sequences of the schema besides those of columns, the current one by default */
    public function sequences(?string $schema = null): Generator
    {
        return array_map(
            static fn (array $row): Sequence => new Sequence((string) $row['name'], (int) $row['start'], (int) $row['step'], $schema),
            yield from $this->rows($this->reading->sequencesSql(), [$schema]),
        );
    }

    /** @return Generator<int, CompiledQuery, Answer, list<string>> the procedures of the schema, the current one by default */
    public function procedures(?string $schema = null): Generator
    {
        return yield from $this->names($this->reading->proceduresSql(), [$schema]);
    }

    /**
     * The procedure as it is described there, or null.
     *
     * @return Generator<int, CompiledQuery, Answer, DbProcedure|null>
     */
    public function procedure(string $name, ?string $schema = null): Generator
    {
        $rows = yield from $this->rows($this->reading->procedureSql(), [$schema, $name]);

        if ($rows === []) {
            return null;
        }

        if (count(array_unique(array_column($rows, 'of'))) > 1) {
            throw new LogicException(sprintf('There are several procedures "%s", of different parameters: describe the one you call, new DbProcedure(…).', $name));
        }

        $in = $out = $order = [];

        foreach ($rows as $row) {
            if ($row['mode'] !== null) {
                $order[] = $of = (string) $row['name'];
                $type = Column::of($this->reading->readType($row))->nullable();
                $in += $row['mode'] === 'OUT' ? [] : [$of => $type];
                $out += $row['mode'] === 'IN' ? [] : [$of => $type];
            }
        }

        return new DbProcedure($name, $in, $out, schema: $schema, order: $order);
    }

    /** @return Generator<int, CompiledQuery, Answer, list<string>> the views of the schema, the current one by default (materialized ones too) */
    public function views(?string $schema = null): Generator
    {
        return yield from $this->names($this->reading->viewsSql(), [$schema]);
    }

    /**
     * The view as it is, or null: its columns typed as the database has them, its query ours where the
     * syntax takes the database's text of it, that text otherwise.
     *
     * @return Generator<int, CompiledQuery, Answer, View|null>
     */
    public function view(string $name, ?string $schema = null): Generator
    {
        $row = (yield from $this->rows($this->reading->viewSql(), [$schema, $name]))[0] ?? null;

        if ($row === null) {
            return null;
        }

        $columns = [];

        foreach (yield from $this->rows($this->reading->columnsSql(), [$schema, $name]) as $column) {
            $columns[(string) $column['name']] = $this->reading->readType($column);
        }

        $text = rtrim(trim($this->reading->viewText($row)), ';');

        try {
            $query = Sql::readBack($text);
        } catch (SyntaxException|\InvalidArgumentException) {
            $query = new RawSql($text, $this->reading->family());
        }

        return new View($name, $query, $schema, (bool) $row['materialized'], $columns, CheckOption::tryFrom(strtoupper((string) ($row['check_option'] ?? ''))));
    }

    /** @return list<string> */
    private static function strings(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : $json;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @return list<array<string, mixed>> */
    private static function objects(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : $json;

        return is_array($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    /**
     * @param array<string, mixed> $row
     * @return Column<AbstractType>
     */
    private function column(array $row, ColumnType $type, Table $shell): Column
    {
        $column = Column::of($type)->comment((string) ($row['comment'] ?? ''));

        if ((bool) $row['nullable']) {
            $column = $column->nullable();
        }

        if ((bool) $row['identity']) {
            return $column->identity();
        }

        $generated = $type->kind === TypeKind::TextVector ? null : $this->reading->readGenerated($row, $type); // a tsvector keeps its own

        if ($generated !== null) {
            [$sql, $stored] = $generated;

            return $column->generated(fn (Table $table): AbstractType => AbstractType::of($this->reading->readCondition($sql, $table)), $stored);
        }

        $default = $this->reading->readDefault($row, $type, $shell);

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
        // one that may wait is of the table: its column may have other keys
        $waits = (bool) ($row['deferrable'] ?? false);
        $later = static fn (Constraint $c): Constraint => $waits ? $c->deferrable(immediate: !(bool) $row['deferred']) : $c;
        $single = count($names) === 1 && !$waits ? $names[0] : null;

        switch ($row['kind']) {
            case 'p':
                if (!$waits && ($name === null || $name === Constraint::primaryKey($names)->nameIn($tableName))) {
                    foreach ($names as $column) {
                        $columns[$column] = $columns[$column]->primaryKey();
                    }
                } else {
                    $table[] = $later(Constraint::primaryKey($names, $name === Constraint::primaryKey($names)->nameIn($tableName) ? null : $name));
                }

                return;
            case 'u':
                $nullsEqual = (bool) ($row['nulls_equal'] ?? false); // of PostgreSQL from version 15

                if ($single !== null && $name === Constraint::unique($names)->nameIn($tableName)) {
                    $columns[$single] = $columns[$single]->unique($nullsEqual);
                } else {
                    $table[] = $later(Constraint::unique($names, $name === Constraint::unique($names)->nameIn($tableName) ? null : $name, $nullsEqual));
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
                    $table[] = $later(Constraint::foreignKey($names, $references, $onDelete, $onUpdate, $name === $conventional->nameIn($tableName) ? null : $name));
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
     * @return Generator<int, CompiledQuery, Answer, list<string>>
     */
    private function names(string $sql, array $params): Generator
    {
        return array_map(static fn (array $row): string => (string) $row['name'], yield from $this->rows($sql, $params));
    }

    /**
     * @param list<string|null> $params
     * @return Generator<int, CompiledQuery, Answer, list<array<string, mixed>>>
     */
    private function rows(string $sql, array $params): Generator
    {
        $answer = yield $this->reading->asked($sql, $params);

        return $answer->rows();
    }
}
