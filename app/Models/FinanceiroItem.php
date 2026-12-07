<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceiroItem extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_itens';

    protected $fillable = [
        'apuramento_id',
        'rubrica_id',
        'valor',
        'descricao',
        'detalhes',
        'data_referencia',
        'origem_tipo',
        'origem_fornecedor',
        'origem_referencia',
        'chave_idempotencia',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'detalhes' => 'array',
            'data_referencia' => 'date:Y-m-d',
            'validado_em' => 'datetime',
        ];
    }

    public function apuramento(): BelongsTo
    {
        return $this->belongsTo(
            FinanceiroApuramento::class,
            'apuramento_id'
        );
    }

    public function rubrica(): BelongsTo
    {
        return $this->belongsTo(
            FinanceiroRubrica::class,
            'rubrica_id'
        );
    }
}