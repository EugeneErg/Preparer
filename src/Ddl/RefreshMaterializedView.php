<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\View;

/** PostgreSQL only. */
final readonly class RefreshMaterializedView implements DdlStatement
{
    public function __construct(public View $view)
    {
    }
}
