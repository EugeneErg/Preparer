<?php

declare(strict_types=1);

namespace Tests\Integration;

use EugeneErg\Preparer\Ddl\CreateTable;
use EugeneErg\Preparer\Ddl\DropTable;
use EugeneErg\Preparer\Query\InsertQuery;
use EugeneErg\Preparer\Query\Statement;
use EugeneErg\Preparer\Schema\Column;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;
use EugeneErg\Preparer\Source\Union;
use EugeneErg\Preparer\Source\Unnest;
use EugeneErg\Preparer\Source\Values;
use EugeneErg\Preparer\Sql;
use EugeneErg\Preparer\Type\AbstractType;
use EugeneErg\Preparer\Type\ArrayType;
use EugeneErg\Preparer\Type\JsonType;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Tests\Connection;
use UnexpectedValueException;

/** The cases of a PHP enum are values of queries and come back as they are (docs/enums.md). */
abstract class CasesResultsTestCase extends TestCase
{
    private Connection $db;

    private Table $orders;

    abstract protected static function dsn(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::dsn());

        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('No database configured for ' . static::class . '.');
        }

        $this->db = new Connection(new PDO($dsn));
        $this->orders = new Table('c_orders', columns: [
            'id' => Column::integer()->primaryKey(),
            'status' => Column::enum(Status::class)->default(Status::New),
            'level' => Column::integer()->cases(Level::class)->nullable(),
            'was' => Column::varchar(20)->cases(Status::class)->nullable(),
            'history' => Column::array(Column::enum(Status::class))->nullable(),
            'data' => Column::json(['status' => Column::enum(Status::class)])->nullable(),
        ]);
        $this->db->execute(new DropTable([$this->orders], ifExists: true));
        $this->db->execute(new CreateTable($this->orders));
        $this->db->execute((new Rows())->insert($this->orders, ['id' => 1, 'level' => Level::High]));
        $this->db->execute(new InsertQuery($this->orders, new Values(
            ['id' => 2, 'status' => Status::Paid, 'level' => Level::Low, 'was' => Status::New, 'history' => [Status::New, Status::Paid], 'data' => Sql::json(['status' => Status::Sent])],
            ['id' => 3, 'status' => Status::Sent, 'level' => null, 'was' => Status::Paid, 'history' => [], 'data' => Sql::json(['status' => Status::New])],
        )));
    }

    protected function tearDown(): void
    {
        if (isset($this->orders)) {
            $this->db->execute(new DropTable([$this->orders], ifExists: true));
        }
    }

    /** @return ArrayType<AbstractType> */
    private function history(): ArrayType
    {
        $history = $this->orders->history;
        self::assertInstanceOf(ArrayType::class, $history);

        return $history;
    }

    #[TestDox('Written as cases, read as them: of a row, of what is taken of rows, of an array')]
    public function testRead(): void
    {
        $o = $this->orders;
        $data = $o->data;
        self::assertInstanceOf(JsonType::class, $data);
        $all = (new Rows())->from($o)->orderBy($o->id);
        self::assertSame([
            ['status' => Status::New, 'level' => Level::High, 'was' => null, 'history' => null, 'member' => null],
            ['status' => Status::Paid, 'level' => Level::Low, 'was' => Status::New, 'history' => [Status::New, Status::Paid], 'member' => Status::Sent],
            ['status' => Status::Sent, 'level' => null, 'was' => Status::Paid, 'history' => [], 'member' => Status::New],
        ], $this->db->fetchAll($all->select([
            'status' => $o->status, 'level' => $o->level, 'was' => $o->was, 'history' => $o->history, 'member' => $data->status,
        ])));

        self::assertSame(Status::New, $this->db->fetchValue((new Rows())->from($o)->where($o->id->equals(2))->select(['x' => $this->history()->at(1)])));

        $q = (new Rows())->from($o);
        self::assertSame(['last' => Status::Sent, 'low' => Level::Low, 'all' => [Status::New, Status::Paid, Status::Sent]], $this->db->fetchAll($q->select([
            'last' => $q->max($o->was->coalesce(Status::Sent)), 'low' => $q->min($o->level), 'all' => $q->arrayAgg($o->status, [$o->id]),
        ]))[0]);
    }

    #[TestDox('In conditions, in a list, as a parameter, in a string')]
    public function testConditions(): void
    {
        $o = $this->orders;
        $rows = (new Rows())->from($o)->orderBy($o->id);
        $ids = fn (Statement $q, array $bind = []): array => array_column($this->db->fetchAll($q, $bind), 'id');

        self::assertSame([2], $ids($rows->where($o->status->equals(Status::Paid))->select(['id' => $o->id])));
        self::assertSame([1, 3], $ids((new Rows())->from($o)->orderBy($o->id)->where($o->status->in(Status::New, Status::Sent))->select(['id' => $o->id])));
        self::assertSame([1], $ids((new Rows())->from($o)->where($o->level->equals(Level::High))->select(['id' => $o->id])));
        self::assertSame([3], $ids((new Rows())->from($o)->where($o->was->equals(Sql::param('was')))->select(['id' => $o->id]), ['was' => Status::Paid]));
        self::assertSame([2], $ids(Sql::statement("SELECT o.id FROM {$o} o WHERE o.status = :status AND o.level = :level"), ['status' => Status::Paid, 'level' => Level::Low]));
        self::assertSame([['status' => Status::Sent]], $this->db->fetchAll(Sql::statement("SELECT o.status FROM {$o} o WHERE o.id = 3")));
        $of = [Status::Paid, Status::Sent];
        self::assertSame([2, 3], $ids(Sql::statement("SELECT o.id FROM {$o} o WHERE o.status IN (:of) ORDER BY o.id"), ['of' => $of]));
        self::assertSame([2, 3], $ids(Sql::statement("SELECT o.id FROM {$o} o WHERE o.status IN (:of) ORDER BY o.id", ['of' => $of])));
    }

    #[TestDox('A change of rows, and what it returns')]
    public function testChange(): void
    {
        $o = $this->orders;
        self::assertSame([['status' => Status::Sent]], $this->db->fetchAll(
            (new Rows())->from($o)->where($o->status->equals(Status::Paid))->update($o, ['status' => Status::Sent, 'level' => Level::High])->select(['status' => $o->status]),
        ));
        self::assertSame(Level::High, $this->db->fetchValue((new Rows())->from($o)->where($o->id->equals(2))->select(['level' => $o->level])));
    }

    #[TestDox('Through a subquery, a union, UNNEST, a window; with a text of its own it is a text')]
    public function testThrough(): void
    {
        $o = $this->orders;
        $value = fn (Rows $rows, AbstractType $of): mixed => $this->db->fetchValue($rows->select(['x' => $of]));

        $sub = (new Rows(limit: 1))->from($o)->orderBy($o->id);
        self::assertSame(Status::New, $value((new Rows())->from($sub), $o->status));

        $same = new Union(false, (new Rows())->from($o)->where($o->id->equals(2))->select(['s' => $o->status]), (new Rows())->select(['s' => AbstractType::ofValue(Status::Paid)]));
        self::assertSame([Status::Paid, Status::Paid], array_column($this->db->fetchAll((new Rows())->from($same)->select(['s' => $same->getString('s')])), 's'));
        $text = new Union(false, (new Rows())->from($o)->where($o->id->equals(2))->select(['s' => $o->status]), (new Rows())->select(['s' => Sql::value('none')]));
        self::assertSame(['paid', 'none'], array_column($this->db->fetchAll((new Rows())->from($text)->select(['s' => $text->getString('s')])), 's'));

        $was = Unnest::of($this->history());
        self::assertSame(Status::New, $value((new Rows(limit: 1))->from($o)->from($was)->orderBy($was->ordinality()), $was->value()));

        $q = (new Rows(limit: 1))->from($o)->orderBy($o->id);
        self::assertSame(Status::Paid, $value($q, $q->window()->orderBy($o->id)->lead($o->status)));
        self::assertSame('none', $value((new Rows())->from($o)->where($o->id->equals(1)), $o->was->coalesce('none')));
        self::assertSame(Status::Sent, $value((new Rows())->from($o)->where($o->id->equals(1)), $o->was->coalesce(Status::Sent)));
    }

    #[TestDox('A case of another enum, a value of no case: refused before the database is asked')]
    public function testRefused(): void
    {
        $o = $this->orders;

        foreach ([
            'What it is compared with is of Tests\Integration\Status, not of Tests\Integration\Level.' => static fn (): AbstractType => $o->status->equals(Level::Low),
            '"was" is of Tests\Integration\Status, and it has no case "lost".' => fn (): int => $this->db->execute((new Rows())->insert($o, ['id' => 9, 'was' => 'lost'])),
            'An enum of the database is of texts, and Tests\Integration\Level is not: keep it as a number, Column::integer()->cases(Tests\Integration\Level::class).' => static fn (): Column => Column::enum(Level::class),
            'The cases of Tests\Integration\Status are texts: the column is of them too.' => static fn (): Column => Column::integer()->cases(Status::class),
        ] as $message => $refused) {
            try {
                $refused();
                self::fail($message);
            } catch (InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }

        // written past the description, it is not read as something else
        $plain = new Table('c_orders', columns: ['id' => Column::integer(), 'was' => Column::text()]);
        $this->db->execute((new Rows())->from($plain)->where($plain->id->equals(1))->update($plain, ['was' => 'lost']));
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('"was" is "lost", and Tests\Integration\Status has no such case.');
        $this->db->fetchAll((new Rows())->from($o)->select(['was' => $o->was]));
    }
}
