<?php

declare(strict_types=1);

use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Point;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function typed(): void
{
    $t = new Table('places');

    $t->column('at', Column::point())->x()->greater(1);
    $t->column('tags', Column::array(Column::text()))->at(1)->lower();
    $t->column('name', Column::text())->lower();
    $change = (new Rows())->from($t)->update($t, ['at' => Column::point()->value(Point::of(1, 2))]);
    $t->column('name', Column::text())->x(); // error
    $t->column('tags', Column::array(Column::integer()))->at(1)->lower(); // error
    $t->at->equals(1);
    $t->at->greater(1);
    $t->at->x(); // error
    $t->name->to(Column::decimal(10, 2))->round(1);
    $t->name->toInteger()->greater(1);
    $t->name->to(Column::decimal(10, 2))->lower(); // error
}
