<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Access;

/**
 * A right on tables and views. The same word means the same in both databases, with one exception
 * refused in MySQL (E15): TRUNCATE, which MySQL gives only with DROP — the right to drop the table.
 */
enum Privilege: string
{
    case Select = 'SELECT';
    case Insert = 'INSERT';
    case Update = 'UPDATE';
    case Delete = 'DELETE';
    case Truncate = 'TRUNCATE';
    case References = 'REFERENCES';
    case Trigger = 'TRIGGER';

    /**
     * Every right on rows, the same in both databases. Not SQL's ALL: that means other sets of rights
     * in PostgreSQL and MySQL (MySQL's includes ALTER and DROP).
     *
     * @return non-empty-list<self>
     */
    public static function all(): array
    {
        return [self::Select, self::Insert, self::Update, self::Delete, self::References, self::Trigger];
    }

    /** Can be given on single columns. */
    public function onColumns(): bool
    {
        return in_array($this, [self::Select, self::Insert, self::Update, self::References], true);
    }
}
