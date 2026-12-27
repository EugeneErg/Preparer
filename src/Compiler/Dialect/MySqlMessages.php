<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Dialect;

use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;

/** @internal NOTIFY and LISTEN, that MySQL has not. */
final class MySqlMessages
{
    public static function none(): PlacementException
    {
        return new PlacementException(PlacementError::FeatureNotSupported, 'NOTIFY, LISTEN: MySQL has no messages between connections. A table of them that is asked now and then is instead (docs/notify.md).');
    }
}
