<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Plain\Notify;
use EugeneErg\Preparer\Compiler\Plain\Inputs;
use EugeneErg\Preparer\Compiler\Plain\Call;
use EugeneErg\Preparer\Compiler\Dialect\Spelling;
use EugeneErg\Preparer\Compiler\Placement\Unwind;
use EugeneErg\Preparer\Compiler\Plain\Merge;
use EugeneErg\Preparer\Compiler\Plain\Reading;
use EugeneErg\Preparer\Compiler\Plain\SetVariable;
use EugeneErg\Preparer\Compiler\Plain\With;
use EugeneErg\Preparer\Compiler\Writing\Writer;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\ModifyingQuery;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;

/**
 * What every kind of DDL is written of: names, queries, expressions, and what the database lacks.
 *
 * @internal
 */
final readonly class DdlText
{
    /**
     * @param \Closure(): Writer $queries who writes the queries of views and the expressions, values in the text
     * @param list<DdlFeature> $lacks
     */
    public function __construct(public Spelling $spelling, private \Closure $queries, private array $lacks)
    {
    }

    public function supports(DdlFeature $feature): bool
    {
        return !in_array($feature, $this->lacks, true);
    }

    public function quote(string $name): string
    {
        return $this->spelling->quote($name);
    }

    /** Refuses what the database lacks; '' to concatenate when it has it. */
    public function need(DdlFeature $feature): string
    {
        if (!$this->supports($feature)) {
            throw new PlacementException(PlacementError::FeatureNotSupported, ucfirst($feature->value) . '.');
        }

        return '';
    }

    public function qualified(?string $schema, string $name): string
    {
        return ($schema === null ? '' : $this->quote($schema) . '.') . $this->quote($name);
    }

    public function name(Table|View $source): string
    {
        return ($source->getSchema() === null ? '' : $this->quote($source->getSchema()) . '.')
            . $this->quote($source->getName());
    }

    /** @param list<string> $columns */
    public function names(array $columns): string
    {
        return implode(', ', array_map(fn (string $c): string => $this->quote($c), $columns));
    }

    public function select(SelectQuery|InsertQuery|ModifyingQuery $query): string
    {
        return ($this->queries)()->write((new Unwind())->statement($query))->sql;
    }

    /** @return list<Table> the tables it reads; the one it changes is not among them */
    public function tables(Expression|SelectQuery|InsertQuery|ModifyingQuery $of): array
    {
        $statement = $of instanceof Expression ? (new Unwind())->expression($of) : (new Unwind())->statement($of);
        $body = $statement->body;

        return [
            ...($body instanceof Merge || $body instanceof SetVariable || $body instanceof Notify || $body instanceof Call || $body instanceof Inputs ? [] : Reading::ofBody($body)),
            ...array_merge([], ...array_map(static fn (With $w): array => [...Reading::tables($w->body), ...Reading::tables($w->step)], $statement->with)),
        ];
    }

    /** @param Rows|null $rows of $table, where the expression has other queries beside it: columns say their table then, orders.id */
    public function expression(Expression $expression, ?Table $table = null, ?Rows $rows = null): string
    {
        $writer = ($this->queries)();

        return ($table === null ? $writer : $writer->inTable())->write((new Unwind())->expression($expression, $table, $rows))->sql;
    }
}
