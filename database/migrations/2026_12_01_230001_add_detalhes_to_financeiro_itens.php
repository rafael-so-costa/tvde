<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financeiro_itens', function (Blueprint $table): void {
            $table->json('detalhes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('financeiro_itens', function (Blueprint $table): void {
            $table->dropColumn('detalhes');
        });
    }
};
