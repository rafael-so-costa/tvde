<?php

namespace App\Services;

use App\Models\Tenant;

class TenantContext
{
    private ?string $tenantId = null;

    public function set(?string $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function id(): ?string
    {
        return $this->tenantId;
    }

    public function hasTenant(): bool
    {
        return $this->tenantId !== null;
    }

    public function tenant(): ?Tenant
    {
        if (!$this->tenantId) {
            return null;
        }

        return Tenant::find($this->tenantId);
    }

    public function requireId(): string
    {
        if (!$this->tenantId) {
            abort(403, "Selecione uma organiza\u{00e7}\u{00e3}o para aceder a este recurso.");
        }

        return $this->tenantId;
    }

    public function clear(): void
    {
        $this->tenantId = null;
    }
}
