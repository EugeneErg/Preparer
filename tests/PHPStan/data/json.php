<?php

declare(strict_types=1);

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;

/** Lines PHPStan must report end with an error marker comment. */
function json(): void
{
    $docs = new Table('docs', columns: [
        'id' => Column::integer()->primaryKey(),
        'doc' => Column::json(),
        'text' => Column::text(),
    ]);

    $docs->doc->get('user', 'age')->number()->greater(17);
    $docs->text->json()->value('$.user.name', SqlType::String)->lower();
    $docs->doc->value('$.age', SqlType::Integer)->greater(17);
    $docs->doc->value('$.ok', SqlType::Boolean)->and($docs->doc->exists('$.tags'));
    $docs->doc->get('tags')->equals(Sql::json(['a', 'b']));
    $docs->doc->greater(1); // error
    $docs->doc->get('user', 'age')->number()->lower(); // error
    $docs->doc->value('$.age', SqlType::Integer)->lower(); // error
}
