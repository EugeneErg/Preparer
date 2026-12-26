<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Enum\OnCommit;
use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateTableLike;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Schema\Index;
use EugeneErg\Preparer\Source\Table;
use LogicException;

/**
 * Tables: made, renamed, emptied and dropped, with what goes with them.
 *
 * @internal
 */
abstract class TablesDdl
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
     * With what is named after it: the types of its columns and the indexes described with it.
     *
     * @return non-empty-list<string>
     */
    public function rename(RenameTable $statement): array
    {
        $table = $statement->table;
        $sql = 'ALTER TABLE ' . $this->text->name($table) . ' RENAME TO ' . $this->renameTo($statement->newName, $table->getSchema());
        $indexes = [];

        foreach ($table->getIndexes() as $key => $index) {
            if (!$index->exact) {
                $indexes[] = $this->indexes->rename(
                    $this->text->quote(Index::nameOf($table->getName(), (string) $key, false)),
                    $this->text->quote(Index::nameOf($statement->newName, (string) $key, false)),
                    $table->getSchema(),
                );
            }
        }

        return $this->text->supports(DdlFeature::IndexesOfTable)
            ? [implode(', ', [$sql, ...$indexes]), ...$this->renamed($statement)]
            : [$sql, ...$indexes, ...$this->columns->renameTypes($table, $statement->newName, null)];
    }

    /** @return list<string> what names the table inside itself, made anew */
    protected function renamed(RenameTable $statement): array
    {
        return [];
    }

    /** @return non-empty-list<string> */
    public function create(CreateTable $statement): array
    {
        $table = $statement->table;

        if ($table->getColumns() === []) {
            throw new LogicException(sprintf('Table "%s" has no columns to create.', $table->getName()));
        }

        $items = [];

        foreach ($table->getColumns() as $name => $column) {
            $items[] = $this->columns->definition($table, $name, $statement->temporary ? $this->columns->temporary($column) : $column);
        }

        $constraints = $this->constraints->all($table);

        foreach ($constraints as $constraint) {
            $items[] = $this->constraints->write($table, $constraint);
        }

        $items[] = $this->partitions->item($table) ?? '';
        [$laid, $parts] = $this->partitions->create($statement, $constraints);
        $items = array_values(array_filter($items, static fn (string $i): bool => $i !== ''));
        [$before, $after] = $this->constraints->around($table, $constraints, ifNotExists: $statement->ifNotExists);

        if ($statement->temporary && $after !== []) {
            $this->text->need(DdlFeature::TemporaryWithoutOverlaps);
        }

        $name = $this->text->name($table);
        $indexes = $this->indexes->of($table->getIndexes(), $table);
        $inside = $this->text->supports(DdlFeature::IndexesOfTable);
        array_push($items, ...($inside ? array_map(fn (IndexText $i): string => $i->clause($this->text->spelling), $indexes->made) : []));

        $comment = $table->getComment();
        $within = $this->text->supports(DdlFeature::CommentsInside);
        $comments = $comment === null || $within ? [] : ['COMMENT ON TABLE ' . $name . ' IS ' . $this->text->spelling->literal($comment)];

        foreach ($table->getColumns() as $column => $definition) {
            array_push($comments, ...$this->columns->commented($table, (string) $column, $definition->comment));
        }

        return [
            ...($statement->temporary ? $this->columns->temporaryTypes($table, 'create', $statement->ifNotExists) : $this->columns->types($table, 'create')),
            ...$indexes->before,
            ...$before,
            $this->start($statement) . $name . ' (' . implode(', ', $items) . ')' . ($within ? '' : $laid) . $this->onCommit($statement->onCommit) . ($comment !== null && $within ? ' COMMENT = ' . $this->text->spelling->literal($comment) : '') . ($within ? $laid : ''),
            ...$parts,
            ...($inside ? [] : array_map(fn (IndexText $i): string => $this->indexes->statement($i, $name, $statement->ifNotExists, false), $indexes->made)),
            ...$indexes->after,
            ...$after,
            ...$comments,
        ];
    }

    public function createAs(CreateTableAs $statement): string
    {
        $query = $this->text->select($statement->query);

        return $this->start($statement) . $this->text->name($statement->table) . $this->onCommit($statement->onCommit) . ' AS ' . ($statement->withData ? $query : $this->withoutData($query));
    }

    public function createLike(CreateTableLike $statement): string
    {
        return $this->start($statement) . $this->text->name($statement->table) . ' ' . $this->like($this->text->name($statement->like)) . $this->onCommit($statement->onCommit);
    }

    /**
     * The types of its columns after it (docs/ddl.md, Т1).
     *
     * @return non-empty-list<string>
     */
    public function drop(DropTable $statement): array
    {
        if ($statement->cascade) {
            $this->text->need(DdlFeature::Cascade);
        }

        return [
            ($statement->temporary ? $this->dropTemporary($statement->ifExists, $statement->tables) : 'DROP TABLE ' . ($statement->ifExists ? 'IF EXISTS ' : '') . implode(', ', array_map($this->text->name(...), $statement->tables))) . ($statement->cascade ? ' CASCADE' : ''),
            ...array_merge(...array_map(fn (Table $t): array => $statement->temporary ? $this->columns->temporaryTypes($t, 'drop') : $this->columns->types($t, 'drop'), $statement->tables)),
        ];
    }

    /**
     * @param non-empty-list<string> $tables
     * @return non-empty-list<string>
     */
    public function truncate(array $tables, bool $restartIdentity, bool $cascade): array
    {
        return ['TRUNCATE TABLE ' . implode(', ', $tables) . ($restartIdentity ? ' RESTART IDENTITY' : ' CONTINUE IDENTITY') . ($cascade ? ' CASCADE' : '')];
    }

    /** @return non-empty-list<string> */
    public function analyze(AnalyzeTable $statement): array
    {
        return ['ANALYZE ' . implode(', ', array_map($this->text->name(...), $statement->tables))
            . ($statement->columns === [] ? '' : ' (' . implode(', ', array_map($this->text->quote(...), $statement->columns)) . ')')];
    }

    private function start(CreateTable|CreateTableAs|CreateTableLike $statement): string
    {
        return 'CREATE ' . ($statement->temporary ? 'TEMPORARY ' : '') . 'TABLE ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '');
    }

    private function onCommit(?OnCommit $what): string
    {
        return $what === null ? '' : $this->text->need(DdlFeature::OnCommit) . ' ON COMMIT ' . $what->value;
    }

    /**
     * DROP TABLE of temporary ones alone.
     *
     * @param non-empty-list<Table> $tables
     */
    abstract protected function dropTemporary(bool $ifExists, array $tables): string;

    /** The query of CREATE TABLE … AS that gives its columns alone. */
    protected function withoutData(string $query): string
    {
        return $query . ' WITH NO DATA';
    }

    /** What CREATE TABLE copies of another table: all but its rows and foreign keys. */
    abstract protected function like(string $table): string;

    /** The new name in ALTER TABLE … RENAME TO. */
    abstract protected function renameTo(string $name, ?string $schema): string;
}
