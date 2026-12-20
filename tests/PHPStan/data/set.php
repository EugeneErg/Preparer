<?php

declare(strict_types=1);

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function sets(): void
{
    $t = new Table('t', columns: [
        'id' => Column::integer()->primaryKey(),
        'tags' => Column::set(['a', 'b']),
    ]);

    $t->tags->has('a')->and($t->tags->hasAll(['a', 'b']), $t->tags->with('b')->without(['a'])->isEmpty());
    $t->tags->count()->round();
    $t->tags->count()->lower(); // error
    $t->tags->has(5); // error
}
