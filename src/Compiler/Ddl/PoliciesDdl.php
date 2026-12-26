<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Compiler\Access\PostgresAccess;
use EugeneErg\Preparer\Ddl\CreatePolicy;
use EugeneErg\Preparer\Ddl\DropPolicy;
use EugeneErg\Preparer\Enum\RowSecurity;
use EugeneErg\Preparer\Source\Rows;
use EugeneErg\Preparer\Source\Table;

/**
 * Rights on rows (docs/policies.md): PostgreSQL alone has them.
 *
 * @internal
 */
final readonly class PoliciesDdl
{
    public function __construct(private DdlText $text)
    {
    }

    /** @return non-empty-list<string> */
    public function create(CreatePolicy $policy): array
    {
        $this->text->need(DdlFeature::RowSecurity);
        $sql = 'CREATE POLICY ' . $this->text->quote($policy->name) . ' ON ' . $this->text->name($policy->table)
            . ($policy->restrictive ? ' AS RESTRICTIVE' : '')
            . ($policy->for === null ? '' : ' FOR ' . $policy->for->value)
            . ($policy->to === null ? '' : ' TO ' . (new PostgresAccess($this->text->spelling))->grantees($policy->to->toArray()));

        foreach ([' USING (' => $policy->using, ' WITH CHECK (' => $policy->check] as $word => $rule) {
            if ($rule !== null) {
                $rows = (new Rows())->from($policy->table);
                $sql .= $word . $this->text->expression($rule($policy->table, $rows)->expression, $policy->table, $rows) . ')';
            }
        }

        return [
            ...($policy->orReplace ? $this->drop(new DropPolicy($policy->name, $policy->table, ifExists: true)) : []),
            $sql,
            // without it the database keeps the policy and does not ask it
            ...$this->alter($policy->table, RowSecurity::On),
        ];
    }

    /** @return non-empty-list<string> */
    public function drop(DropPolicy $policy): array
    {
        $this->text->need(DdlFeature::RowSecurity);

        return ['DROP POLICY ' . ($policy->ifExists ? 'IF EXISTS ' : '') . $this->text->quote($policy->name) . ' ON ' . $this->text->name($policy->table)];
    }

    /** @return non-empty-list<string> */
    public function alter(Table $table, RowSecurity $security): array
    {
        $this->text->need(DdlFeature::RowSecurity);
        $words = $security === RowSecurity::Forced ? [RowSecurity::On, $security] : [$security];

        return ['ALTER TABLE ' . $this->text->name($table) . ' ' . implode(', ', array_map(static fn (RowSecurity $w): string => $w->value . ' ROW LEVEL SECURITY', $words))];
    }
}
