<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Source\View;

/** DROP [MATERIALIZED] VIEW. $cascade is PostgreSQL only (MySQL ignores the word). */
final readonly class DropView implements DdlStatement
{
    public function __construct(
        public View $view,
        public bool $ifExists = false,
        public bool $cascade = false,
    ) {
    }
}
