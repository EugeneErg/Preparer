<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\PHPStan;

use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Syntax\Registry;
use EugeneErg\Preparer\Type;
use EugeneErg\Preparer\Type\AbstractType;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\VarLikeIdentifier;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type as PhpType;

/**
 * Objects like those a string of SQL will be given when the program runs, made of what PHPStan knows of them: a table with the
 * same columns, a value of the same type. Of what it does not know enough there is only a mark: a string with it is read as a
 * text, and what is told by its objects is not judged.
 *
 * @internal
 */
final class StandIns
{
    private bool $known = true;

    /** @var list<string> columns that are there, of a type that is not modelled: an array, a set, a figure */
    private array $vague = [];

    /** @var array<int|string, object> by the code that gives them: {$users} twice is one table */
    private array $made = [];

    public function __construct(private readonly Scope $scope)
    {
    }

    public function token(Expr $expr): string
    {
        $code = self::code($expr);

        if ($code === null) {
            $this->known = false;

            return Registry::token($this->made[] = new Table('…'));
        }

        return Registry::token($this->made[$code] ??= $this->make($expr, $code));
    }

    /** Whether the string $sql can be judged by these objects. */
    public function known(string $sql): bool
    {
        return $this->known && ($this->vague === [] || !str_contains($sql, '*')
            && preg_match('/\b(?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $this->vague)) . ')\b/ui', $sql) !== 1);
    }

    private function make(Expr $expr, string $code): object
    {
        $type = $this->scope->getType($expr);

        if ($type->getObjectClassNames() === [Table::class]) {
            $columns = $this->columns($type);

            if ($columns !== null) {
                return new Table($code, columns: $columns);
            }
        } elseif ($expr instanceof Expr\PropertyFetch && $expr->name instanceof Identifier && ($of = self::code($expr->var)) !== null
            && $this->scope->getType($expr->var)->getObjectClassNames() === [Table::class]) {
            // {$users->id}: of the same {$users} that stands beside
            $table = $this->made[$of] ??= $this->make($expr->var, $of);

            if ($table instanceof Table && isset($table->getColumns()[$expr->name->toString()])) {
                return $table->__get($expr->name->toString());
            }
        } elseif (($column = self::column($type)) !== null) {
            $name = 'v' . count($this->made);

            return (new Table($code, columns: [$name => $column]))->__get($name);
        }

        $this->known = false;

        return new Table($code);
    }

    /** @return array<string, Column<AbstractType>>|null of new Table(…, columns: […]); null — it is not known which */
    private function columns(PhpType $table): ?array
    {
        $arrays = $table->getTemplateType(Table::class, 'TColumns')->getConstantArrays();

        if (count($arrays) !== 1 || $arrays[0]->getOptionalKeys() !== []) {
            return null;
        }

        $columns = [];

        foreach ($arrays[0]->getKeyTypes() as $i => $key) {
            $column = self::column($arrays[0]->getValueTypes()[$i]->getTemplateType(Column::class, 'T'));

            if ($column === null) {
                $this->vague[] = (string) $key->getValue();
            }

            $columns[(string) $key->getValue()] = ($column ?? Column::text())->nullable();
        }

        return $columns;
    }

    /**
     * A column that gives such a value. PHP tells no whole number from a decimal: the one with more operations is taken.
     *
     * @return Column<AbstractType>|null
     */
    private static function column(PhpType $type): ?Column
    {
        $classes = $type->getObjectClassNames();

        return match (count($classes) === 1 ? $classes[0] : null) {
            Type\NumericType::class => Column::integer(),
            Type\StringType::class => Column::text(),
            Type\BooleanType::class => Column::boolean(),
            Type\DateTimeType::class => Column::timestamp(),
            Type\TimeType::class => Column::time(),
            Type\JsonType::class => Column::json(),
            Type\InetType::class => Column::inet(),
            Type\MonthsType::class => Column::months(),
            Type\DurationType::class => Column::duration(),
            Type\IntervalType::class => Column::interval(),
            default => null,
        };
    }

    /** $users, $this->users, self::$users: the same object each time; null — a call may give another one. */
    private static function code(Expr $expr): ?string
    {
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name) ? '$' . $expr->name : null;
        }

        if ($expr instanceof Expr\PropertyFetch && $expr->name instanceof Identifier) {
            $of = self::code($expr->var);

            return $of === null ? null : $of . '->' . $expr->name->toString();
        }

        return $expr instanceof Expr\StaticPropertyFetch && $expr->class instanceof \PhpParser\Node\Name && $expr->name instanceof VarLikeIdentifier
            ? $expr->class->toString() . '::$' . $expr->name->toString()
            : null;
    }
}
