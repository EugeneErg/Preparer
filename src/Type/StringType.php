<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use EugeneErg\Preparer\Expression\Function\Concat;
use EugeneErg\Preparer\Expression\Function\Length;
use EugeneErg\Preparer\Expression\Function\Like;
use EugeneErg\Preparer\Expression\Function\Lower;
use EugeneErg\Preparer\Expression\Function\Upper;
use EugeneErg\Preparer\Expression\Literal;

final readonly class StringType extends AbstractType
{
    /** % any run, _ one character. */
    public function like(self|string $pattern): BooleanType
    {
        return new BooleanType(new Like($this->expression, $this->operand($pattern)));
    }

    public function lower(): self
    {
        return new self(new Lower($this->expression));
    }

    public function upper(): self
    {
        return new self(new Upper($this->expression));
    }

    /** In characters. */
    public function length(): NumericType
    {
        return new NumericType(new Length($this->expression));
    }

    /** NULL if any part is NULL. */
    public function concat(self|string ...$parts): self
    {
        return new self(new Concat(
            $this->expression,
            ...array_map(fn (self|string $p) => $p instanceof self ? $p->expression : new Literal($p), array_values($parts)),
        ));
    }
}
