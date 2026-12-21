<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUpTraits(): array
    {
        $defaultConnection = config('database.default');
        $sqliteDatabase    = config('database.connections.sqlite.database');
        $mysqlHost         = (string) config('database.connections.mysql.host');
        $mysqlPort         = (string) config('database.connections.mysql.port');
        $mysqlDatabase     = (string) config('database.connections.mysql.database');
        $mysqlUsername     = (string) config('database.connections.mysql.username');

        $isSafeSqlite = $defaultConnection === 'sqlite' && $sqliteDatabase === ':memory:';
        $isSafeMysql  = $defaultConnection === 'mysql'
            && $mysqlDatabase === 'ortotraceability_test'
            && $mysqlUsername === 'test_runner'
            && ($mysqlPort === '3307' || $mysqlHost === 'mysql_test');

        if (!$isSafeSqlite && !$isSafeMysql) {
            throw new RuntimeException(sprintf(
                'BLOQUEADO POR SEGURANÇA: Testes só podem rodar em sqlite (:memory:) ou na instância dedicada mysql_test (ortotraceability_test / test_runner / porta 3307). ' .
                'Atual: driver=%s host=%s port=%s db=%s user=%s',
                (string) $defaultConnection,
                $mysqlHost,
                $mysqlPort,
                $mysqlDatabase,
                $mysqlUsername,
            ));
        }

        return parent::setUpTraits();
    }
}
