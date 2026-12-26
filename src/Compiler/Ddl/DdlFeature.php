<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

/** What a database may lack in DDL. */
enum DdlFeature: string
{
    case CheckConstraints = 'CHECK constraints';
    case MaterializedViews = 'materialized views';
    case Cascade = 'CASCADE';
    case IndexIfExists = 'IF [NOT] EXISTS for indexes';
    case ReplaceMaterializedView = 'OR REPLACE for materialized views';
    case SetDefaultAction = 'ON DELETE/UPDATE SET DEFAULT';
    case DropSchemaRestrict = 'DROP SCHEMA without CASCADE';
    case DropConstraintByName = 'DROP CONSTRAINT by name alone';
    case Collations = 'CREATE and DROP COLLATION (its rules are files of the server)';
    case PartialIndexes = 'partial indexes (CREATE INDEX … WHERE)';
    case IndexNullsOrder = 'NULLS FIRST / LAST in an index';
    case NullsEqual = 'NULLs that are equal in a unique key, NULLS NOT DISTINCT (of PostgreSQL from version 15)';
    case IndexesOfTable = 'indexes in CREATE and ALTER TABLE';
    case CommentsInside = 'COMMENT in the definition of a table and a column';
    case OnCommit = 'ON COMMIT of a temporary table (it lives as long as the connection: drop it, new DropTable([$t], temporary: true))';
    case Deferrable = 'a key checked at COMMIT, DEFERRABLE and SET CONSTRAINTS: MySQL checks each row at once, and with the check off never comes back to it (docs/ddl.md)';
    case TemporaryWithoutOverlaps = 'WITHOUT OVERLAPS of a temporary table: MySQL keeps it by triggers, and a temporary table has none';
    case TemporaryPartitions = 'partitions of a temporary table';
    case ForeignKeysOfPartitions = 'a foreign key of a table in partitions';
    case DefaultPartition = 'a partition for the rest: let the last range be without an upper end, Range::of(from, null); a list has none';
    case RowSecurity = 'policies, rights on rows: MySQL has none; a view of the rows of a user is instead, with the rights on it and none on the table (docs/policies.md)';
    case RenameWithOtherChanges = 'RENAME COLUMN together with other changes in one ALTER TABLE';
}
