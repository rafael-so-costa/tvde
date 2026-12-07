<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financeiro_semana_eventos', function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->foreignUuid('tenant_id')
                ->constrained('tenants')
                ->restrictOnDelete();

            $table->uuid('semana_id');

            $table->foreignUuid('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('acao', 40);
            $table->string('estado_anterior', 30);
            $table->string('estado_novo', 30);
            $table->text('motivo')->nullable();
            $table->timestamp('created_at');

            $table->foreign(
                ['tenant_id', 'semana_id'],
                'fin_semana_evento_semana_fk'
            )
                ->references(['tenant_id', 'id'])
                ->on('financeiro_semanas')
                ->restrictOnDelete();

            $table->index(
                ['tenant_id', 'semana_id', 'created_at'],
                'fin_semana_evento_data_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financeiro_semana_eventos');
    }
};
