<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Syntax;

use EugeneErg\Preparer\Query\Order;
use EugeneErg\PegParser\Nodes\Node;
use EugeneErg\PegParser\Nodes\Token;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropSchema;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RefreshMaterializedView;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Schema\Constraint;
use EugeneErg\Preparer\Schema\ReferenceAction;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;

/**
 * DDL in the string syntax: the same objects as CreateTable, AlterTable… (docs/ddl.md, docs/syntax.md).
 * Types are the common names of both databases; a name we do not know is written as it is
 * (ColumnType::raw), as with objects.
 *
 * @internal
 */
final class DdlBuilder
{
    public function __construct(private readonly Builder $builder)
    {
    }

    public function statement(Node $node): DdlStatement
    {
        $b = $this->builder;

        return match ($node->name) {
            'createTable' => $this->createTable($node),
            'alterTable' => $this->alterTable($node),
            'dropTable' => new DropTable(
                $this->nonEmpty(array_map(fn (Node $t): Table => $this->table($t), $b->all($node, 'ddlTarget')), $node),
                $node->get('ifExists') !== null,
                $node->get('cascade') !== null,
            ),
            'truncate' => $this->truncate($node),
            'createIndex' => $this->createIndex($node),
            'dropIndex' => new DropIndex(
                $this->name($node),
                $this->table($b->first($node, 'ddlTarget')),
                $node->get('ifExists') !== null,
            ),
            'createView' => $this->createView($node),
            'dropView' => new DropView($this->view($b->first($node, 'ddlTarget'), $node->get('materialized') !== null), $node->get('ifExists') !== null, $node->get('cascade') !== null),
            'refresh' => new RefreshMaterializedView($this->view($b->first($node, 'ddlTarget'), true)),
            'createSchema' => new CreateSchema($this->name($node), $node->get('ifNotExists') !== null),
            'dropSchema' => new DropSchema($this->name($node), $node->get('ifExists') !== null, $node->get('cascade') !== null),
            default => throw $b->error($node, 'Unexpected ' . $node->name . '.'),
        };
    }

    // ------------------------------------------------------------ tables

    private function createTable(Node $node): DdlStatement
    {
        $b = $this->builder;
        $target = $b->first($node, 'ddlTarget');
        $ifNotExists = $node->get('ifNotExists') !== null;

        if (($as = $b->first($node, 'as', false)) !== null) {
            $query = $b->query($b->first($as, 'query'), null);

            return $query instanceof SelectQuery
                ? new CreateTableAs($this->table($target), $query, $ifNotExists)
                : throw $b->error($as, 'CREATE TABLE … AS takes a query; put a UNION into FROM (…).');
        }

        $definition = $b->first($node, 'definition', false);

        if ($definition === null) {
            $table = $this->table($target);

            return $table->getColumns() === []
                ? throw $b->error($node, 'CREATE TABLE needs its columns: (…), AS SELECT …, or a table object with them.')
                : new CreateTable($table, $ifNotExists);
        }

        [$name, $schema] = $this->tableName($target);

        if ($this->isObject($target) && $this->table($target)->getColumns() !== []) {
            throw $b->error($node, 'The table object has its columns already: write CREATE TABLE {$table} alone.');
        }

        $columns = [];
        $checks = [];

        foreach ($b->all($definition, 'columnDef') as $columnNode) {
            [$column, $check] = $this->column($columnNode, null);
            $columns[$this->name($columnNode)] = $column;

            if ($check !== null) {
                $checks[] = $check;
            }
        }

        $table = new Table($name, $schema, $columns);

        // read now, that a mistake is told here
        foreach ($columns as $column) {
            if ($column->generated !== null) {
                ($column->generated)($table);
            }
        }

        foreach ($checks as $check) {
            $table->check($this->condition($check, $table));
        }

        foreach ($b->all($definition, 'tableConstraint') as $constraint) {
            $this->addTo($table, $this->constraint($constraint, $table));
        }

        return new CreateTable($table, $ifNotExists);
    }

