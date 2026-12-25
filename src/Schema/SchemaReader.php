<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use Closure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Compiler\Dialect\SchemaReading;
use EugeneErg\Preparer\Compiler\Planning\SchemaSteps;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\RawDdl;
use EugeneErg\Preparer\Plan\Answer;
use EugeneErg\Preparer\Plan\Plan;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;

/**
 * The schema as the database has it, as Table objects:
 *
 *     (new SchemaReader($send, $compiler->schema()))->table('users')
 *
 * A table created from a Table reads back as one that creates the same table.
 */
final readonly class SchemaReader
{
    private SchemaSteps $steps;

    /** @param Closure(CompiledQuery): Answer $send who asks the database, as for a plan (docs/plan.md) */
    public function __construct(private Closure $send, SchemaReading $reading)
    {
        $this->steps = new SchemaSteps($reading);
    }

    /** @return list<string> the schemas (MySQL: databases) besides the system ones */
    public function schemas(): array
    {
        return Plan::through($this->steps->schemas(), $this->send);
    }

    /** @return list<string> the base tables of the schema, the current one by default */
    public function tables(?string $schema = null): array
    {
        return Plan::through($this->steps->tables($schema), $this->send);
    }

    /** The table as it is, or null when there is none. */
    public function table(string $name, ?string $schema = null): ?Table
    {
        return Plan::through($this->steps->table($name, $schema), $this->send);
    }

    /**
     * The names of the indexes that are there and serve no query: left by a CREATE INDEX CONCURRENTLY that failed, or still
     * being built by one. PostgreSQL's; each has to be dropped and made again (docs/ddl.md).
     *
     * @return list<string>
     */
    public function brokenIndexes(string $table, ?string $schema = null): array
    {
        return Plan::through($this->steps->brokenIndexes($table, $schema), $this->send);
    }

    /**
     * The table's indexes besides its keys and constraints: CreateIndex where our objects hold them,
     * the database's own DDL (RawDdl) where not (GIN, FULLTEXT, a prefix…). Those that serve no query are not among
     * them: brokenIndexes().
     *
     * @return list<CreateIndex|RawDdl>
     */
    public function indexes(string $table, ?string $schema = null): array
    {
        return Plan::through($this->steps->indexes($table, $schema), $this->send);
    }

    /** @return list<string> the functions of the schema that return one value, the current one by default */
    public function functions(?string $schema = null): array
    {
        return Plan::through($this->steps->functions($schema), $this->send);
    }

    /**
     * The function as it is described there, or null; its values are allowed NULL. PostgreSQL keeps no size of numeric(12, 2).
     *
     * @return DbFunction<AbstractType>|null
     */
    public function function(string $name, ?string $schema = null): ?DbFunction
    {
        return Plan::through($this->steps->function($name, $schema), $this->send);
    }

    /** @return list<Sequence> the sequences of the schema, the current one by default; those of identity() and serial belong to their columns */
    public function sequences(?string $schema = null): array
    {
        return Plan::through($this->steps->sequences($schema), $this->send);
    }

    /** @return list<string> the procedures of the schema, the current one by default */
    public function procedures(?string $schema = null): array
    {
        return Plan::through($this->steps->procedures($schema), $this->send);
    }

    /** The procedure as it is described there, or null. PostgreSQL keeps no size of numeric(12, 2). */
    public function procedure(string $name, ?string $schema = null): ?DbProcedure
    {
        return Plan::through($this->steps->procedure($name, $schema), $this->send);
    }

    /** @return list<string> the views of the schema, the current one by default (materialized ones too) */
    public function views(?string $schema = null): array
    {
        return Plan::through($this->steps->views($schema), $this->send);
    }

    /**
     * The view as it is, or null: its columns typed as the database has them, its query ours where the
     * syntax takes the database's text of it, that text otherwise.
     */
    public function view(string $name, ?string $schema = null): ?View
    {
        return Plan::through($this->steps->view($name, $schema), $this->send);
    }
}
