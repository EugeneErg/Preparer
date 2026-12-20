<?php

declare(strict_types=1);

use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;

/** Lines PHPStan must report end with an error marker comment. */
function arrays(): void
{
    $t = new Table('t', columns: [
        'id' => Column::integer()->primaryKey(),
        'tags' => Column::array(Column::varchar(20), max: 5),
        'nums' => Column::array(Column::decimal(10, 2)),
        'grid' => Column::array(Column::array(Column::integer())),
        'matrix' => Column::matrix(Column::integer()),
    ]);

    $t->tags->at(1)->lower();
    $t->nums->at(2)->round(1);
    $t->tags->trim(1)->concat(['x'])->at(1)->upper();
    $t->tags->count()->greater(2)->and($t->tags->has('a'), $t->tags->contains(['a', 'b']));
    $q = (new SelectQuery())->from($t)->groupBy($t->id);
    $q->arrayAgg($t->id, [$t->id])->at(1)->round();
    $tag = Unnest::of($t->tags);
    $tag->value()->upper();
    $tag->ordinality()->round();
    $t->tags->with(2, 'x')->at(2)->lower();
    $t->nums->less([1, 2])->not();
    $t->grid->at(1)->at(2)->round();
    $t->grid->at(1)->count();
    $t->grid->at(1)->at(2)->lower(); // error
    $t->matrix->at(1)->at(2)->round();
    $t->matrix->loose()->concat([[1]])->at(1)->at(1)->round();
    $t->matrix->at(1)->at(2)->lower(); // error
    $t->nums->toJson()->get(0)->number()->round();
    $t->tags->toJson()->asArray(Column::text())->at(1)->lower();
    $t->tags->toJson()->asArray(Column::text())->at(1)->round(); // error
    $tag->value()->round(); // error
    $t->nums->at(1)->lower(); // error
    $t->tags->contains('x'); // error
}
