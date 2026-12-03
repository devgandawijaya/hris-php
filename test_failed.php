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

$routes = ['/dashboard', '/analytics', '/wltk', '/mentorship', '/expatriates'];

foreach ($routes as $r) {
    echo "========================================\n";
    echo "Testing $r\n";
    $req = Illuminate\Http\Request::create($r, 'GET');
    try {
        $res = $kernel->handle($req);
        echo "Status: " . $res->getStatusCode() . "\n";
        if ($res->getStatusCode() >= 400 && isset($res->exception)) {
            echo "Exception: " . $res->exception->getMessage() . "\n";
            echo "In: " . $res->exception->getFile() . ":" . $res->exception->getLine() . "\n";
        }
    } catch (\Throwable $e) {
        echo "Exception: " . $e->getMessage() . "\n";
        echo "In: " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
}
