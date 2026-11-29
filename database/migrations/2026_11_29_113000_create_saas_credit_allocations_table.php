<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create(
            'saas_credit_allocations',
            function (Blueprint $table): void {

                $table->uuid('id')->primary();

                $table->foreignUuid('tenant_id')
                    ->constrained('tenants')
                    ->restrictOnDelete();

                $table->foreignUuid('credit_grant_id')
                    ->constrained('saas_credit_grants')
                    ->restrictOnDelete();

                $table->foreignUuid('billing_charge_id')
                    ->constrained('billing_charges')
                    ->restrictOnDelete();

                $table->unsignedBigInteger('amount_cents');

                $table->string('state', 16);

                $table->timestamp('reserved_at');

                $table->timestamp('consumed_at')
                    ->nullable();

                $table->timestamp('released_at')
                    ->nullable();

                $table->unique(
                    [
                        'credit_grant_id',
                        'billing_charge_id',
                    ],
                    'sca_grant_charge_uq'
                );

                $table->index(
                    ['tenant_id', 'state'],
                    'sca_tenant_state_idx'
                );
            }
        );
    }

    public function down(): void
    {
        if (
            DB::table('saas_credit_allocations')->exists()
        ) {
            throw new \RuntimeException(
                'Existem movimentos de crédito a preservar.'
            );
        }

        Schema::dropIfExists(
            'saas_credit_allocations'
        );
    }
};