<?php

declare(strict_types=1);

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;

/** Lines PHPStan must report end with an error marker comment. */
function params(): void
{
    $users = new Table('users', columns: [
        'id' => Column::bigInt()->identity()->primaryKey(),
        'email' => Column::varchar(255),
    ]);

    $users->id->greater(Sql::param('min', SqlType::Integer));
    $users->email->like(Sql::param('mask', SqlType::String));
    Sql::param('day', SqlType::DateTime)->dayOfWeek();
    $users->id->greater(Sql::param('min', SqlType::String)); // error
}
