<?php

namespace Database\Seeders;

use App\Models\SaasPlan;
use Illuminate\Database\Seeder;

class SaasPlanSeeder extends Seeder
{
    public function run(): void
    {
        SaasPlan::firstOrCreate(
            [
                'codigo' => 'starter',
            ],
            [
                'nome' => 'Starter',

                'descricao' => 'Plano base do FrotaPRO.',

                'ativo' => true,

                'limits' => [
                    'empresas' => 1,
                    'veiculos' => 10,
                    'motoristas' => 10,
                    'utilizadores' => 10,
                ],

                'features' => [
                    'multi_company' => false,
                    'integracoes' => false,
                    'relatorios_avancados' => false,
                ],

                'ordem' => 10,
            ]
        );
    }
}
