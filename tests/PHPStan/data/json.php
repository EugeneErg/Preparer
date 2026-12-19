<?php

declare(strict_types=1);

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
    $docs->text->json('user', 'name')->string()->lower();
    $docs->doc->get('tags')->equals(Sql::json(['a', 'b']));
    $docs->doc->greater(1); // error
    $docs->doc->get('user', 'age')->number()->lower(); // error
}
