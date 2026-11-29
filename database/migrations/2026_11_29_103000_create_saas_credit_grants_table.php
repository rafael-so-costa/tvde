<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create(
            'saas_credit_grants',
            function (Blueprint $table): void {
                $table->uuid('id')->primary();

                $table->foreignUuid('tenant_id')
                    ->constrained('tenants')
                    ->restrictOnDelete();

                $table->foreignUuid('billing_payment_id')
                    ->unique()
                    ->constrained('billing_payments')
                    ->restrictOnDelete();

                $table->foreignUuid('billing_charge_id')
                    ->unique()
                    ->constrained('billing_charges')
                    ->restrictOnDelete();

                $table->char(
                    'provider_request_key',
                    64
                )->unique();

                $table->unsignedBigInteger('amount_cents');

                $table->char('currency', 3);

                $table->foreignUuid('granted_by_user_id')
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->text('notes');

                $table->json('evidence');

                $table->timestamp('created_at');

                $table->index(
                    ['tenant_id', 'currency', 'created_at'],
                    'scg_tenant_currency_created_idx'
                );
            }
        );
    }

    public function down(): void
    {
        if (DB::table('saas_credit_grants')->exists()) {
            throw new \RuntimeException(
                'Não é permitido remover créditos comerciais registados.'
            );
        }

        Schema::dropIfExists('saas_credit_grants');
    }
};