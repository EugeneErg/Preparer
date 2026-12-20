<?php

declare(strict_types=1);

use EugeneErg\Preparer\Inet;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function inet(): void
{
    $t = new Table('t', columns: [
        'id' => Column::integer()->primaryKey(),
        'ip' => Column::inet(),
        'net' => Column::cidr(),
    ]);

    $t->ip->within($t->net)->and($t->net->contains('10.0.0.1'), $t->ip->equals(Inet::of('10.0.0.1')));
    $t->ip->host()->lower();
    $t->ip->masklen()->round();
    $t->ip->network()->broadcast()->plus(3)->within($t->net);
    $t->ip->distance($t->net)->round();
    $t->ip->host()->round(); // error
    $t->ip->within(5); // error
}
