<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Models\Company;

class TenantManager
{
    protected ?Tenant $currentTenant = null;
    protected ?Company $currentCompany = null;

    /**
     * Set the currently active tenant in the application container.
     */
    public function setCurrentTenant(?Tenant $tenant): self
    {
        $this->currentTenant = $tenant;

        if ($tenant) {
            // Find default or primary company for this tenant
            $this->currentCompany = Company::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->first();
        } else {
            $this->currentCompany = null;
        }

        return $this;
    }

    /**
     * Alias for setCurrentTenant for compatibility with test suites and helpers.
     */
    public function setTenant(?Tenant $tenant): self
    {
        return $this->setCurrentTenant($tenant);
    }

    /**
     * Get the active tenant model instance.
     */
    public function getTenant(): ?Tenant
    {
        return $this->currentTenant;
    }

    /**
     * Check if a tenant is currently bound.
     */
    public function hasActiveTenant(): bool
    {
        return !is_null($this->currentTenant);
    }

    /**
     * Get the active tenant ID.
     */
    public function getActiveTenantId(): ?int
    {
        return $this->currentTenant?->id;
    }

    /**
     * Alias for getActiveTenantId.
     */
    public function getCurrentTenantId(): ?int
    {
        return $this->getActiveTenantId();
    }

    /**
     * Get active primary company.
     */
    public function getCompany(): ?Company
    {
        return $this->currentCompany;
    }

    /**
     * Resolve the primary company strictly scoped to the active (or specified) tenant.
     */
    public function resolveCompany(?int $tenantId = null): ?Company
    {
        $resolvedTenantId = $tenantId ?? $this->getActiveTenantId();
        if (!$resolvedTenantId) {
            return null;
        }

        if ($this->currentCompany && (int) $this->currentCompany->tenant_id === (int) $resolvedTenantId) {
            return $this->currentCompany;
        }

        return Company::withoutGlobalScopes()
            ->where('tenant_id', $resolvedTenantId)
            ->first();
    }

    /**
     * Resolve the primary company for the active tenant or abort with 404.
     */
    public function requireCompany(?int $tenantId = null): Company
    {
        $company = $this->resolveCompany($tenantId);
        abort_if(!$company, 404, 'Data profil perusahaan untuk ruang kerja Anda belum tersedia. Silakan hubungi administrator.');

        return $company;
    }
}

