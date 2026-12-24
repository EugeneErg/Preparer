<?php

declare(strict_types=1);

namespace EugeneErg\Preparer\Compiler\Ddl;

use EugeneErg\Preparer\Ddl\CreateView;
use EugeneErg\Preparer\Ddl\DropView;
use EugeneErg\Preparer\Ddl\RefreshMaterializedView;
use EugeneErg\Preparer\Exception\PlacementError;
use EugeneErg\Preparer\Exception\PlacementException;
use EugeneErg\Preparer\Expression\RawSql;
use EugeneErg\Preparer\Query\SelectQuery;

/**
 * Views and materialized views.
 *
 * @internal
 */
final class ViewsDdl
{
    public function __construct(private readonly DdlText $text)
    {
    }

    public function create(CreateView $statement): string
    {
        $materialized = $statement->view->isMaterialized();
        $check = $statement->view->getCheckOption();

        if ($materialized) {
            $this->text->need(DdlFeature::MaterializedViews);

            if ($statement->orReplace) {
                $this->text->need(DdlFeature::ReplaceMaterializedView);
            }
        }

        return 'CREATE ' . ($statement->orReplace ? 'OR REPLACE ' : '') . ($materialized ? 'MATERIALIZED ' : '')
            . 'VIEW ' . $this->text->name($statement->view) . ' AS ' . $this->query($statement->view->getQuery())
            . ($check === null ? '' : ' WITH ' . $check->value . ' CHECK OPTION');
    }

    public function drop(DropView $statement): string
    {
        $materialized = $statement->view->isMaterialized();

        if ($materialized) {
            $this->text->need(DdlFeature::MaterializedViews);
        }

        if ($statement->cascade) {
            $this->text->need(DdlFeature::Cascade);
        }

        return 'DROP ' . ($materialized ? 'MATERIALIZED ' : '') . 'VIEW ' . ($statement->ifExists ? 'IF EXISTS ' : '')
            . $this->text->name($statement->view) . ($statement->cascade ? ' CASCADE' : '');
    }

    public function refresh(RefreshMaterializedView $statement): string
    {
        return $this->text->need(DdlFeature::MaterializedViews) . 'REFRESH MATERIALIZED VIEW ' . $this->text->name($statement->view);
    }

    private function query(SelectQuery|RawSql $query): string
    {
        if ($query instanceof SelectQuery) {
            return $this->text->select($query);
        }

        return $query->family === $this->text->spelling->family()
            ? rtrim(trim($query->sql), ';')
            : throw new PlacementException(PlacementError::FeatureNotSupported, sprintf('A view of %s SQL read from the database.', $query->family));
    }
}
