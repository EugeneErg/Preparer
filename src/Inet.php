<?php

declare(strict_types=1);

namespace EugeneErg\Preparer;

use InvalidArgumentException;

/**
 * A network address (docs/inet.md): IPv4 or IPv6 and the length of its mask — PostgreSQL's inet and
 * cidr. Inet::of('192.168.1.5/24'); without a mask, all of it: '10.0.0.1' is 10.0.0.1/32. The address is kept
 * as the databases write it: '2001:0DB8::0001' is 2001:db8::1.
 */
final readonly class Inet
{
    private function __construct(public string $address, public int $masklen)
    {
    }

    public static function of(string $text): self
    {
        [$address, $mask] = array_pad(explode('/', trim($text), 2), 2, null);
        $bytes = @inet_pton((string) $address);

        if ($bytes === false || ($mask !== null && preg_match('/^\d{1,3}$/', $mask) !== 1)) {
            throw new InvalidArgumentException(sprintf('Not a network address: "%s".', $text));
        }

        $max = strlen($bytes) * 8;
        $masklen = $mask === null ? $max : (int) $mask;

        if ($masklen > $max) {
            throw new InvalidArgumentException(sprintf('A mask of %d bits for an address of %d: "%s".', $masklen, $max, $text));
        }

        return new self((string) inet_ntop($bytes), $masklen);
    }

    /** 4 or 6. */
    public function family(): int
    {
        return str_contains($this->address, ':') ? 6 : 4;
    }

    /** As PostgreSQL writes an inet: the mask only when it is not all of the address. */
    public function __toString(): string
    {
        return $this->masklen === ($this->family() === 4 ? 32 : 128) ? $this->address : $this->address . '/' . $this->masklen;
    }
}
