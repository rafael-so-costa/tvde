<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait BelongsToFinanceiroTenant
{
    public function scopeDoTenant(
        Builder $query,
        string $tenantId
    ): Builder {
        return $query->where(
            $this->qualifyColumn('tenant_id'),
            $tenantId
        );
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}