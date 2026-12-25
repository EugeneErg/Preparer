<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Schema;

use EugeneErg\Preparer\Expression\Function\NextValue;
use EugeneErg\Preparer\Syntax\Embeddable;
use EugeneErg\Preparer\Type\NumericType;
use InvalidArgumentException;

/**
 * Numbers one after another, given out by the database: for documents, for keys of several tables (docs/sequences.md).
 *
 *     $numbers = new Sequence('doc_numbers', start: 100, step: 5);
 *     $db->execute(new CreateSequence($numbers));
 *     $rows->insert($invoices, ['number' => $numbers->next()]);
 *     "INSERT INTO invoices (number) VALUES (NEXT VALUE FOR {$numbers})"
 *
 * $start and $step are for CreateSequence; one that is there already needs only its name.
 */
final readonly class Sequence
{
    use Embeddable;

    public int $start;

    /** @param int|null $start the first number: 1, or -1 when they go down */
    public function __construct(
        public string $name,
        ?int $start = null,
        public int $step = 1,
        public ?string $schema = null,
    ) {
        if ($step === 0) {
            throw new InvalidArgumentException(sprintf('The step of the sequence "%s" is 0: its numbers would be the same.', $name));
        }

        $this->start = $start ?? ($step > 0 ? 1 : -1);
    }

    /** The next number, another one each time: once given it is never given again, not after ROLLBACK either. */
    public function next(): NumericType
    {
        return new NumericType(new NextValue($this));
    }
}
