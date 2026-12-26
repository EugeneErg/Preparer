<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

/** The connection is told of the messages of a channel from now on (docs/notify.md). PostgreSQL's. */
final readonly class Listen implements Statement
{
    public function __construct(public string $channel)
    {
    }
}
