<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Permite garantir ao nivel da base de dados
         * que um motorista pertence ao mesmo tenant
         * do apuramento financeiro.
         */
        Schema::table('motoristas', function (Blueprint $table): void {
            $table->unique(
                ['tenant_id', 'id'],
                'fin_motorista_tenant_id_unique'
            );
        });

        Schema::create('financeiro_semanas', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->unsignedSmallInteger('ano_iso');
            $table->unsignedTinyInteger('numero_semana');

            $table->date('data_inicio');
            $table->date('data_fim');

            $table->string('estado', 30)->default('aberta');

            $table->timestamp('validada_em')->nullable();
            $table->timestamp('fechada_em')->nullable();
            $table->timestamp('arquivada_em')->nullable();

            $table->timestamps();

            $table->unique(
                ['tenant_id', 'id'],
                'fin_semana_tenant_id_unique'
            );

            $table->unique(
                ['tenant_id', 'ano_iso', 'numero_semana'],
                'fin_semana_periodo_unique'
            );

            $table->index(
                ['tenant_id', 'estado', 'data_inicio'],
                'fin_semana_estado_data_index'
            );
        });

        Schema::create('financeiro_rubricas', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->string('codigo', 64);
            $table->string('nome', 120);

            // credito ou desconto
            $table->string('natureza', 20);

            $table->unsignedInteger('ordem')->default(0);
            $table->boolean('ativo')->default(true);

            $table->timestamps();

            $table->unique(
                ['tenant_id', 'id'],
                'fin_rubrica_tenant_id_unique'
            );

            $table->unique(
                ['tenant_id', 'codigo'],
                'fin_rubrica_codigo_unique'
            );

            $table->index(
                ['tenant_id', 'natureza', 'ordem'],
                'fin_rubrica_natureza_ordem_index'
            );
        });

        Schema::create('financeiro_apuramentos', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->uuid('semana_id');
            $table->uuid('motorista_id');

            $table->string('estado', 30)->default('aberto');

            /*
             * Valores de fechamento.
             * Permanecem nulos enquanto nao forem
             * calculados e validados pelo servidor.
             */
            $table->decimal('total_creditos', 15, 2)->nullable();
            $table->decimal('total_descontos', 15, 2)->nullable();
            $table->decimal('saldo_liquido', 15, 2)->nullable();

            $table->timestamp('validado_em')->nullable();
            $table->timestamp('fechado_em')->nullable();

            $table->timestamps();

            $table->unique(
                ['tenant_id', 'id'],
                'fin_apuramento_tenant_id_unique'
            );

            $table->unique(
                ['tenant_id', 'semana_id', 'motorista_id'],
                'fin_apuramento_motorista_semana_unique'
            );

            $table->foreign(
                ['tenant_id', 'semana_id'],
                'fin_apuramento_semana_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_semanas')
                ->restrictOnDelete();

            $table->foreign(
                ['tenant_id', 'motorista_id'],
                'fin_apuramento_motorista_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('motoristas')
                ->restrictOnDelete();
        });

        Schema::create('financeiro_itens', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->uuid('apuramento_id');
            $table->uuid('rubrica_id');

            $table->decimal('valor', 15, 2);
            $table->string('descricao', 255);

            $table->date('data_referencia');

            /*
             * manual, integracao ou ficheiro.
             * O fornecedor e a referencia externa
             * permitem sincronizacao idempotente.
             */
            $table->string('origem_tipo', 30)->default('manual');

            $table->string('origem_fornecedor', 60)->nullable();
            $table->string('origem_referencia', 150)->nullable();

            $table->string('chave_idempotencia', 120)->nullable();

            $table->string('estado', 30)->default('pendente');

            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignUuid('validado_por')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamp('validado_em')->nullable();

            $table->timestamps();

            $table->foreign(
                ['tenant_id', 'apuramento_id'],
                'fin_item_apuramento_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_apuramentos')
                ->restrictOnDelete();

            $table->foreign(
                ['tenant_id', 'rubrica_id'],
                'fin_item_rubrica_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_rubricas')
                ->restrictOnDelete();

            $table->unique(
                ['tenant_id', 'chave_idempotencia'],
                'fin_item_idempotencia_unique'
            );

            $table->unique(
                [
                    'tenant_id',
                    'origem_fornecedor',
                    'origem_referencia',
                ],
                'fin_item_origem_unique'
            );

            $table->index(
                ['tenant_id', 'apuramento_id', 'rubrica_id'],
                'fin_item_apuramento_rubrica_index'
            );

            $table->index(
                ['tenant_id', 'estado', 'data_referencia'],
                'fin_item_estado_data_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financeiro_itens');
        Schema::dropIfExists('financeiro_apuramentos');
        Schema::dropIfExists('financeiro_rubricas');
        Schema::dropIfExists('financeiro_semanas');

        Schema::table('motoristas', function (Blueprint $table): void {
            $table->dropUnique('fin_motorista_tenant_id_unique');
        });
    }
};