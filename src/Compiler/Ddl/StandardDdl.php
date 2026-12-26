<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\AnalyzeTable;
use EugeneErg\Preparer\Ddl\SetConstraints;
use EugeneErg\Preparer\Ddl\DropPolicy;
use EugeneErg\Preparer\Ddl\DropProcedure;
use EugeneErg\Preparer\Ddl\CreatePolicy;
use EugeneErg\Preparer\Ddl\CreateProcedure;
use EugeneErg\Preparer\Compiler\CompiledQuery;
use EugeneErg\Preparer\Ddl\AlterTable;
use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Ddl\CreateFunction;
use EugeneErg\Preparer\Ddl\CreateIndex;
use EugeneErg\Preparer\Ddl\CreateCollation;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\DropCollation;
use EugeneErg\Preparer\Ddl\CreateSequence;
use EugeneErg\Preparer\Ddl\DropSequence;
use EugeneErg\Preparer\Ddl\RestartSequence;
use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\CreateTableAs;
use EugeneErg\Preparer\Ddl\CreateTableLike;
use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DdlStatement;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Ddl\DropFunction;
use EugeneErg\Preparer\Ddl\DropIndex;
use EugeneErg\Preparer\Ddl\DropSchema;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Ddl\DropTrigger;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RawDdl;
use EugeneErg\Preparer\Ddl\RefreshMaterializedView;
use EugeneErg\Preparer\Ddl\RenameTable;
use EugeneErg\Preparer\Ddl\TruncateTable;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use LogicException;

/**
 * DDL as text (docs/ddl.md): each statement to who writes its kind. Values are written in (no parameters in DDL); queries
 * of views and CREATE TABLE … AS are placed by the usual compiler; what a database cannot do is refused (E15).
 *
 * What a database has of its own is in the writers it is made of: PostgresDdl, MySqlDdl.
 *
 * @internal
 */
final readonly class StandardDdl
{
    private ViewsDdl $views;

    private SchemasDdl $schemas;

    private PoliciesDdl $policies;

    public function __construct(
        private DdlText $text,
        private TablesDdl $tables,
        private AlterDdl $alter,
        private IndexesDdl $indexes,
        private FunctionsDdl $functions,
        private ProceduresDdl $procedures,
        private TriggersDdl $triggers,
        private SequencesDdl $sequences,
        private ConstraintsDdl $constraints,
    ) {
        $this->views = new ViewsDdl($text);
        $this->schemas = new SchemasDdl($text);
        $this->policies = new PoliciesDdl($text);
    }

    public function write(DdlStatement $statement): CompiledQuery
    {
        $written = $this->written($statement);

        return CompiledQuery::ofStatements(is_array($written) ? $written : [$written]);
    }

    /** @return non-empty-list<string>|string one statement, or several when the database needs them */
    private function written(DdlStatement $statement): array|string
    {
        return match (true) {
            $statement instanceof CreateTable => $this->tables->create($statement),
            $statement instanceof CreateTableAs => $this->tables->createAs($statement),
            $statement instanceof CreateTableLike => $this->tables->createLike($statement),
            $statement instanceof RenameTable => $this->tables->rename($statement),
            $statement instanceof AnalyzeTable => $this->tables->analyze($statement),
            $statement instanceof TruncateTable => $this->tables->truncate(array_map($this->text->name(...), $statement->tables), $statement->restartIdentity, $statement->cascade),
            $statement instanceof DropTable => $this->tables->drop($statement),
            $statement instanceof AlterTable => $this->alter->write($statement),
            $statement instanceof CreateIndex => $this->indexes->create($statement),
            $statement instanceof DropIndex => $this->indexes->drop($statement->name, $this->text->name($statement->table), $statement->table->getSchema(), $statement->ifExists),
            $statement instanceof CreateFunction => $this->functions->create($statement),
            $statement instanceof DropFunction => $this->functions->drop($statement),
            $statement instanceof CreateProcedure => $this->procedures->create($statement),
            $statement instanceof DropProcedure => $this->procedures->drop($statement),
            $statement instanceof CreateTrigger => $this->triggers->create($statement),
            $statement instanceof DropTrigger => $this->triggers->drop($statement),
            $statement instanceof CreatePolicy => $this->policies->create($statement),
            $statement instanceof DropPolicy => $this->policies->drop($statement),
            $statement instanceof CreateSequence => $this->sequences->create($statement),
            $statement instanceof RestartSequence => $this->sequences->restart($statement),
            $statement instanceof DropSequence => $this->sequences->drop($statement),
            $statement instanceof SetConstraints => $this->constraints->set($statement),
            $statement instanceof CreateView => $this->views->create($statement),
            $statement instanceof DropView => $this->views->drop($statement),
            $statement instanceof RefreshMaterializedView => $this->views->refresh($statement),
            $statement instanceof CreateSchema => $this->schemas->create($statement),
            $statement instanceof DropSchema => $this->schemas->drop($statement),
            $statement instanceof CreateCollation => $this->schemas->createCollation($statement),
            $statement instanceof DropCollation => $this->schemas->dropCollation($statement),
            $statement instanceof CreateDatabase => $this->schemas->createDatabase($statement),
            $statement instanceof DropDatabase => $this->schemas->dropDatabase($statement),
            $statement instanceof RawDdl => $statement->family === $this->text->spelling->family()
                ? $statement->sql
                : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('DDL of %s read from the database: %s', $statement->family, $statement->sql)),
            default => throw new LogicException('Unknown DDL statement ' . $statement::class),
        };
    }
}
