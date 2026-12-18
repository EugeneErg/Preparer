<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Exception;

use LogicException;

final class PlacementException extends LogicException
{
    public function __construct(public readonly PlacementError $error, string $details)
    {
        parent::__construct(sprintf('[%s] %s %s', $error->value, $details, $error->hint()));
    }
}
