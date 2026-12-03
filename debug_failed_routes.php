<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$owner = App\Models\User::where('email', 'owner@solusidigital.id')->first();
Illuminate\Support\Facades\Auth::login($owner);
$tenant = App\Models\Tenant::find($owner->active_tenant_id);
app(App\Tenancy\TenantManager::class)->setCurrentTenant($tenant);
Illuminate\Support\Facades\View::share('currentTenant', $tenant);
Illuminate\Support\Facades\View::share('currentCompany', app(App\Tenancy\TenantManager::class)->getCompany());

$routesToTest = [
    '/dashboard',
    '/analytics',
    '/analytics/export/headcount',
    '/wltk',
    '/mentorship',
    '/expatriates',
];

foreach ($routesToTest as $uri) {
    echo "========================================\n";
    echo "Testing: $uri\n";
    $req = Illuminate\Http\Request::create($uri, 'GET');
    try {
        $res = $kernel->handle($req);
        if ($res->getStatusCode() >= 400) {
            echo "Status: " . $res->getStatusCode() . "\n";
            if ($res->exception) {
                echo "Exception: " . get_class($res->exception) . "\n";
                echo "Message: " . $res->exception->getMessage() . "\n";
                echo "File: " . $res->exception->getFile() . ":" . $res->exception->getLine() . "\n";
            }
        } else {
            echo "Status: " . $res->getStatusCode() . " OK\n";
        }
    } catch (\Throwable $e) {
        echo "Exception: " . get_class($e) . "\n";
        echo "Message: " . $e->getMessage() . "\n";
        echo "File: " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
}
