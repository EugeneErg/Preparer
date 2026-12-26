<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Expression;

/** A message to a channel, Steps::notify(). */
final readonly class Notifies implements Step
{
    public function __construct(public string $channel, public Expression $message)
    {
    }
}