    private function alterTable(Node $node): DdlStatement
    {
        $b = $this->builder;
        $table = $this->table($b->first($node, 'ddlTarget'));

        if (($rename = $b->first($node, 'renameTable', false)) !== null) {
            return new RenameTable($table, $this->name($rename));
        }

        $alter = new AlterTable($table);
        /** @var array<string, Column> $altered columns changed piece by piece, in one definition each */
        $altered = [];

        foreach ($b->nodes($node) as $change) {
            match ($change->name) {
                'addColumn' => $this->addColumn($alter, $change, $table),
                'dropColumn' => $alter->dropColumn($this->name($change)),
                'renameColumn' => $alter->renameColumn(...$this->names($change)),
                'modifyColumn' => $alter->alterColumn($this->name($b->first($change, 'columnDef')), $this->column($b->first($change, 'columnDef'), $table)[0]),
                'alterColumn' => $altered[$this->name($change)] = $this->alterColumn($change, $table, $altered[$this->name($change)] ?? null),
                'addConstraint' => $alter->addConstraint($this->constraint($b->first($change, 'tableConstraint'), $table)),
                'dropConstraint' => $alter->dropConstraint($this->name($change)),
                default => null,
            };
        }

        foreach ($altered as $name => $column) {
            $alter->alterColumn($name, $column);
        }

        return $alter;
    }

    private function addColumn(AlterTable $alter, Node $change, Table $table): void
    {
        $definition = $this->builder->first($change, 'columnDef');
        [$column, $check] = $this->column($definition, $table);
        $alter->addColumn($this->name($definition), $column);

        if ($check !== null) {
            $alter->addConstraint(Constraint::check($this->condition($check, $table)));
        }
    }

    /**
     * ALTER COLUMN … TYPE / SET NOT NULL / DROP DEFAULT…: one change, the rest of the column kept. It
     * takes the column's definition from the table's schema; without it the change would replace the
     * whole column and lose what is not said (MODIFY COLUMN says it all).
     */
    private function alterColumn(Node $change, Table $table, ?Column $current): Column
    {
        $b = $this->builder;
        $name = $this->name($change);
        $current ??= $table->getColumns()[$name] ?? throw $b->error($change, sprintf(
            'ALTER COLUMN %s changes one thing and keeps the rest, which is known only from the table\'s schema: '
                . 'write ALTER TABLE {$table} with the table object, or MODIFY COLUMN %1$s with the whole definition.',
            $name,
        ));

        if (($type = $b->first($change, 'setType', false)) !== null) {
            if (!preg_match('/^\s*set\b/i', $type->text)) {
                $b->canonical($type, 'ALTER COLUMN x SET DATA TYPE t');
            }

            return $current->withType($this->type($b->first($type, 'type')));
        }

        if (($default = $b->first($change, 'setDefault', false)) !== null) {
            return $current->default(AbstractType::of($b->expr($b->nodes($default)[0], new Scope())));
        }

        return match (true) {
            $change->get('setNotNull') !== null => $current->notNull(),
            $change->get('dropNotNull') !== null => $current->nullable(),
            default => $current->withoutDefault(),
        };
    }

