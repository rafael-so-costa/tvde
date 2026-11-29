<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financeiro_itens', function (Blueprint $table): void {
            $table->unique(
                ['tenant_id', 'id'],
                'fin_item_tenant_id_unique'
            );
        });

        Schema::create('financeiro_item_eventos', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->uuid('item_id');
            $table->string('acao', 30);

            $table->foreignUuid('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->json('dados_antes')->nullable();
            $table->json('dados_depois');
            $table->timestamp('created_at');

            $table->foreign(
                ['tenant_id', 'item_id'],
                'fin_evento_item_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_itens')
                ->restrictOnDelete();

            $table->index(
                ['tenant_id', 'created_at'],
                'fin_evento_tenant_data_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financeiro_item_eventos');

        Schema::table('financeiro_itens', function (Blueprint $table): void {
            $table->dropUnique('fin_item_tenant_id_unique');
        });
    }
};