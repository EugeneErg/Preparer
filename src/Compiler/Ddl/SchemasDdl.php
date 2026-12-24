<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateDatabase;
use EugeneErg\Preparer\Compiler\Dialect\Collations;
use EugeneErg\Preparer\Ddl\CreateCollation;
use EugeneErg\Preparer\Ddl\DropCollation;
use EugeneErg\Preparer\Ddl\CreateSchema;
use EugeneErg\Preparer\Ddl\DropDatabase;
use EugeneErg\Preparer\Ddl\DropSchema;

/**
 * Schemas and databases, and the rules strings are compared by.
 *
 * @internal
 */
final class SchemasDdl
{
    public function __construct(private readonly DdlText $text)
    {
    }

    public function create(CreateSchema $statement): string
    {
        return 'CREATE SCHEMA ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->text->quote($statement->name);
    }

    public function createDatabase(CreateDatabase $statement): string
    {
        return 'CREATE DATABASE ' . $this->text->quote($statement->name);
    }

    public function dropDatabase(DropDatabase $statement): string
    {
        return 'DROP DATABASE ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->text->quote($statement->name);
    }

    public function createCollation(CreateCollation $statement): string
    {
        $this->text->need(DdlFeature::Collations);

        return 'CREATE COLLATION ' . ($statement->ifNotExists ? 'IF NOT EXISTS ' : '') . $this->text->quote($statement->name)
            . " (provider = icu, locale = '" . Collations::locale($statement) . "'"
            // equal strings are of the same bytes otherwise
            . ($statement->ignoreCase || $statement->ignoreAccents ? ', deterministic = false' : '') . ')';
    }

    public function dropCollation(DropCollation $statement): string
    {
        $this->text->need(DdlFeature::Collations);

        return 'DROP COLLATION ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->text->quote($statement->name) . ($statement->cascade ? ' CASCADE' : '');
    }

    public function drop(DropSchema $statement): string
    {
        if (!$statement->cascade) {
            $this->text->need(DdlFeature::DropSchemaRestrict);
        } elseif ($this->text->supports(DdlFeature::DropSchemaRestrict)) {
            $this->text->need(DdlFeature::Cascade);
        }

        $cascade = $statement->cascade && $this->text->supports(DdlFeature::Cascade);

        return 'DROP SCHEMA ' . ($statement->ifExists ? 'IF EXISTS ' : '') . $this->text->quote($statement->name)
            . ($cascade ? ' CASCADE' : '');
    }
}
