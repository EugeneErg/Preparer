<?php

declare(strict_types=1);

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;

/** Lines PHPStan must report end with an error marker comment. */
function examples(Table $users, string $name, int $id, string $built): void
{
    $q = new Sql();
    $userName = $users->getString('name');

    Sql::select("SELECT {$users}.id FROM {$users} WHERE {$users}.name = :name", ['name' => $name]);
    Sql::select("SELECT {$users}.id FROM {$users} WHERE {$userName} = {$q($name)}");
    Sql::select('SELECT id FROM users');
    Sql::select("SELECT {$users}.id FROM {$users} WHERE {$users}.name = '{$name}'"); // error
    Sql::select("SELECT {$users}.id FROM {$users} WHERE {$users}.id = {$id}"); // error
    Sql::condition($built); // error
    Sql::rows("FROM {$users} u WHERE u.id = {$id}"); // error
}
