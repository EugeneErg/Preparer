<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Source;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Field;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;

/** Typed access to the columns of a source. */
trait HasFields
{
    public function getInteger(string $name): NumericType
    {
        return new NumericType($this->field($name, SqlType::Integer));
    }

    public function getNumeric(string $name): NumericType
    {
        return new NumericType($this->field($name, SqlType::Numeric));
    }

    public function getString(string $name): StringType
    {
        return new StringType($this->field($name, SqlType::String));
    }

    public function getBoolean(string $name): BooleanType
    {
        return new BooleanType($this->field($name, SqlType::Boolean));
    }

    abstract protected function field(string $name, SqlType $type): Field;
}
