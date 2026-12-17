<?php

namespace App\Support\Scopes;

use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    /**
     * Apply the tenant scope to a given Eloquent query builder.
     */
    public function apply(Builder $builder, Model $model): void
    {
        /** @var TenantManager $tenantManager */
        $tenantManager = app(TenantManager::class);

        if ($tenantManager->hasActiveTenant()) {
            $table = $model->getTable();
            $tenantId = $tenantManager->getActiveTenantId();

            if (method_exists($model, 'includesGlobalTenantRows') && $model->includesGlobalTenantRows()) {
                $builder->where(function (Builder $query) use ($table, $tenantId) {
                    $query->where($table . '.tenant_id', '=', $tenantId)
                        ->orWhereNull($table . '.tenant_id');
                });
            } else {
                $builder->where($table . '.tenant_id', '=', $tenantId);
            }
            return;
        }

        // Defense-in-depth fail-closed guard for HTTP requests on tenant-protected routes
        if (!app()->runningInConsole() && app()->bound('request')) {
            $request = app('request');
            $route = $request->route();
            if ($route && in_array('tenant.access', $route->gatherMiddleware(), true)) {
                $builder->whereRaw('1 = 0');
            }
        }
    }
}

