<?php

declare(strict_types=1);

namespace Tests\Queries;

use EugeneErg\Preparer\Compiler\PostgresCompiler;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Query\SelectQuery;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\NumericType;
use LogicException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A parameter typed like a column: it compares as its type, and bind() refuses a value of another kind. */
final class ParamsTest extends TestCase
{
    #[TestDox('Sql::param(name, type) is a value of that type and is bound later')]
    public function testTyped(): void
    {
        $users = new Table('users', columns: ['id' => Column::integer()->primaryKey(), 'email' => Column::string(50)]);
        $min = Sql::param('min', SqlType::Integer);
        self::assertInstanceOf(NumericType::class, $min);

        $q = (new SelectQuery())->from($users)->where($users->id->greater($min))->select(['email' => $users->email]);
        $compiled = (new PostgresCompiler())->compile($q);
        self::assertSame(['min'], $compiled->unbound());
        self::assertSame([5], $compiled->bind(['min' => 5])->params);
        self::assertSame([null], $compiled->bind(['min' => null])->params);
    }

    #[TestDox('A value of another kind is refused at bind(), not converted')]
    public function testRefused(): void
    {
        $users = new Table('users', columns: ['id' => Column::integer()->primaryKey()]);
        $q = (new SelectQuery())->from($users)->where($users->id->greater(Sql::param('min', SqlType::Integer)))->select(['id' => $users->id]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Parameter :min is integer, given string.');
        (new PostgresCompiler())->compile($q)->bind(['min' => '5']);
    }
}
