<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceiroPagamento extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_pagamentos';

    protected $fillable = [
        'lancamento_id',
        'conta_id',
        'valor',
        'data_pagamento',
        'metodo',
        'referencia',
        'idempotency_key',
        'observacoes',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'data_pagamento' => 'date',
        ];
    }

    public function lancamento(): BelongsTo
    {
        return $this->belongsTo(
            FinanceiroLancamento::class,
            'lancamento_id'
        );
    }

    public function conta(): BelongsTo
    {
        return $this->belongsTo(
            FinanceiroConta::class,
            'conta_id'
        );
    }
}