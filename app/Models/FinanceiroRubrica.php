<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroRubrica extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_rubricas';

    protected $fillable = [
        'codigo',
        'nome',
        'natureza',
        'ordem',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'ordem' => 'integer',
            'ativo' => 'boolean',
        ];
    }

    public function itens(): HasMany
    {
        return $this->hasMany(
            FinanceiroItem::class,
            'rubrica_id'
        );
    }
}