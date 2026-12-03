<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$routes = app('router')->getRoutes();

// Test as Owner
$owner = App\Models\User::where('email', 'owner@solusidigital.id')->first();
$superAdmin = App\Models\User::where('email', 'superadmin@rihris.id')->first();
$employee = App\Models\User::where('email', 'budi@solusidigital.id')->first();

echo "Testing all parameterless GET routes...\n\n";

$tested = 0;
$passed = 0;
$failed = [];

foreach ($routes as $route) {
    if (!in_array('GET', $route->methods())) continue;
    $uri = $route->uri();
    if (str_contains($uri, '{')) continue;
    if (str_starts_with($uri, '_')) continue;
    if (str_starts_with($uri, 'sanctum')) continue;
    if (str_starts_with($uri, 'api')) continue;

    $tested++;
    
    // Determine user to test with
    if (str_starts_with($uri, 'super-admin')) {
        $user = $superAdmin;
    } elseif (str_starts_with($uri, 'ess')) {
        $user = $employee;
    } elseif ($uri === '/' || $uri === 'login' || $uri === 'register') {
        $user = null;
    } else {
        $user = $owner;
    }

    $request = Illuminate\Http\Request::create('/' . ltrim($uri, '/'), 'GET');
    
    if ($user) {
        Illuminate\Support\Facades\Auth::login($user);
        if ($user->active_tenant_id) {
            $tenant = App\Models\Tenant::find($user->active_tenant_id);
            if ($tenant) {
                app(App\Tenancy\TenantManager::class)->setCurrentTenant($tenant);
                Illuminate\Support\Facades\View::share('currentTenant', $tenant);
                Illuminate\Support\Facades\View::share('currentCompany', app(App\Tenancy\TenantManager::class)->getCompany());
            }
        }
    } else {
        Illuminate\Support\Facades\Auth::logout();
    }

    try {
        $response = $kernel->handle($request);
        $status = $response->getStatusCode();
        
        if ($status >= 200 && $status < 400) {
            $passed++;
            echo "[OK $status] /$uri\n";
        } else {
            $failed[] = ['uri' => $uri, 'status' => $status, 'error' => 'HTTP status ' . $status];
            echo "[FAIL $status] /$uri\n";
        }
    } catch (\Throwable $e) {
        $failed[] = ['uri' => $uri, 'status' => 500, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()];
        echo "[ERROR 500] /$uri -> " . $e->getMessage() . " in " . basename($e->getFile()) . ":" . $e->getLine() . "\n";
    }
}

echo "\n============================================\n";
echo "Total Tested: $tested | Passed: $passed | Failed: " . count($failed) . "\n";
echo "============================================\n";

if (!empty($failed)) {
    echo "\nFailed Routes Breakdown:\n";
    foreach ($failed as $f) {
        echo "- /{$f['uri']} (Status: {$f['status']}): {$f['error']}\n";
        if (isset($f['file'])) echo "  At: {$f['file']}\n";
    }
}
