<?php

declare(strict_types=1);

namespace Tests\Integration;

/** Of texts, in the order of an order's life. */
enum Status: string
{
    case New = 'new';
    case Paid = 'paid';
    case Sent = 'sent';
}
