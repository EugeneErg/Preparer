<?php

declare(strict_types=1);

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function columns(): void
{
    $users = new Table('users', columns: [
        'id' => Column::bigInt()->identity()->primaryKey(),
        'email' => Column::varchar(255)->notNull(),
    ]);

    $users->email->lower()->like('a%');
    $users->id->greater(5);
    $users->emial; // error
    $users->id->lower(); // error
}
