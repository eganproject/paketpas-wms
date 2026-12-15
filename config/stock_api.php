<?php

return [
    'enabled' => (bool) env('STOCK_API_ENABLED', true),
    'warehouse_code' => env('STOCK_API_WAREHOUSE_CODE', 'WMSPAKETPAS'),
    'token' => env('STOCK_API_TOKEN'),
    // Token lama di .env (STOCK_API_TOKEN) melayani tenant ini. Tenant lain
    // memakai tokennya sendiri (tenants.stock_api_token_hash).
    'token_tenant_id' => (int) env('STOCK_API_TOKEN_TENANT_ID', 1),
    'rate_limit_per_minute' => (int) env('STOCK_API_RATE_LIMIT_PER_MINUTE', 60),
];
