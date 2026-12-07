<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financeiro_obrigacoes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('apuramento_id');
            $table->uuid('empresa_id');

            $table->decimal('total_creditos', 15, 2);
            $table->decimal('total_descontos', 15, 2);
            $table->decimal('saldo_liquido', 15, 2);

            $table->string('natureza', 20);
            $table->json('snapshot');
            $table->string('plano_sha256', 64);

            $table->foreignUuid('confirmado_por')
                ->nullable()->constrained('users')->nullOnDelete();

            $table->timestamp('confirmado_em');

            $table->unique(
                ['tenant_id', 'id'],
                'fin_obrigacao_tenant_id_unique'
            );

            $table->unique(
                ['tenant_id', 'apuramento_id', 'empresa_id'],
                'fin_obrigacao_grupo_unique'
            );

            $table->index(
                ['tenant_id', 'empresa_id'],
                'fin_obrigacao_empresa_index'
            );

            $table->foreign(
                ['tenant_id', 'apuramento_id'],
                'fin_obrigacao_apuramento_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_apuramentos')
                ->restrictOnDelete()->restrictOnUpdate();

            $table->foreign(
                ['tenant_id', 'empresa_id'],
                'fin_obrigacao_empresa_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('empresas')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        if (DB::table('financeiro_obrigacoes')->exists()) {
            throw new RuntimeException(
                'Existem obrigacoes financeiras. Rollback bloqueado.'
            );
        }

        Schema::dropIfExists('financeiro_obrigacoes');
    }
};
