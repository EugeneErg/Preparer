<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\PHPStan;

use EugeneErg\Preparer\Routine\Arguments;
use EugeneErg\Preparer\Routine\Row;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Changed;
use EugeneErg\Preparer\Source\Recursive;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\View;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\MixedType;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\PropertiesClassReflectionExtension;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\TrinaryLogic;
use EugeneErg\Preparer\Type\JsonType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * $table->column and $view->column: read-only values of the column; $arguments->price in the body of a function, too.
 *
 * For a table built with a literal columns array, the type comes from it — Column::varchar() is
 * Column<StringType>, so $users->email is StringType — and a column not in it is an undefined property.
 * A table without columns gives MixedType, as at run time; a view or a recursive query gives AbstractType.
 */
final class ColumnPropertiesExtension implements PropertiesClassReflectionExtension
{
    public function hasProperty(ClassReflection $classReflection, string $propertyName): bool
    {
        if (in_array($classReflection->getName(), [View::class, Recursive::class, Changed::class], true)) {
            return true;
        }

        if (!in_array($classReflection->getName(), [Table::class, Arguments::class, Row::class, JsonType::class], true)) {
            return false;
        }

        $columns = $this->columns($classReflection, $propertyName);

        if ($columns === null && $classReflection->getName() === JsonType::class) {
            return false; // ->column('name', Column::text()) says it
        }

        return $columns === null || !$columns->hasOffsetValueType(new ConstantStringType($propertyName))->no();
    }

    public function getProperty(ClassReflection $classReflection, string $propertyName): PropertyReflection
    {
        $type = new ObjectType(AbstractType::class);

        if (in_array($classReflection->getName(), [Table::class, Arguments::class, Row::class, JsonType::class], true)) {
            $columns = $this->columns($classReflection, $propertyName);
            $type = $columns === null
                ? ($classReflection->getName() === Table::class ? new ObjectType(MixedType::class) : new \PHPStan\Type\MixedType()) // fn (Arguments $a): not said which
                : ($columns->getOffsetValueType(new ConstantStringType($propertyName))->getTemplateType(Column::class, 'T'));

            if ($type instanceof ErrorType || $type instanceof NeverType) {
                $type = new ObjectType(AbstractType::class);
            }
        }

        return new class ($classReflection, $type) implements PropertyReflection {
            public function __construct(private readonly ClassReflection $class, private readonly Type $type)
            {
            }

            public function getDeclaringClass(): ClassReflection
            {
                return $this->class;
            }

            public function isStatic(): bool
            {
                return false;
            }

            public function isPrivate(): bool
            {
                return false;
            }

            public function isPublic(): bool
            {
                return true;
            }

            public function getDocComment(): ?string
            {
                return null;
            }

            public function getReadableType(): Type
            {
                return $this->type;
            }

            public function getWritableType(): Type
            {
                return $this->type;
            }

            public function canChangeTypeAfterAssignment(): bool
            {
                return false;
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function isDeprecated(): TrinaryLogic
            {
                return TrinaryLogic::createNo();
            }

            public function getDeprecatedDescription(): ?string
            {
                return null;
            }

            public function isInternal(): TrinaryLogic
            {
                return TrinaryLogic::createNo();
            }
        };
    }

    /** The literal columns array the table was built with, or null when it is not known: none given, or not a literal. */
    private function columns(ClassReflection $classReflection, string $property): ?Type
    {
        $types = $classReflection->getActiveTemplateTypeMap();
        $columns = $types->getType($classReflection->getName() === Arguments::class ? 'TParameters' : 'TColumns');
        $returned = $types->getType('TReturned');

        // of a procedure: what it takes, and what it gives back
        if ($returned !== null && $returned->getConstantArrays() !== [] && !$returned->hasOffsetValueType(new ConstantStringType($property))->no()) {
            return $returned;
        }

        return $columns !== null && $columns->getConstantArrays() !== [] && !$columns->isIterableAtLeastOnce()->no() ? $columns : null;
    }
}
