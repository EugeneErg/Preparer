<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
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

    private readonly SelectQuery $viewQuery;

    private readonly ?string $viewSchema;

    private readonly bool $viewMaterialized;

    public function __construct(string $name, SelectQuery $query, ?string $schema = null, bool $materialized = false)
    {
        $this->viewName = $name;
        $this->viewQuery = $query;
        $this->viewSchema = $schema;
        $this->viewMaterialized = $materialized;
    }

    public function getName(): string
    {
        return $this->viewName;
    }

    public function getSchema(): ?string
    {
        return $this->viewSchema;
    }

    public function getQuery(): SelectQuery
    {
        return $this->viewQuery;
    }

    /** PostgreSQL only: the rows are stored and refreshed on demand. */
    public function isMaterialized(): bool
    {
        return $this->viewMaterialized;
    }

    public function __get(string $column): AbstractType
    {
        $value = $this->viewQuery->getSelect()[$column]
            ?? throw new InvalidArgumentException(sprintf('View "%s" has no column "%s".', $this->viewName, $column));

        return AbstractType::of(new Field($this, $column, $value->expression->sqlType()));
    }

    public function __isset(string $column): bool
    {
        return isset($this->viewQuery->getSelect()[$column]);
    }

    protected function field(string $name, SqlType $type): Field
    {
        if (!isset($this->viewQuery->getSelect()[$name])) {
            throw new InvalidArgumentException(sprintf('View "%s" has no column "%s".', $this->viewName, $name));
        }

        return new Field($this, $name, $type);
    }
}