    /** @return array{Column<AbstractType>, ?Node} the column, and its CHECK for the table */
    private function column(Node $node, ?Table $table): array
    {
        $b = $this->builder;
        $column = Column::of($this->type($b->first($node, 'type')));
        $check = null;
        $said = array_filter($node->children, static fn ($c): bool => $c instanceof Token && in_array($c->name, ['notNull', 'nullable', 'primaryKey', 'identity', 'always'], true));

        if ($said === []) {
            // SQL lets NULL in unless told otherwise, our columns are required unless told otherwise: say which.
            throw $b->error($node, sprintf('Write NULL or NOT NULL for "%s".', $this->name($node)));
        }

        foreach ($node->children as $option) {
            if ($option instanceof Token) {
                $column = match ($option->name) {
                    'notNull' => $column->notNull(),
                    'nullable' => $column->nullable(),
                    'identity' => $this->identity($option, $column),
                    'primaryKey' => $column->primaryKey(),
                    'unique' => $column->unique(),
                    'always' => throw $b->error($option, 'GENERATED ALWAYS forbids giving the value: ours is BY DEFAULT (AUTO_INCREMENT in MySQL).'),
                    default => $column,
                };
                continue;
            }

            $column = match ($option->name) {
                'default' => $column->default(AbstractType::of($b->expr($b->nodes($option)[0], new Scope()))),
                'references' => $this->references($column, $option),
                'generated' => $this->generated($column, $option),
                default => $column,
            };

            if ($option->name === 'check') {
                $check = $b->nodes($option)[0];
            }
        }

        return [$column, $check];
    }

    /**
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    private function references(Column $column, Node $node): Column
    {
        $b = $this->builder;
        $target = $this->table($b->first($node, 'ddlTarget'));
        $names = array_map(fn (Token $t): string => $b->unquote($t->value), $b->tokens($node, 'name'));
        $referenced = $names[0] ?? throw $b->error($node, 'REFERENCES needs the column: REFERENCES users (id).');
        [$onDelete, $onUpdate] = $this->actions($node);

        return $column->references($this->field($target, $referenced), $onDelete, $onUpdate);
    }

    private function constraint(Node $node, Table $table): Constraint
    {
        $b = $this->builder;
        $name = ($named = $b->first($node, 'constraintName', false)) === null ? null : $this->name($named);
        $body = $b->nodes($node)[count($b->nodes($node)) - 1];
        $columns = fn (Node $n): array => array_map(fn (Token $t): string => $b->unquote($t->value), $b->tokens($n, 'name'));
        $lists = $b->all($body, 'nameList');

        return match ($body->name) {
            'primaryKey' => Constraint::primaryKey($columns($lists[0]), $name),
            'unique' => Constraint::unique($columns($lists[0]), $name),
            'foreignKey' => (function () use ($b, $body, $lists, $columns, $name): Constraint {
                $target = $this->table($b->first($body, 'ddlTarget'));
                [$onDelete, $onUpdate] = $this->actions($body);

                return Constraint::foreignKey(
                    $columns($lists[0]),
                    $this->nonEmpty(array_map(fn (string $c): AbstractType => $this->field($target, $c), $columns($lists[1])), $body),
                    $onDelete,
                    $onUpdate,
                    $name,
                );
            })(),
            default => Constraint::check($this->condition($b->nodes($body)[0], $table), $name),
        };
    }

    private function addTo(Table $table, Constraint $constraint): void
    {
        $table->addConstraint($constraint);
    }

    /** @return array{ReferenceAction, ReferenceAction} on delete, on update */
    private function actions(Node $node): array
    {
        $actions = ['delete' => ReferenceAction::NoAction, 'update' => ReferenceAction::NoAction];

        foreach ($this->builder->all($node, 'refAction') as $action) {
            $event = strtolower($this->builder->token($action, 'event')->value);
            $what = strtoupper((string) preg_replace('/\s+/', ' ', trim($this->builder->token($action, 'action')->value)));
            $actions[trim($event)] = ReferenceAction::from($what);
        }

        return [$actions['delete'], $actions['update']];
    }

