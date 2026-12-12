<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Testes que simulam falhas de auditoria com CREATE TRIGGER ... RAISE(ABORT)
     * ou com DDL (sintaxe so SQLite) e afirmam driver sqlite. Em MySQL/MariaDB
     * ficam saltados. Ver B05 e B22 (reescrever a injecao de falha em PHP).
     */
    private const SO_SQLITE = [
        'fin6b2_falha_de_auditoria',
        'fin6b3_reverte_criacao',
        'fin6b4_reverte_todo',
        'fin6b4b_falha_de_segunda_auditoria',
        'fin6b4b_ausencia_de_auditoria',
        'fin6c_falha_de_auditoria',
        'fin6de_falha_de_auditoria',
        'fin55_rollback_integral',
        'fin55c_reverte_fecho',
        'fin55d_rollback_integral',
        'fin55d_bloqueia_reversao',
        'fin56b_falha_de_auditoria',
        'fin56b_ausencia_de_tabela',
        'fin56c2c_resumo_provis',
        'fin61_rollback_da_auditoria',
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
