<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Ddl;

use EugeneErg\Preparer\Enum\Language;

/**
 * CREATE COLLATION: rules of your own to compare strings by, those of a language with something changed. They are used by their
 * name, $u->name->collate('natural'). PostgreSQL only: in MySQL they are files of the server.
 */
final readonly class CreateCollation implements DdlStatement
{
    public function __construct(
        public string $name,
        public Language $language,
        /** Numbers in a text by their value: a2 before a10. */
        public bool $numeric = false,
        /** Anna and anna are equal. PostgreSQL before 18 has no LIKE by such rules. */
        public bool $ignoreCase = false,
        /** e and é are equal; Ä and A only where the language takes them for one letter. */
        public bool $ignoreAccents = false,
        /** A before a; otherwise as the language has it, a first in most. */
        public bool $upperFirst = false,
        public bool $ifNotExists = false,
    ) {
    }
}
