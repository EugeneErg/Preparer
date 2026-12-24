<?php

declare(strict_types=1);

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Unnest;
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
    $docs->text->json()->path('user', 'name')->value(SqlType::String)->lower();
    $docs->doc->path('age')->strict()->value(SqlType::Integer)->greater(17);
    $docs->doc->path('ok')->value(SqlType::Boolean)->and($docs->doc->path('tags')->exists());
    $docs->doc->get('tags')->equals(Sql::json(['a', 'b']));
    $docs->doc->greater(1); // error
    $docs->doc->get('user', 'age')->number()->lower(); // error
    $docs->doc->path('age')->value(SqlType::Integer)->lower(); // error

    $orders = new Table('orders', columns: [
        'data' => Column::json([
            'client' => Column::json(['name' => Column::text()]),
            'n' => Column::integer(),
            'items' => Column::array(Column::json(['name' => Column::text()])),
        ]),
    ]);

    $orders->data->client->name->lower();
    $orders->data->merge(['n' => 1])->n->greater(5);
    $orders->data->n->greater(5);
    Unnest::of($orders->data->items)->value()->name->lower();
    $orders->data->column('city', Column::text())->lower();
    $orders->data->column('to', Column::json(['zip' => Column::text()]))->zip->lower();
    $orders->data->n->lower(); // error
    $orders->data->client->nmae; // error
    Unnest::of($orders->data->items)->value()->price; // error
    $docs->doc->user; // error
}
