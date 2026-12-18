<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

/**
 * Anything a query can select from: a table, a Values array, a union or another query.
 * Sources are compared by instance: the same object in two places of one tree is an error (Р3).
 */
interface Source
{
}
