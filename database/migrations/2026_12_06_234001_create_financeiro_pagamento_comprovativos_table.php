<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('financeiro_pagamentos', function (Blueprint $t): void {
            $t->unique(['tenant_id','id'], 'fin_pagamento_tenant_id_unique');
        });

        Schema::create('financeiro_pagamento_comprovativos', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->uuid('tenant_id');
            $t->uuid('pagamento_id');
            $t->string('mime', 40);
            $t->unsignedInteger('bytes');
            $t->string('sha256', 64);
            $t->longText('conteudo_cifrado');
            $t->foreignUuid('created_by')->nullable()
                ->constrained('users')->nullOnDelete();
            $t->timestamp('created_at');

            $t->unique(
                ['tenant_id','pagamento_id'],
                'fin_comprovativo_pagamento_unique'
            );

            $t->foreign(
                ['tenant_id','pagamento_id'],
                'fin_comprovativo_pagamento_fk'
            )->references(['tenant_id','id'])
                ->on('financeiro_pagamentos')
                ->restrictOnDelete()->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        if (
            Schema::hasTable('financeiro_pagamento_comprovativos') &&
            DB::table('financeiro_pagamento_comprovativos')->exists()
        ) {
            throw new RuntimeException('Existem comprovativos financeiros.');
        }

        Schema::dropIfExists('financeiro_pagamento_comprovativos');

        Schema::table('financeiro_pagamentos', function (Blueprint $t): void {
            $t->dropUnique('fin_pagamento_tenant_id_unique');
        });
    }
};
