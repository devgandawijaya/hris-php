<?php

namespace App\Support\Traits;

use App\Models\Role;
use App\Models\Permission;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

trait HasRolesAndPermissions
{
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot('tenant_id')
            ->withTimestamps();
    }

    /**
     * Resolve roles strictly scoped to the currently active tenant (or global roles with null tenant_id).
     */
    public function scopedRoles(?int $tenantId = null): Collection
    {
        $activeTenantId = $tenantId
            ?? app(TenantManager::class)->getActiveTenantId()
            ?? $this->active_tenant_id;

        if (!$activeTenantId) {
            return $this->roles()->get();
        }

        $roles = $this->roles()
            ->where(function ($query) use ($activeTenantId) {
                $query->where('user_roles.tenant_id', $activeTenantId)
                    ->orWhereNull('user_roles.tenant_id');
            })
            ->get();

        // Also include the primary role stored on tenant_user_access.role_id pivot for consistency
        if (method_exists($this, 'tenants')) {
            $tenantPivotRoleId = $this->tenants()
                ->where('tenants.id', $activeTenantId)
                ->value('tenant_user_access.role_id');

            if ($tenantPivotRoleId && !$roles->contains('id', $tenantPivotRoleId)) {
                $pivotRole = Role::withoutGlobalScopes()->find($tenantPivotRoleId);
                if ($pivotRole) {
                    $roles->push($pivotRole);
                }
            }
        }

        return $roles;
    }

    /**
     * Check if user has specific role by slug within the active tenant.
     */
    public function hasRole(string|array $roles, ?int $tenantId = null): bool
    {
        if ($this->is_super_admin) {
            return true;
        }

        $roleSlugs = is_array($roles) ? $roles : [$roles];

        return $this->scopedRoles($tenantId)->pluck('slug')->intersect($roleSlugs)->isNotEmpty();
    }

    /**
     * Check if user has specific permission within the active tenant.
     */
    public function hasPermission(string $permission, ?int $tenantId = null): bool
    {
        if ($this->is_super_admin) {
            return true;
        }

        foreach ($this->scopedRoles($tenantId)->loadMissing('permissions') as $role) {
            if ($role->permissions->pluck('slug')->contains($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if user has management / HR admin access for the active tenant.
     */
    public function hasManagementAccess(?int $tenantId = null): bool
    {
        if ($this->is_super_admin) {
            return true;
        }

        $activeTenantId = $tenantId
            ?? app(TenantManager::class)->getActiveTenantId()
            ?? $this->active_tenant_id;

        if ($activeTenantId && $this->tenants()->where('tenants.id', $activeTenantId)->wherePivot('is_owner', true)->exists()) {
            return true;
        }

        return $this->hasRole(\App\Http\Middleware\EnsureCompanyAdminAccess::MANAGEMENT_ROLES, $activeTenantId);
    }

    /**
     * Assign role to user for a specific tenant.
     */
    public function assignRole(Role|string $role, ?int $tenantId = null): void
    {
        $tenantId = $tenantId ?? app(TenantManager::class)->getActiveTenantId() ?? $this->active_tenant_id;

        $roleModel = is_string($role)
            ? Role::where('slug', $role)
                ->where(function ($q) use ($tenantId) {
                    $q->whereNull('tenant_id');
                    if ($tenantId) {
                        $q->orWhere('tenant_id', $tenantId);
                    }
                })
                ->firstOrFail()
            : $role;

        $exists = $this->roles()
            ->where('roles.id', $roleModel->id)
            ->wherePivot('tenant_id', $tenantId)
            ->exists();

        if (!$exists) {
            $this->roles()->attach($roleModel->id, ['tenant_id' => $tenantId]);
        }
    }
}

