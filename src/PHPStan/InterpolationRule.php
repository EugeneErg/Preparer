<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\PHPStan;

use EugeneErg\Preparer\Schema\DbProcedure;
use EugeneErg\Preparer\Schema\DbFunction;
use EugeneErg\Preparer\Schema\NamedLock;
use EugeneErg\Preparer\Schema\Sequence;
use EugeneErg\Preparer\Schema\SessionVariable;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Source\Source;
use EugeneErg\Preparer\Source\UnionPart;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\AbstractType;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * The string syntax turns objects into tokens, but a plain string interpolated into it is SQL text:
 * "… WHERE id = {$id}" with $id = "1 OR 1=1" parses fine. PHP cannot tell them apart at run time,
 * so this rule does: only our objects may be interpolated; values go as :name bindings or {$q($value)}.
 *
 * @implements Rule<StaticCall>
 */
final class InterpolationRule implements Rule
{
    /** What takes a string of SQL. */
    public const METHODS = ['statement', 'select', 'rows', 'insert', 'update', 'delete', 'condition', 'expr'];

    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $sql = self::sqlOf($node, $scope);

        if ($sql === null || !$node->name instanceof Identifier) {
            return [];
        }

        if ($sql instanceof String_) {
            return [];
        }

        if (!$sql instanceof InterpolatedString) {
            return $scope->getType($sql)->isLiteralString()->yes() ? [] : [
                RuleErrorBuilder::message('Write the SQL of Sql::' . $node->name->toString() . '() in place, as a literal or an interpolated string: a string built elsewhere may carry values as text.')
                    ->identifier('preparer.sqlNotLiteral')
                    ->build(),
            ];
        }

        $errors = [];

        foreach ($sql->parts as $part) {
            if (!$part instanceof Expr || self::allowed($scope, $part)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(sprintf(
                'Only Preparer objects may be interpolated into Sql::%s(), not %s: pass a value as a :name binding or {$q($value)}.',
                $node->name->toString(),
                $scope->getType($part)->describe(\PHPStan\Type\VerbosityLevel::typeOnly()),
            ))
                ->identifier('preparer.rawInterpolation')
                ->line($part->getStartLine())
                ->build();
        }

        return $errors;
    }

    /** The string of SQL in a call that takes one; null — another call. */
    public static function sqlOf(StaticCall $node, Scope $scope): ?Expr
    {
        return $node->class instanceof Name
            && $node->name instanceof Identifier
            && $scope->resolveName($node->class) === Sql::class
            && in_array($node->name->toLowerString(), self::METHODS, true)
            && $scope->getClassReflection()?->getName() !== Sql::class
            ? ($node->getArgs()[0] ?? null)?->value
            : null;
    }

    public static function allowed(Scope $scope, Expr $part): bool
    {
        $type = $scope->getType($part);

        foreach ([Source::class, SelectQuery::class, UnionPart::class, AbstractType::class, DbFunction::class, DbProcedure::class, NamedLock::class, Sequence::class, SessionVariable::class] as $class) {
            if ((new ObjectType($class))->isSuperTypeOf($type)->yes()) {
                return true;
            }
        }

        return false;
    }
}
