<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\PHPStan;

use EugeneErg\Preparer\Query\DeleteQuery;
use EugeneErg\Preparer\Query\SeveralChanges;
use EugeneErg\Preparer\Source\Rows;
use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** $rows->delete($orders) is a DeleteQuery, ->delete($orders, $users) — SeveralChanges. */
final class DeleteExtension implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return Rows::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'delete';
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $arguments = $methodCall->getArgs();

        return array_filter($arguments, static fn ($a): bool => $a->unpack) !== [] ? null : new ObjectType(count($arguments) > 1 ? SeveralChanges::class : DeleteQuery::class);
    }
}
