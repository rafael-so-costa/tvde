<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroSemana extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_semanas';

    protected $attributes = [
        'estado' => 'aberta',
    ];

    protected $fillable = [
        'ano_iso',
        'numero_semana',
        'data_inicio',
        'data_fim',
    ];

    protected function casts(): array
    {
        return [
            'ano_iso' => 'integer',
            'numero_semana' => 'integer',
            'data_inicio' => 'date:Y-m-d',
            'data_fim' => 'date:Y-m-d',
            'validada_em' => 'datetime',
            'fechada_em' => 'datetime',
            'arquivada_em' => 'datetime',
        ];
    }

    public function apuramentos(): HasMany
    {
        return $this->hasMany(
            FinanceiroApuramento::class,
            'semana_id'
        );
    }
}