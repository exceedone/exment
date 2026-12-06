<?php

namespace Exceedone\Exment\Services\Plugin;

use Exceedone\Exment\Model\Define;

/**
 * Plugin (External Database) trait
 */
trait PluginDatabaseExTrait
{
    /**
     * Set external connection
     *
     */
    public function setConnection()
    {
        config(['database.connections.plugin_connection' => [
            'driver'    => $this->plugin->getCustomOption('custom_driver', 'mysql'),
            'host'      => $this->plugin->getCustomOption('custom_host', '127.0.0.1'),
            'port'  => $this->plugin->getCustomOption('custom_port', '3306'),
            'database'  => $this->plugin->getCustomOption('custom_database', 'test'),
            'username'  => $this->plugin->getCustomOption('custom_user', 'root'),
            'password'  => $this->plugin->getCustomOption('custom_password', 'password'),
            'charset'   => 'utf8',
            'collation' => 'utf8_unicode_ci'
        ]]);
    }

    /**
     * カスタムオプション（外部データベース接続先）
     *
     * @param $form
     * @return void
     */
    public function setCustomOptionForm(&$form)
    {
        $form->exmheader(exmtrans('plugin.database_ex.header'));
        $form->select('custom_driver', exmtrans('plugin.database_ex.driver'))
            ->options(Define::DATABASE_TYPE)
            ->default('mysql');
        $form->text('custom_host', exmtrans('plugin.database_ex.host'))
            ->default('127.0.0.1');
        $form->text('custom_port', exmtrans('plugin.database_ex.port'))
            ->default('3306');
        $form->text('custom_database', exmtrans('plugin.database_ex.database'));
        $form->text('custom_user', exmtrans('plugin.database_ex.user'))
            ->default('root');
        $form->password('custom_password', exmtrans('plugin.database_ex.password'));
        $form->text('custom_table', exmtrans('plugin.database_ex.table'));
    }
}
