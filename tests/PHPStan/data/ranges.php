<?php

declare(strict_types=1);

use EugeneErg\Preparer\Range;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function ranges(): void
{
    $t = new Table('t', columns: [
        'id' => Column::integer()->primaryKey(),
        'span' => Column::range(Column::integer()),
        'days' => Column::range(Column::date()),
    ]);

    $t->span->lower()->round();
    $t->span->contains(3)->and($t->span->overlaps(Range::of(1, 5)), $t->span->isEmpty()->not());
    $t->days->upper()->year()->round();
    $t->span->lower()->lower(); // error
    $t->days->lower()->round(); // error
}
