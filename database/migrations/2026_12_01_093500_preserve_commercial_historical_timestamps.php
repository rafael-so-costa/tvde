<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const TARGETS = [
        'ad_delivery_events' => 'occurred_at',
        'saas_coupon_redemptions' => 'reserved_until',
        'saas_subscriptions' => 'starts_at',
        'saas_credit_grants' => 'created_at',
        'saas_credit_allocations' => 'reserved_at',
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $driver = $db->getDriverName();

        if ($driver === 'sqlite') {
            return;
        }

        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new \RuntimeException(
                'Unsupported timestamp migration driver.'
            );
        }

        $inspect = static function (
            string $table,
            string $column
        ) use ($db): object {

            $row = $db->selectOne(
                'SELECT COLUMN_TYPE AS column_type,
                        IS_NULLABLE AS nullable,
                        COLUMN_DEFAULT AS column_default,
                        EXTRA AS extra,
                        COLUMN_COMMENT AS column_comment
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = ?
                   AND COLUMN_NAME = ?',
                [$table, $column],
                false
            );

            if (
                !$row ||
                !in_array(
                    strtolower($row->column_type),
                    ['timestamp', 'timestamp(0)'],
                    true
                ) ||
                $row->nullable !== 'NO'
            ) {
                throw new \RuntimeException(
                    "Unexpected timestamp definition: {$table}.{$column}"
                );
            }

            return $row;
        };

        // Validate every target before executing any DDL.

        $plan = [];

        foreach (self::TARGETS as $table => $column) {

            $table = $db->getTablePrefix().$table;

            if (!preg_match(
                '/\A[A-Za-z0-9_]{1,64}\z/',
                $table
            )) {
                throw new \RuntimeException(
                    'Invalid table identifier.'
                );
            }

            $row = $inspect($table, $column);

            // Already safe: preserve the definition.

            if (!preg_match(
                '/\bon\s+update\b/i',
                $row->extra
            )) {
                continue;
            }

            if (
                !preg_match(
                    '/\A(?:default_generated\s+)?on\s+update\s+current_timestamp(?:\(0?\))?\z/i',
                    trim($row->extra)
                ) ||

                !preg_match(
                    '/\Acurrent_timestamp(?:\(0?\))?\z/i',
                    trim((string) $row->column_default)
                ) ||

                $row->column_comment !== ''
            ) {
                throw new \RuntimeException(
                    "Unapproved timestamp attributes: {$table}.{$column}"
                );
            }

            $plan[] = [$table, $column];
        }

        // Remove only the implicit automatic update.

        foreach ($plan as [$table, $column]) {

            if (!$db->statement(
                "ALTER TABLE `{$table}`
                 MODIFY COLUMN `{$column}`
                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP"
            )) {
                throw new \RuntimeException(
                    "Timestamp correction failed: {$table}.{$column}"
                );
            }

            $row = $inspect($table, $column);

            if (
                preg_match(
                    '/\bon\s+update\b/i',
                    $row->extra
                ) ||

                !preg_match(
                    '/\Acurrent_timestamp(?:\(0?\))?\z/i',
                    trim((string) $row->column_default)
                )
            ) {
                throw new \RuntimeException(
                    "Timestamp correction not confirmed: {$table}.{$column}"
                );
            }
        }
    }

    public function down(): void
    {
        // Intentionally keep the safe definitions.
        // A rollback must not reintroduce automatic
        // changes to historical timestamps.
    }
};