<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\PHPStan;

use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\Preparer\Secret;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Syntax\SyntaxException;
use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Reads the strings of SQL as Sql::select() and the rest will read them when the program runs: a word, a function, a column
 * that is not there is seen in the editor.
 *
 * @implements Rule<StaticCall>
 */
final class SqlRule implements Rule
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $sql = InterpolationRule::sqlOf($node, $scope);

        if (!$sql instanceof String_ && !$sql instanceof InterpolatedString || !$node->name instanceof Identifier) {
            return []; // written elsewhere: InterpolationRule says so
        }

        $text = '';
        $standIns = new StandIns($scope);

        foreach ($sql instanceof String_ ? [$sql] : $sql->parts as $part) {
            if ($part instanceof Expr && !$part instanceof String_) {
                if (!InterpolationRule::allowed($scope, $part)) {
                    return []; // a value as text: InterpolationRule says so
                }

                $text .= $standIns->token($part);
            } else {
                $text .= $part->value;
            }
        }

        $bindings = $standIns->known($text) ? $this->bindings($node, $scope) : null;

        try {
            $bindings === null ? Sql::check($node->name->toLowerString(), $text) : Sql::{$node->name->toString()}($text, $bindings);
        } catch (SyntaxException $e) {
            return [RuleErrorBuilder::message(self::reason($e) . ($e->near === '' ? '' : ' Here: ' . $e->near))
                ->identifier('preparer.sql')
                ->line(self::line($sql, $text, $e->lineNumber))
                ->build()];
        } catch (LogicException $e) {
            return [RuleErrorBuilder::message($e->getMessage())->identifier('preparer.sql')->line($sql->getStartLine())->build()];
        }

        return [];
    }

    /**
     * Values like those given for :name; null — it is not known which are given.
     *
     * @return array<string, int|float|string|bool|null|Secret>|null
     */
    private function bindings(StaticCall $node, Scope $scope): ?array
    {
        $given = $node->getArgs()[1] ?? null;

        if ($given === null) {
            return [];
        }

        $arrays = $scope->getType($given->value)->getConstantArrays();

        if (count($arrays) !== 1 || $arrays[0]->getOptionalKeys() !== []) {
            return null;
        }

        $values = [];

        foreach ($arrays[0]->getKeyTypes() as $i => $key) {
            $value = self::like($arrays[0]->getValueTypes()[$i]);

            if ($value === []) {
                return null;
            }

            $values[(string) $key->getValue()] = $value[0];
        }

        return $values;
    }

    /** @return array{}|array{int|float|string|bool|null|Secret} a value of the type */
    private static function like(Type $type): array
    {
        $values = $type->getConstantScalarValues();

        return match (true) {
            $values !== [] => [$values[0]],
            $type->isInteger()->yes() => [1],
            $type->isFloat()->yes() => [1.5],
            $type->isBoolean()->yes() => [true],
            $type->isString()->yes() => ['1'], // a number may be given as text
            (new ObjectType(Secret::class))->isSuperTypeOf($type)->yes() => [Secret::of('1')],
            default => [],
        };
    }

    /** What is wrong; of all that could stand there only the words: the rest is patterns of the grammar. */
    private static function reason(SyntaxException $e): string
    {
        $parse = $e->getPrevious();

        if (!$parse instanceof ParseException) {
            return $e->reason;
        }

        $words = array_values(array_filter($parse->expected, static fn (string $word): bool => preg_match('/^[A-Z ]+$/', $word) === 1));

        return explode(', expected ', $e->reason)[0] . ($words === [] ? '.' : ', expected ' . implode(', ', $words) . '.');
    }

    /** The line of the file where line $number of the text is. */
    private static function line(String_|InterpolatedString $sql, string $text, int $number): int
    {
        $first = $sql->getStartLine() + ($sql->getAttribute('kind') === String_::KIND_HEREDOC || $sql->getAttribute('kind') === String_::KIND_NOWDOC ? 1 : 0);

        // "SELECT …\nFROM …" is of two lines and stands in one
        return min($first + $number - 1, $sql->getEndLine());
    }
}
