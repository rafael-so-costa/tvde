<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financeiro_item_imputacoes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('item_id');
            $table->uuid('empresa_id');
            $table->text('motivo');
            $table->foreignUuid('atribuido_por')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'item_id'], 'fin_imputacao_item_unique');
            $table->index(['tenant_id', 'empresa_id'], 'fin_imputacao_empresa_index');
            $table->foreign(['tenant_id', 'item_id'], 'fin_imputacao_item_fk')
                ->references(['tenant_id', 'id'])->on('financeiro_itens')
                ->restrictOnDelete()->restrictOnUpdate();
            $table->foreign(['tenant_id', 'empresa_id'], 'fin_imputacao_empresa_fk')
                ->references(['tenant_id', 'id'])->on('empresas')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        if (DB::table('financeiro_item_imputacoes')->exists()) {
            throw new RuntimeException('Existem imputacoes financeiras. Rollback bloqueado.');
        }
        Schema::dropIfExists('financeiro_item_imputacoes');
    }
};
