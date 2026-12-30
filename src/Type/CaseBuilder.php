<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\CaseWhen;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Expression\Moment;

/**
 * Sql::case()->when($cond, $then)->when(…)->else($value) — or ->end() for no ELSE (then NULL).
 * Typed by the first THEN value.
 */
final class CaseBuilder
{
    /** @var list<Expression> */
    private array $arguments = [];

    public function when(BooleanType $condition, AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum|null $then): self
    {
        $this->arguments[] = $condition->expression;
        $this->arguments[] = $then instanceof AbstractType ? $then->expression : new Literal($then);

        return $this;
    }

    public function else(AbstractType|int|float|string|bool|DateTimeInterface|\BackedEnum|null $value): AbstractType
    {
        return $this->build([...$this->arguments, $value instanceof AbstractType ? $value->expression : new Literal($value)]);
    }

    public function end(): AbstractType
    {
        return $this->build($this->arguments);
    }

    /** @param list<Expression> $arguments */
    private function build(array $arguments): AbstractType
    {
        if (count($this->arguments) < 2) {
            throw new \LogicException('CASE needs at least one when().');
        }

        return AbstractType::of(Moment::beside(new CaseWhen(...$arguments)));
    }
}
