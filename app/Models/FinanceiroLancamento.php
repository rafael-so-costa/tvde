<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroLancamento extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_lancamentos';

    protected $fillable = [
        'categoria_id',
        'tipo',
        'descricao',
        'valor',
        'data_emissao',
        'data_vencimento',
        'estado',
        'origem_tipo',
        'origem_id',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'data_emissao' => 'date',
            'data_vencimento' => 'date',
        ];
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(
            FinanceiroCategoria::class,
            'categoria_id'
        );
    }

    public function pagamentos(): HasMany
    {
        return $this->hasMany(
            FinanceiroPagamento::class,
            'lancamento_id'
        );
    }
}