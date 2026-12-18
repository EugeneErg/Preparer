<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;

/** ALTER … OWNER TO: PostgreSQL only — MySQL objects have no owner (E15). A string is a schema. */
final readonly class ChangeOwner implements AccessStatement
{
    public function __construct(public Table|View|string $object, public User|Role $owner)
    {
    }
}
