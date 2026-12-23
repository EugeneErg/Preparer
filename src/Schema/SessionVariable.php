<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\SessionValue;
use EugeneErg\Preparer\Query\SetVariable;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\AbstractType;
use InvalidArgumentException;

/**
 * A variable of the connection (docs/routines.md): given a value once, read by every query of the connection, and by the
 * functions and triggers they call.
 *
 *     $user = new SessionVariable('app.user_id', Column::integer());
 *     $db->execute($user->set(5));
 *     $orders->user_id->equals($user())                    // WHERE user_id = the variable
 *     "SELECT * FROM {$orders} o WHERE o.user_id = {$user}"
 *
 * NULL until it is set. An empty text is NULL, too: PostgreSQL does not tell them apart.
 *
 * @template-covariant T of AbstractType = AbstractType
 */
final readonly class SessionVariable
{
    use Embeddable;

    /**
     * @param string $name of two parts, app.user_id: PostgreSQL keeps names of one part for itself
     * @param Column<T> $type
     */
    public function __construct(public string $name, public Column $type)
    {
        if (preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)+$/', $name) !== 1 || strlen($name) > 63) {
            throw new InvalidArgumentException(sprintf('A variable of the connection is named in two parts, in small letters: app.user_id, not "%s".', $name));
        }

        $of = $type->type;

        if (!in_array($of->sqlType(), [SqlType::Integer, SqlType::Numeric, SqlType::Float, SqlType::String, SqlType::Boolean, SqlType::DateTime], true)
            || $of->timeZone || $of->caseInsensitive || $of->raw !== null || !in_array($of->kind, [TypeKind::Integer, TypeKind::Decimal, TypeKind::Float, TypeKind::String, TypeKind::Boolean, TypeKind::Date, TypeKind::DateTime], true)
        ) {
            throw new InvalidArgumentException(sprintf('"%s": a variable of the connection holds a number, a text, a boolean, a date or a date and time without a zone.', $name));
        }
    }

    /**
     * Its value.
     *
     * @return T
     */
    public function __invoke(): AbstractType
    {
        /** @var T */
        return AbstractType::of(new SessionValue($this));
    }

    /** SET {$user} = 5: until it is set again or the connection is closed. null: as if it was never set. */
    public function set(mixed $value): SetVariable
    {
        return new SetVariable($this, $value);
    }
}
