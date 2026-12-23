<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

/**
 * The body of a procedure (docs/routines.md): what it gives back is set as a variable is, $body->set($args->rest, …), and is NULL
 * until then.
 */
final class ProcedureBody extends Steps
{
}
