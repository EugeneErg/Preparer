<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\CheckOption;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Schema\ColumnType;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A view: CREATE VIEW name AS $query, and a source like a table whose columns are the query's select
 * list, typed by it: $view->total is what the query selects as "total".
 */
final class View implements Source
{
    use HasFields;
    use Embeddable;

    private readonly string $viewName;

    private readonly SelectQuery|RawSql $viewQuery;

    /** @var array<string, ColumnType> the columns as the database has them (a view read back) */
    private readonly array $viewColumns;

    private readonly ?string $viewSchema;

    private readonly bool $viewMaterialized;

    private readonly ?CheckOption $viewCheckOption;

    /**
     * A view read from the database carries its columns' types; its query is ours where the syntax takes
     * it, the database's own SQL (RawSql) otherwise.
     *
     * $checkOption: rows written through the view have to be of those it shows, WITH CHECK OPTION.
     *
     * @param array<string, ColumnType> $columns
     */
    public function __construct(string $name, SelectQuery|RawSql $query, ?string $schema = null, bool $materialized = false, array $columns = [], ?CheckOption $checkOption = null)
    {
        if ($query instanceof RawSql && $columns === []) {
            throw new InvalidArgumentException(sprintf('View "%s" of raw SQL needs its columns.', $name));
        }

        $this->viewName = $name;
        $this->viewQuery = $query instanceof SelectQuery ? $query->flat('a view') : $query;
        $this->viewSchema = $schema;
        $this->viewMaterialized = $materialized;
        $this->viewColumns = $columns;
        $this->viewCheckOption = $checkOption;
    }

    /** @return array<string, ColumnType> the columns' types where the view was read from the database */
    public function getColumns(): array
    {
        return $this->viewColumns;
    }

    public function getName(): string
    {
        return $this->viewName;
    }

    public function getSchema(): ?string
    {
        return $this->viewSchema;
    }

    public function getQuery(): SelectQuery|RawSql
    {
        return $this->viewQuery;
    }

    public function getCheckOption(): ?CheckOption
    {
        return $this->viewCheckOption;
    }

    /** PostgreSQL only: the rows are stored and refreshed on demand. */
    public function isMaterialized(): bool
    {
        return $this->viewMaterialized;
    }

    public function __get(string $column): AbstractType
    {
        return AbstractType::of(new Field($this, $column, $this->typeOf($column)
            ?? throw new InvalidArgumentException(sprintf('View "%s" has no column "%s".', $this->viewName, $column))));
    }

    /**
     * Every column, for a list: SELECT * — new SelectQuery($view->all(), $view).
     *
     * @return array<string, AbstractType>
     */
    public function all(): array
    {
        $names = $this->viewColumns !== [] || !$this->viewQuery instanceof SelectQuery ? $this->viewColumns : $this->viewQuery->getSelect();
        $all = [];

        foreach (array_keys($names) as $name) {
            $all[(string) $name] = $this->__get((string) $name);
        }

        return $all;
    }

    public function __isset(string $column): bool
    {
        return $this->typeOf($column) !== null;
    }

    private function typeOf(string $column): ?SqlType
    {
        if ($this->viewColumns !== []) {
            return ($this->viewColumns[$column] ?? null)?->sqlType();
        }

        return $this->viewQuery instanceof SelectQuery ? ($this->viewQuery->getSelect()[$column] ?? null)?->expression->sqlType() : null;
    }

    protected function field(string $name, SqlType $type): Field
    {
        if ($this->typeOf($name) === null) {
            throw new InvalidArgumentException(sprintf('View "%s" has no column "%s".', $this->viewName, $name));
        }

        return new Field($this, $name, $type);
    }
}