    private function createIndex(Node $node): CreateIndex
    {
        $b = $this->builder;
        $table = $this->table($b->first($node, 'ddlTarget'));
        $scope = new Scope(new SelectQuery());
        $scope->add($table, $table->getName());
        $parts = [];

        foreach ($b->nodes($node) as $part) {
            if ($part->name !== 'indexPart') {
                continue;
            }

            $value = $b->expr($b->nodes($part)[0], $scope);
            $direction = $part->get('direction');
            $descending = $direction instanceof Token && strtolower($direction->value) === 'desc';
            $nulls = $b->nulls($part);
            $parts[] = $descending || $nulls !== null ? new Order($value, $descending, $nulls) : AbstractType::of($value);
        }

        $where = $b->first($node, 'indexWhere', false);
        $vector = count($parts) === 1 && $parts[0] instanceof AbstractType && $parts[0]->expression instanceof \EugeneErg\Preparer\Expression\Function\TextVector
            ? $parts[0]->expression
            : null;

        // USING gin (to_tsvector('simple', column)): the full-text index (docs/search.md); GIN is otherwise PostgreSQL's alone
        if (($node->get('gin') !== null) !== ($vector !== null)) {
            throw $b->error($node, "A full-text index: CREATE INDEX name ON table USING gin (to_tsvector('simple', column)) (docs/search.md).");
        }

        return new CreateIndex(
            $this->name($node),
            $table,
            $parts !== [] ? $parts : throw $b->error($node, 'An index needs a column or an expression.'),
            $node->get('unique') !== null,
            $node->get('ifNotExists') !== null,
            $where === null ? null : new BooleanType($b->expr($b->nodes($where)[0], $scope)),
            $vector === null ? false : ($vector->language === 'simple' ? true : $vector->language),
        );
    }

    private function createView(Node $node): CreateView
    {
        $b = $this->builder;
        $target = $b->first($node, 'ddlTarget');
        $query = $b->query($b->first($node, 'query'), null);

        if (!$query instanceof SelectQuery) {
            throw $b->error($node, 'A view of a UNION: put it into FROM (…).');
        }

        [$name, $schema] = $this->tableName($target);

        return new CreateView(new View($name, $query, $schema, $node->get('materialized') !== null), $node->get('orReplace') !== null);
    }

    // ------------------------------------------------------------ names and types

