<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financeiro_contas', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->string('nome', 120);
            $table->string('tipo', 30);
            $table->string('moeda', 3)->default('EUR');
            $table->decimal('saldo_inicial', 15, 2)->default(0);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'id'],
                'fin_conta_tenant_id_unique'
            );
            $table->unique(
                ['tenant_id', 'nome'],
                'fin_conta_nome_unique'
            );
        });

        Schema::create('financeiro_categorias', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->string('nome', 120);
            $table->string('tipo', 20);
            $table->boolean('ativo')->default(true);
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'id'],
                'fin_categoria_tenant_id_unique'
            );
            $table->unique(
                ['tenant_id', 'tipo', 'nome'],
                'fin_categoria_nome_unique'
            );
        });

        Schema::create('financeiro_lancamentos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->uuid('categoria_id')->nullable();

            $table->string('tipo', 20);
            $table->string('descricao', 255);
            $table->decimal('valor', 15, 2);

            $table->date('data_emissao');
            $table->date('data_vencimento')->nullable();

            $table->string('estado', 30)->default('pendente');

            $table->string('origem_tipo', 60)->nullable();
            $table->uuid('origem_id')->nullable();

            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->unique(
                ['tenant_id', 'id'],
                'fin_lancamento_tenant_id_unique'
            );

            $table->unique(
                ['tenant_id', 'origem_tipo', 'origem_id'],
                'fin_lancamento_origem_unique'
            );

            $table->index(
                ['tenant_id', 'estado', 'data_vencimento'],
                'fin_lancamento_estado_data_index'
            );

            $table->index(
                ['tenant_id', 'tipo', 'data_emissao'],
                'fin_lancamento_tipo_data_index'
            );

            $table->foreign(
                ['tenant_id', 'categoria_id'],
                'fin_lancamento_categoria_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_categorias')
                ->restrictOnDelete();
        });

        Schema::create('financeiro_pagamentos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->uuid('lancamento_id');
            $table->uuid('conta_id');

            $table->decimal('valor', 15, 2);
            $table->date('data_pagamento');
            $table->string('metodo', 30);
            $table->string('referencia', 120)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->text('observacoes')->nullable();

            $table->foreignUuid('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->foreign(
                ['tenant_id', 'lancamento_id'],
                'fin_pagamento_lancamento_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_lancamentos')
                ->restrictOnDelete();

            $table->foreign(
                ['tenant_id', 'conta_id'],
                'fin_pagamento_conta_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_contas')
                ->restrictOnDelete();

            $table->unique(
                ['tenant_id', 'idempotency_key'],
                'fin_pagamento_idempotencia_unique'
            );

            $table->index(
                ['tenant_id', 'data_pagamento'],
                'fin_pagamento_tenant_data_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financeiro_pagamentos');
        Schema::dropIfExists('financeiro_lancamentos');
        Schema::dropIfExists('financeiro_categorias');
        Schema::dropIfExists('financeiro_contas');
    }
};