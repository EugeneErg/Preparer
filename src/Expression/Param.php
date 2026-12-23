<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Expression;

use EugeneErg\Preparer\Enum\SqlType;

/** A named value given later: CompiledQuery::bind(['name' => …]) — like Assert::ref() in eugene-erg/assert. */
final readonly class Param implements Expression
{
    public function __construct(
        public string $name,
        public SqlType $type = SqlType::Unknown,
        /** Its string is bytes, not a text (docs/bytes.md). */
        public bool $bytes = false,
        /** They are sent as PostgreSQL reads them in a text: in hex. */
        public bool $hex = false,
    ) {
    }

    public function asBytes(): self
    {
        return new self($this->name, SqlType::String, true, $this->hex);
    }

    public function asHex(): self
    {
        return new self($this->name, $this->type, $this->bytes, true);
    }

    public function sqlType(): SqlType
    {
        return $this->type;
    }

    public function identity(): string
    {
        return 'param#' . $this->name;
    }
}
