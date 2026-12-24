<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Connection;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Schema\Column;
use PHPUnit\Framework\Attributes\TestDox;
use PDO;

/** Skipped unless PREPARER_MYSQL_DSN is set. */
final class MySqlConversionsTest extends ConversionsResultsTestCase
{
    protected static function connect(): ?PDO
    {
        $dsn = getenv('PREPARER_MYSQL_DSN');

        return $dsn === false || $dsn === '' ? null : new PDO($dsn);
    }

    protected static function prepare(PDO $pdo): void
    {
    }

    #[TestDox('Computed text beside columns of tables made otherwise: by their rules, by their index')]
    public function testForeignCollations(): void
    {
        $pdo = self::connect() ?? self::markTestSkipped('No MySQL.');
        $db = new Connection($pdo);
        $pdo->exec('DROP TABLE IF EXISTS c_foreign');
        $pdo->exec('CREATE TABLE c_foreign (id INT, name VARCHAR(20) COLLATE utf8mb4_0900_ai_ci, old VARCHAR(20) COLLATE utf8mb4_general_ci, doc JSON, tags JSON, KEY (name))');
        $pdo->exec("INSERT INTO c_foreign VALUES (1, '1', '1', '{\"a\": \"1\"}', '[\"1\"]'), (2, 'Ann', 'Ann', '{\"a\": \"ann\"}', '[\"ann\"]')");
        $t = new Table('c_foreign', columns: [
            'id' => Column::integer(), 'name' => Column::text(), 'old' => Column::text(), 'doc' => Column::json(['a' => Column::text()]), 'tags' => Column::array(Column::text()),
        ]);

        foreach ([$t->name, $t->old] as $column) {
            foreach ([[$t->id->toString(), [1]], [$t->doc->a, [1, 2]], [$t->tags->at(1), [1, 2]]] as [$text, $ids]) {
                self::assertSame($ids, array_column($db->fetchAll((new Rows())->from($t)->where($column->equals($text))->orderBy($t->id)->select(['id' => $t->id])), 'id'));
            }
        }

        $pdo->exec('DROP TABLE c_foreign');
    }
}
