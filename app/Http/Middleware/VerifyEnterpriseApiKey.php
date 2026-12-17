<?php

namespace App\Http\Middleware;

use App\Services\Integration\EnterpriseApiService;
use App\Services\Security\AuditService;
use App\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyEnterpriseApiKey
{
    public function __construct(
        protected EnterpriseApiService $apiService,
        protected TenantManager $tenantManager,
        protected AuditService $auditService
    ) {}

    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $headerKey = $request->header('X-API-KEY');
        if (!$headerKey && $request->bearerToken()) {
            $headerKey = $request->bearerToken();
        }

        if (!$headerKey) {
            return response()->json([
                'success' => false,
                'message' => 'Header X-API-KEY atau Bearer token wajib disertakan.',
                'request_id' => $request->attributes->get('request_id'),
            ], 401);
        }

        $apiKey = $this->apiService->validateApiKey($headerKey);
        if (!$apiKey || !$apiKey->tenant) {
            return response()->json([
                'success' => false,
                'message' => 'API Key tidak valid atau telah kedaluwarsa.',
                'request_id' => $request->attributes->get('request_id'),
            ], 401);
        }

        $tenant = $apiKey->tenant;

        if ($tenant->status === 'suspended') {
            return response()->json([
                'success' => false,
                'message' => 'Akses API ditolak karena akun perusahaan sedang ditangguhkan.',
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        if ($tenant->status === 'expired') {
            return response()->json([
                'success' => false,
                'message' => 'Akses API ditolak karena masa aktif langganan perusahaan telah berakhir.',
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        if (!$this->auditService->isIpAllowed($tenant->id, $request->ip() ?? '127.0.0.1')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses API dari alamat IP ini tidak diizinkan oleh kebijakan keamanan perusahaan.',
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        if ($scope && !$this->hasScope($apiKey, $scope)) {
            return response()->json([
                'success' => false,
                'message' => "API Key ini tidak memiliki izin akses untuk ruang lingkup '{$scope}'.",
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        // Set tenant context for this API request and enrich structured logs
        $this->tenantManager->setCurrentTenant($tenant);
        $request->attributes->set('api_key', $apiKey);
        Log::shareContext([
            'tenant_id' => $tenant->id,
            'api_key_id' => $apiKey->id,
        ]);

        return $next($request);
    }

    protected function hasScope($apiKey, string $scope): bool
    {
        $permissions = $apiKey->permissions ?? ['*'];
        if (in_array('*', $permissions)) {
            return true;
        }

        return in_array($scope, $permissions);
    }
}
