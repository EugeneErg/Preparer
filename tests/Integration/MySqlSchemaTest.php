<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Table;
use PDO;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlSchemaTest extends SchemaResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
    }

    protected function otherIndex(): string
    {
        return "CREATE FULLTEXT INDEX s_users_other ON s_users (name, email)";
    }

    protected function handMade(): string
    {
        return "CREATE TABLE s_hand (id INT AUTO_INCREMENT PRIMARY KEY, flags TINYINT UNSIGNED NOT NULL DEFAULT 3,
            is_on TINYINT(1) NOT NULL DEFAULT 1, name VARCHAR(20) NOT NULL DEFAULT 'x', note TEXT, kind ENUM('a', 'b'),
            at DATETIME DEFAULT CURRENT_TIMESTAMP, lo INT, hi INT, CHECK (lo < hi))";
    }

    protected function checkHandMade(Table $table): void
    {
        $columns = $table->getColumns();
        self::assertTrue($columns['id']->identity);
        self::assertSame([1, true], [$columns['flags']->type->bytes, $columns['flags']->type->unsigned]); // a mask, not a flag
        self::assertKind(TypeKind::Boolean, $table, 'is_on');
        self::assertTrue($columns['name']->type->caseInsensitive); // the server's default collation
        self::assertSame(65535, $columns['note']->type->bytes); // TEXT: a string of at most 65535 bytes
        self::assertSame(['a', 'b'], $columns['kind']->type->values);
        self::assertSame(0, $columns['at']->type->fraction);
        self::assertCount(1, $table->getConstraints());
    }
}
