<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (!in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Unsupported billing database driver.');
        }

        // Reject inconsistencies without altering historical records.

        if (DB::table('billing_payments')->where('status', 'pending')
            ->select('billing_charge_id')->groupBy('billing_charge_id')
            ->havingRaw('COUNT(*) > 1')->first() !== null) {

            throw new RuntimeException(
                'Duplicate pending billing payments; manual review required.'
            );
        }

        if (DB::table('saas_coupon_redemptions')->where('status', 'redeemed')
            ->where('subtotal_amount', '>', 0)
            ->whereColumn('subtotal_amount', 'discount_amount')
            ->select('saas_coupon_id')->groupBy('saas_coupon_id')
            ->havingRaw('COUNT(*) > 1')->first() !== null) {

            throw new RuntimeException(
                'Duplicate full coupon redemptions; manual review required.'
            );
        }

        if ($driver === 'sqlite') {
            DB::statement(
                "CREATE UNIQUE INDEX IF NOT EXISTS bp_one_pending_uq
                 ON billing_payments (billing_charge_id)
                 WHERE status = 'pending'"
            );

            DB::statement(
                "CREATE UNIQUE INDEX IF NOT EXISTS scr_one_full_uq
                 ON saas_coupon_redemptions (saas_coupon_id)
                 WHERE status = 'redeemed'
                 AND subtotal_amount > 0
                 AND subtotal_amount = discount_amount"
            );

            return;
        }

        // MySQL/MariaDB unique indexes allow multiple NULL values.
        $mariaDb = $this->isMariaDb();
        $chargeKey = $mariaDb ? 'RTRIM(billing_charge_id)' : 'billing_charge_id';
        $couponKey = $mariaDb ? 'RTRIM(saas_coupon_id)' : 'saas_coupon_id';

        $this->installKey(
            'billing_payments',
            'pending_charge_key',
            'bp_one_pending_uq',
            "CASE WHEN status = 'pending'
                  THEN {$chargeKey} ELSE NULL END"
        );

        $this->installKey(
            'saas_coupon_redemptions',
            'full_coupon_key',
            'scr_one_full_uq',
            "CASE WHEN status = 'redeemed'
                  AND subtotal_amount > 0
                  AND subtotal_amount = discount_amount
                  THEN {$couponKey} ELSE NULL END"
        );
    }

    private function isMariaDb(): bool
    {
        $connection = DB::connection();

        return $connection->getDriverName() === 'mariadb' ||
            stripos((string) $connection->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), 'MariaDB') !== false;
    }

    private function installKey(
        string $table,
        string $column,
        string $index,
        string $expression
    ): void {
        $hasColumn = Schema::hasColumn($table, $column);
        $hasIndex = Schema::hasIndex($table, $index, 'unique');

        if ($hasColumn && $hasIndex) {
            return;
        }

        if ($hasColumn || Schema::hasIndex($table, $index)) {
            throw new RuntimeException(
                'Incomplete or conflicting billing constraint: ' . $index
            );
        }

        $algorithm = $this->isMariaDb() ? ', ALGORITHM=COPY' : '';

        DB::statement(
            "ALTER TABLE `{$table}`
             ADD COLUMN `{$column}` VARCHAR(36)
             GENERATED ALWAYS AS ({$expression}) VIRTUAL,
             ADD UNIQUE INDEX `{$index}` (`{$column}`){$algorithm}"
        );
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS scr_one_full_uq');
            DB::statement('DROP INDEX IF EXISTS bp_one_pending_uq');

            return;
        }

        if (!in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Unsupported billing database driver.');
        }

        $algorithm = $this->isMariaDb() ? ', ALGORITHM=COPY' : '';

        foreach ([
            [
                'saas_coupon_redemptions',
                'full_coupon_key',
                'scr_one_full_uq',
            ],
            [
                'billing_payments',
                'pending_charge_key',
                'bp_one_pending_uq',
            ],
        ] as [$table, $column, $index]) {

            if (
                Schema::hasColumn($table, $column) &&
                Schema::hasIndex($table, $index, 'unique')
            ) {
                DB::statement(
                    "ALTER TABLE `{$table}`
                     DROP INDEX `{$index}`,
                     DROP COLUMN `{$column}`{$algorithm}"
                );

            } elseif (
                Schema::hasColumn($table, $column) ||
                Schema::hasIndex($table, $index)
            ) {
                throw new RuntimeException(
                    'Incomplete billing constraint: ' . $index
                );
            }
        }
    }
};