    private function type(Node $node): ColumnType
    {
        $b = $this->builder;
        $written = trim($b->token($node, 'typeName')->value);
        $name = strtolower((string) preg_replace('/\s+/', ' ', $written));
        $sizes = array_map(static fn (Token $t): int => (int) $t->value, $b->tokens($node, 'size'));
        $size = fn (string $what): int => $sizes[0] ?? throw $b->error($node, sprintf('%s needs its %s: %s(…).', strtoupper($name), $what, $name));

        $unsigned = $node->get('unsigned') !== null;
        $values = array_map(static fn (Token $t): string => str_replace("''", "'", substr($t->value, 1, -1)), $b->tokens($node, 'value'));
        $collationToken = $node->get('collation');
        $collation = $collationToken instanceof Token ? strtolower($collationToken->value) : '';

        // one name per type (C5): the standard's, else PostgreSQL's, else ours; a database's text keeps its own
        $one = ['int2' => 'smallint', 'int' => 'integer', 'int4' => 'integer', 'int8' => 'bigint', 'decimal' => 'numeric', 'float4' => 'real',
            'double' => 'double precision', 'float8' => 'double precision', 'character varying' => 'varchar', 'character' => 'char',
            'longtext' => 'text', 'citext' => 'text COLLATE utf8mb4_0900_as_ci', 'bool' => 'boolean', 'time without time zone' => 'time',
            'timetz' => 'time with time zone', 'timestamp without time zone' => 'timestamp', 'timestamptz' => 'timestamp with time zone',
            'datetime' => 'timestamp(0)', 'longblob' => 'bytea', 'tinyblob' => 'varbinary(255)', 'blob' => 'varbinary(65535)',
            'mediumblob' => 'varbinary(16777215)'][$name] ?? null;

        if ($one !== null) {
            $b->canonical($node, $one);
        }

        // a name both databases use means what PostgreSQL means by it (text: no limit, timestamp: no zone, json: as written)
        $type = match ($name) {
            'tinyint' => ColumnType::integer(1, $unsigned),
            'smallint', 'int2' => ColumnType::integer(2, $unsigned),
            'mediumint' => ColumnType::integer(3, $unsigned),
            'integer', 'int', 'int4' => ColumnType::integer(4, $unsigned),
            'bigint', 'int8' => ColumnType::integer(8, $unsigned),
            'decimal', 'numeric' => ColumnType::decimal($size('precision'), $sizes[1] ?? 0),
            'real', 'float4' => ColumnType::real(),
            'double precision', 'double', 'float8' => ColumnType::double(),
            'float' => throw $b->error($node, 'FLOAT is single precision in MySQL and double in PostgreSQL: write REAL or DOUBLE PRECISION.'),
            'varchar', 'character varying' => ColumnType::varchar($size('length')),
            'char', 'character' => ColumnType::char($size('length')),
            'text', 'longtext' => ColumnType::text(),
            'tinytext' => ColumnType::string(bytes: 255),
            'mediumtext' => ColumnType::string(bytes: 16777215),
            'citext' => ColumnType::text()->caseInsensitive(),
            'boolean', 'bool' => ColumnType::boolean(),
            'date' => ColumnType::date(),
            'time', 'time without time zone' => ColumnType::time($sizes[0] ?? 0),
            'timetz', 'time with time zone' => ColumnType::time($sizes[0] ?? 0, true),
            'timestamp', 'timestamp without time zone' => ColumnType::dateTime(false, $sizes[0] ?? 6),
            'datetime' => ColumnType::dateTime(false, $sizes[0] ?? 0), // MySQL's: seconds unless told
            'timestamptz', 'timestamp with time zone' => ColumnType::dateTime(true, $sizes[0] ?? 6),
            'year' => ColumnType::year(),
            'interval year to month' => ColumnType::months(),
            'interval' => ColumnType::interval(), // PostgreSQL's: months and time (the standard has no such type)
            'interval day to second' => ($sizes[0] ?? 6) === 6 ? ColumnType::duration() : throw $b->error($node, 'A duration keeps microseconds: interval day to second, or (6).'),
            'enum' => ColumnType::enum($values !== [] ? $values : throw $b->error($node, "ENUM needs its values: ENUM('a', 'b').")),
            'set' => ColumnType::set($values !== [] ? $values : throw $b->error($node, "SET needs its values: SET('a', 'b') (docs/set.md).")),
            'jsonb' => ColumnType::json(),
            'json' => ColumnType::json(true),
            'uuid' => ColumnType::uuid(),
            'inet' => ColumnType::inet(),
            'cidr' => ColumnType::cidr(),
            // PostgreSQL's ranges (docs/ranges.md)
            'int4range' => ColumnType::rangeOf(ColumnType::integer()),
            'int8range' => ColumnType::rangeOf(ColumnType::bigInt()),
            'numrange' => ColumnType::rangeOf(ColumnType::numeric()),
            'daterange' => ColumnType::rangeOf(ColumnType::date()),
            'tsrange' => ColumnType::rangeOf(ColumnType::dateTime()),
            'tstzrange' => ColumnType::rangeOf(ColumnType::dateTime(true)),
            'int4multirange' => ColumnType::multirangeOf(ColumnType::integer()),
            'int8multirange' => ColumnType::multirangeOf(ColumnType::bigInt()),
            'nummultirange' => ColumnType::multirangeOf(ColumnType::numeric()),
            'datemultirange' => ColumnType::multirangeOf(ColumnType::date()),
            'tsmultirange' => ColumnType::multirangeOf(ColumnType::dateTime()),
            'tstzmultirange' => ColumnType::multirangeOf(ColumnType::dateTime(true)),
            'bytea', 'longblob' => ColumnType::bytes(),
            'tinyblob' => ColumnType::bytes(255),
            'blob' => ColumnType::bytes(65535),
            'mediumblob' => ColumnType::bytes(16777215),
            'binary' => ColumnType::bytes($size('length'), true),
            'varbinary' => ColumnType::bytes($size('length')),
            'bit' => ColumnType::bits($sizes[0] ?? 1),
            'money' => ColumnType::money(),
            'macaddr' => ColumnType::macaddr(),
            'macaddr8' => ColumnType::macaddr(8),
            // filled by others, its language not known (docs/search.md); generated ones are made by objects
            'tsvector' => ColumnType::textVector(null),
            // PostgreSQL's own figures of a plane (docs/geometry.md)
            'point' => ColumnType::point(),
            // PostgreSQL's: one outline, no holes; the standard's — geometry(Polygon, 0)
            'polygon' => ColumnType::solidPolygon(),
            'path' => ColumnType::path(),
            'lseg' => ColumnType::segment(),
            'circle' => ColumnType::circle(),
            'line' => ColumnType::line(),
            'box' => ColumnType::box(),
            // geometry(Point, 4326), PostGIS's spelling
            'geometry' => self::geometry($b, $node, $sizes[0] ?? null),
            // not a type we know: as written, the dialect's own (ColumnType::raw)
            default => ColumnType::raw($written . ($sizes === [] ? '' : '(' . implode(', ', $sizes) . ')'), SqlType::Unknown),
        };

        if ($collation !== '' && $type->kind === \EugeneErg\Preparer\Schema\TypeKind::String) {
            $type = match (true) {
                str_ends_with($collation, '_as_ci') => $type->caseInsensitive(),
                str_ends_with($collation, '_ci') => $type->caseInsensitive()->accentInsensitive(),
                default => $type,
            };
        }

        // T ARRAY[n] ARRAY of the standard, inner first; T[] is how PostgreSQL writes one (its own text keeps it)
        if ($node->get('brackets') !== null) {
            $b->canonical($node, $name . ' ARRAY');
        }

        $arrays = array_values(array_filter($node->children, static fn ($c): bool => $c instanceof Node && $c->name === 'arrayOf'));

        try {
            foreach ($arrays as $array) {
                $max = $array->get('max');
                $type = ColumnType::array($type, $max instanceof Token ? (int) $max->value : null);
            }

            return $node->get('brackets') !== null && $arrays === [] ? ColumnType::array($type) : $type;
        } catch (\InvalidArgumentException $e) {
            throw $b->error($node, $e->getMessage());
        }
    }

