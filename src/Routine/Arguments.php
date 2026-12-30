<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Routine;

use EugeneErg\Preparer\Expression\Argument;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\BooleanType;
use EugeneErg\Preparer\Type\DateTimeType;
use EugeneErg\Preparer\Type\NumericType;
use EugeneErg\Preparer\Type\StringType;
use EugeneErg\Preparer\Type\TimeType;
use InvalidArgumentException;

/**
 * The arguments of a function or a procedure inside its body, by the names they are described with: $args->price, as $table->price is
 * (docs/routines.md). $args->getNumeric('price') is the same with its type written out.
 *
 * It has no other properties: an argument may be named as it likes.
 *
 * @template TParameters of array<string, Column<AbstractType>> = array<string, Column<AbstractType>>
 * @template TReturned of array<string, Column<AbstractType>> = array{} of a procedure: what it gives back
 */
final readonly class Arguments
{
    /**
     * @internal
     * @param array<string, Argument> $argumentsByName
     */
    public function __construct(private array $argumentsByName)
    {
    }

    public function __get(string $name): AbstractType
    {
        return AbstractType::of($this->argumentsByName[$name] ?? throw new InvalidArgumentException(sprintf(
            'There is no argument "%s": %s.',
            $name,
            $this->argumentsByName === [] ? 'it has none' : 'it has ' . implode(', ', array_keys($this->argumentsByName)),
        )));
    }

    public function __isset(string $name): bool
    {
        return isset($this->argumentsByName[$name]);
    }

    public function getInteger(string $name): NumericType
    {
        return $this->typed($name, NumericType::class);
    }

    public function getNumeric(string $name): NumericType
    {
        return $this->typed($name, NumericType::class);
    }

    public function getString(string $name): StringType
    {
        return $this->typed($name, StringType::class);
    }

    public function getBoolean(string $name): BooleanType
    {
        return $this->typed($name, BooleanType::class);
    }

    public function getDateTime(string $name): DateTimeType
    {
        return $this->typed($name, DateTimeType::class);
    }

    public function getTime(string $name): TimeType
    {
        return $this->typed($name, TimeType::class);
    }

    /**
     * @internal
     * @return array<string, Argument>
     */
    public function all(): array
    {
        return $this->argumentsByName;
    }

    /**
     * @template T of AbstractType
     * @param class-string<T> $class
     * @return T
     */
    private function typed(string $name, string $class): AbstractType
    {
        $value = $this->__get($name);

        return $value instanceof $class ? $value : throw new InvalidArgumentException(sprintf('The argument "%s" is %s.', $name, $value->expression->sqlType()->value));
    }
}
