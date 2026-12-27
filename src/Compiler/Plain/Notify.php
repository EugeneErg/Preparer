<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

/** @internal A message to a channel. */
final readonly class Notify
{
    public function __construct(public string $channel, public Value $message)
    {
    }
}