    /**
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    private function identity(Token $option, Column $column): Column
    {
        if (preg_match('/^\s*auto_increment\b/i', $option->value) === 1) {
            $this->builder->canonical($option, 'GENERATED BY DEFAULT AS IDENTITY');
        }

        return $column->identity();
    }

    private function truncate(Node $node): TruncateTable
    {
        $b = $this->builder;

        if (preg_match('/^\s*truncate\s+table\b/i', $node->text) !== 1) {
            $b->canonical($node, 'TRUNCATE TABLE …');
        }

        return new TruncateTable(
            $this->table($b->first($node, 'ddlTarget')),
            // ours: restarted, the same in both databases; CONTINUE IDENTITY keeps the counter (PostgreSQL)
            !(($identity = $node->get('identity')) instanceof Token && str_starts_with(strtolower($identity->value), 'continue')),
            $node->get('cascade') !== null,
        );
    }

    private function table(Node $target): Table
    {
        $b = $this->builder;
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $b->object($first);

            return $object instanceof Table ? $object : throw $b->error($target, 'A table is expected here.');
        }

        [$name, $schema] = $this->tableName($target);

        return new Table($name, $schema);
    }

    private function view(Node $target, bool $materialized): View
    {
        $b = $this->builder;
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $b->object($first);

            return $object instanceof View ? $object : throw $b->error($target, 'A view is expected here.');
        }

        [$name, $schema] = $this->tableName($target);

        return new View($name, new SelectQuery(), $schema, $materialized);
    }

    /** @return array{string, ?string} name, schema */
    private function tableName(Node $target): array
    {
        $b = $this->builder;
        $first = $target->children[0];

        if ($first instanceof Token && $first->name === 'object') {
            $object = $b->object($first);

            return $object instanceof Table || $object instanceof View
                ? [$object->getName(), $object->getSchema()]
                : throw $b->error($target, 'A table or a view is expected here.');
        }

        $names = array_map(fn (Token $t): string => $b->unquote($t->value), $b->tokens($target, 'name'));

        return count($names) === 2 ? [$names[1], $names[0]] : [$names[0], null];
    }

