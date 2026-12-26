<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Type\StringType;

/**
 * A message to the connections that listen (docs/notify.md): NOTIFY "orders.paid", '5'. PostgreSQL's.
 * It goes out at COMMIT, and to no one when none is listening.
 */
final readonly class Notify implements Statement
{
    /** @internal */
    public Expression $message;

    public function __construct(public string $channel, StringType|string $message = '')
    {
        $this->message = $message instanceof StringType ? $message->expression : new Literal($message);
    }
}
