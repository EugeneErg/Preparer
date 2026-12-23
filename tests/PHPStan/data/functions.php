<?php

declare(strict_types=1);

use EugeneErg\Preparer\Ddl\CreateTrigger;
use EugeneErg\Preparer\Enum\Change;
use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Source\Table;

/** Lines PHPStan must report end with an error marker comment. */
function functions(): void
{
    $discount = new DbFunction('discount', [
        'price' => Column::decimal(12, 2),
        'title' => Column::varchar(20),
    ], returns: Column::decimal(12, 2), body: fn ($a) => $a->price->times(2));

    $discount(5, 'a')->greater(100);
    $discount(5, 'a')->lower(); // error

    $orders = new Table('orders', columns: ['id' => Column::integer(), 'note' => Column::text()]);
    new CreateTrigger('t', $orders, fn ($new, $old, $b) => $b->set($new->note, $old->note->lower()), before: [Change::Update], when: fn ($new) => $new->id->greater(5));
    new CreateTrigger('t', $orders, fn ($new, $old, $b) => $b->set($new->nope, 1), before: [Change::Update]); // error

    $user = new SessionVariable('app.user_id', Column::integer());
    $user()->greater(1);
    $user()->lower(); // error

    new DbFunction('f', ['price' => Column::integer()], Column::integer(), fn (Arguments $a) => $a->price->times(2));
    new DbFunction('f', ['price' => Column::integer()], Column::integer(), fn ($a) => $a->prise); // error
    new DbFunction('f', ['price' => Column::integer()], Column::integer(), fn ($a) => $a->price->lower()); // error

    new DbProcedure('p', ['n' => Column::integer()], ['text' => Column::text()], fn ($a, $b) => $b->set($a->text, $a->n->times(2)->toString()));
    $pay = new DbProcedure('pay', ['id' => Column::integer()], ['rest' => Column::integer()]);
    new DbProcedure('p', [], ['n' => Column::integer()], fn ($args, $body) => $body->set($args->n, $body->call($pay(1))->rest->times(2)));
    new DbProcedure('p', [], ['n' => Column::integer()], fn ($args, $body) => $body->set($args->n, $body->call($pay(1))->id)); // error
    new DbProcedure('p', [], ['n' => Column::integer()], fn ($args, $body) => $body->set($args->n, $body->call($pay(1))->rest->lower())); // error
    new DbProcedure('p', ['n' => Column::integer()], ['text' => Column::text()], fn ($a, $b) => $b->set($a->nope, 1)); // error
    new DbProcedure('p', ['n' => Column::integer()], ['text' => Column::text()], fn ($a, $b) => $b->set($a->text, $a->text->times(2))); // error
}
