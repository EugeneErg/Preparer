<?php

declare(strict_types=1);

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;

/** A table of which PHPStan knows the columns, and $free of which it does not. */
function strings(Table $free, string $text, int $number, mixed $any): void
{
    $users = new Table('users', columns: [
        'id' => Column::integer(), 'name' => Column::text(), 'paid' => Column::decimal(10, 2), 'at' => Column::timestampTz(), 'data' => Column::bytes(), 'tags' => Column::array(Column::text()),
    ]);
    $rows = (new Rows())->from($users);

    Sql::select("SELECT u.id, paid * 1.5 AS more FROM {$users} u WHERE u.name = :name AND id > :id", ['name' => $text, 'id' => $number]);
    Sql::select("SELECT id FROM {$users} WHERE data = X'00ff' AND at AT TIME ZONE 'UTC' > :at", ['at' => $text]);
    Sql::select("SELECT tags[1] AS tag FROM {$users} WHERE tags @> ARRAY['a']");
    Sql::select("SELECT x.whatever FROM {$free} x JOIN {$users} u ON u.id = x.user_id WHERE other = :o", ['o' => $any]);
    Sql::select("SELECT r.name FROM {$rows} r WHERE {$users->id} IS NOT NULL");
    Sql::condition("{$users}.id > 5 AND {$users->name} LIKE 'a%'");
    Sql::insert("INSERT INTO {$users} (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name");

    Sql::select("SELECT u.nmae FROM {$users} u"); // error
    Sql::select("SELECT id FROM {$users} WHRE id = 1"); // error
    Sql::select("SELECT id FROM {$free} WHERE id = = 1"); // error
    Sql::select("SELECT FOO(id) AS x FROM {$free}"); // error
    Sql::select("SELECT id::text AS x FROM {$users}"); // error
    Sql::select("SELECT x.id FROM {$users} u"); // error
    Sql::select("SELECT id FROM {$users} WHERE id = :id", ['ids' => 1]); // error
    Sql::select("SELECT id FROM {$users} WHERE id = 'abc'"); // error
    Sql::select("SELECT nmae FROM {$users} WHERE id = 1"); // error
    Sql::insert("SELECT id FROM {$users}"); // error
    Sql::select(<<<SQL
        SELECT u.id
        FROM {$users} u
        WHERE u.idd = 1 -- // error
        SQL);
}
