<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\View;

/** CREATE [OR REPLACE] [MATERIALIZED] VIEW name AS query. Materialized views are PostgreSQL only. */
final readonly class CreateView implements DdlStatement
{
    public function __construct(
        public View $view,
        public bool $orReplace = false,
    ) {
    }
}
