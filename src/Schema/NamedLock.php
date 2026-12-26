<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Expression\Function\LockTaken;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\BooleanType;
use InvalidArgumentException;

/**
 * A lock that is of a name and not of rows (docs/locks.md): a report is made by one at a time.
 *
 *     $report = new NamedLock('report');
 *     $db->fetchValue(new SelectQuery(['taken' => $report->take(wait: 5)]));   // true; false — another has it still
 *     $db->fetchValue(new SelectQuery(['given' => $report->release()]));
 *
 * It is the connection's, of no transaction: held until it is released, as many times as it was taken, or the connection
 * is closed. Other names, other databases of the server are other locks.
 */
final readonly class NamedLock
{
    use Embeddable;

    public function __construct(public string $name)
    {
        if ($name === '') {
            throw new InvalidArgumentException('A lock without a name.');
        }
    }

    /**
     * Whether it is taken now.
     *
     * @param int|null $wait seconds for it to become free: 0 — none, null — as long as it takes
     */
    public function take(?int $wait = null): BooleanType
    {
        if ($wait !== null && $wait < 0) {
            throw new InvalidArgumentException(sprintf('To wait %d seconds: 0 is not to wait, null — as long as it takes.', $wait));
        }

        return new BooleanType(new LockTaken($this, true, $wait));
    }

    /** Whether it was this connection's: false — there was nothing to release. */
    public function release(): BooleanType
    {
        return new BooleanType(new LockTaken($this, false, null));
    }
}
