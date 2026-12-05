<?php

namespace Exceedone\Exment\Database\View;

use Exceedone\Exment\Enums\SystemTableName;

/**
 * Exment's views (view_workflow_*), made again where a view may be stale or unreadable
 * (ISS03001): after a restore, after exment:update.
 *
 * On MySQL / MariaDB a view is made with SQL SECURITY INVOKER (MySqlConnection::createView()):
 * it is read with the rights of the user who reads it, so it does not break when the database
 * user who made it (its DEFINER) is removed, e.g. after a move to another server or another
 * database user. A view made before (SQL SECURITY DEFINER, the default of MySQL) breaks then:
 * "The user specified as a definer does not exist", and a mysqldump that locks it stops.
 */
class SystemViews
{
    /** The views of Exment. */
    public const NAMES = [
        SystemTableName::VIEW_WORKFLOW_VALUE_UNION,
        SystemTableName::VIEW_WORKFLOW_START,
    ];

    /**
     * Make the views of Exment again (CREATE OR REPLACE), as the current database user.
     */
    public static function rebuild(): void
    {
        \ExmentDB::createView(SystemTableName::VIEW_WORKFLOW_VALUE_UNION, WorkflowValueView::createWorkflowValueUnionView());
        \ExmentDB::createView(SystemTableName::VIEW_WORKFLOW_START, WorkflowStartView::createWorkflowStartView());
    }

    /**
     * The views of the database that cannot be read now (MySQL / MariaDB; [] on the others):
     * their DEFINER is not in the database, or a table they read is gone.
     *
     * @return array<int, array{view: string, definer: string, exment: bool}>
     */
    public static function unreadable(): array
    {
        $connection = \DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return [];
        }
        try {
            $rows = $connection->select(
                'select TABLE_NAME as view_name, DEFINER as definer from information_schema.VIEWS where TABLE_SCHEMA = ? order by TABLE_NAME',
                [$connection->getDatabaseName()]
            );
        } catch (\Throwable $e) {
            return [];
        }
        $grammar = $connection->getQueryGrammar();
        $bad = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $view = strval($row['view_name'] ?? '');
            if ($view === '') {
                continue;
            }
            try {
                $connection->select('select 1 from ' . $grammar->wrapTable($view) . ' limit 0');
            } catch (\Throwable $e) {
                $bad[] = [
                    'view' => $view,
                    'definer' => strval($row['definer'] ?? ''),
                    'exment' => in_array($view, static::NAMES, true),
                ];
            }
        }
        return $bad;
    }
}
