<?php

return [
    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY', 'SB-Mid-client-demo123456'),
        'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
    ],

    'whatsapp' => [
        'endpoint' => env('WHATSAPP_GATEWAY_ENDPOINT'),
        'token' => env('WHATSAPP_GATEWAY_TOKEN'),
        'business_number' => env('WHATSAPP_BUSINESS_NUMBER', '082218866002'),
    ],
];