    private function isObject(Node $target): bool
    {
        $first = $target->children[0];

        return $first instanceof Token && $first->name === 'object';
    }

    private function name(Node $node): string
    {
        $names = $this->builder->tokens($node, 'name');

        return $this->builder->unquote(($names[0] ?? throw $this->builder->error($node, 'A name is expected.'))->value);
    }

    /** @return array{string, string} */
    private function names(Node $node): array
    {
        $names = $this->builder->tokens($node, 'name');

        return [$this->builder->unquote($names[0]->value), $this->builder->unquote(($names[1] ?? $names[0])->value)];
    }

    private function field(Table $table, string $column): AbstractType
    {
        return $table->getColumns() === []
            ? AbstractType::of(new Field($table, $column, SqlType::Unknown))
            : $table->__get($column);
    }

    /**
     * @template T
     * @param list<T> $items
     * @return non-empty-list<T>
     */
    private function nonEmpty(array $items, Node $at): array
    {
        return $items === [] ? throw $this->builder->error($at, 'Something is missing here.') : $items;
    }

    /** A condition over the table's columns, bare or by the table's name. */
    private function condition(Node $expression, Table $table): BooleanType
    {
        $scope = new Scope(new SelectQuery());
        $scope->add($table, $table->getName());

        return new BooleanType($this->builder->expr($expression, $scope));
    }

    /**
     * GENERATED ALWAYS AS (…) STORED | VIRTUAL: which is written, the databases' own defaults differ.
     *
     * @param Column<AbstractType> $column
     * @return Column<AbstractType>
     */
    private function generated(Column $column, Node $node): Column
    {
        $b = $this->builder;
        $kept = $node->get('kept');

        if (!$kept instanceof Token) {
            throw $b->error($node, 'Write GENERATED ALWAYS AS (…) STORED — kept in the row, or VIRTUAL — computed when read.');
        }

        return $column->generated(function (Table $table) use ($b, $node): AbstractType {
            $scope = new Scope(new SelectQuery());
            $scope->add($table, $table->getName());

            return AbstractType::of($b->expr($b->nodes($node)[0], $scope));
        }, strcasecmp(trim($kept->value), 'stored') === 0);
    }

    /** geometry(PointZ, 4326): the figure, what its points hold (Z, M, ZM), the SRID. */
    private static function geometry(Builder $b, Node $node, ?int $srid): ColumnType
    {
        $written = $node->get('shape');

        if (!$written instanceof Token) {
            return ColumnType::geometry(null, $srid);
        }

        $name = trim($written->value);
        $suffix = preg_match('/(ZM|Z|M)$/i', $name, $m) === 1 ? strtoupper($m[1]) : '';
        $name = substr($name, 0, strlen($name) - strlen($suffix));
        $types = \EugeneErg\Preparer\Geometry::TYPES;
        $any = strcasecmp($name, 'Geometry') === 0;
        $shape = $types[array_search(strtolower($name), array_map('strtolower', $types), true) ?: 0] ?? null;

        if ($shape === null && !$any) {
            throw $b->error($node, sprintf('No figure "%s": one of %s.', trim($written->value), implode(', ', $types)));
        }

        // geometry(Geometry) is PostGIS's geometry: of any dimension
        return ColumnType::geometry($shape, $srid, $any && $suffix === '' ? null : \EugeneErg\Preparer\Enum\Dimension::of(str_starts_with($suffix, 'Z'), str_ends_with($suffix, 'M')));
    }
}
