<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler;

use EugeneErg\Preparer\Enum\SqlType;
use EugeneErg\Preparer\Expression\Param;
use LogicException;

/**
 * SQL with placeholders and the values to bind, in order. User values are never inlined.
 * A named parameter (Param) waits for bind(): the SQL can be compiled once and run with new values.
 */
final readonly class CompiledQuery
{
    /**
     * @param list<int|float|string|bool|null|Param> $params
     * @param array<string, SqlType> $columns what the statement returns (select list or RETURNING): alias => type
     * @param list<string> $statements when the dialect needs several statements for it (DDL): all of them, in order;
     *        $sql is then them joined by ";\n", for reading
     */
    public function __construct(
        public string $sql,
        public array $params = [],
        public array $columns = [],
        public array $statements = [],
    ) {
    }

    /** @return list<string> the statements to run, in order: usually just $sql */
    public function statements(): array
    {
        return $this->statements === [] ? [$this->sql] : $this->statements;
    }

    /** @param array<string, int|float|string|bool|null> $values name => value */
    public function bind(array $values): self
    {
        $missing = [];
        $params = [];

        foreach ($this->params as $param) {
            if (!$param instanceof Param) {
                $params[] = $param;
            } elseif (array_key_exists($param->name, $values)) {
                $params[] = $values[$param->name];
            } else {
                $params[] = $param;
                $missing[$param->name] = $param->name;
            }
        }

        if ($missing !== []) {
            throw new LogicException('No value for: ' . implode(', ', $missing) . '.');
        }

        return new self($this->sql, $params, $this->columns, $this->statements);
    }

    /** @return list<string> names still waiting for bind() */
    public function unbound(): array
    {
        $names = [];

        foreach ($this->params as $param) {
            if ($param instanceof Param) {
                $names[$param->name] = $param->name;
            }
        }

        return array_values($names);
    }
}
