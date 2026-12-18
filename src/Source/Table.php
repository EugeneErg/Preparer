<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Syntax\Embeddable;

final class Table implements Source
{
    use HasFields;
    use Embeddable;

    public function __construct(
        public readonly string $name,
        public readonly ?string $schema = null,
    ) {
    }

    /** A second, independent occurrence of the same table — for self-joins (Р3). */
    public function copy(): self
    {
        return new self($this->name, $this->schema);
    }

    protected function field(string $name, SqlType $type): Field
    {
        return new Field($this, $name, $type);
    }
}
