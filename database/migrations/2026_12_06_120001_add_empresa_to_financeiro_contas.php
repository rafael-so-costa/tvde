<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'id'], 'fin_empresa_tenant_id_unique');
        });

        Schema::table('financeiro_contas', function (Blueprint $table): void {
            $table->uuid('empresa_id')->nullable();
        });

        Schema::table('financeiro_contas', function (Blueprint $table): void {
            $table->foreign(['tenant_id', 'empresa_id'], 'fin_conta_empresa_fk')
                ->references(['tenant_id', 'id'])
                ->on('empresas')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });
    }

    public function down(): void
    {
        if (DB::table('financeiro_contas')->whereNotNull('empresa_id')->exists()) {
            throw new \RuntimeException('Existem contas associadas a empresas.');
        }

        Schema::table('financeiro_contas', function (Blueprint $table): void {
            $table->dropForeign(DB::getDriverName() === 'sqlite'
                ? ['tenant_id', 'empresa_id']
                : 'fin_conta_empresa_fk');
        });

        Schema::table('financeiro_contas', function (Blueprint $table): void {
            $table->dropColumn('empresa_id');
        });

        Schema::table('empresas', function (Blueprint $table): void {
            $table->dropUnique('fin_empresa_tenant_id_unique');
        });
    }
};
