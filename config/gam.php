<?php

return [
    'application_name' => env('GAM_APPLICATION_NAME', 'Horus Media Platform'),
    'rest' => [
        'base_url' => env('GAM_REST_BASE_URL', 'https://admanager.googleapis.com/v1'),
        'timeout' => (int) env('GAM_REST_TIMEOUT', 30),
    ],
    'soap' => [
        // Google Ads Developer Blog, 2026-12-08. Keep dates out of business logic.
        'new_clients_cutoff' => '2027-02-01',
        'sunsets' => [
            'v202602' => '2027-03-01',
            'v202605' => '2027-06-01',
            'v202608' => '2028-03-01',
        ],
        // Emergency rollback only. Empty means discover the newest generated
        // version shipped by googleads/googleads-php-lib at runtime.
        'version_override' => env('GAM_SOAP_VERSION_OVERRIDE'),
    ],
    'oauth' => [
        'scope' => 'https://www.googleapis.com/auth/admanager',
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ],
    'onboarding' => [
        'storage_path' => storage_path('app/private/gam-credentials'),
        'oauth_app_reference' => env('GAM_REPORTING_OAUTH_APP_REFERENCE'),
    ],
    'retry' => [
        'read_attempts' => (int) env('GAM_READ_ATTEMPTS', 3),
        'write_attempts' => (int) env('GAM_SAFE_WRITE_ATTEMPTS', 2),
        'base_delay_ms' => (int) env('GAM_RETRY_BASE_DELAY_MS', 250),
    ],
    'dry_run_default' => env('GAM_DRY_RUN_DEFAULT', true),
    'credential_reference_prefixes' => ['env:', 'file:'],
    'required_permissions' => ['api.access', 'network.read'],
];
