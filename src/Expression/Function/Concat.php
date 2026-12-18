<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression\Function;

/**
 * a || b || … — NULL if any part is NULL, in every dialect (PostgreSQL ||, MySQL CONCAT()).
 * PostgreSQL's CONCAT() would skip NULLs instead; the same query must not mean two things.
 */
final readonly class Concat extends StringFunction
{
}
