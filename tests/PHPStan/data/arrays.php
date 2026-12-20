<?php

declare(strict_types=1);

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function arrays(): void
{
    $t = new Table('t', columns: [
        'id' => Column::integer()->primaryKey(),
        'tags' => Column::array(Column::varchar(20), max: 5),
        'nums' => Column::array(Column::decimal(10, 2)),
    ]);

    $t->tags->at(1)->lower();
    $t->nums->at(2)->round(1);
    $t->tags->trim(1)->concat(['x'])->at(1)->upper();
    $t->tags->count()->greater(2)->and($t->tags->has('a'), $t->tags->contains(['a', 'b']));
    $q = (new SelectQuery())->from($t)->groupBy($t->id);
    $q->arrayAgg($t->id, [$t->id])->at(1)->round();
    $t->nums->at(1)->lower(); // error
    $t->tags->has([1]); // error
}
