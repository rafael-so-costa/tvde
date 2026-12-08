<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Em MySQL/MariaDB com explicit_defaults_for_timestamp desligado, a primeira
     * coluna TIMESTAMP NOT NULL sem valor por omissão fica com
     * ON UPDATE CURRENT_TIMESTAMP, e a data é reescrita a cada UPDATE à linha.
     *
     * Esta migração retira essa regra de todas as colunas TIMESTAMP onde exista.
     * É idempotente: se a regra não existir (por exemplo MySQL 8 ou SQLite),
     * não faz nada. As colunas updated_at são mantidas pelo Eloquent e não
     * dependem desta regra.
     */
    public function up(): void
    {
        $connection = DB::connection();

        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $columns = $connection->select(
            "SELECT TABLE_NAME AS tabela, COLUMN_NAME AS coluna,
                    COLUMN_TYPE AS tipo, IS_NULLABLE AS nulo,
                    COLUMN_DEFAULT AS padrao, COLUMN_COMMENT AS comentario
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ?
               AND DATA_TYPE = 'timestamp'
               AND EXTRA LIKE '%on update%'",
            [$connection->getDatabaseName()]
        );

        foreach ($columns as $column) {
            $type = $column->tipo;
            $nullable = $column->nulo === 'YES';
            $default = $column->padrao;

            if ($default === null) {
                $definition = $nullable
                    ? "{$type} NULL DEFAULT NULL"
                    : "{$type} NOT NULL";
            } elseif (stripos((string) $default, 'current_timestamp') === 0) {
                $precision = preg_match('/\((\d+)\)/', $type, $m)
                    ? '(' . $m[1] . ')'
                    : '';

                $definition = $type
                    . ($nullable ? ' NULL' : ' NOT NULL')
                    . ' DEFAULT CURRENT_TIMESTAMP' . $precision;
            } else {
                $definition = $type
                    . ($nullable ? ' NULL' : ' NOT NULL')
                    . ' DEFAULT ' . $connection->getPdo()->quote((string) $default);
            }

            if ((string) $column->comentario !== '') {
                $definition .= ' COMMENT '
                    . $connection->getPdo()->quote((string) $column->comentario);
            }

            $table = str_replace('`', '``', (string) $column->tabela);
            $name = str_replace('`', '``', (string) $column->coluna);

            $connection->statement(
                "ALTER TABLE `{$table}` MODIFY `{$name}` {$definition}"
            );
        }
    }

    public function down(): void
    {
        // Intencionalmente vazio: repor o ON UPDATE reintroduziria o defeito.
    }
};