<?php

declare(strict_types=1);

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function intervals(): void
{
    $t = new Table('t', columns: [
        'id' => Column::integer()->primaryKey(),
        'term' => Column::months(),
        'pause' => Column::duration(),
        'at' => Column::timestamp(),
        'span' => Column::interval(),
    ]);

    $t->term->times(2)->greater(new DateInterval('P1Y'));
    $t->pause->divide(new DateInterval('PT1H'))->round(2);
    $t->at->plus($t->term)->since($t->at)->toSeconds();
    $t->term->plus($t->pause)->greater(new DateInterval('P30D'))->not();
    $t->at->plus($t->span)->intervalSince($t->at)->times(2)->months()->toMonths();
    $t->term->plus($t->pause)->divide(2); // error
    $t->span->lower(); // error
    $t->term->lower(); // error
}
