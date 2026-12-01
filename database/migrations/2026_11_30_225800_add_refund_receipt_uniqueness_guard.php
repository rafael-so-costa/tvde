<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private const KIND = 'external_refund_execution_declared';
    private const INDEX = 'bp_refund_receipt_uq';
    private const COLUMN = 'refund_reference_key';

    private function driver(): string
    {
        $driver = DB::connection()->getDriverName();

        if (!in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException(
                'Unsupported refund database driver.'
            );
        }

        return $driver;
    }

    private function jsonText(string $path, string $driver): string
    {
        $sql = "JSON_EXTRACT(metadata, '{$path}')";

        return $driver === 'sqlite'
            ? $sql
            : "JSON_UNQUOTE({$sql})";
    }

    private function algorithm(): string
    {
        return DB::connection()->getDriverName() === 'mariadb' ||
            stripos(
                (string) DB::connection()
                    ->getPdo()
                    ->getAttribute(\PDO::ATTR_SERVER_VERSION),
                'MariaDB'
            ) !== false
            ? ', ALGORITHM=COPY'
            : '';
    }

    public function up(): void
    {
        $driver = $this->driver();

        $type = $this->jsonText(
            '$.late_payment_review.resolution.type',
            $driver
        );

        $reference = $this->jsonText(
            '$.late_payment_review.resolution.external_reference',
            $driver
        );

        $key = "UPPER(TRIM({$reference}))";

        $expression = "CASE WHEN {$type} = '".self::KIND."' THEN {$key} ELSE NULL END";

        // Validate existing execution declarations.
        // Never rewrite or silently repair historical data.

        DB::table('billing_payments')
            ->useWritePdo()
            ->whereRaw("{$type} = ?", [self::KIND])
            ->select('id', 'metadata')
            ->chunkById(500, function ($rows): void {

                foreach ($rows as $row) {

                    $meta = json_decode(
                        $row->metadata,
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );

                    $reference = data_get(
                        $meta,
                        'late_payment_review.resolution.external_reference'
                    );

                    if (
                        !is_string($reference) ||
                        !preg_match(
                            '/\A[A-Za-z0-9][A-Za-z0-9._\/-]{4,119}\z/',
                            trim($reference, ' ')
                        )
                    ) {
                        throw new RuntimeException(
                            'Invalid recorded refund reference; manual review required.'
                        );
                    }
                }
            });

        // Reject collisions involving a documented execution.
        // Historical-only duplicate declarations are preserved.

        if (
            DB::table('billing_payments')
                ->useWritePdo()
                ->selectRaw("{$key} AS receipt_key")
                ->whereRaw("{$key} IS NOT NULL")
                ->groupByRaw($key)
                ->havingRaw(
                    "COUNT(*) > 1 AND SUM(CASE WHEN {$type} = ? THEN 1 ELSE 0 END) > 0",
                    [self::KIND]
                )
                ->first() !== null
        ) {
            throw new RuntimeException(
                'Conflicting recorded refund references; manual review required.'
            );
        }

        if ($driver === 'sqlite') {

            DB::statement(
                'CREATE UNIQUE INDEX '.self::INDEX.
                ' ON billing_payments ('.$expression.')'
            );

            return;
        }

        // MariaDB requires a VIRTUAL indexed column.
        // Existing NULL keys do not participate in uniqueness.

        DB::statement(
            'ALTER TABLE `billing_payments`'.
            ' ADD COLUMN `'.self::COLUMN.'` VARCHAR(120)'.
            ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'.
            ' GENERATED ALWAYS AS ('.$expression.') VIRTUAL,'.
            ' ADD UNIQUE INDEX `'.self::INDEX.'` (`'.self::COLUMN.'`)'.
            $this->algorithm()
        );
    }

    public function down(): void
    {
        if ($this->driver() === 'sqlite') {

            DB::statement('DROP INDEX '.self::INDEX);

            return;
        }

        DB::statement(
            'ALTER TABLE `billing_payments`'.
            ' DROP INDEX `'.self::INDEX.'`,'.
            ' DROP COLUMN `'.self::COLUMN.'`'.
            $this->algorithm()
        );
    }
};
