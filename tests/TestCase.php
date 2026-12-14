<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Testes so-SQLite, saltados em MySQL/MariaDB: precisam de DDL (apagar ou
     * renomear a tabela de auditoria), que no MariaDB faz commit implicito e
     * suja a base dos testes seguintes. A injecao de falhas de escrita e feita
     * em PHP (Tests\Support\FalhaInjetada), por isso corre nos dois motores.
     * Ver B22.
     */
    private const SO_SQLITE = [
        'fin6b4b_ausencia_de_auditoria',
        'fin56b_ausencia_de_tabela',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->app['db']->connection()->getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::SO_SQLITE as $marcador) {
            if (str_contains($this->name(), $marcador)) {
                $this->markTestSkipped('So corre em SQLite (trigger/DDL nao portavel). Ver B22.');
            }
        }
    }
}
