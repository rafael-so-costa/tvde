<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroConta extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_contas';

    protected $fillable = [
        'nome',
        'tipo',
        'moeda',
        'saldo_inicial',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'saldo_inicial' => 'decimal:2',
            'ativo' => 'boolean',
        ];
    }

    public function pagamentos(): HasMany
    {
        return $this->hasMany(
            FinanceiroPagamento::class,
            'conta_id'
        );
    }
}