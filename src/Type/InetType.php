<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Type;

use DateTimeInterface;
use EugeneErg\Preparer\Enum\Func;
use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Expression;
use EugeneErg\Preparer\Expression\Function\Call;
use EugeneErg\Preparer\Expression\Function\Equals;
use EugeneErg\Preparer\Expression\Function\NotEquals;
use EugeneErg\Preparer\Expression\Literal;
use EugeneErg\Preparer\Inet;

/**
 * A network address (docs/inet.md): PostgreSQL's inet and cidr, VARBINARY(17) of ours in MySQL.
 *
 *     $t->ip->within('10.0.0.0/8');       // ip << '10.0.0.0/8'
 *     $t->net->contains($t->ip);          // net >> ip
 */
final readonly class InetType extends AbstractType
{
    /** A PHP value as an address: Inet::of() of a string, checked now. */
    public static function value(Inet|string $value): self
    {
        return new self(new Call(Func::Cast, SqlType::Inet, SqlType::Inet->value, new Literal((string) ($value instanceof Inet ? $value : Inet::of($value)), SqlType::String)));
    }

    /** Whether it is inside $network and not all of it: ip << network. */
    public function within(self|Inet|string $network): BooleanType
    {
        return $this->test(Func::InetWithin, $this, self::other($network));
    }

    /** Whether it is inside $network or is it: ip <<= network. */
    public function withinOrEquals(self|Inet|string $network): BooleanType
    {
        return $this->test(Func::InetWithinOrEquals, $this, self::other($network));
    }

    /** Whether $address is inside it and not all of it: network >> address. */
    public function contains(self|Inet|string $address): BooleanType
    {
        return $this->test(Func::InetWithin, self::other($address), $this);
    }

    /** Whether $address is inside it or is it: network >>= address. */
    public function containsOrEquals(self|Inet|string $address): BooleanType
    {
        return $this->test(Func::InetWithinOrEquals, self::other($address), $this);
    }

    /** Whether one is inside the other: a && b. */
    public function overlaps(self|Inet|string $other): BooleanType
    {
        return $this->test(Func::InetOverlaps, $this, self::other($other));
    }

    /** The address without the mask, as text: host(ip). */
    public function host(): StringType
    {
        return new StringType(new Call(Func::InetHost, SqlType::String, null, $this->expression));
    }

    /** The length of the mask: masklen(ip). */
    public function masklen(): NumericType
    {
        return new NumericType(new Call(Func::InetMasklen, SqlType::Integer, null, $this->expression));
    }

    /** 4 or 6: family(ip). */
    public function family(): NumericType
    {
        return new NumericType(new Call(Func::InetFamily, SqlType::Integer, null, $this->expression));
    }

    /** The network: the address's bits past the mask zero — network('192.168.1.5/24') is 192.168.1.0/24. */
    public function network(): self
    {
        return $this->made(Func::InetNetwork);
    }

    /** The last address of the network, the mask kept: broadcast('192.168.1.5/24') is 192.168.1.255/24. */
    public function broadcast(): self
    {
        return $this->made(Func::InetBroadcast);
    }

    /** The mask as an address: netmask('192.168.1.5/24') is 255.255.255.0. */
    public function netmask(): self
    {
        return $this->made(Func::InetNetmask);
    }

    /** The bits past the mask as an address: hostmask('192.168.1.5/24') is 0.0.0.255. */
    public function hostmask(): self
    {
        return $this->made(Func::InetHostmask);
    }

    /** The same address under another mask: set_masklen; a mask longer than the address fails. */
    public function withMasklen(NumericType|int $bits): self
    {
        return $this->made(Func::InetSetMasklen, $bits instanceof NumericType ? $bits->expression : new Literal($bits));
    }

    /** The address $n further, the mask kept: ip + n (ip - n when negative); past the family's end fails. */
    public function plus(NumericType|int $n): self
    {
        return $this->made(Func::InetPlus, $n instanceof NumericType ? $n->expression : new Literal($n));
    }

    /** The address $n before: ip - n. */
    public function minus(NumericType|int $n): self
    {
        // a number written is negated here: 3 * -1 of two parameters has no type in PostgreSQL
        if ($n instanceof NumericType && $n->expression instanceof Literal && is_int($n->expression->value)) {
            $n = $n->expression->value;
        }

        return $this->plus($n instanceof NumericType ? $n->times(-1) : -$n);
    }

    /** How many addresses from $other to it: ip - other, a bigint; of other families it fails. */
    public function distance(self|Inet|string $other): NumericType
    {
        return new NumericType(new Call(Func::InetDistance, SqlType::Integer, null, $this->expression, self::other($other)->expression));
    }

    private function made(Func $fn, Expression ...$more): self
    {
        return new self(new Call($fn, SqlType::Inet, null, $this->expression, ...$more));
    }

    /** The same address and mask: 10.0.0.1 is 10.0.0.1/32, not 10.0.0.1/24. */
    public function equals(AbstractType|Inet|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new Equals($this->expression, $this->operand($value)));
    }

    public function notEquals(AbstractType|Inet|int|float|string|bool|DateTimeInterface|\BackedEnum $value): BooleanType
    {
        return new BooleanType(new NotEquals($this->expression, $this->operand($value)));
    }

    /** A string or an Inet is an address, checked now. */
    protected function operand(AbstractType|Inet|int|float|string|bool|DateTimeInterface|\BackedEnum $value): Expression
    {
        return match (true) {
            $value instanceof Inet, is_string($value) => self::value($value)->expression,
            $value instanceof AbstractType => $value->expression,
            default => throw new \InvalidArgumentException('An address is compared with an address: ' . get_debug_type($value) . '.'),
        };
    }

    private function test(Func $fn, self $a, self $b): BooleanType
    {
        return new BooleanType(new Call($fn, SqlType::Boolean, null, $a->expression, $b->expression));
    }

    private static function other(self|Inet|string $value): self
    {
        return $value instanceof self ? $value : self::value($value);
    }
}
