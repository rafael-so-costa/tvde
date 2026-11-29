<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroApuramento extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_apuramentos';

    protected $attributes = [
        'estado' => 'aberto',
    ];

    protected $fillable = [
        'semana_id',
        'motorista_id',
    ];

    protected function casts(): array
    {
        return [
            'total_creditos' => 'decimal:2',
            'total_descontos' => 'decimal:2',
            'saldo_liquido' => 'decimal:2',
            'validado_em' => 'datetime',
            'fechado_em' => 'datetime',
        ];
    }

    public function semana(): BelongsTo
    {
        return $this->belongsTo(
            FinanceiroSemana::class,
            'semana_id'
        );
    }

    public function motorista(): BelongsTo
    {
        return $this->belongsTo(
            Motorista::class,
            'motorista_id'
        );
    }

    public function itens(): HasMany
    {
        return $this->hasMany(
            FinanceiroItem::class,
            'apuramento_id'
        );
    }
}