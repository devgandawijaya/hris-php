<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Services\Integration\MobileOpenApiService;
use Illuminate\Http\JsonResponse;

class MobileOpenApiController extends Controller
{
    public function __construct(
        protected MobileOpenApiService $mobileOpenApiService
    ) {}

    public function spec(): JsonResponse
    {
        return response()->json(
            $this->mobileOpenApiService->getSpec(),
            200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );
    }
}
