<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'saas_plans',
            function (Blueprint $table): void {
                $table->decimal('price_monthly', 10, 2)
                    ->nullable();

                $table->decimal('price_yearly', 10, 2)
                    ->nullable();
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'saas_plans',
            function (Blueprint $table): void {
                $table->dropColumn([
                    'price_monthly',
                    'price_yearly',
                ]);
            }
        );
    }
};