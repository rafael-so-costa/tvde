<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFinanceiroTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroCategoria extends Model
{
    use HasUuids;
    use BelongsToFinanceiroTenant;

    protected $table = 'financeiro_categorias';

    protected $fillable = [
        'nome',
        'tipo',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
        ];
    }

    public function lancamentos(): HasMany
    {
        return $this->hasMany(
            FinanceiroLancamento::class,
            'categoria_id'
        );
    }
}