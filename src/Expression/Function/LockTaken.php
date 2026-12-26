<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Schema\NamedLock;

/** GET_LOCK and RELEASE_LOCK (docs/locks.md): done anew each time it is counted. */
final readonly class LockTaken extends FunctionCall implements Drawn
{
    /** @param bool $take or released */
    public function __construct(public NamedLock $lock, public bool $take, public ?int $wait)
    {
        parent::__construct();
    }

    public function sqlType(): SqlType
    {
        return SqlType::Boolean;
    }

    public function identity(): string
    {
        return 'lock#' . spl_object_id($this);
    }
}
