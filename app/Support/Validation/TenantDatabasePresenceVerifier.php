<?php

namespace App\Support\Validation;

use App\Tenancy\TenantManager;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Validation\DatabasePresenceVerifier;

class TenantDatabasePresenceVerifier extends DatabasePresenceVerifier
{
    /**
     * Global or cross-tenant tables that must never be implicitly filtered by tenant_id.
     */
    protected const GLOBAL_TABLES = [
        'tenants',
        'users',
        'subscription_plans',
        'roles',
        'permissions',
        'role_permissions',
        'user_roles',
        'tenant_user_access',
        'holidays',
        'cms_settings',
        'cms_sliders',
        'cms_features',
        'cms_modules',
        'cms_faqs',
        'cms_testimonials',
        'cms_contact_messages',
        'password_reset_tokens',
        'sessions',
        'jobs',
        'job_batches',
        'failed_jobs',
        'migrations',
        'cache',
        'cache_locks',
        'cron_execution_logs',
    ];

    /**
     * In-memory cache of whether a given connection+table has a tenant_id column.
     *
     * @var array<string, bool>
     */
    protected static array $tenantColumnCache = [];

    public function __construct(
        ConnectionResolverInterface $db,
        protected TenantManager $tenantManager
    ) {
        parent::__construct($db);
    }

    protected function table($table)
    {
        $query = parent::table($table);

        if (!$this->tenantManager->hasActiveTenant()) {
            return $query;
        }

        $cleanTable = trim((string) $table, '`"[]');
        if (str_contains($cleanTable, '.')) {
            $parts = explode('.', $cleanTable);
            $cleanTable = end($parts);
        }

        if (in_array($cleanTable, self::GLOBAL_TABLES, true)) {
            return $query;
        }

        if ($this->tableHasTenantColumn($cleanTable)) {
            $query->where($cleanTable . '.tenant_id', '=', $this->tenantManager->getActiveTenantId());
        }

        return $query;
    }

    protected function tableHasTenantColumn(string $table): bool
    {
        $connectionName = $this->connection ?: $this->db->getDefaultConnection();
        $cacheKey = "{$connectionName}:{$table}";

        if (!array_key_exists($cacheKey, self::$tenantColumnCache)) {
            self::$tenantColumnCache[$cacheKey] = $this->db
                ->connection($this->connection)
                ->getSchemaBuilder()
                ->hasColumn($table, 'tenant_id');
        }

        return self::$tenantColumnCache[$cacheKey];
    }
}
