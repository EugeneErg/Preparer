<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Plain;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Query\Span;
use EugeneErg\Preparer\Schema\TypeKind;
use EugeneErg\Preparer\Source\Series as Source;

/**
 * GENERATE_SERIES.
 *
 * @internal
 */
final readonly class Series
{
    public function __construct(public Source $of, public Value $from, public Value $to)
    {
    }

    /** Its dates are days, without a time: the first is one, and the step is of whole days. */
    public function ofDays(): bool
    {
        $first = $this->from->of;

        return $this->of->step instanceof Span && ($this->of->step->months !== 0 || $this->of->step->time()[1] === 'DAY') && (
            $first instanceof Literal && $first->written === 'date'
            || $first instanceof Field && $first->columnType()?->kind === TypeKind::Date
            || $first instanceof Call && $first->fn === Func::Cast && $first->type === SqlType::DateTime && str_ends_with((string) $first->option, ':date')
        );
    }
}
