<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Query;

/** No more of the messages of a channel; null — of any. PostgreSQL's. */
final readonly class Unlisten implements Statement
{
    public function __construct(public ?string $channel = null)
    {
    }
}
